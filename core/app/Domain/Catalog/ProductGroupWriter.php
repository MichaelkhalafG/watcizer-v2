<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use App\Domain\Activity\ActivityLog;
use App\Domain\Inventory\StockTarget;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use App\Support\LegacySlug;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE WRITER OF PRODUCT GROUPS (2 Jan 2027, the dashboard's Variants page). Saving a group never changes a product, its
 * price or its stock. A product is in one group: the database says so (`cpgm_product_unique`), and a product of another
 * group is taken only when the team said "move it here".
 *
 * @phpstan-type GroupMember array{product_id: int, color_id: ?int, size_id: ?int, other_ar: ?string, other_en: ?string}
 * @phpstan-type GroupShop array{is_visible: bool, slug: ?string, meta_title_ar: ?string, meta_title_en: ?string, meta_description_ar: ?string, meta_description_en: ?string}
 * @phpstan-type GroupData array{by_color: bool, by_size: bool, by_other: bool, other_name_ar: ?string, other_name_en: ?string, title_ar: string, title_en: string, description_ar: ?string, description_en: ?string, image_path: ?string, default_product_id: int, members: list<GroupMember>, shops: array<int, GroupShop>}
 */
final class ProductGroupWriter
{
    public const MAX_MEMBERS = 60;

    private const ATTEMPTS = 3;

    public function __construct(private readonly StorefrontCache $cache) {}

    /**
     * @param  GroupData  $data
     */
    public function save(?int $id, array $data, bool $move, ?int $actorId): int
    {
        $data = $this->clean($data);
        $shops = [];
        $touched = [];
        try {
            // two people at once: the one the database turned away tries again, and then sees what the other one saved
            // (the change is a closure of its own: an arrow function would hand it COPIES of $shops and $touched, and nothing would be flushed)
            $change = function () use ($id, $data, $move, $actorId, &$shops, &$touched): int {
                $shops = [];
                $before = $id === null ? [] : self::picture($id, lock: true);
                if ($id !== null && $before === []) {
                    throw new FieldRefusal('group', ManageText::t('groups.gone', 'هذه المجموعة حُذفت. افتح القائمة من جديد.'));
                }
                $row = [
                    'by_color' => $data['by_color'], 'by_size' => $data['by_size'], 'by_other' => $data['by_other'],
                    'other_name_ar' => $data['other_name_ar'], 'other_name_en' => $data['other_name_en'],
                    'title_ar' => $data['title_ar'], 'title_en' => $data['title_en'],
                    'description_ar' => $data['description_ar'], 'description_en' => $data['description_en'],
                    'image_path' => $data['image_path'], 'default_product_id' => $data['default_product_id'],
                    'updated_by' => $actorId, 'updated_at' => now(),
                ];
                if ($id === null) {
                    $id = (int) DB::table('catalog_product_groups')->insertGetId($row + ['created_by' => $actorId, 'created_at' => now()]);
                } else {
                    DB::table('catalog_product_groups')->where('id', $id)->update($row);
                }
                $touched = $this->members($id, $data['members'], $move);
                foreach ($data['shops'] as $storefrontId => $shop) {
                    $this->shop($id, $storefrontId, $shop, $data['title_en']);
                    $shops[] = $storefrontId;
                }
                ActivityLog::record('catalog_product_groups', $id, $before === [] ? ActivityLog::CREATED : ActivityLog::UPDATED, $before, self::picture($id), $data['title_en']);

                return $id;
            };
            $id = self::again(fn (): int => DB::transaction($change, self::ATTEMPTS));
        } catch (UniqueConstraintViolationException $e) {
            // two people at once: the database kept one of them
            throw str_contains($e->getMessage(), 'cpgm_product_unique')
                ? new FieldRefusal('members', ManageText::t('groups.taken_now', 'أضاف شخص آخر أحد هذه المنتجات إلى مجموعة في هذه اللحظة. حدّث الصفحة وراجع.'))
                : new FieldRefusal('shops', ManageText::t('groups.address_taken_now', 'استُخدم رابط المجموعة في هذه اللحظة. احفظ مرة أخرى.'));
        }
        $this->flush([...$shops, ...$this->shopsOf($touched)]);

        return $id;
    }

    /** The group only: its products stay as they are, and its addresses lead permanently to its default product. */
    public function delete(int $id): void
    {
        $shops = DB::transaction(function () use ($id): array {
            $before = self::picture($id, lock: true);
            if ($before === []) {
                return [];
            }
            $group = Row::cast(DB::table('catalog_product_groups')->where('id', $id)->first(['default_product_id', 'title_en']) ?? new \stdClass);
            $members = Coerce::intList(DB::table('catalog_product_group_members')->where('group_id', $id)->orderBy('position')->pluck('product_id'));
            $order = array_values(array_unique([...array_filter([Row::nint($group, 'default_product_id')]), ...$members]));
            $shops = [];
            foreach (DB::table('storefront_product_groups')->where('group_id', $id)->get(['storefront_id', 'slug']) as $shop) {
                $storefrontId = Row::int($shop, 'storefront_id');
                $shops[] = $storefrontId;
                $slug = Row::str($shop, 'slug');
                DB::table('storefront_product_groups')->where('group_id', $id)->where('storefront_id', $storefrontId)->delete();
                $target = self::productAddress($storefrontId, $order);
                if ($target !== null) {
                    GroupAddress::lead($storefrontId, $slug, $target);
                }
            }
            DB::table('catalog_product_groups')->where('id', $id)->delete();      // its member rows go with it
            ActivityLog::record('catalog_product_groups', $id, ActivityLog::DELETED, $before, [], Row::str($group, 'title_en'));

            return $shops;
        }, self::ATTEMPTS);
        $this->flush($shops);
    }

    /**
     * The address of the first of these products that the shop has, a shown one first.
     *
     * @param  list<int>  $productIds
     */
    public static function productAddress(int $storefrontId, array $productIds): ?string
    {
        $found = [];
        foreach (DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
            ->where('sp.storefront_id', $storefrontId)->whereIn('sp.product_id', $productIds)->whereNull('p.deleted_at')
            ->get(['sp.product_id', 'sp.slug', 'sp.is_visible', 'p.is_active']) as $r) {
            $found[Row::int($r, 'product_id')] = ['slug' => Row::str($r, 'slug'), 'shown' => Row::bool($r, 'is_visible') && Row::bool($r, 'is_active')];
        }
        foreach ([true, false] as $shown) {
            foreach ($productIds as $pid) {
                if (isset($found[$pid]) && $found[$pid]['slug'] !== '' && ($found[$pid]['shown'] || ! $shown)) {
                    return $found[$pid]['slug'];
                }
            }
        }

        return null;
    }

    /**
     * @param  GroupData  $data
     * @return GroupData
     */
    private function clean(array $data): array
    {
        if (! $data['by_color'] && ! $data['by_size'] && ! $data['by_other']) {
            throw new FieldRefusal('varies', ManageText::t('groups.need_varies', 'حدّد ما الذي يختلف بين المنتجات: اللون أو المقاس أو شيء آخر.'));
        }
        if ($data['by_other'] && (($data['other_name_ar'] ?? '') === '' || ($data['other_name_en'] ?? '') === '')) {
            throw new FieldRefusal('other_name', ManageText::t('groups.need_other_name', 'اكتب اسم الاختلاف الآخر بالعربية والإنجليزية، مثل «السوار».'));
        }
        if (! $data['by_other']) {
            $data['other_name_ar'] = $data['other_name_en'] = null;
        }
        $ids = array_column($data['members'], 'product_id');
        if (count($ids) < 2 || count($ids) !== count(array_unique($ids))) {
            throw new FieldRefusal('members', ManageText::t('groups.need_two', 'اختر منتجين مختلفين على الأقل.'));
        }
        if (count($ids) > self::MAX_MEMBERS) {
            throw new FieldRefusal('members', ManageText::t('groups.too_many', 'الحد الأقصى :max منتجًا في المجموعة الواحدة.', ['max' => self::MAX_MEMBERS]));
        }
        $alive = Coerce::intList(DB::table('catalog_products')->whereIn('id', $ids)->whereNull('deleted_at')->pluck('id'));
        if (count($alive) !== count($ids)) {
            throw new FieldRefusal('members', ManageText::t('groups.product_gone', 'أحد المنتجات حُذف. أزله من المجموعة ثم احفظ.'));
        }
        foreach (StockTarget::productsWithVariants($ids) as $pid) {
            throw new FieldRefusal('members', ManageText::t('groups.old_options', 'المنتج رقم :id ما زالت به خيارات قديمة، ولا يمكن إضافته إلى مجموعة.', ['id' => $pid]));
        }
        $seen = [];
        foreach ($data['members'] as $i => $m) {
            $m['color_id'] = $data['by_color'] ? $m['color_id'] : null;
            $m['size_id'] = $data['by_size'] ? $m['size_id'] : null;
            $m['other_ar'] = $data['by_other'] ? $m['other_ar'] : null;
            $m['other_en'] = $data['by_other'] ? $m['other_en'] : null;
            $data['members'][$i] = $m;
            if (($data['by_color'] && $m['color_id'] === null) || ($data['by_size'] && $m['size_id'] === null)
                || ($data['by_other'] && (($m['other_ar'] ?? '') === '' || ($m['other_en'] ?? '') === ''))) {
                throw new FieldRefusal("members.{$i}", ManageText::t('groups.need_values', 'اختر قيمة لكل اختلاف في كل منتج، بالعربية والإنجليزية.'));
            }
            $key = $m['color_id'].'|'.$m['size_id'].'|'.mb_strtolower(trim((string) $m['other_en']));
            $keyAr = $m['color_id'].'|'.$m['size_id'].'|ar|'.mb_strtolower(trim((string) $m['other_ar']));
            if (isset($seen[$key]) || ($data['by_other'] && isset($seen[$keyAr]))) {
                throw new FieldRefusal("members.{$i}", ManageText::t('groups.same_values', 'منتجان لهما القيم نفسها. غيّر أحدهما حتى يفرّق العميل بينهما.'));
            }
            $seen[$key] = $seen[$keyAr] = true;
        }
        foreach (['color_id' => 'catalog_colors', 'size_id' => 'catalog_sizes'] as $field => $table) {
            $asked = array_values(array_unique(array_filter(array_column($data['members'], $field))));
            if ($asked !== [] && DB::table($table)->whereIn('id', $asked)->count() !== count($asked)) {
                throw new FieldRefusal('members', ManageText::t('groups.value_gone', 'أحد الألوان أو المقاسات المختارة لم يعد موجودًا. اختر غيره.'));
            }
        }
        if (! in_array($data['default_product_id'], $ids, true)) {
            throw new FieldRefusal('default_product_id', ManageText::t('groups.need_default', 'اختر المنتج الأساسي من منتجات المجموعة.'));
        }
        // the photo is one of its products' own, so it can never be a file that is gone
        if (($data['image_path'] ?? '') === '' || ! DB::table('catalog_product_images')->where('path', $data['image_path'])->whereIn('product_id', $ids)->exists()) {
            $data['image_path'] = null;
        }

        return $data;
    }

    /**
     * @param  list<GroupMember>  $members
     * @return list<int> the other groups a product was taken from
     */
    private function members(int $id, array $members, bool $move): array
    {
        $ids = array_column($members, 'product_id');
        $elsewhere = [];
        foreach (DB::table('catalog_product_group_members as m')->join('catalog_product_groups as g', 'g.id', '=', 'm.group_id')
            ->whereIn('m.product_id', $ids)->where('m.group_id', '<>', $id)->lockForUpdate()->get(['m.product_id', 'm.group_id', 'g.title_ar', 'g.title_en']) as $r) {
            $elsewhere[Row::int($r, 'product_id')] = ['group' => Row::int($r, 'group_id'), 'title' => app()->getLocale() === 'en' ? Row::str($r, 'title_en') : Row::str($r, 'title_ar')];
        }
        if ($elsewhere !== [] && ! $move) {
            $names = implode(ManageText::t('common.list_separator', '، '), array_values(array_unique(array_map(fn (array $e): string => '«'.$e['title'].'»', $elsewhere))));
            throw new FieldRefusal('move', ManageText::t('groups.in_other', ':count من هذه المنتجات في مجموعة أخرى: :names. انقلها إلى هنا؟', ['count' => count($elsewhere), 'names' => $names]));
        }
        foreach (array_unique(array_column($elsewhere, 'group')) as $other) {
            $before = self::picture($other);
            $taken = array_keys(array_filter($elsewhere, fn (array $e): bool => $e['group'] === $other));
            DB::table('catalog_product_group_members')->where('group_id', $other)->whereIn('product_id', $taken)->delete();
            DB::table('catalog_product_groups')->where('id', $other)->whereIn('default_product_id', $taken)
                ->update(['default_product_id' => DB::table('catalog_product_group_members')->where('group_id', $other)->orderBy('position')->value('product_id')]);
            ActivityLog::record('catalog_product_groups', $other, ActivityLog::UPDATED, $before, self::picture($other), Coerce::str($before['title_en'] ?? ''));
        }
        DB::table('catalog_product_group_members')->where('group_id', $id)->whereNotIn('product_id', $ids)->delete();
        foreach ($members as $position => $m) {
            $row = ['group_id' => $id, 'position' => $position, 'color_id' => $m['color_id'], 'size_id' => $m['size_id'], 'other_ar' => $m['other_ar'], 'other_en' => $m['other_en'], 'updated_at' => now()];
            // asked, not read from update()'s count: MariaDB counts a row it did not have to change as 0
            $mine = DB::table('catalog_product_group_members')->where('group_id', $id)->where('product_id', $m['product_id']);
            (clone $mine)->exists() ? $mine->update($row) : DB::table('catalog_product_group_members')->insert($row + ['product_id' => $m['product_id'], 'created_at' => now()]);
        }

        return array_values(array_unique(array_column($elsewhere, 'group')));
    }

    /** @param  GroupShop  $shop */
    private function shop(int $id, int $storefrontId, array $shop, string $titleEn): void
    {
        $row = ['is_visible' => $shop['is_visible'], 'meta_title_ar' => $shop['meta_title_ar'], 'meta_title_en' => $shop['meta_title_en'],
            'meta_description_ar' => $shop['meta_description_ar'], 'meta_description_en' => $shop['meta_description_en'], 'updated_at' => now()];
        $current = DB::table('storefront_product_groups')->where('group_id', $id)->where('storefront_id', $storefrontId)->value('slug');
        $current = is_string($current) ? $current : null;
        $typed = trim((string) $shop['slug']);
        $wanted = LegacySlug::make($typed !== '' ? $typed : $titleEn);
        if ($typed !== '' && $wanted === '') {
            throw new FieldRefusal("shops.{$storefrontId}", ManageText::t('groups.address_latin', 'الرابط يُكتب بحروف إنجليزية وأرقام وشرطات فقط.'));
        }
        // an address stays as it is unless the team typed another one
        if ($current !== null && ($typed === '' || $wanted === $current)) {
            DB::table('storefront_product_groups')->where('group_id', $id)->where('storefront_id', $storefrontId)->update($row);

            return;
        }
        $base = PlacementWriter::fitSlug($wanted !== '' ? $wanted : 'group-'.$id, 5);
        $titles = GroupAddress::titleSlugs();
        for ($n = 1; $n <= 50; $n++) {
            $slug = $n === 1 ? $base : $base.'-'.$n;
            if (isset($titles[$slug]) || GroupAddress::redirects($storefrontId, $slug, $current)
                || DB::table('storefront_product_groups')->where('storefront_id', $storefrontId)->where('slug', $slug)->where('group_id', '<>', $id)->exists()) {
                continue;
            }
            // the group's row first, then the products: see GroupAddress
            DB::table('storefront_product_groups')->updateOrInsert(['group_id' => $id, 'storefront_id' => $storefrontId], $row + ['slug' => $slug, 'created_at' => now()]);
            if (GroupAddress::takenByProduct($storefrontId, $slug)) {
                continue;
            }
            if ($current !== null) {
                GroupAddress::lead($storefrontId, $current, $slug);
            }

            return;
        }
        throw new FieldRefusal("shops.{$storefrontId}", ManageText::t('groups.address_none', 'تعذّر إيجاد رابط متاح. اكتب رابطًا آخر.'));
    }

    /**
     * What the activity log compares: the group, its products and its shops, in words a person can read.
     *
     * @return array<string, mixed>
     */
    private static function picture(int $id, bool $lock = false): array
    {
        $q = DB::table('catalog_product_groups')->where('id', $id);
        $raw = ($lock ? $q->lockForUpdate() : $q)->first();
        if ($raw === null) {
            return [];
        }
        $g = Row::cast($raw);
        $out = [
            'title_ar' => Row::str($g, 'title_ar'), 'title_en' => Row::str($g, 'title_en'),
            'description_ar' => Row::nstr($g, 'description_ar'), 'description_en' => Row::nstr($g, 'description_en'),
            'varies' => implode(', ', array_keys(array_filter(['colour' => Row::bool($g, 'by_color'), 'size' => Row::bool($g, 'by_size'), (string) Row::nstr($g, 'other_name_en') => Row::bool($g, 'by_other')]))),
            'photo' => Row::nstr($g, 'image_path'), 'default_product' => Row::nint($g, 'default_product_id'),
        ];
        $members = [];
        foreach (DB::table('catalog_product_group_members')->where('group_id', $id)->orderBy('position')->orderBy('id')->get() as $m) {
            $members[] = Row::int($m, 'product_id').' ('.implode(' / ', array_filter([Row::nint($m, 'color_id') === null ? null : 'colour '.Row::nint($m, 'color_id'), Row::nint($m, 'size_id') === null ? null : 'size '.Row::nint($m, 'size_id'), Row::nstr($m, 'other_en')])).')';
        }
        $out['products'] = implode(', ', $members);
        foreach (DB::table('storefront_product_groups')->where('group_id', $id)->orderBy('storefront_id')->get() as $s) {
            $sf = Row::int($s, 'storefront_id');
            $out["shop_{$sf}_shown"] = Row::bool($s, 'is_visible');
            $out["shop_{$sf}_address"] = Row::str($s, 'slug');
            $out["shop_{$sf}_search_texts"] = implode(' | ', array_filter([Row::nstr($s, 'meta_title_ar'), Row::nstr($s, 'meta_title_en'), Row::nstr($s, 'meta_description_ar'), Row::nstr($s, 'meta_description_en')])) ?: null;
        }

        return $out;
    }

    /**
     * @param  list<int>  $groups
     * @return list<int>
     */
    private function shopsOf(array $groups): array
    {
        return $groups === [] ? [] : Coerce::intList(DB::table('storefront_product_groups')->whereIn('group_id', $groups)->pluck('storefront_id'));
    }

    /**
     * Runs a save again when another save took its address in the same moment (the next number is free then). Deadlocks are
     * the transaction's own retries.
     *
     * @param  callable(): int  $save
     */
    private static function again(callable $save): int
    {
        for ($try = 1; ; $try++) {
            try {
                return $save();
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= self::ATTEMPTS || DB::transactionLevel() > 0 || str_contains($e->getMessage(), 'cpgm_product_unique')) {
                    throw $e;
                }
            }
        }
    }

    /** @param  list<int>  $storefrontIds */
    private function flush(array $storefrontIds): void
    {
        foreach (array_unique($storefrontIds) as $storefrontId) {
            $this->cache->flushExceptProducts($storefrontId);
        }
    }
}
