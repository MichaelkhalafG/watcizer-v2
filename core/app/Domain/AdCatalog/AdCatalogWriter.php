<?php

declare(strict_types=1);

namespace App\Domain\AdCatalog;

use App\Domain\Activity\ActivityLog;
use App\Domain\Catalog\FieldRefusal;
use App\Support\Coerce;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one writer of the ad catalog's choices (2 Jan 2027). Nothing here touches a product, its price, its page or its place
 * on the shop. Every change is in the activity log with its before and after, and the files are rebuilt within a minute.
 */
final class AdCatalogWriter
{
    /** The most products one action changes: each is a line in the activity log. */
    public const MAX_BULK = 3000;

    private const FIELDS = ['choice', 'title', 'description', 'image_path', 'label_3', 'label_4'];

    /**
     * Include, exclude or leave to the rules. A product the shop does not show is left out of an "include".
     *
     * @param  list<int>  $ids
     * @return int how many changed
     */
    public function choose(int $storefrontId, array $ids, ?string $choice, ?int $actorId): int
    {
        if ($choice === 'in') {
            $can = [];
            foreach (array_chunk($ids, 1000) as $some) {
                foreach (DB::query()->fromSub(AdCatalog::query($storefrontId)->whereIn('p.id', $some), 'c')->whereNotIn('reason', [...AdCatalog::NOT_SHOWN, 'search_rule', 'search_title'])->pluck('id') as $id) {
                    $can[] = Coerce::int($id);
                }
            }
            $ids = $can;
        }

        return $this->write($storefrontId, $ids, ['choice' => $choice], $actorId);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, string|null>  $labels  label_3 and/or label_4
     */
    public function label(int $storefrontId, array $ids, array $labels, ?int $actorId): int
    {
        return $this->write($storefrontId, $ids, array_intersect_key($labels, ['label_3' => true, 'label_4' => true]), $actorId);
    }

    /** @param  array{title: string|null, description: string|null, image_path: string|null, label_3: string|null, label_4: string|null}  $texts */
    public function texts(int $storefrontId, int $productId, array $texts, ?int $actorId): void
    {
        if ($texts['image_path'] !== null && ! DB::table('catalog_product_images')->where('product_id', $productId)->where('path', $texts['image_path'])->exists()) {
            throw new FieldRefusal('image_path', ManageText::t('ad_catalog.photo_gone', 'هذه الصورة لم تعد من صور المنتج. اختر صورة أخرى.'));
        }
        $flagged = $texts['title'] !== null && AdCatalog::titleProblems($productId, $texts['title']) !== [];
        if ($flagged && ! AdCatalog::allowsSearchRule($storefrontId)) {
            throw new FieldRefusal('title', ManageText::t('ad_catalog.title_rule', 'هذا العنوان به كلمة تمنعها قاعدة البحث (مثل copy أو replica، أو Style مع ماركة محمية). غيّر العنوان.'));
        }
        $this->write($storefrontId, [$productId], $texts + ['title_flagged' => $flagged], $actorId);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, string|bool|null>  $set
     */
    private function write(int $storefrontId, array $ids, array $set, ?int $actorId): int
    {
        $ids = array_values(array_unique($ids));
        if (count($ids) > self::MAX_BULK) {
            throw new FieldRefusal('items', ManageText::t('ad_catalog.too_many', 'الحد الأقصى :max منتج في المرة الواحدة. استخدم المرشحات لتقليل العدد.', ['max' => self::MAX_BULK]));
        }
        $changed = DB::transaction(function () use ($storefrontId, $ids, $set, $actorId): int {
            $before = [];
            foreach (array_chunk($ids, 1000) as $some) {
                foreach (DB::table('storefront_ad_catalog_items')->where('storefront_id', $storefrontId)->whereIn('product_id', $some)->lockForUpdate()->get() as $r) {
                    $before[Row::int($r, 'product_id')] = (array) $r;
                }
            }
            $names = [];
            foreach (array_chunk($ids, 1000) as $some) {
                foreach (DB::table('catalog_product_translations')->whereIn('product_id', $some)->where('locale', 'ar')->pluck('title', 'product_id') as $id => $title) {
                    $names[(int) $id] = Coerce::nstr($title);
                }
            }
            $rows = [];
            $log = [];
            foreach ($ids as $id) {
                $was = $before[$id] ?? [];
                $from = [];
                $to = [];
                foreach (array_intersect_key($set, array_flip(self::FIELDS)) as $field => $value) {
                    $from[$field] = $was[$field] ?? null;
                    $to[$field] = $value;
                }
                if ($from === $to) {
                    continue;
                }
                $log[$id] = [$from, $to];
                $rows[] = ['storefront_id' => $storefrontId, 'product_id' => $id, 'updated_by' => $actorId, 'created_at' => now(), 'updated_at' => now()] + $set;
            }
            foreach (array_chunk($rows, 500) as $some) {
                DB::table('storefront_ad_catalog_items')->upsert($some, ['storefront_id', 'product_id'], [...array_keys($set), 'updated_by', 'updated_at']);
            }
            $record = function () use ($log, $names, $storefrontId): void {
                foreach ($log as $id => [$from, $to]) {
                    ActivityLog::record('storefront_ad_catalog_items', $id, ActivityLog::UPDATED, $from, $to, $names[$id] ?? null, $storefrontId);
                }
            };
            count($log) > 1 ? ActivityLog::within(ActivityLog::CONTEXT_BULK, $record) : $record();

            return count($log);
        });
        if ($changed > 0) {
            $this->askRebuild($storefrontId, $actorId);
        }

        return $changed;
    }

    /** @param  array{kind: string, target_id: int|null, amount: float|null}  $rule */
    public function addRule(int $storefrontId, array $rule, ?int $actorId): void
    {
        $label = self::ruleLabel($rule);
        if ($label === null) {
            throw new FieldRefusal('target_id', ManageText::t('ad_catalog.rule_incomplete', 'أكمل القاعدة: اختر ماركة أو تصنيفًا، أو اكتب السعر.'));
        }
        if (DB::table('storefront_ad_catalog_rules')->where('storefront_id', $storefrontId)->where('kind', $rule['kind'])
            ->where(fn (Builder $q): Builder => $rule['target_id'] === null ? $q->whereNull('target_id') : $q->where('target_id', $rule['target_id']))
            ->where(fn (Builder $q): Builder => $rule['amount'] === null ? $q->whereNull('amount') : $q->where('amount', $rule['amount']))->exists()) {
            throw new FieldRefusal('kind', ManageText::t('ad_catalog.rule_exists', 'هذه القاعدة موجودة.'));
        }
        $id = (int) DB::table('storefront_ad_catalog_rules')->insertGetId(['storefront_id' => $storefrontId] + $rule + ['created_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
        ActivityLog::record('storefront_ad_catalog_rules', $id, ActivityLog::CREATED, [], $rule, $label, $storefrontId);
        $this->askRebuild($storefrontId, $actorId);
    }

    public function removeRule(int $storefrontId, int $ruleId, ?int $actorId): void
    {
        $row = DB::table('storefront_ad_catalog_rules')->where('storefront_id', $storefrontId)->where('id', $ruleId)->first(['kind', 'target_id', 'amount']);
        if ($row === null) {
            return;
        }
        $rule = ['kind' => Row::str($row, 'kind'), 'target_id' => Row::nint($row, 'target_id'), 'amount' => Row::nfloat($row, 'amount')];
        DB::table('storefront_ad_catalog_rules')->where('id', $ruleId)->delete();
        ActivityLog::record('storefront_ad_catalog_rules', $ruleId, ActivityLog::DELETED, $rule, [], self::ruleLabel($rule), $storefrontId);
        $this->askRebuild($storefrontId, $actorId);
    }

    /** The search-rule switch. On: the products become ALLOWED, none enters. Off: they leave both files at the next build. */
    public function allowSearchRule(int $storefrontId, bool $on, ?int $actorId): void
    {
        $was = AdCatalog::allowsSearchRule($storefrontId);
        if ($was === $on) {
            return;
        }
        DB::table('storefront_ad_catalog_settings')->updateOrInsert(['storefront_id' => $storefrontId],
            ['allow_search_rule' => $on, 'allowed_by' => $actorId, 'allowed_at' => now(), 'updated_at' => now()]);
        ActivityLog::record('storefront_ad_catalog_settings', $storefrontId, ActivityLog::UPDATED, ['allow_search_rule' => $was], ['allow_search_rule' => $on], null, $storefrontId);
        $this->askRebuild($storefrontId, $actorId);
    }

    /** `feeds:due`, every minute, builds both files and clears this. */
    public function askRebuild(int $storefrontId, ?int $actorId): void
    {
        DB::table('storefront_ad_catalog_settings')->updateOrInsert(['storefront_id' => $storefrontId], ['rebuild_at' => now(), 'rebuild_by' => $actorId, 'updated_at' => now()]);
    }

    /**
     * A rule in words, or null when it is not complete.
     *
     * @param  array{kind: string, target_id: int|null, amount: float|null}  $rule
     */
    public static function ruleLabel(array $rule): ?string
    {
        $name = function (string $table, string $fk, ?int $id): ?string {
            if ($id === null) {
                return null;
            }
            $names = DB::table($table)->where($fk, $id)->whereIn('locale', ['ar', 'en'])->pluck('name', 'locale');

            return Coerce::nstr($names[app()->getLocale()] ?? null) ?? Coerce::nstr($names['ar'] ?? null) ?? Coerce::nstr($names['en'] ?? null);
        };
        $amount = $rule['amount'] === null ? null : number_format($rule['amount'], fmod($rule['amount'], 1.0) === 0.0 ? 0 : 2);

        return match ($rule['kind']) {
            'out_of_stock' => ManageText::t('ad_catalog.rule_stock', 'غير متوفر'),
            'brand' => ($n = $name('catalog_brand_translations', 'brand_id', $rule['target_id'])) === null ? null : ManageText::t('ad_catalog.rule_brand', 'ماركة :name', ['name' => $n]),
            'category' => ($n = $name('storefront_category_translations', 'storefront_category_id', $rule['target_id'])) === null ? null : ManageText::t('ad_catalog.rule_category', 'تصنيف :name وما تحته', ['name' => $n]),
            'price_below' => $amount === null ? null : ManageText::t('ad_catalog.rule_below', 'السعر أقل من :amount جنيه', ['amount' => $amount]),
            'price_above' => $amount === null ? null : ManageText::t('ad_catalog.rule_above', 'السعر أعلى من :amount جنيه', ['amount' => $amount]),
            default => null,
        };
    }
}
