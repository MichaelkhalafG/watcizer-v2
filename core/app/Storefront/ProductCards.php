<?php

namespace App\Storefront;

use App\Domain\Campaigns\CampaignPrices;
use App\Domain\Catalog\SearchExposure;
use App\Support\Val;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The native `ProductCard` (CLEAN_CORE_STUDY §3.5.1) built for a set of product ids with a fixed
 * number of queries (§5.1 / §5.3): translations, cover images and primary placements are fetched
 * per id set, brand/grade/category names come from the cached lookups and tree.
 *
 * The card is the listing unit: it carries what a card renders (title, price, cover, brand,
 * grade, primary category, stock, rating, position flags — and, since 2026-10-16, the product's
 * attribute COLOURS). Filter facets (genders, filter ids) are NOT on the card — v2 filters
 * server-side, so the client never needs them per row; they live on the detail (`attributes`,
 * `specs`). This keeps §5.3's listing budget honest.
 *
 * Colours are the one facet that moved onto the card, deliberately: BRAND_FASHION_UI_SPEC v2.5
 * §8.2 puts a DESCRIPTIVE swatch row on every card (dial then band, as `catalog_product_color`
 * positions them; 92.3% of visible products carry one), and a card cannot render what the row
 * does not carry. One batch query per page (`colors()`), hex and names from the cached lookups —
 * the listing budget in QueryBudgetTest grew by exactly that one query.
 *
 * Two more card fields since 2026-10-17 (the Brand Fashion card, spec v2.11 §8): `hover_image`, the
 * product's SECOND photo for the card's hover swap — read by the same images query as the cover
 * (one query, two rows per product, no budget change) — and `variants`, the product's active
 * variant rows reduced to what a card's picker needs (id, colour ref, size ref, in stock): one
 * batch query per page over `catalog_product_variants`, the SEVENTH listing query (QueryBudgetTest
 * carries the reason). These are SELECTABLE options (`catalog_product_variants`), kept apart by name
 * from the DESCRIPTIVE `colors` above — the two were once drawn alike and read as one thing.
 */
final class ProductCards
{
    public function __construct(
        private readonly StorefrontContext $ctx,
        private readonly Lookups $lookups,
        private readonly CategoryTree $tree,
    ) {}

    /**
     * The base listing query (visible placement ⨝ active product), no filters, no order.
     *
     * `$plan` (ProductListing::PLANS) pins the driving table and index for an index-ordered
     * page at depth (review 🟠-5): `sp` + a storefront_product index for position/price/featured,
     * `p` + a catalog_products index for newest/rating. Null lets the optimizer choose (small
     * result sets, where its semijoin + filesort over a handful of rows is the cheaper plan).
     */
    public function base(?string $plan = null): Builder
    {
        $sf = $this->ctx->id();

        $query = match ($plan) {
            'sp:sp_list_sort_idx' => DB::table(DB::raw('`storefront_product` as `sp` FORCE INDEX (`sp_list_sort_idx`)'))->join('catalog_products as p', 'p.id', '=', 'sp.product_id'),
            'sp:sp_list_price_idx' => DB::table(DB::raw('`storefront_product` as `sp` FORCE INDEX (`sp_list_price_idx`)'))->join('catalog_products as p', 'p.id', '=', 'sp.product_id'),
            'sp:sp_featured_idx' => DB::table(DB::raw('`storefront_product` as `sp` FORCE INDEX (`sp_featured_idx`)'))->join('catalog_products as p', 'p.id', '=', 'sp.product_id'),
            'p:cp_active_created_idx' => DB::table(DB::raw('`catalog_products` as `p` FORCE INDEX (`cp_active_created_idx`)'))->join('storefront_product as sp', 'sp.product_id', '=', 'p.id'),
            'p:cp_rating_idx' => DB::table(DB::raw('`catalog_products` as `p` FORCE INDEX (`cp_rating_idx`)'))->join('storefront_product as sp', 'sp.product_id', '=', 'p.id'),
            default => DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id'),
        };

        return self::visibleOn($query, $sf);
    }

    /**
     * What a shop SHOWS (Michael, 12 Dec 2026): `base()` without the brands switched off on this shop
     * ({@see BrandsOff}). Every list, page, sitemap and feed reads this; the cart and the campaign prices keep
     * `base()`, so a cart or an order holding a product of a switched-off brand is not changed.
     */
    public function listed(?string $plan = null): Builder
    {
        return BrandsOff::exclude($this->base($plan), $this->ctx->id());
    }

    /**
     * The ONE rule for "this product's page answers on this storefront" (`sp` = storefront_product, `p` = catalog_products):
     * placed on the storefront, visible, published (no date or a past one), active, not deleted. v2's product page
     * (ProductDetail::bySlug, through base()) and a storefront's sitemap (CompatLocaleSitemap, 2026-11-14 — Brand
     * Fashion's listed ~4,000 product URLs its pages 404 on) both ask it, so the two cannot disagree again.
     */
    public static function visibleOn(Builder $query, int $storefrontId): Builder
    {
        return $query
            ->where('sp.storefront_id', $storefrontId)
            ->where('sp.is_visible', 1)
            ->where(function (Builder $q): void {
                $q->whereNull('sp.published_at')->orWhere('sp.published_at', '<=', now());
            })
            ->where('p.is_active', 1)
            ->whereNull('p.deleted_at');
    }

    /** visibleOn() without the brands switched off on the shop - what the shop SHOWS ({@see self::listed()}) */
    public static function listedOn(Builder $query, int $storefrontId): Builder
    {
        return BrandsOff::exclude(self::visibleOn($query, $storefrontId), $storefrontId);
    }

    /** @return list<string> */
    public static function columns(): array
    {
        return [
            'sp.product_id', 'sp.slug', 'sp.is_featured', 'sp.sort_order', 'sp.effective_price', 'sp.effective_sale_price',
            'p.family', 'p.brand_id', 'p.grade_id', 'p.stock_express', 'p.stock_market', 'p.in_stock', 'p.rating_avg',
            'p.rating_count', 'p.created_at', 'p.updated_at',
            // what search engines and AI are shown of it (2026-11-14, SearchExposure)
            'p.search_class', 'p.search_override',
        ];
    }

    /**
     * Cards for base rows (in row order).
     *
     * @param  iterable<stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    public function build(iterable $rows): array
    {
        $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
        $ids = array_values(array_map(fn (stdClass $r) => Row::int($r, 'product_id'), $rows));
        $translations = $this->translations($ids, ['title', 'short_description']);
        $images = $this->images($ids);
        $primary = $this->primaryPlacements($ids);
        $colors = $this->colors($ids);
        $variants = $this->variants($ids);
        // the id the pixel, the Conversions API and the feeds give this product (Block C, 2026-11-12) — ONE rule
        $content = ContentIds::map($this->ctx->id(), $ids);

        $out = [];
        foreach ($rows as $row) {
            $card = $this->card($row, $translations, $images, $primary, $colors, $variants);
            $card['content_id'] = $content[Row::int($row, 'product_id')] ?? (string) Row::int($row, 'product_id');
            $out[] = $card;
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, array<string, string>>>  $translations  product id => field => locale => value
     * @param  array<int, array{cover: ?array<string, mixed>, hover: ?array<string, mixed>}>  $images  product id => cover and second photo
     * @param  array<int, int>  $primary  product id => node id
     * @param  array<int, list<array<string, mixed>>>  $colors  product id => attribute colours, dial then band then main
     * @param  array<int, list<array<string, mixed>>>  $variants  product id => active variant rows for a picker
     * @return array<string, mixed>
     */
    public function card(stdClass $row, array $translations, array $images, array $primary, array $colors = [], array $variants = []): array
    {
        $id = Row::int($row, 'product_id');
        $tr = $translations[$id] ?? [];
        $primaryNode = isset($primary[$id]) ? $this->tree->node($primary[$id]) : null;
        $sf = $this->ctx->id();
        $this->ctx->tags->product($sf, $id);

        return [
            'id' => $id,
            'slug' => Row::str($row, 'slug'),
            'family' => Row::str($row, 'family'),
            'title' => $tr['title'] ?? [],
            'short_description' => $tr['short_description'] ?? [],
            'brand' => $this->lookups->ref('brands', Row::int($row, 'brand_id')),
            'grade' => $this->lookups->ref('grades', Row::nint($row, 'grade_id')),
            'primary_category' => $primaryNode === null ? null : CategoryTree::ref($primaryNode),
            'image' => $images[$id]['cover'] ?? null,
            'hover_image' => $images[$id]['hover'] ?? null,
            'colors' => $colors[$id] ?? [],
            'variants' => $variants[$id] ?? [],
            // the campaign price while a priced campaign is live, with `regular` and `campaign` beside it (2026-11-10)
            'price' => CampaignPrices::priceOf($sf, $id, Row::money($row, 'effective_price'), Row::nmoney($row, 'effective_sale_price'), $this->currency()),
            'stock' => ['express' => Row::int($row, 'stock_express'), 'market' => Row::int($row, 'stock_market'), 'in_stock' => Row::bool($row, 'in_stock')],
            'rating' => ['avg' => Row::nfloat($row, 'rating_avg'), 'count' => Row::int($row, 'rating_count')],
            'is_featured' => Row::bool($row, 'is_featured'),
            'sort_order' => Row::int($row, 'sort_order'),
            // `hidden` / `restricted` / null (2026-11-14, SearchExposure): the switch, else the rule. Pages, lists and
            // structured data read it; nothing a shopper sees changes
            'search' => SearchExposure::effective($row),
            'created_at' => self::ts(Row::nstr($row, 'created_at')),
            'updated_at' => self::ts(Row::nstr($row, 'updated_at')),
        ];
    }

    public function currency(): string
    {
        $c = $this->ctx->storefront->getAttribute('currency');

        return is_string($c) && $c !== '' ? $c : 'EGP';
    }

    /**
     * product id => field => locale => value; a missing locale row leaves the locale key out (fallback OFF).
     *
     * @param  list<int>  $ids
     * @param  list<string>  $fields
     * @return array<int, array<string, array<string, string>>>
     */
    public function translations(array $ids, array $fields): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $rows = DB::table('catalog_product_translations')
            ->select(array_merge(['product_id', 'locale'], $fields))
            ->whereIn('product_id', $ids)
            ->whereIn('locale', $this->ctx->locales())
            ->orderBy('product_id')->orderBy('locale')
            ->get();
        foreach ($rows as $r) {
            $pid = Row::int($r, 'product_id');
            $locale = Row::str($r, 'locale');
            foreach ($fields as $field) {
                $v = Row::nstr($r, $field);
                if ($v !== null && $v !== '') {
                    $out[$pid][$field][$locale] = $v;
                }
            }
        }

        return $out;
    }

    /**
     * product id => the cover (lowest-sort cover row, else the first image) and the SECOND image
     * (the next row in cover-first, sort, id order) — one query for both, so the card's hover swap
     * costs no budget. A product with one image has `hover` null.
     *
     * @param  list<int>  $ids
     * @return array<int, array{cover: ?array<string, mixed>, hover: ?array<string, mixed>}>
     */
    public function images(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $rows = DB::table('catalog_product_images')
            ->select(['product_id', 'path', 'width', 'height', 'alt_en', 'alt_ar', 'renditions'])
            ->whereIn('product_id', $ids)
            ->orderBy('product_id')->orderByDesc('is_cover')->orderBy('sort')->orderBy('id')
            ->get();
        foreach ($rows as $r) {
            $pid = Row::int($r, 'product_id');
            if (! isset($out[$pid])) {
                $out[$pid] = ['cover' => self::image($r), 'hover' => null];
            } elseif ($out[$pid]['hover'] === null) {
                $out[$pid]['hover'] = self::image($r);
            }
        }

        return $out;
    }

    /**
     * product id => cover image object (the detail reads this one; the card reads {@see images()}).
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function covers(array $ids): array
    {
        $out = [];
        foreach ($this->images($ids) as $pid => $pair) {
            if ($pair['cover'] !== null) {
                $out[$pid] = $pair['cover'];
            }
        }

        return $out;
    }

    /**
     * product id => the product's ACTIVE variant rows, as a card's picker needs them: the row id,
     * its colour ref (hex, names) and size ref (names, type, sort), and whether that row has stock.
     * One query per page over `cpv_product_active_idx`; an empty list means "no picker" (spec §11.5).
     * These SELECT; the attribute colours of {@see colors()} DESCRIBE — never conflate the two.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array<string, mixed>>>
     */
    public function variants(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $rows = DB::table('catalog_product_variants')
            ->select(['id', 'product_id', 'color_id', 'size_id', 'stock_express', 'stock_market'])
            ->whereIn('product_id', $ids)
            ->where('is_active', 1)
            ->orderBy('product_id')->orderBy('sort')->orderBy('id')
            ->get();
        foreach ($rows as $r) {
            $colorId = Row::nint($r, 'color_id');
            $sizeId = Row::nint($r, 'size_id');
            $out[Row::int($r, 'product_id')][] = [
                'id' => Row::int($r, 'id'),
                'color' => $colorId === null ? null : $this->lookups->ref('colors', $colorId),
                'size' => $sizeId === null ? null : $this->lookups->ref('sizes', $sizeId),
                'in_stock' => Row::int($r, 'stock_express') > 0 || Row::int($r, 'stock_market') > 0,
            ];
        }

        return $out;
    }

    /**
     * product id => the product's ATTRIBUTE colours for the card's swatch row (spec §8.2): dial first,
     * then band, then main, each in its own position order; the same colour is listed once. These
     * describe the product — they are `catalog_product_color` rows, never variant rows — and the
     * hex and names come from the cached colours lookup, so this is one query per page of cards.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array<string, mixed>>>
     */
    public function colors(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $order = ['dial' => 0, 'band' => 1, 'main' => 2];
        $rows = DB::table('catalog_product_color')
            ->select(['product_id', 'color_id', 'role', 'position'])
            ->whereIn('product_id', $ids)
            ->orderBy('product_id')->orderBy('position')->orderBy('color_id')
            ->get();
        /** @var array<int, list<array{role: string, position: int, color_id: int}>> $grouped */
        $grouped = [];
        foreach ($rows as $r) {
            $grouped[Row::int($r, 'product_id')][] = ['role' => Row::str($r, 'role'), 'position' => Row::int($r, 'position'), 'color_id' => Row::int($r, 'color_id')];
        }
        foreach ($grouped as $pid => $links) {
            usort($links, fn (array $a, array $b): int => [$order[$a['role']] ?? 9, $a['position'], $a['color_id']] <=> [$order[$b['role']] ?? 9, $b['position'], $b['color_id']]);
            $seen = [];
            foreach ($links as $link) {
                if (isset($seen[$link['color_id']])) {
                    continue;
                }
                $ref = $this->lookups->ref('colors', $link['color_id']);
                if ($ref === null) {
                    continue;
                }
                $seen[$link['color_id']] = true;
                $out[$pid][] = $ref + ['role' => $link['role']];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function image(stdClass $r): array
    {
        $renditions = Row::nstr($r, 'renditions');
        $decoded = $renditions === null ? null : json_decode($renditions, true);
        $alt = Row::nstr($r, 'alt_ar') ?? Row::nstr($r, 'alt_en');

        return ImageUrl::object(Row::str($r, 'path'), Row::nint($r, 'width'), Row::nint($r, 'height'), $alt, is_array($decoded) ? $decoded : null);
    }

    /**
     * product id => primary visible node id (deepest primary placement; falls back to any visible placement).
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    public function primaryPlacements(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        // Deterministic order (milestone audit 🔴-2): primary first, then deepest, then lowest id —
        // the same rule the compat layer and the transform use, so all three name one category.
        $rows = DB::table('storefront_category_product as scp')
            ->join('storefront_categories as c', 'c.id', '=', 'scp.storefront_category_id')
            ->select(['scp.product_id', 'scp.storefront_category_id'])
            ->where('scp.storefront_id', $this->ctx->id())
            ->whereIn('scp.product_id', $ids)
            ->orderByDesc('scp.is_primary')->orderByDesc('c.depth')->orderBy('c.id')
            ->get();
        foreach ($rows as $r) {
            $pid = Row::int($r, 'product_id');
            if (isset($out[$pid])) {
                continue;                                   // the first row per product already won
            }
            $node = $this->tree->node(Row::int($r, 'storefront_category_id'));
            if ($node === null) {
                continue;                                   // invisible node: never a public reference
            }
            $out[$pid] = Val::int($node, 'id');
        }

        return $out;
    }

    /**
     * Placement filter: products placed on any of the given nodes.
     *
     * Small subtrees: an IN-subquery the optimizer may turn into a semijoin driven from the
     * placement table (a few rows, then a cheap filesort). Large subtrees (`$indexed`): a correlated
     * EXISTS with LIMIT 1 — MariaDB never rewrites it into a semijoin, so the driving table stays
     * the index-ordered `sp` scan and membership is one unique-index probe per candidate row.
     *
     * @param  list<int>  $nodeIds
     */
    public function placedIn(Builder $query, array $nodeIds, bool $indexed = false): Builder
    {
        $sf = $this->ctx->id();
        if ($indexed) {
            return $query->whereExists(function (Builder $sub) use ($nodeIds, $sf): void {
                $sub->selectRaw('1')->from('storefront_category_product as scp')
                    ->whereColumn('scp.product_id', 'sp.product_id')
                    ->where('scp.storefront_id', $sf)
                    ->whereIn('scp.storefront_category_id', $nodeIds)
                    ->limit(1);
            });
        }

        return $query->whereIn('sp.product_id', function (Builder $sub) use ($nodeIds, $sf): void {
            $sub->select('scp.product_id')->from('storefront_category_product as scp')
                ->where('scp.storefront_id', $sf)
                ->whereIn('scp.storefront_category_id', $nodeIds);
        });
    }

    public static function ts(?string $dbValue): ?string
    {
        if ($dbValue === null || $dbValue === '') {
            return null;
        }

        return Carbon::parse($dbValue, config()->string('app.timezone'))->toJSON();
    }
}
