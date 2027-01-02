<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manage;

use App\Domain\AdCatalog\AdCatalog;
use App\Domain\AdCatalog\AdCatalogWriter;
use App\Domain\Catalog\FieldRefusal;
use App\Domain\Catalog\ProductSearch;
use App\Feeds\GoogleFeed;
use App\Feeds\MetaFeed;
use App\Models\Storefront\Storefront;
use App\Storefront\ImageUrl;
use App\Support\Coerce;
use App\Support\ManageText;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * /manage/storefronts/{storefront}/ad-catalog - THE AD CATALOG PAGE (2 Jan 2027): what Meta and Google receive, and why.
 * Administrators and the developer (`manage-ad-catalog`); an administrator of one shop gets that shop only (the scope
 * middleware). Everything is decided by AdCatalog and written by AdCatalogWriter.
 */
final class AdCatalogController
{
    public const PER_PAGE = 50;

    public function __construct(private readonly AdCatalogWriter $writer) {}

    public function index(Request $request, Storefront $storefront): Response
    {
        $sf = (int) $storefront->id;
        $filters = self::filters($request);
        $query = $this->filtered($sf, $filters);
        $total = (clone $query)->count();
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, Coerce::int($request->input('page', 1))), $last);
        $ids = [];
        $state = [];
        foreach ($query->orderByDesc('p2.created_at')->orderByDesc('p2.id')->forPage($page, self::PER_PAGE)->get(['p2.id', 'c.reason', 'c.paid']) as $r) {
            $ids[] = $id = Row::int($r, 'id');
            $state[$id] = ['reason' => Row::str($r, 'reason'), 'paid' => Row::nfloat($r, 'paid')];
        }
        $shops = [];
        foreach (DB::table('storefronts')->where('is_active', 1)->orderBy('id')->get(['id', 'name']) as $s) {
            $shops[] = ['value' => (string) Row::int($s, 'id'), 'label' => Row::str($s, 'name')];
        }

        return Inertia::render('Manage/AdCatalog/Index', [
            'storefront' => ['id' => $sf, 'name' => (string) $storefront->name],
            'storefronts' => $shops,
            'filters' => $filters,
            'total' => $total,
            'pages' => ['current' => $page, 'last' => $last],
            'rows' => $this->rows($sf, $ids, $state),
            'counts' => AdCatalog::counts($sf),
            'rules' => array_map(fn (array $r): array => ['id' => $r['id'], 'label' => AdCatalogWriter::ruleLabel($r) ?? $r['kind']], AdCatalog::rules($sf)),
            'brands' => self::options('catalog_brands', 'catalog_brand_translations', 'brand_id', null),
            'categories' => self::options('storefront_categories', 'storefront_category_translations', 'storefront_category_id', $sf),
            'allow_search_rule' => $this->switchState($sf),
            'feeds' => $this->feeds($storefront),
            'max_bulk' => AdCatalogWriter::MAX_BULK,
        ]);
    }

    /** Where the two files stand: the page asks again while one is being built. */
    public function status(Storefront $storefront): JsonResponse
    {
        return response()->json(['data' => $this->feeds($storefront)]);
    }

    public function refresh(Request $request, Storefront $storefront): RedirectResponse
    {
        $this->writer->askRebuild((int) $storefront->id, self::actor($request));

        return back()->with('status', ManageText::t('ad_catalog.refresh_asked', 'سيبدأ التحديث خلال دقيقة.'));
    }

    /** Include, exclude, leave to the rules, or set labels 3-4: for the ticked products, or for everything the filters show. */
    public function bulk(Request $request, Storefront $storefront): RedirectResponse
    {
        $sf = (int) $storefront->id;
        $data = Coerce::arr($request->validate([
            'action' => ['required', Rule::in(['in', 'out', 'rules', 'labels'])],
            'all' => 'sometimes|boolean',
            'ids' => 'required_without:all|array|max:'.AdCatalogWriter::MAX_BULK, 'ids.*' => 'integer|min:1',
            'label_3' => 'nullable|string|max:100', 'label_4' => 'nullable|string|max:100',
        ]));
        $ids = Coerce::bool($data['all'] ?? false)
            ? Coerce::intList($this->filtered($sf, self::filters($request))->limit(AdCatalogWriter::MAX_BULK + 1)->pluck('p2.id'))
            : Coerce::intList($data['ids'] ?? []);
        $labels = [];
        foreach (['label_3', 'label_4'] as $field) {
            if ($request->exists($field)) {
                $labels[$field] = self::text($data[$field] ?? null);
            }
        }
        try {
            $n = $data['action'] === 'labels'
                ? $this->writer->label($sf, $ids, $labels, self::actor($request))
                : $this->writer->choose($sf, $ids, $data['action'] === 'rules' ? null : Coerce::str($data['action']), self::actor($request));
        } catch (FieldRefusal $e) {
            throw ValidationException::withMessages([$e->field() => $e->getMessage()]);
        }

        return back()->with('status', ManageText::t('ad_catalog.changed', 'تم تغيير :count منتج. يُحدَّث الملفان خلال دقيقة.', ['count' => $n]));
    }

    /** The catalogue's own title, description, photo and labels of one product. The product itself does not change. */
    public function update(Request $request, Storefront $storefront, int $product): RedirectResponse
    {
        abort_unless(DB::table('catalog_products')->where('id', $product)->whereNull('deleted_at')->exists(), 404);
        $data = Coerce::arr($request->validate([
            'title' => 'nullable|string|max:200', 'description' => 'nullable|string|max:5000', 'image_path' => 'nullable|string|max:255',
            'label_3' => 'nullable|string|max:100', 'label_4' => 'nullable|string|max:100',
        ]));
        try {
            $this->writer->texts((int) $storefront->id, $product, [
                'title' => self::text($data['title'] ?? null), 'description' => self::text($data['description'] ?? null), 'image_path' => self::text($data['image_path'] ?? null),
                'label_3' => self::text($data['label_3'] ?? null), 'label_4' => self::text($data['label_4'] ?? null),
            ], self::actor($request));
        } catch (FieldRefusal $e) {
            throw ValidationException::withMessages([$e->field() => $e->getMessage()]);
        }

        return back()->with('status', ManageText::t('ad_catalog.saved', 'تم الحفظ. يُحدَّث الملفان خلال دقيقة.'));
    }

    /** Every field of one product as Meta and Google receive it, what was set here, and its photos to choose from. */
    public function preview(Storefront $storefront, int $product, MetaFeed $meta, GoogleFeed $google): JsonResponse
    {
        $sf = (int) $storefront->id;
        $code = (string) $storefront->code;
        $cfg = MetaFeed::configFrom('meta', $code, withToken: false);
        $line = null;
        foreach ($cfg === null ? [] : $meta->lines($cfg, 1, [$product]) as $one) {
            $line = $one;
        }
        $warnings = [];
        if ($line !== null) {
            foreach (['title' => GoogleFeed::LIMITS['title'], 'description' => GoogleFeed::LIMITS['description']] as $field => $limit) {
                if (mb_strlen($line[$field]) > $limit) {
                    $warnings[] = $field === 'title'
                        ? ManageText::t('ad_catalog.warn_title', 'العنوان أطول من حد جوجل (:limit حرفًا).', ['limit' => $limit])
                        : ManageText::t('ad_catalog.warn_description', 'الوصف أطول من حد جوجل (:limit حرف).', ['limit' => $limit]);
                }
            }
            if ($line['product_type'] === '') {
                $warnings[] = ManageText::t('ad_catalog.warn_category', 'المنتج بلا تصنيف في هذا المتجر.');
            }
            if ($line['image_link'] === '') {
                $warnings[] = ManageText::t('ad_catalog.warn_photo', 'المنتج بلا صورة، وسيرفضه فيسبوك وجوجل.');
            }
        }
        $photos = [];
        foreach (DB::table('catalog_product_images')->where('product_id', $product)->orderByDesc('is_cover')->orderBy('sort')->orderBy('id')->pluck('path') as $path) {
            $photos[] = ['path' => Coerce::str($path), 'url' => ImageUrl::src(Coerce::str($path))];
        }
        $googleLine = $line === null ? null : $google->preview($sf, $product, $line);
        if ($line !== null) {
            unset($line['google_group_id']);
        }

        return response()->json(['data' => [
            'meta' => $line, 'google' => $googleLine, 'warnings' => $warnings, 'photos' => $photos,
            'set' => AdCatalog::texts($sf, [$product])[$product] ?? ['title' => null, 'description' => null, 'image_path' => null, 'label_3' => null, 'label_4' => null],
        ]]);
    }

    /** How many products a rule would take out, before it is saved. */
    public function ruleCount(Request $request, Storefront $storefront): JsonResponse
    {
        $rule = self::ruleOf($request);

        return response()->json(['data' => AdCatalogWriter::ruleLabel($rule) === null ? null : AdCatalog::ruleRemoves((int) $storefront->id, $rule)]);
    }

    public function storeRule(Request $request, Storefront $storefront): RedirectResponse
    {
        try {
            $this->writer->addRule((int) $storefront->id, self::ruleOf($request), self::actor($request));
        } catch (FieldRefusal $e) {
            throw ValidationException::withMessages([$e->field() => $e->getMessage()]);
        }

        return back()->with('status', ManageText::t('ad_catalog.rule_saved', 'تمت إضافة القاعدة.'));
    }

    public function destroyRule(Request $request, Storefront $storefront, int $rule): RedirectResponse
    {
        $this->writer->removeRule((int) $storefront->id, $rule, self::actor($request));

        return back()->with('status', ManageText::t('ad_catalog.rule_removed', 'تم حذف القاعدة.'));
    }

    /** The search-rule switch. Turning it on asks for the shop's name, typed. */
    public function allow(Request $request, Storefront $storefront): RedirectResponse
    {
        $data = Coerce::arr($request->validate(['on' => 'required|boolean', 'name' => 'nullable|string|max:191']));
        $on = Coerce::bool($data['on'] ?? false);
        if ($on && mb_strtolower(trim(Coerce::str($data['name'] ?? ''))) !== mb_strtolower(trim((string) $storefront->name))) {
            return back()->withErrors(['name' => ManageText::t('ad_catalog.type_name', 'اكتب اسم المتجر كما هو للتأكيد.')]);
        }
        $this->writer->allowSearchRule((int) $storefront->id, $on, self::actor($request));

        return back()->with('status', $on ? ManageText::t('ad_catalog.allowed_on', 'أصبحت مسموحة. لا يدخل أي منتج حتى تضيفه بنفسك.') : ManageText::t('ad_catalog.allowed_off', 'خرجت هذه المنتجات. يُحدَّث الملفان خلال دقيقة.'));
    }

    /** @return array{q: string, state: string, reason: string, brand: string, category: string, stock: string} */
    private static function filters(Request $request): array
    {
        $one = fn (string $key, array $allowed): string => in_array($value = Coerce::str($request->input($key)), $allowed, true) ? $value : '';
        $id = fn (string $key): string => ($value = Coerce::int($request->input($key))) > 0 ? (string) $value : '';

        return ['q' => trim(Coerce::str($request->input('q'))), 'state' => $one('state', ['in', 'out']), 'reason' => $one('reason', [...AdCatalog::IN, ...AdCatalog::OUT]),
            'brand' => $id('brand'), 'category' => $id('category'), 'stock' => $one('stock', ['in', 'out'])];
    }

    /** @param  array{q: string, state: string, reason: string, brand: string, category: string, stock: string}  $f */
    private function filtered(int $sf, array $f): Builder
    {
        $query = DB::query()->fromSub(AdCatalog::query($sf), 'c')->join('catalog_products as p2', 'p2.id', '=', 'c.id');
        // a product that is not on this shop at all is listed only when its reason is asked for
        $f['reason'] !== '' ? $query->where('c.reason', $f['reason']) : $query->where('c.reason', '<>', 'not_placed');
        if ($f['state'] !== '') {
            $f['state'] === 'in' ? $query->whereIn('c.reason', AdCatalog::IN) : $query->whereNotIn('c.reason', AdCatalog::IN);
        }
        if ($f['brand'] !== '') {
            $query->where('p2.brand_id', (int) $f['brand']);
        }
        if ($f['stock'] !== '') {
            $query->where('p2.in_stock', $f['stock'] === 'in' ? 1 : 0);
        }
        if ($f['category'] !== '') {
            $query->whereIn('p2.id', fn (Builder $q) => $q->select('scp.product_id')->from('storefront_category_product as scp')
                ->join('storefront_categories as sc', 'sc.id', '=', 'scp.storefront_category_id')
                ->join('storefront_categories as top', fn (JoinClause $j) => $j->where('top.id', '=', (int) $f['category']))
                ->where('scp.storefront_id', $sf)->whereRaw("sc.path LIKE CONCAT(top.path, '%')"));
        }
        if ($f['q'] !== '') {
            // the one answer to "find me this product" (ProductSearch), as a set of ids
            $query->whereIn('p2.id', function (Builder $q) use ($f): void {
                $q->select('p.id')->from('catalog_products as p')
                    ->leftJoin('catalog_product_translations as t', fn (JoinClause $j) => $j->on('t.product_id', '=', 'p.id')->where('t.locale', '=', 'ar'))
                    ->leftJoin('catalog_product_translations as te', fn (JoinClause $j) => $j->on('te.product_id', '=', 'p.id')->where('te.locale', '=', 'en'));
                ProductSearch::apply($q, $f['q'], 't', 'te');
            });
        }

        return $query;
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, array{reason: string, paid: float|null}>  $state
     * @return list<array<string, mixed>>
     */
    private function rows(int $sf, array $ids, array $state): array
    {
        if ($ids === []) {
            return [];
        }
        $locale = app()->getLocale() === 'en' ? 'en' : 'ar';
        $titles = [];
        foreach (DB::table('catalog_product_translations')->whereIn('product_id', $ids)->whereIn('locale', ['ar', 'en'])->get(['product_id', 'locale', 'title']) as $t) {
            $titles[Row::int($t, 'product_id')][Row::str($t, 'locale')] = Row::nstr($t, 'title');
        }
        $covers = [];
        foreach (DB::table('catalog_product_images')->whereIn('product_id', $ids)->where('is_cover', 1)->orderByDesc('sort')->orderByDesc('id')->get(['product_id', 'path']) as $i) {
            $covers[Row::int($i, 'product_id')] = Row::str($i, 'path');
        }
        $groups = [];
        foreach (DB::table('catalog_product_group_members as m')->join('catalog_product_groups as g', 'g.id', '=', 'm.group_id')->whereIn('m.product_id', $ids)->get(['m.product_id', 'g.id', 'g.title_'.$locale.' as title']) as $g) {
            $groups[Row::int($g, 'product_id')] = ['id' => Row::int($g, 'id'), 'title' => Row::str($g, 'title')];
        }
        $categories = [];
        foreach (DB::table('storefront_category_product as scp')->leftJoin('storefront_category_translations as t', fn (JoinClause $j) => $j->on('t.storefront_category_id', '=', 'scp.storefront_category_id')->where('t.locale', '=', $locale))
            ->where('scp.storefront_id', $sf)->whereIn('scp.product_id', $ids)->where('scp.is_primary', 1)->get(['scp.product_id', 't.name']) as $c) {
            $categories[Row::int($c, 'product_id')] = Row::nstr($c, 'name');
        }
        $set = AdCatalog::texts($sf, $ids);
        $products = [];
        foreach (DB::table('catalog_products as p')->leftJoin('catalog_brand_translations as b', fn (JoinClause $j) => $j->on('b.brand_id', '=', 'p.brand_id')->where('b.locale', '=', $locale))
            ->whereIn('p.id', $ids)->get(['p.id', 'p.wa_code', 'p.in_stock', 'b.name as brand']) as $p) {
            $products[Row::int($p, 'id')] = $p;
        }
        $out = [];
        foreach ($ids as $id) {
            $p = Row::cast($products[$id] ?? new \stdClass);
            $own = $titles[$id][$locale] ?? $titles[$id]['en'] ?? $titles[$id]['ar'] ?? '#'.$id;
            $texts = $set[$id] ?? null;
            $photo = $texts['image_path'] ?? $covers[$id] ?? null;
            $out[] = [
                'id' => $id, 'title' => $own, 'catalog_title' => $texts['title'] ?? null,
                'image' => $photo === null ? null : ImageUrl::src($photo), 'code' => Row::nstr($p, 'wa_code'), 'brand' => Row::nstr($p, 'brand'), 'category' => $categories[$id] ?? null,
                'price' => $state[$id]['paid'], 'in_stock' => Row::bool($p, 'in_stock'), 'group' => $groups[$id] ?? null,
                'in' => in_array($state[$id]['reason'], AdCatalog::IN, true), 'reason' => $state[$id]['reason'],
                'edited' => $texts !== null && array_filter($texts, fn (?string $v): bool => $v !== null) !== [],
                'label_3' => $texts['label_3'] ?? null, 'label_4' => $texts['label_4'] ?? null,
            ];
        }

        return $out;
    }

    /** @return array{on: bool, by: string|null, at: string|null} */
    private function switchState(int $sf): array
    {
        $row = DB::table('storefront_ad_catalog_settings as s')->leftJoin('users as u', 'u.id', '=', 's.allowed_by')->where('s.storefront_id', $sf)
            ->first(['s.allow_search_rule', 's.allowed_at', 'u.first_name', 'u.last_name']);

        return ['on' => $row !== null && Row::bool($row, 'allow_search_rule'),
            'by' => $row === null ? null : (trim(Row::nstr($row, 'first_name').' '.Row::nstr($row, 'last_name')) ?: null), 'at' => self::cairo($row === null ? null : Row::nstr($row, 'allowed_at'))];
    }

    /** @return array{waiting: bool, list: list<array<string, mixed>>} */
    private function feeds(Storefront $storefront): array
    {
        $sf = (int) $storefront->id;
        $code = (string) $storefront->code;
        $list = [];
        $running = false;
        foreach (['meta' => MetaFeed::config($code), 'google' => GoogleFeed::config($code)] as $feed => $cfg) {
            $history = [];
            foreach (DB::table('storefront_ad_catalog_builds as b')->leftJoin('users as u', 'u.id', '=', 'b.user_id')->where('b.storefront_id', $sf)->where('b.feed', $feed)->orderByDesc('b.id')->limit(20)
                ->get(['b.cause', 'b.started_at', 'b.finished_at', 'b.items', 'b.warnings', 'b.error', 'u.first_name', 'u.last_name']) as $b) {
                $started = Row::nstr($b, 'started_at');
                $open = Row::nstr($b, 'finished_at') === null;
                $running = $running || ($open && $started !== null && Carbon::parse($started)->gt(now()->subMinutes(10)));
                $history[] = ['cause' => Row::str($b, 'cause'), 'at' => self::cairo($started), 'running' => $open, 'items' => Row::nint($b, 'items'), 'warnings' => Row::nint($b, 'warnings'), 'error' => Row::nstr($b, 'error'),
                    'by' => trim(Row::nstr($b, 'first_name').' '.Row::nstr($b, 'last_name')) ?: null];
            }
            $path = $feed === 'meta' ? MetaFeed::path($code) : GoogleFeed::path($code);
            $list[] = [
                'feed' => $feed, 'on' => $cfg !== null,
                'url' => $cfg === null ? null : $cfg['image_host'].'/feeds/'.$feed.'/'.$code.'/'.$cfg['token'].($feed === 'meta' ? '.csv' : '.tsv'),
                'file_at' => is_file($path) ? self::cairo(date('Y-m-d H:i:s', (int) filemtime($path))) : null,
                'history' => $history,
            ];
        }
        $waiting = DB::table('storefront_ad_catalog_settings')->where('storefront_id', $sf)->whereNotNull('rebuild_at')->exists() && array_filter($list, fn (array $f): bool => $f['on']) !== [];

        return ['waiting' => $waiting || $running, 'list' => $list];
    }

    private static function cairo(?string $at): ?string
    {
        return $at === null ? null : Carbon::parse($at)->setTimezone('Africa/Cairo')->format('Y-m-d H:i');
    }

    /** @return list<array{value: string, label: string}> */
    private static function options(string $table, string $translations, string $fk, ?int $storefrontId): array
    {
        $out = [];
        $query = DB::table($table.' as l')
            ->leftJoin($translations.' as t', fn (JoinClause $j) => $j->on('t.'.$fk, '=', 'l.id')->where('t.locale', '=', app()->getLocale() === 'en' ? 'en' : 'ar'))->where('l.is_active', 1);
        if ($storefrontId !== null) {
            $query->where('l.storefront_id', $storefrontId)->orderBy('l.path');
        }
        foreach ($query->orderBy('t.name')->get($storefrontId === null ? ['l.id', 't.name'] : ['l.id', 't.name', 'l.depth']) as $r) {
            $out[] = ['value' => (string) Row::int($r, 'id'), 'label' => ($storefrontId === null ? '' : str_repeat('— ', max(0, Row::int($r, 'depth') - 1))).(Row::nstr($r, 'name') ?? '#'.Row::int($r, 'id'))];
        }

        return $out;
    }

    /** @return array{kind: string, target_id: int|null, amount: float|null} */
    private static function ruleOf(Request $request): array
    {
        $data = Coerce::arr($request->validate(['kind' => ['required', Rule::in(AdCatalog::RULES)], 'target_id' => 'nullable|integer|min:1', 'amount' => 'nullable|numeric|min:0|max:99999999']));
        $kind = Coerce::str($data['kind'] ?? '');

        return ['kind' => $kind, 'target_id' => in_array($kind, ['brand', 'category'], true) ? Coerce::nint($data['target_id'] ?? null) : null,
            'amount' => in_array($kind, ['price_below', 'price_above'], true) ? Coerce::nfloat($data['amount'] ?? null) : null];
    }

    private static function text(mixed $value): ?string
    {
        $text = trim(Coerce::str($value));

        return $text === '' ? null : $text;
    }

    private static function actor(Request $request): ?int
    {
        return Coerce::nint($request->user()?->getAuthIdentifier());
    }
}
