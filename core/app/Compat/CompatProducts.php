<?php

namespace App\Compat;

use App\Storefront\BrandsOff;
use App\Storefront\Warranty;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Product rows in the legacy `products` column vocabulary, read from the clean tables for
 * storefront 1: `catalog_products` ⨝ `storefront_product` (visible) ⟕ `catalog_product_watch_specs`
 * ⟕ cover image, plus translations, pivots and placements fetched per id set (never per row).
 *
 * The legacy column → clean home mapping is CLEAN_CORE_STUDY §2.2 / Appendix A; this class is
 * the single place the reverse mapping (clean → legacy names) lives for the compat layer.
 */
final class CompatProducts
{
    /** @var list<string> legacy watch columns, in the legacy select order of `all_product` */
    public const WATCH_COLUMNS = [
        'band_closure_id', 'dial_display_type_id', 'case_size_type_id', 'case_shape_id', 'band_material_id',
        'watch_movement_id', 'band_length', 'band_size_type_id', 'water_resistance', 'water_resistance_size_type_id',
        'band_width', 'band_width_size_type_id', 'case_thickness', 'case_thickness_size_type_id',
        'dial_case_material_id', 'dial_glass_material_id', 'watch_height', 'watch_height_size_type_id',
        'watch_width', 'watch_width_size_type_id', 'watch_length', 'watch_length_size_type_id',
    ];

    /** legacy column => clean watch_specs column */
    private const WATCH_MAP = [
        'band_closure_id' => 'band_closure_id', 'dial_display_type_id' => 'dial_display_type_id',
        'case_size_type_id' => 'case_size_unit_id', 'case_shape_id' => 'case_shape_id',
        'band_material_id' => 'band_material_id', 'watch_movement_id' => 'movement_type_id',
        'band_length' => 'band_length', 'band_size_type_id' => 'band_length_unit_id',
        'water_resistance' => 'water_resistance', 'water_resistance_size_type_id' => 'water_resistance_unit_id',
        'band_width' => 'band_width', 'band_width_size_type_id' => 'band_width_unit_id',
        'case_thickness' => 'case_thickness', 'case_thickness_size_type_id' => 'case_thickness_unit_id',
        'dial_case_material_id' => 'case_material_id', 'dial_glass_material_id' => 'glass_material_id',
        'watch_height' => 'height', 'watch_height_size_type_id' => 'height_unit_id',
        'watch_width' => 'width', 'watch_width_size_type_id' => 'width_unit_id',
        'watch_length' => 'length', 'watch_length_size_type_id' => 'length_unit_id',
        'case_size' => 'case_size', 'interchangeable_dial' => 'interchangeable_dial',
        'interchangeable_strap' => 'interchangeable_strap', 'watch_box' => 'watch_box',
    ];

    public function __construct(private readonly int $storefrontId) {}

    /** Visible, active, not soft-deleted products of the storefront in the legacy vocabulary. */
    public function query(): Builder
    {
        $sf = $this->storefrontId;
        $select = [
            'p.id', 'p.brand_id', 'p.grade_id', 'p.model_number', 'p.warranty_years', 'p.rating_avg', 'p.rating_count',
            'p.selling_price', 'p.sale_price', 'p.stock_express', 'p.stock_market', 'p.search_keywords', 'p.is_active',
            'p.specs', 'p.family', 'p.created_at', 'p.updated_at', 'sp.slug AS storefront_slug',
            // what search engines and AI are shown of it (2026-11-14, SearchExposure)
            'p.search_class', 'p.search_override',
        ];
        foreach (self::WATCH_MAP as $legacy => $clean) {
            $select[] = "ws.$clean AS ws_$legacy";
        }

        return DB::table('catalog_products as p')
            ->join('storefront_product as sp', function (JoinClause $j) use ($sf): void {
                $j->on('sp.product_id', '=', 'p.id')->where('sp.storefront_id', '=', $sf)->where('sp.is_visible', '=', 1);
            })
            ->leftJoin('catalog_product_watch_specs as ws', 'ws.product_id', '=', 'p.id')
            ->where('p.is_active', 1)
            ->whereNull('p.deleted_at')
            // not a brand switched off on this shop (12 Dec 2026, BrandsOff) - display only; the compat cart reads its own query
            ->tap(fn (Builder $q) => BrandsOff::exclude($q, $sf))
            ->select($select)
            ->selectRaw('(SELECT ci.path FROM catalog_product_images ci WHERE ci.product_id = p.id AND ci.is_cover = 1 ORDER BY ci.sort, ci.id LIMIT 1) AS cover_path')
            // the brand's default watch warranty, for Warranty::years() (2026-11-14) — on this row, never a second read
            ->selectRaw(Warranty::BRAND_SUBSELECT)
            // The cover's recorded renditions (2026-10-22), for the card's `image_srcset`: the same row the
            // path comes from, so the two can never name different files.
            ->selectRaw('(SELECT ci.renditions FROM catalog_product_images ci WHERE ci.product_id = p.id AND ci.is_cover = 1 ORDER BY ci.sort, ci.id LIMIT 1) AS cover_renditions');
    }

    /**
     * The LEAN product rows the listing index and the header nav are built from (L8, 2026-10-06):
     * only the id columns, prices, stock, keywords, created_at and the FOUR watch-attribute ids the
     * filters read — NOT the 22-column watch block, the descriptions or the cover-image sub-select of
     * `query()`. Visible, active, not soft-deleted, ordered by id (the pre-L8 `all_product` order the
     * index then re-sorts). The four watch ids are aliased `ws_*` so `self::watch()` reads them
     * exactly as it does off a full `all_product` row, which is what keeps the lean index byte-equal
     * to the row-built one (CatalogL8ParityTest).
     *
     * Measured on Brand Fashion's 7,579 products: ~15 MB held, where the full rows are 55 MB (3.3).
     *
     * @return list<stdClass>
     */
    public function leanRows(): array
    {
        $sf = $this->storefrontId;

        return array_values(DB::table('catalog_products as p')
            ->join('storefront_product as sp', function (JoinClause $j) use ($sf): void {
                $j->on('sp.product_id', '=', 'p.id')->where('sp.storefront_id', '=', $sf)->where('sp.is_visible', '=', 1);
            })
            ->leftJoin('catalog_product_watch_specs as ws', 'ws.product_id', '=', 'p.id')
            ->where('p.is_active', 1)
            ->whereNull('p.deleted_at')
            ->tap(fn (Builder $q) => BrandsOff::exclude($q, $sf))
            ->orderBy('p.id')
            ->get([
                'p.id', 'p.brand_id', 'p.grade_id', 'p.selling_price', 'p.sale_price',
                'p.stock_express', 'p.stock_market', 'p.search_keywords', 'p.created_at',
                // the product page's address on THIS storefront (2026-12-06): the index links by it
                'sp.slug AS storefront_slug',
                'ws.band_material_id AS ws_band_material_id', 'ws.movement_type_id AS ws_watch_movement_id',
                'ws.case_shape_id AS ws_case_shape_id', 'ws.dial_display_type_id AS ws_dial_display_type_id',
            ])->all());
    }

    /**
     * Just the two translated fields the index reads — title and short description — per locale, so a
     * lean index build never loads the model_name / country / stone / long_description columns. Same
     * selection rule as `translations()` (ordered by product_id, locale; last row of a locale wins),
     * so the folded search text and the slug are identical to the row-built index.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, array{title: ?string, short_description: ?string}>>
     */
    public function titles(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('catalog_product_translations')
            ->select(['product_id', 'locale', 'title', 'short_description'])
            ->whereIn('product_id', $ids)->whereIn('locale', ['en', 'ar'])
            ->orderBy('product_id')->orderBy('locale')->get() as $row) {
            $out[Row::int($row, 'product_id')][Row::str($row, 'locale')] = [
                'title' => Row::nstr($row, 'title'),
                'short_description' => Row::nstr($row, 'short_description'),
            ];
        }

        return $out;
    }

    /** The legacy watch column value (raw PDO type: int / decimal string / null) of a row. */
    public static function watch(stdClass $row, string $legacyColumn): int|string|null
    {
        $v = $row->{'ws_'.$legacyColumn} ?? null;
        if ($v === null || is_int($v)) {
            return $v;
        }
        if (is_string($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (string) $v;
        }

        return null;
    }

    /**
     * Legacy `warranty_years` is varchar: "1", "3" or null; clean is tinyint. Since 2026-11-14 it is the warranty the
     * product CARRIES (App\Storefront\Warranty): its own, else a watch's brand default, else a watch's 1 year.
     */
    public static function warranty(stdClass $row): ?string
    {
        $v = Warranty::years(Row::nint($row, 'warranty_years'), Row::nint($row, 'brand_warranty_years'), Row::nstr($row, 'family'));

        return $v === null ? null : (string) $v;
    }

    /** Legacy `percentage_discount` (decimal 8,2 string) derived from the valid sale (study §2.2, A-22). */
    public static function percentageDiscount(stdClass $row): string
    {
        $selling = Row::nstr($row, 'selling_price') ?? '0';
        $sale = Row::nstr($row, 'sale_price');
        $s = (float) $selling;
        $d = $sale === null ? null : (float) $sale;
        if ($d === null || $s <= 0 || $d <= 0 || $d >= $s) {
            return LegacyJson::decimal2(0);
        }

        return LegacyJson::decimal2(round(($s - $d) / $s * 100));
    }

    /**
     * product id => locale => translation row (clean column names).
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, array<string, mixed>>>
     */
    public function translations(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        $rows = DB::table('catalog_product_translations')
            ->select(['id', 'product_id', 'locale', 'title', 'short_description', 'long_description', 'model_name', 'country', 'stone'])
            ->whereIn('product_id', $ids)
            ->orderBy('product_id')->orderBy('locale')
            ->get();
        foreach ($rows as $row) {
            $out[Row::int($row, 'product_id')][Row::str($row, 'locale')] = [
                'id' => Row::int($row, 'id'),
                'title' => Row::nstr($row, 'title'),
                'short_description' => Row::nstr($row, 'short_description'),
                'long_description' => Row::nstr($row, 'long_description'),
                'model_name' => Row::nstr($row, 'model_name'),
                'country' => Row::nstr($row, 'country'),
                'stone' => Row::nstr($row, 'stone'),
            ];
        }

        return $out;
    }

    /**
     * product id => {features: ids, genders: ids, dial: color ids, band: color ids}, each ascending —
     * except colours, which follow their `position` first (primary first; 2026-09-27). Every
     * existing row is position 0, so the legacy colour-id order the harness froze is unchanged.
     *
     * @param  list<int>  $ids
     * @return array<int, array{features: list<int>, genders: list<int>, dial: list<int>, band: list<int>}>
     */
    public function pivots(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var array<int, list<int>> $features */
        $features = [];
        /** @var array<int, list<int>> $genders */
        $genders = [];
        /** @var array<int, list<int>> $dial */
        $dial = [];
        /** @var array<int, list<int>> $band */
        $band = [];
        foreach (DB::table('catalog_product_feature')->select(['product_id', 'feature_id'])->whereIn('product_id', $ids)->orderBy('product_id')->orderBy('feature_id')->get() as $r) {
            $features[Row::int($r, 'product_id')][] = Row::int($r, 'feature_id');
        }
        foreach (DB::table('catalog_product_gender')->select(['product_id', 'gender_id'])->whereIn('product_id', $ids)->orderBy('product_id')->orderBy('gender_id')->get() as $r) {
            $genders[Row::int($r, 'product_id')][] = Row::int($r, 'gender_id');
        }
        foreach (DB::table('catalog_product_color')->select(['product_id', 'color_id', 'role'])->whereIn('product_id', $ids)->whereIn('role', ['dial', 'band'])->orderBy('product_id')->orderBy('position')->orderBy('color_id')->get() as $r) {
            if (Row::str($r, 'role') === 'dial') {
                $dial[Row::int($r, 'product_id')][] = Row::int($r, 'color_id');
            } else {
                $band[Row::int($r, 'product_id')][] = Row::int($r, 'color_id');
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['features' => $features[$id] ?? [], 'genders' => $genders[$id] ?? [], 'dial' => $dial[$id] ?? [], 'band' => $band[$id] ?? []];
        }

        return $out;
    }

    /**
     * product id => {type: node|null, sub: node|null} — the depth-1 placement and the primary depth-2 placement.
     *
     * @param  list<int>  $ids
     * @return array<int, array{type: array<string, mixed>|null, sub: array<string, mixed>|null}>
     */
    public function placements(array $ids, CompatCategories $categories): array
    {
        /** @var array<int, array{type: array<string, mixed>|null, sub: array<string, mixed>|null}> $out */
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach ($ids as $id) {
            $out[$id] = ['type' => null, 'sub' => null];
        }
        // Deterministic order (milestone audit 🔴-2): primary rows first, then the deepest node,
        // then the lowest node id. M1d guarantees at most one primary per product, so the first
        // depth-≥2 row this loop sees IS the primary; the tie-breaks only matter for legacy data
        // that predates the constraint.
        $rows = DB::table('storefront_category_product as scp')
            ->join('storefront_categories as c', 'c.id', '=', 'scp.storefront_category_id')
            ->select(['scp.product_id', 'scp.storefront_category_id', 'scp.is_primary'])
            ->where('scp.storefront_id', $this->storefrontId)
            ->whereIn('scp.product_id', $ids)
            ->orderByDesc('scp.is_primary')->orderByDesc('c.depth')->orderBy('c.id')
            ->get();
        foreach ($rows as $r) {
            $node = $categories->node(Row::int($r, 'storefront_category_id'));
            if ($node === null || $node['legacy_source'] === 'category' || $node['legacy_source'] === 'category_root') {
                continue;
            }
            $pid = Row::int($r, 'product_id');
            if ($node['depth'] === 1 && $out[$pid]['type'] === null) {
                $out[$pid]['type'] = $node;
            } elseif ($node['depth'] >= 2 && Row::bool($r, 'is_primary') && $out[$pid]['sub'] === null) {
                $out[$pid]['sub'] = $node;
            }
        }
        // A primary placement implies its depth-1 ancestor when no explicit type placement exists.
        foreach ($out as $pid => $p) {
            if ($p['type'] === null && $p['sub'] !== null) {
                $parentId = $p['sub']['parent_id'] ?? null;
                $out[$pid]['type'] = is_int($parentId) ? $categories->node($parentId) : null;
            }
        }

        return $out;
    }

    /**
     * Product ratings from the shared table (read-only): product id => {avg: float|null, count: int}.
     *
     * @param  list<int>  $ids
     * @return array<int, array{avg: float|null, count: int}>
     */
    public function ratingStats(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $rows = DB::connection('legacy')->table('product_ratings')
            ->selectRaw('product_id, AVG(rating) AS avg_rating, COUNT(*) AS n')
            ->whereIn('product_id', $ids)
            ->groupBy('product_id')
            ->get();
        foreach ($rows as $r) {
            $out[Row::int($r, 'product_id')] = ['avg' => Row::nfloat($r, 'avg_rating'), 'count' => Row::int($r, 'n')];
        }

        return $out;
    }
}
