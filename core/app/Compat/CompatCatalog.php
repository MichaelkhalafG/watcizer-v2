<?php

namespace App\Compat;

use App\Storefront\ImageUrl;
use App\Storefront\StorefrontCache;
use App\Storefront\StorefrontUrls;
use App\Transform\Row;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * `all_product`, `all_product_image`, `all_product_rating`, `show_shipping_city` in the legacy
 * shapes (DetailsProductController / OrderController@ShowShippingCity), built from the clean
 * tables and the shared tables.
 */
final class CompatCatalog
{
    /** Relation-level translations as the legacy eager load orders them (index order = locale asc). */
    private const RELATION_ORDER = ['ar', 'en'];

    public function __construct(
        private readonly StorefrontCache $cache,
        private readonly CompatNames $names,
        private readonly CompatCategories $categories,
        private readonly CompatProducts $products,
        private readonly int $storefrontId,
    ) {}

    /**
     * The LEAN per-product facts the listing index (`CompatListing::buildIndex`) and the header nav
     * (`buildNav`) are built from — read straight from SQL, never from the full legacy `all_product`
     * rows (L8, 2026-10-06). Building the whole catalogue as `all_product` rows cost 55 MB held /
     * 136 MB peak on Brand Fashion's 7,579 products and took the warm-up over PHP's 128 MB (§3.2);
     * this reads ~15 MB. Each lean row carries scalars under the SAME keys the row-built index read,
     * and the relations pre-reduced to what the index/nav actually use — gender names (both locales)
     * and colour ids — so both builders reproduce their pre-L8 output byte-for-byte on Watchizer's
     * catalogue (CatalogL8ParityTest), which is the whole point of reading leanly.
     *
     * @return list<array{id: int, brand_id: int, category_type_id: ?int, sub_type_id: ?int, grade_id: ?int, band_material_id: int|string|null, watch_movement_id: int|string|null, case_shape_id: int|string|null, dial_display_type_id: int|string|null, genders: list<array{en: ?string, ar: ?string}>, dialColors: list<int>, bandColors: list<int>, percentage_discount: string, selling_price: ?string, sale_price_after_discount: ?string, search_keywords: ?string, stock: int, market_stock: int, created_at: ?string, translations: list<array{locale: string, product_title: ?string, short_description: ?string}>}>
     */
    public function leanCatalog(string $appLocale): array
    {
        $rows = $this->products->leanRows();
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = Row::int($row, 'id');
        }
        $titles = $this->products->titles($ids);
        $pivots = $this->products->pivots($ids);
        $placements = $this->products->placements($ids, $this->categories);

        $out = [];
        foreach ($rows as $row) {
            $id = Row::int($row, 'id');
            $place = $placements[$id] ?? ['type' => null, 'sub' => null];
            $piv = $pivots[$id] ?? ['features' => [], 'genders' => [], 'dial' => [], 'band' => []];

            // Genders as {en, ar} names, in pivot order, ONLY where the lookup master exists — exactly
            // the set and order `relationRows('genders', …)` produced, so `relationNames` (index) and
            // the nav loop see the same names they saw off the full rows.
            $genders = [];
            foreach ($piv['genders'] as $gid) {
                if ($this->names->master('genders', $gid) !== null) {
                    $genders[] = ['en' => $this->names->name('genders', $gid, 'en'), 'ar' => $this->names->name('genders', $gid, 'ar')];
                }
            }

            $out[] = [
                'id' => $id,
                'brand_id' => Row::int($row, 'brand_id'),
                'category_type_id' => $place['type'] === null ? null : CompatCategories::legacyIdOf($place['type']),
                'sub_type_id' => $place['sub'] === null ? null : CompatCategories::legacyIdOf($place['sub']),
                'grade_id' => Row::nint($row, 'grade_id'),
                'band_material_id' => CompatProducts::watch($row, 'band_material_id'),
                'watch_movement_id' => CompatProducts::watch($row, 'watch_movement_id'),
                'case_shape_id' => CompatProducts::watch($row, 'case_shape_id'),
                'dial_display_type_id' => CompatProducts::watch($row, 'dial_display_type_id'),
                'genders' => $genders,
                'dialColors' => $this->masteredColorIds($piv['dial']),
                'bandColors' => $this->masteredColorIds($piv['band']),
                'percentage_discount' => CompatProducts::percentageDiscount($row),
                'selling_price' => Row::nstr($row, 'selling_price'),
                'sale_price_after_discount' => Row::nstr($row, 'sale_price'),
                'search_keywords' => Row::nstr($row, 'search_keywords'),
                'stock' => Row::int($row, 'stock_express'),
                'market_stock' => Row::int($row, 'stock_market'),
                'created_at' => LegacyJson::ts(Row::nstr($row, 'created_at')),
                'translations' => self::leanTranslations($titles[$id] ?? []),
                'storefront_slug' => Row::str($row, 'storefront_slug'),
            ];
        }

        return $out;
    }

    /**
     * Colour ids in the given order, kept ONLY where the colour master exists — what
     * `relationRows('colors', …)` + `relationIds` produced off the full rows (a colour with no master
     * was skipped there, so it is skipped here).
     *
     * @param  list<int>  $colorIds
     * @return list<int>
     */
    private function masteredColorIds(array $colorIds): array
    {
        $out = [];
        foreach ($colorIds as $cid) {
            if ($this->names->master('colors', $cid) !== null) {
                $out[] = $cid;
            }
        }

        return $out;
    }

    /**
     * The index reads only `product_title` and `short_description` off each translation row, in ar-then-en
     * order (the legacy order). Build exactly those two keys, dropping the other translated columns a
     * card/index never touches.
     *
     * @param  array<string, array{title: ?string, short_description: ?string}>  $byLocale
     * @return list<array{locale: string, product_title: ?string, short_description: ?string}>
     */
    private static function leanTranslations(array $byLocale): array
    {
        $rows = [];
        foreach (['ar', 'en'] as $locale) {
            $t = $byLocale[$locale] ?? null;
            if ($t === null) {
                continue;
            }
            $rows[] = ['locale' => $locale, 'product_title' => $t['title'], 'short_description' => $t['short_description']];
        }

        return $rows;
    }

    /**
     * The whole catalogue in the legacy `all_product` row shape, built UNCACHED — the pre-L8 input to
     * the index and nav builders. Kept ONLY as the reference `CatalogL8ParityTest` compares the lean
     * builders against on Watchizer's 698 products; it is on NO request path, because building the
     * whole catalogue at once is exactly the out-of-memory risk L8 removed. Never call it for a large
     * storefront.
     *
     * @return list<array<string, mixed>>
     */
    public function wholeForParity(string $appLocale): array
    {
        return $this->buildAllProduct($appLocale);
    }

    /**
     * The `all_product` rows of just these products, read LIVE — no cache. A listing page needs 24
     * rows; reading them out of the cached whole catalogue cost 40–67 ms warm and ~400 ms cold on
     * the live host (2026-09-28), while these few indexed queries cost a few ms and are never stale.
     * Same `buildAllProduct` builder either way, so a row is identical (CatalogCardsLiveTest).
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    public function productRows(string $appLocale, array $ids): array
    {
        return $ids === [] ? [] : $this->buildAllProduct($appLocale, $ids);
    }

    /**
     * @param  list<int>|null  $only  these products only (null = the whole catalogue)
     * @return list<array<string, mixed>>
     */
    private function buildAllProduct(string $appLocale, ?array $only = null): array
    {
        $query = $this->products->query()->orderBy('p.id');
        if ($only !== null) {
            $query->whereIn('p.id', $only);
        }
        $rows = $query->get();
        $ids = [];
        $families = [];
        foreach ($rows as $row) {
            $ids[] = Row::int($row, 'id');
            // Already on the selected row (`p.family`); carried onto the per-id rows below (cards)
            // without a second query — the warm budget test holds the per-product reads to one.
            $families[Row::int($row, 'id')] = Row::nstr($row, 'family');
        }
        $translations = $this->products->translations($ids);
        $pivots = $this->products->pivots($ids);
        $placements = $this->products->placements($ids, $this->categories);

        $out = [];
        foreach ($rows as $row) {
            $id = Row::int($row, 'id');
            $place = $placements[$id] ?? ['type' => null, 'sub' => null];
            $tr = $translations[$id] ?? [];
            $current = $tr[$appLocale] ?? null;
            $piv = $pivots[$id] ?? ['features' => [], 'genders' => [], 'dial' => [], 'band' => []];

            $r = [
                'id' => $id,
                'category_type_id' => $place['type'] === null ? null : CompatCategories::legacyIdOf($place['type']),
                'brand_id' => Row::int($row, 'brand_id'),
                'grade_id' => Row::nint($row, 'grade_id'),
                'sub_type_id' => $place['sub'] === null ? null : CompatCategories::legacyIdOf($place['sub']),
            ];
            foreach (CompatProducts::WATCH_COLUMNS as $col) {
                $r[$col] = CompatProducts::watch($row, $col);
            }
            $r['image'] = LegacyJson::legacyImage(Row::nstr($row, 'cover_path'), 'Product') ?? '';
            // NEW KEY (2026-10-22), beside the legacy `image` and never instead of it: the cover's recorded
            // renditions as absolute URLs on this storefront's compat image host — `[]` when the row has
            // none. The Watchizer home still draws its rails from this row (catalog/home), and a card
            // cannot offer a `<picture>` it was not told about. CARD_SHAPE carries the change.
            $r['image_srcset'] = $this->srcset(Row::nstr($row, 'cover_path'), Row::nstr($row, 'cover_renditions'));
            $r['warranty_years'] = CompatProducts::warranty($row);
            $r['interchangeable_dial'] = CompatProducts::watch($row, 'interchangeable_dial');
            $r['interchangeable_strap'] = CompatProducts::watch($row, 'interchangeable_strap');
            $r['average_rate'] = Row::nstr($row, 'rating_avg');
            $r['selling_price'] = Row::nstr($row, 'selling_price');
            $r['sale_price_after_discount'] = Row::nstr($row, 'sale_price');
            $r['percentage_discount'] = CompatProducts::percentageDiscount($row);
            $r['stock'] = Row::int($row, 'stock_express');
            $r['market_stock'] = Row::int($row, 'stock_market');
            $r['search_keywords'] = Row::nstr($row, 'search_keywords');
            $r['watch_box'] = CompatProducts::watch($row, 'watch_box');
            $r['active'] = Row::int($row, 'is_active');
            $r['created_at'] = LegacyJson::ts(Row::nstr($row, 'created_at'));
            $r['updated_at'] = LegacyJson::ts(Row::nstr($row, 'updated_at'));
            // NEW KEY (2026-12-06): the product page's address on THIS storefront (`storefront_product.slug`). Links
            // are built from it, never from the title: a title edit must not move a URL (the Tissot ads, 6 Dec).
            $r['storefront_slug'] = Row::str($row, 'storefront_slug');
            // astrotomic appends the current-locale translated attributes (null when the locale row is missing).
            $r['product_title'] = $current['title'] ?? null;
            $r['model_name'] = $current['model_name'] ?? null;
            $r['country'] = $current['country'] ?? null;
            $r['stone'] = $current['stone'] ?? null;
            $r['long_description'] = $current['long_description'] ?? null;
            $r['short_description'] = $current['short_description'] ?? null;
            $r['feature'] = $this->relationRows('features', $piv['features'], $id, 'feature_id', $appLocale);
            $r['gender'] = $this->relationRows('genders', $piv['genders'], $id, 'gender_id', $appLocale);
            $r['dial_color'] = $this->relationRows('colors', $piv['dial'], $id, 'color_id', $appLocale);
            $r['band_color'] = $this->relationRows('colors', $piv['band'], $id, 'color_id', $appLocale);
            $r['translations'] = self::productTranslationRows($id, $tr);
            if ($only !== null) {
                // The CARD row only (spec §19-W1, A2 2026-10-12): the product's family (watch, bag,
                // wallet, …), which the Brand Fashion storefront tints cards by. The whole-catalogue
                // row (`$only === null`, parity and feeds) keeps the legacy shape untouched.
                $family = $families[$id] ?? null;
                $r['family'] = $family === '' ? null : $family;
            }
            $out[] = $r;
        }

        return $out;
    }

    /** Gender order in the menu, the sidebar and the chip strip; any other gender follows by name. */
    private const GENDER_ORDER = ['Men', 'Women', 'Unisex', 'Kids', 'Boys', 'Girls'];

    /**
     * What the storefront's header menu needs to know about the catalogue (C-1 stage 2, 2026-09-27),
     * so it no longer scans every product in the browser:
     *
     *  - `brand_ids`: brands with at least one product (no dead brand links);
     *  - `sub_types_by_category`: category type id → the sub-type ids its products are in;
     *  - `brands_by_category`: category type id → the brand ids with products in it;
     *  - `genders`: every gender a product carries, with both names.
     *
     * Derived from the `all_product` rows themselves, so "has products" means exactly what the
     * listing shows. Ids are the legacy ids the storefront's links and filters use. There is no
     * legacy counterpart: this is a storefront-only read, not a compat shape.
     *
     * @return array{brand_ids: list<int>, sub_types_by_category: array<string, list<int>>, brands_by_category: array<string, list<int>>, genders: list<array{en: string, ar: string}>}
     */
    public function nav(): array
    {
        $ttl = config()->integer('compat.ttl.all_product');

        /** @var array{brand_ids: list<int>, sub_types_by_category: array<string, list<int>>, brands_by_category: array<string, list<int>>, genders: list<array{en: string, ar: string}>} */
        return $this->cache->remember($this->storefrontId, 'compat_nav', '', $ttl, fn () => $this->buildNav());
    }

    /**
     * The nav facts, built from the LEAN catalogue (L8, 2026-10-06) — no longer from the full
     * `all_product` rows. `buildNavFromRows()` is the pre-L8 builder, kept as the parity reference;
     * this produces the identical result from `leanCatalog()`.
     *
     * @return array{brand_ids: list<int>, sub_types_by_category: array<string, list<int>>, brands_by_category: array<string, list<int>>, genders: list<array{en: string, ar: string}>}
     */
    private function buildNav(): array
    {
        $brands = [];
        $subTypes = [];
        $brandsByCategory = [];
        $genders = [];
        foreach ($this->leanCatalog(config()->string('compat.pinned_locale')) as $row) {
            $brand = $row['brand_id'];
            $type = $row['category_type_id'];
            $sub = $row['sub_type_id'];
            $brands[$brand] = true;
            if ($type !== null && $sub !== null) {
                $subTypes[$type][$sub] = true;
            }
            if ($type !== null) {
                $brandsByCategory[$type][$brand] = true;
            }
            foreach ($row['genders'] as $gender) {
                $en = $gender['en'] ?? '';
                if ($en !== '' && ! isset($genders[$en])) {
                    $ar = $gender['ar'] ?? '';
                    $genders[$en] = ['en' => $en, 'ar' => $ar !== '' ? $ar : $en];
                }
            }
        }

        return $this->navFacts($brands, $subTypes, $brandsByCategory, $genders);
    }

    /**
     * The pre-L8 nav builder, reading the full legacy `all_product` rows — kept ONLY as the reference
     * `CatalogL8ParityTest` holds `buildNav()`/`leanCatalog()` to. Not on any request path.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{brand_ids: list<int>, sub_types_by_category: array<string, list<int>>, brands_by_category: array<string, list<int>>, genders: list<array{en: string, ar: string}>}
     */
    public function buildNavFromRows(array $rows): array
    {
        $brands = [];
        $subTypes = [];
        $brandsByCategory = [];
        $genders = [];
        foreach ($rows as $row) {
            $brand = is_int($row['brand_id'] ?? null) ? $row['brand_id'] : null;
            $type = is_int($row['category_type_id'] ?? null) ? $row['category_type_id'] : null;
            $sub = is_int($row['sub_type_id'] ?? null) ? $row['sub_type_id'] : null;
            if ($brand !== null) {
                $brands[$brand] = true;
            }
            if ($type !== null && $sub !== null) {
                $subTypes[$type][$sub] = true;
            }
            if ($type !== null && $brand !== null) {
                $brandsByCategory[$type][$brand] = true;
            }
            foreach (is_array($row['gender'] ?? null) ? $row['gender'] : [] as $gender) {
                $names = ['en' => '', 'ar' => ''];
                foreach (is_array($gender) && is_array($gender['translations'] ?? null) ? $gender['translations'] : [] as $t) {
                    if (is_array($t) && is_string($t['locale'] ?? null) && is_string($t['gender_name'] ?? null) && array_key_exists($t['locale'], $names)) {
                        $names[$t['locale']] = $t['gender_name'];
                    }
                }
                if ($names['en'] !== '' && ! isset($genders[$names['en']])) {
                    $genders[$names['en']] = ['en' => $names['en'], 'ar' => $names['ar'] !== '' ? $names['ar'] : $names['en']];
                }
            }
        }

        return $this->navFacts($brands, $subTypes, $brandsByCategory, $genders);
    }

    /**
     * The shared tail of both nav builders: ids sorted, category maps keyed and sorted, genders in
     * `GENDER_ORDER`.
     *
     * @param  array<int, true>  $brands
     * @param  array<int, array<int, true>>  $subTypes
     * @param  array<int, array<int, true>>  $brandsByCategory
     * @param  array<string, array{en: string, ar: string}>  $genders
     * @return array{brand_ids: list<int>, sub_types_by_category: array<string, list<int>>, brands_by_category: array<string, list<int>>, genders: list<array{en: string, ar: string}>}
     */
    private function navFacts(array $brands, array $subTypes, array $brandsByCategory, array $genders): array
    {
        $ids = static function (array $set): array {
            $out = array_map('intval', array_keys($set));
            sort($out);

            return $out;
        };
        $byCategory = static function (array $map) use ($ids): array {
            ksort($map);
            $out = [];
            foreach ($map as $type => $set) {
                $out[(string) $type] = $ids(is_array($set) ? $set : []);
            }

            return $out;
        };
        uksort($genders, static function (string $a, string $b): int {
            $ia = array_search($a, self::GENDER_ORDER, true);
            $ib = array_search($b, self::GENDER_ORDER, true);

            return [$ia === false ? 99 : $ia, $a] <=> [$ib === false ? 99 : $ib, $b];
        });

        return [
            'brand_ids' => $ids($brands),
            'sub_types_by_category' => $byCategory($subTypes),
            'brands_by_category' => $byCategory($brandsByCategory),
            'genders' => array_values($genders),
        ];
    }

    /**
     * Legacy `product_translations` rows for one product, locale ascending (the legacy index order).
     *
     * @param  array<string, array<string, mixed>>  $tr
     * @return list<array<string, mixed>>
     */
    public static function productTranslationRows(int $productId, array $tr): array
    {
        $rows = [];
        foreach (['ar', 'en'] as $locale) {
            $t = $tr[$locale] ?? null;
            if ($t === null) {
                continue;
            }
            $rows[] = [
                'id' => $t['id'],
                'locale' => $locale,
                'product_id' => $productId,
                'product_title' => $t['title'],
                'model_name' => $t['model_name'],
                'country' => $t['country'],
                'stone' => $t['stone'],
                'long_description' => $t['long_description'],
                'short_description' => $t['short_description'],
            ];
        }

        return $rows;
    }

    /**
     * belongsToMany rows as the legacy models serialise them: columns, appended name, pivot, translations.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function relationRows(string $legacyTable, array $ids, int $productId, string $pivotFk, string $appLocale): array
    {
        $out = [];
        foreach ($ids as $id) {
            $row = $this->names->legacyRow($legacyTable, $id, $appLocale, self::RELATION_ORDER);
            if ($row === null) {
                continue;
            }
            $translations = $row['translations'];
            unset($row['translations']);
            $row['pivot'] = ['product_id' => $productId, $pivotFk => $id];
            $row['translations'] = $translations;
            $out[] = $row;
        }

        return $out;
    }

    /**
     * The gallery rows of just these products, read live (see `productRows`). The whole-catalogue
     * `GET /api/all_product_image` endpoint was RETIRED with `all_product` (L8 / E5, 2026-10-06): no
     * storefront or dashboard called it, and an unbounded gallery read of 7,579 products is the same
     * class of liability. Core reads galleries per page through here (`CompatListing::cards`); the
     * legacy `is_cover = 0` + `sort - 1` rule still lives in `buildProductImages`.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    public function productImages(array $ids): array
    {
        return $ids === [] ? [] : $this->buildProductImages($ids);
    }

    /**
     * @param  list<int>|null  $only
     * @return list<array<string, mixed>>
     */
    private function buildProductImages(?array $only): array
    {
        $out = [];
        $query = DB::table('catalog_product_images')
            ->select(['id', 'product_id', 'path', 'sort', 'alt_ar', 'alt_en', 'renditions', 'created_at', 'updated_at'])
            ->where('is_cover', 0)
            ->orderBy('id');
        if ($only !== null) {
            $query->whereIn('product_id', $only);
        }
        foreach ($query->get() as $row) {
            $out[] = [
                'id' => Row::int($row, 'id'),
                'product_id' => Row::int($row, 'product_id'),
                'image' => LegacyJson::legacyImage(Row::str($row, 'path'), 'Product_image') ?? '',
                'srcset' => $this->srcset(Row::str($row, 'path'), Row::nstr($row, 'renditions')),
                'is_cover' => false,
                'sort' => max(0, Row::int($row, 'sort') - 1),
                'alt_ar' => Row::nstr($row, 'alt_ar'),
                'alt_en' => Row::nstr($row, 'alt_en'),
                'created_at' => LegacyJson::ts(Row::nstr($row, 'created_at')),
                'updated_at' => LegacyJson::ts(Row::nstr($row, 'updated_at')),
            ];
        }

        return $out;
    }

    /**
     * A row's recorded renditions as `{src, width, format}` on this storefront's compat image host
     * (COMPAT-ASSET-HOST: the default storefront keeps `compat.asset_base`, every other its own).
     * Only what the row RECORDS: nothing is derived from the naming convention.
     *
     * @return list<array{src: string, width: int, format: string}>
     */
    private function srcset(?string $path, ?string $renditions): array
    {
        if ($path === null || $path === '' || $renditions === null || $renditions === '') {
            return [];
        }
        $decoded = json_decode($renditions, true);

        return is_array($decoded) ? ImageUrl::srcset($path, $decoded, StorefrontUrls::compatAssetBase($this->storefrontId)) : [];
    }

    /**
     * `ProductRating::all()` — shared table, read-only.
     *
     * @return list<array<string, mixed>>
     */
    public function allProductRating(): array
    {
        return $this->buildProductRatings(null);
    }

    /**
     * The ratings of just these products (see `productRows`).
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    public function productRatings(array $ids): array
    {
        return $ids === [] ? [] : $this->buildProductRatings($ids);
    }

    /**
     * @param  list<int>|null  $only
     * @return list<array<string, mixed>>
     */
    private function buildProductRatings(?array $only): array
    {
        $out = [];
        // Core's own connection since B1 (2026-10-01): core WRITES this table now (ProductRatings), so it
        // reads it where it writes it. The same database as `legacy` everywhere (LEGACY_DB_* unset).
        $query = DB::table('product_ratings')
            ->select(['id', 'user_id', 'product_id', 'rating', 'comment', 'created_at', 'updated_at'])
            ->orderBy('id');
        if ($only !== null) {
            $query->whereIn('product_id', $only);
        }
        foreach ($query->get() as $row) {
            $out[] = [
                'id' => Row::int($row, 'id'),
                'user_id' => Row::int($row, 'user_id'),
                'product_id' => Row::int($row, 'product_id'),
                'rating' => Row::int($row, 'rating'),
                'comment' => Row::nstr($row, 'comment'),
                'created_at' => LegacyJson::ts(Row::nstr($row, 'created_at')),
                'updated_at' => LegacyJson::ts(Row::nstr($row, 'updated_at')),
            ];
        }

        return $out;
    }

    /**
     * `ShippingCity::with('translations')->get()` — shared table, read-only.
     *
     * @return list<array<string, mixed>>
     */
    public function shippingCities(string $appLocale): array
    {
        $translations = [];
        $rows = DB::connection('legacy')->table('shipping_city_translations')
            ->select(['id', 'locale', 'shipping_city_id', 'city_name'])
            ->orderBy('id')
            ->get();
        foreach ($rows as $row) {
            $translations[Row::int($row, 'shipping_city_id')][] = [
                'id' => Row::int($row, 'id'),
                'locale' => Row::str($row, 'locale'),
                'shipping_city_id' => Row::int($row, 'shipping_city_id'),
                'city_name' => Row::nstr($row, 'city_name'),
            ];
        }
        $out = [];
        foreach (DB::connection('legacy')->table('shipping_cities')->select(['id', 'shipping_cost', 'created_at', 'updated_at'])->orderBy('id')->get() as $row) {
            $id = Row::int($row, 'id');
            $name = null;
            foreach ($translations[$id] ?? [] as $t) {
                if ($t['locale'] === $appLocale) {
                    $name = $t['city_name'];
                }
            }
            $out[] = [
                'id' => $id,
                'shipping_cost' => Row::nstr($row, 'shipping_cost'),
                'created_at' => LegacyJson::ts(Row::nstr($row, 'created_at')),
                'updated_at' => LegacyJson::ts(Row::nstr($row, 'updated_at')),
                'city_name' => $name,
                'translations' => $translations[$id] ?? [],
            ];
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, stdClass>
     */
    public function rowsById(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach ($this->products->query()->whereIn('p.id', $ids)->orderBy('p.id')->get() as $row) {
            $out[Row::int($row, 'id')] = $row;
        }

        return $out;
    }
}
