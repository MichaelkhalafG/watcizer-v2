<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manage;

use App\Domain\Access\Role;
use App\Domain\Access\Roles;
use App\Domain\Catalog\FieldRefusal;
use App\Domain\Catalog\GroupNames;
use App\Domain\Catalog\ProductGroupWriter;
use App\Domain\Catalog\ProductSearch;
use App\Domain\Inventory\StockTarget;
use App\Models\User;
use App\Storefront\ImageUrl;
use App\Storefront\StorefrontUrls;
use App\Support\Coerce;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * /manage/variants - THE VARIANTS PAGE (2 Jan 2027): every colour or size is a normal product, and a group links them. For
 * the accounts that edit products (`manage-catalog`). Everything is written by ProductGroupWriter.
 *
 * Products are shared by the shops, and so are groups; what belongs to a shop (shown, address, search texts) is shown and
 * saved only for the shops an account may work on. The rest stays as it is.
 */
final class ProductGroupController
{
    public const PER_PAGE = 30;

    /** Enough for a pick list, and for a whole group's rows. */
    public const SEARCH_LIMIT = 30;

    public function __construct(private readonly ProductGroupWriter $writer, private readonly Roles $roles) {}

    public function index(Request $request): Response
    {
        $term = trim(Coerce::str($request->input('q')));
        $query = DB::table('catalog_product_groups as g')->orderByDesc('g.updated_at')->orderByDesc('g.id');
        if ($term !== '') {
            $like = '%'.ProductSearch::escapeLike($term).'%';
            $query->where(fn (Builder $q) => $q->where('g.title_ar', 'like', $like)->orWhere('g.title_en', 'like', $like)
                ->orWhereIn('g.id', fn (Builder $s) => $s->select('m.group_id')->from('catalog_product_group_members as m')
                    ->join('catalog_products as p', 'p.id', '=', 'm.product_id')->where('p.sku', 'like', $like)->orWhere('p.wa_code', 'like', $like)));
        }
        $page = $query->paginate(self::PER_PAGE, ['g.id', 'g.title_ar', 'g.title_en', 'g.image_path', 'g.default_product_id', 'g.updated_at'])->withQueryString();
        $ids = [];
        foreach (Coerce::objectList($page->items()) as $raw) {
            $ids[] = Row::int(Row::cast($raw), 'id');
        }
        $members = [];
        foreach ($ids === [] ? [] : DB::table('catalog_product_group_members')->whereIn('group_id', $ids)->orderBy('position')->orderBy('id')->get(['group_id', 'product_id']) as $m) {
            $members[Row::int($m, 'group_id')][] = Row::int($m, 'product_id');
        }
        $products = $this->products(array_merge(...array_values($members ?: [[]])));
        $shops = [];
        foreach ($ids === [] ? [] : DB::table('storefront_product_groups')->whereIn('group_id', $ids)->get(['group_id', 'storefront_id', 'is_visible', 'slug']) as $s) {
            $shops[Row::int($s, 'group_id')][Row::int($s, 'storefront_id')] = ['is_visible' => Row::bool($s, 'is_visible'), 'slug' => Row::str($s, 'slug')];
        }
        $names = $this->shopNames();
        $rows = [];
        foreach (Coerce::objectList($page->items()) as $raw) {
            $g = Row::cast($raw);
            $id = Row::int($g, 'id');
            $mine = array_values(array_filter(array_map(fn (int $pid): ?array => $products[$pid] ?? null, $members[$id] ?? [])));
            $default = Row::nint($g, 'default_product_id');
            $photo = Row::nstr($g, 'image_path');
            $rows[] = [
                'id' => $id, 'title_ar' => Row::str($g, 'title_ar'), 'title_en' => Row::str($g, 'title_en'),
                'image' => $photo !== null ? ImageUrl::src($photo) : ($products[$default ?? 0]['cover'] ?? ($mine[0]['cover'] ?? null)),
                'count' => count($mine),
                'in_stock' => count(array_filter($mine, fn (array $p): bool => $p['stock'] > 0)),
                'shops' => array_map(fn (int $sf): array => ['id' => $sf, 'name' => $names[$sf] ?? (string) $sf] + $shops[$id][$sf] + [
                    // what a shopper can choose from there now: under two, the group is not shown
                    'shown' => count(array_filter($mine, fn (array $p): bool => $p['active'] && ($p['shops'][$sf]['visible'] ?? false))),
                ], array_keys($shops[$id] ?? [])),
                'default_hidden' => $default === null || ! isset($products[$default]) || ! $products[$default]['active'],
            ];
        }

        return Inertia::render('Manage/Variants/Index', [
            'groups' => $rows,
            'q' => $term,
            'pages' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form($request, null, [
            'by_color' => true, 'by_size' => false, 'by_other' => false, 'other_name_ar' => '', 'other_name_en' => '',
            'title_ar' => '', 'title_en' => '', 'description_ar' => '', 'description_en' => '', 'image_path' => null,
            'default_product_id' => null, 'members' => [],
            'shops' => array_map(fn (array $s): array => ['storefront_id' => $s['id'], 'is_visible' => true, 'slug' => '', 'meta_title_ar' => '', 'meta_title_en' => '', 'meta_description_ar' => '', 'meta_description_en' => ''], $this->shops($request)),
        ]);
    }

    public function edit(Request $request, int $group): Response
    {
        $raw = DB::table('catalog_product_groups')->where('id', $group)->first();
        abort_if($raw === null, 404);
        $g = Row::cast($raw);
        $members = [];
        foreach (DB::table('catalog_product_group_members')->where('group_id', $group)->orderBy('position')->orderBy('id')->get() as $m) {
            $members[] = ['product_id' => Row::int($m, 'product_id'), 'color_id' => Row::nint($m, 'color_id'), 'size_id' => Row::nint($m, 'size_id'),
                'other_ar' => Row::nstr($m, 'other_ar') ?? '', 'other_en' => Row::nstr($m, 'other_en') ?? ''];
        }
        $saved = [];
        foreach (DB::table('storefront_product_groups')->where('group_id', $group)->get() as $s) {
            $saved[Row::int($s, 'storefront_id')] = Row::cast($s);
        }
        $shops = [];
        foreach ($this->shops($request) as $shop) {
            $s = $saved[$shop['id']] ?? null;
            $shops[] = ['storefront_id' => $shop['id'], 'is_visible' => $s !== null && Row::bool($s, 'is_visible'), 'slug' => $s === null ? '' : Row::str($s, 'slug')]
                + array_map(fn (?string $v): string => $v ?? '', ['meta_title_ar' => $s === null ? null : Row::nstr($s, 'meta_title_ar'), 'meta_title_en' => $s === null ? null : Row::nstr($s, 'meta_title_en'),
                    'meta_description_ar' => $s === null ? null : Row::nstr($s, 'meta_description_ar'), 'meta_description_en' => $s === null ? null : Row::nstr($s, 'meta_description_en')]);
        }

        return $this->form($request, $group, [
            'by_color' => Row::bool($g, 'by_color'), 'by_size' => Row::bool($g, 'by_size'), 'by_other' => Row::bool($g, 'by_other'),
            'other_name_ar' => Row::nstr($g, 'other_name_ar') ?? '', 'other_name_en' => Row::nstr($g, 'other_name_en') ?? '',
            'title_ar' => Row::str($g, 'title_ar'), 'title_en' => Row::str($g, 'title_en'),
            'description_ar' => Row::nstr($g, 'description_ar') ?? '', 'description_en' => Row::nstr($g, 'description_en') ?? '',
            'image_path' => Row::nstr($g, 'image_path'), 'default_product_id' => Row::nint($g, 'default_product_id'),
            'members' => $members, 'shops' => $shops,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $id = $this->save($request, null);

        return redirect()->route('manage.variants.edit', ['group' => $id])->with('status', ManageText::t('groups.created', 'تم إنشاء المجموعة.'));
    }

    public function update(Request $request, int $group): RedirectResponse
    {
        $this->save($request, $group);

        return back()->with('status', ManageText::t('groups.saved', 'تم حفظ المجموعة.'));
    }

    public function destroy(Request $request, int $group): RedirectResponse
    {
        $on = Coerce::intList(DB::table('storefront_product_groups')->where('group_id', $group)->pluck('storefront_id'));
        $may = array_column($this->shops($request), 'id');
        if (array_diff($on, $may) !== []) {
            return back()->withErrors(['group' => ManageText::t('groups.other_shop', 'هذه المجموعة تظهر أيضًا في متجر لا تعمل عليه. اطلب من مسؤول حذفها.')]);
        }
        $this->writer->delete($group);

        return redirect()->route('manage.variants.index')->with('status', ManageText::t('groups.deleted', 'تم حذف المجموعة. المنتجات كما هي.'));
    }

    /** The product search of the form (`q`), or the rows of products already chosen (`ids`, in that order). */
    public function productSearch(Request $request): JsonResponse
    {
        $ids = array_slice(array_values(array_filter(array_map(intval(...), explode(',', Coerce::str($request->input('ids')))), fn (int $id): bool => $id > 0)), 0, ProductGroupWriter::MAX_MEMBERS);
        $term = trim(Coerce::str($request->input('q')));
        if ($ids === [] && mb_strlen($term) >= 2) {
            $query = DB::table('catalog_products as p')
                ->leftJoin('catalog_product_translations as t', fn (JoinClause $j) => $j->on('t.product_id', '=', 'p.id')->where('t.locale', '=', 'ar'))
                ->leftJoin('catalog_product_translations as te', fn (JoinClause $j) => $j->on('te.product_id', '=', 'p.id')->where('te.locale', '=', 'en'))
                ->whereNull('p.deleted_at');
            ProductSearch::apply($query, $term, 't', 'te');
            $ids = Coerce::intList($query->orderByDesc('p.is_active')->orderByDesc('p.id')->limit(self::SEARCH_LIMIT)->pluck('p.id'));
        }
        $rows = $this->products($ids);

        return response()->json(['data' => array_values(array_filter(array_map(fn (int $id): ?array => $rows[$id] ?? null, $ids)))]);
    }

    /** The name the group could have, from its products' names (GroupNames). */
    public function suggestName(Request $request): JsonResponse
    {
        $ids = array_slice(Coerce::intList(explode(',', Coerce::str($request->input('ids')))), 0, ProductGroupWriter::MAX_MEMBERS);
        $titles = ['ar' => [], 'en' => []];
        foreach ($this->titles($ids) as $t) {
            $titles['ar'][] = $t['ar'];
            $titles['en'][] = $t['en'];
        }
        $by = [$request->boolean('color'), $request->boolean('size'), $request->boolean('other')];

        return response()->json(['data' => [
            'ar' => GroupNames::suggest($titles['ar'], $by[0], $by[1], $by[2], 'ar'),
            'en' => GroupNames::suggest($titles['en'], $by[0], $by[1], $by[2], 'en'),
        ]]);
    }

    /** @param  array<string, mixed>  $values */
    private function form(Request $request, ?int $id, array $values): Response
    {
        return Inertia::render('Manage/Variants/Form', [
            'id' => $id,
            'values' => $values,
            'shops' => $this->shops($request),
            'colors' => self::lookup('catalog_colors', 'catalog_color_translations', 'color_id'),
            'sizes' => self::lookup('catalog_sizes', 'catalog_size_translations', 'size_id'),
            'max' => ProductGroupWriter::MAX_MEMBERS,
        ]);
    }

    private function save(Request $request, ?int $id): int
    {
        $data = Coerce::arr($request->validate([
            'by_color' => 'required|boolean', 'by_size' => 'required|boolean', 'by_other' => 'required|boolean',
            'other_name_ar' => 'nullable|string|max:60', 'other_name_en' => 'nullable|string|max:60',
            'title_ar' => 'required|string|max:191', 'title_en' => 'required|string|max:191',
            'description_ar' => 'nullable|string|max:5000', 'description_en' => 'nullable|string|max:5000',
            'image_path' => 'nullable|string|max:255',
            'default_product_id' => 'required|integer|min:1',
            'move' => 'sometimes|boolean',
            'members' => 'required|array|min:2|max:'.ProductGroupWriter::MAX_MEMBERS,
            'members.*.product_id' => 'required|integer|min:1',
            'members.*.color_id' => 'nullable|integer|min:1', 'members.*.size_id' => 'nullable|integer|min:1',
            'members.*.other_ar' => 'nullable|string|max:60', 'members.*.other_en' => 'nullable|string|max:60',
            'shops' => 'present|array|max:20',
            'shops.*.storefront_id' => 'required|integer|min:1', 'shops.*.is_visible' => 'required|boolean',
            'shops.*.slug' => 'nullable|string|max:191',
            'shops.*.meta_title_ar' => 'nullable|string|max:191', 'shops.*.meta_title_en' => 'nullable|string|max:191',
            'shops.*.meta_description_ar' => 'nullable|string|max:255', 'shops.*.meta_description_en' => 'nullable|string|max:255',
        ], [], [
            'title_ar' => ManageText::t('groups.title_ar', 'الاسم بالعربية'), 'title_en' => ManageText::t('groups.title_en', 'الاسم بالإنجليزية'),
            'members' => ManageText::t('groups.products', 'المنتجات'), 'default_product_id' => ManageText::t('groups.default', 'المنتج الأساسي'),
        ]));
        $members = [];
        foreach ((is_array($data['members'] ?? null) ? $data['members'] : []) as $m) {
            $m = Coerce::arr($m);
            $members[] = ['product_id' => Coerce::int($m['product_id'] ?? 0), 'color_id' => Coerce::nint($m['color_id'] ?? null), 'size_id' => Coerce::nint($m['size_id'] ?? null),
                'other_ar' => self::text($m['other_ar'] ?? null), 'other_en' => self::text($m['other_en'] ?? null)];
        }
        $may = array_column($this->shops($request), 'id');
        $shops = [];
        foreach ((is_array($data['shops'] ?? null) ? $data['shops'] : []) as $s) {
            $s = Coerce::arr($s);
            $sf = Coerce::int($s['storefront_id'] ?? 0);
            if (in_array($sf, $may, true)) {
                $shops[$sf] = ['is_visible' => Coerce::bool($s['is_visible'] ?? false), 'slug' => self::text($s['slug'] ?? null),
                    'meta_title_ar' => self::text($s['meta_title_ar'] ?? null), 'meta_title_en' => self::text($s['meta_title_en'] ?? null),
                    'meta_description_ar' => self::text($s['meta_description_ar'] ?? null), 'meta_description_en' => self::text($s['meta_description_en'] ?? null)];
            }
        }
        try {
            return $this->writer->save($id, [
                'by_color' => Coerce::bool($data['by_color'] ?? false), 'by_size' => Coerce::bool($data['by_size'] ?? false), 'by_other' => Coerce::bool($data['by_other'] ?? false),
                'other_name_ar' => self::text($data['other_name_ar'] ?? null), 'other_name_en' => self::text($data['other_name_en'] ?? null),
                'title_ar' => trim(Coerce::str($data['title_ar'] ?? '')), 'title_en' => trim(Coerce::str($data['title_en'] ?? '')),
                'description_ar' => self::text($data['description_ar'] ?? null), 'description_en' => self::text($data['description_en'] ?? null),
                'image_path' => self::text($data['image_path'] ?? null), 'default_product_id' => Coerce::int($data['default_product_id'] ?? 0),
                'members' => $members, 'shops' => $shops,
            ], Coerce::bool($data['move'] ?? false), Coerce::nint($request->user()?->getAuthIdentifier()));
        } catch (FieldRefusal $e) {
            throw ValidationException::withMessages([$e->field() => $e->getMessage()]);
        }
    }

    private static function text(mixed $value): ?string
    {
        $text = trim(Coerce::str($value));

        return $text === '' ? null : $text;
    }

    /** @return list<array{id: int, name: string, url: string|null}> the shops this account may work on */
    private function shops(Request $request): array
    {
        $user = $request->user();
        $scope = $user instanceof User ? $this->roles->scopeForAbility($user, Role::MANAGE_CATALOG) : [];
        $out = [];
        foreach ($this->shopNames() as $id => $name) {
            if ($scope === null || in_array($id, $scope, true)) {
                $out[] = ['id' => $id, 'name' => $name, 'url' => rescue(fn (): string => StorefrontUrls::frontend($id), null, false)];
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    private function shopNames(): array
    {
        $out = [];
        foreach (DB::table('storefronts')->where('is_active', 1)->orderBy('id')->get(['id', 'name']) as $s) {
            $out[Row::int($s, 'id')] = Row::str($s, 'name');
        }

        return $out;
    }

    /** @return list<array{id: int, ar: string, en: string, hex: string|null, type: string|null}> */
    private static function lookup(string $table, string $translations, string $fk): array
    {
        $out = [];
        foreach (DB::table($table.' as l')
            ->leftJoin($translations.' as a', fn (JoinClause $j) => $j->on('a.'.$fk, '=', 'l.id')->where('a.locale', '=', 'ar'))
            ->leftJoin($translations.' as e', fn (JoinClause $j) => $j->on('e.'.$fk, '=', 'l.id')->where('e.locale', '=', 'en'))
            ->orderBy($table === 'catalog_sizes' ? 'l.type' : 'e.name')->orderBy($table === 'catalog_sizes' ? 'l.sort' : 'l.id')
            ->get(['l.*', 'a.name as name_ar', 'e.name as name_en']) as $raw) {
            $r = Row::cast($raw);
            $en = Row::nstr($r, 'name_en') ?? Row::nstr($r, 'name_ar') ?? '#'.Row::int($r, 'id');
            $out[] = ['id' => Row::int($r, 'id'), 'ar' => Row::nstr($r, 'name_ar') ?? $en, 'en' => $en, 'hex' => $table === 'catalog_colors' ? Row::nstr($r, 'hex') : null, 'type' => $table === 'catalog_sizes' ? Row::nstr($r, 'type') : null];
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{ar: string, en: string}> in the order asked
     */
    private function titles(array $ids): array
    {
        $found = [];
        foreach ($ids === [] ? [] : DB::table('catalog_product_translations')->whereIn('product_id', $ids)->whereIn('locale', ['ar', 'en'])->get(['product_id', 'locale', 'title']) as $t) {
            $found[Row::int($t, 'product_id')][Row::str($t, 'locale')] = Row::nstr($t, 'title') ?? '';
        }
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['ar' => $found[$id]['ar'] ?? '', 'en' => $found[$id]['en'] ?? ''];
        }

        return $out;
    }

    /**
     * What the page needs of each product: name, photos, price and stock, where it is shown, its colour, its group.
     *
     * @param  list<int>  $ids
     * @return array<int, array{id: int, title_ar: string, title_en: string, description_ar: string, description_en: string, code: string|null, sku: string|null, cover: string|null, photos: list<array{path: string, url: string}>, stock: int, active: bool, old_options: bool, color_id: int|null, group: array{id: int, title_ar: string, title_en: string}|null, shops: array<int, array{visible: bool, slug: string, price: float}>}>
     */
    private function products(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $texts = [];
        foreach (DB::table('catalog_product_translations')->whereIn('product_id', $ids)->whereIn('locale', ['ar', 'en'])->get(['product_id', 'locale', 'title', 'short_description']) as $t) {
            $texts[Row::int($t, 'product_id')][Row::str($t, 'locale')] = ['title' => Row::nstr($t, 'title') ?? '', 'short' => Row::nstr($t, 'short_description') ?? ''];
        }
        $photos = [];
        foreach (DB::table('catalog_product_images')->whereIn('product_id', $ids)->orderByDesc('is_cover')->orderBy('sort')->orderBy('id')->get(['product_id', 'path']) as $i) {
            $photos[Row::int($i, 'product_id')][] = ['path' => Row::str($i, 'path'), 'url' => ImageUrl::src(Row::str($i, 'path'))];
        }
        $shops = [];
        foreach (DB::table('storefront_product')->whereIn('product_id', $ids)->get(['product_id', 'storefront_id', 'is_visible', 'slug', 'effective_price', 'effective_sale_price']) as $s) {
            $price = (float) Row::money($s, 'effective_price');
            $sale = (float) (Row::nmoney($s, 'effective_sale_price') ?? 0);
            $shops[Row::int($s, 'product_id')][Row::int($s, 'storefront_id')] = ['visible' => Row::bool($s, 'is_visible'), 'slug' => Row::str($s, 'slug'), 'price' => $sale > 0 && $sale < $price ? $sale : $price];
        }
        // a product's own colour: its main one, or a watch's dial
        $colors = [];
        foreach (DB::table('catalog_product_color')->whereIn('product_id', $ids)->whereIn('role', ['main', 'dial'])->orderByRaw("FIELD(role, 'main', 'dial')")->orderBy('position')->get(['product_id', 'color_id']) as $c) {
            $colors[Row::int($c, 'product_id')] ??= Row::int($c, 'color_id');
        }
        $groups = [];
        foreach (DB::table('catalog_product_group_members as m')->join('catalog_product_groups as g', 'g.id', '=', 'm.group_id')->whereIn('m.product_id', $ids)->get(['m.product_id', 'g.id', 'g.title_ar', 'g.title_en']) as $g) {
            $groups[Row::int($g, 'product_id')] = ['id' => Row::int($g, 'id'), 'title_ar' => Row::str($g, 'title_ar'), 'title_en' => Row::str($g, 'title_en')];
        }
        $old = array_flip(StockTarget::productsWithVariants($ids));
        $out = [];
        foreach (DB::table('catalog_products')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'wa_code', 'sku', 'stock_express', 'stock_market', 'is_active']) as $p) {
            $id = Row::int($p, 'id');
            $out[$id] = [
                'id' => $id,
                'title_ar' => $texts[$id]['ar']['title'] ?? '', 'title_en' => $texts[$id]['en']['title'] ?? '',
                'description_ar' => $texts[$id]['ar']['short'] ?? '', 'description_en' => $texts[$id]['en']['short'] ?? '',
                'code' => Row::nstr($p, 'wa_code'), 'sku' => Row::nstr($p, 'sku'),
                'cover' => $photos[$id][0]['url'] ?? null, 'photos' => $photos[$id] ?? [],
                'stock' => Row::int($p, 'stock_express') + Row::int($p, 'stock_market'), 'active' => Row::bool($p, 'is_active'),
                'old_options' => isset($old[$id]),
                'color_id' => $colors[$id] ?? null, 'group' => $groups[$id] ?? null, 'shops' => $shops[$id] ?? [],
            ];
        }

        return $out;
    }
}
