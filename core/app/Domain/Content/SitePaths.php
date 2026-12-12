<?php

declare(strict_types=1);

namespace App\Domain\Content;

use App\Storefront\BrandsOff;
use App\Compat\CompatCategories;
use App\Compat\CompatListing;
use App\Compat\CompatLocaleSitemap;
use App\Compat\CompatServices;
use App\Compat\CompatStorefront;
use App\Domain\Catalog\SearchExposure;
use App\Domain\Import\BrandFashion\LegacyRedirects;
use App\Domain\Inventory\InventoryService;
use App\Storefront\StorefrontCache;
use App\Domain\Seo\LandingPages;
use App\Support\Coerce;
use App\Support\LegacySlug;
use App\Transform\Row;
use Illuminate\Support\Facades\DB;

/**
 * Does a shop have this page? (the quality gate, 2026-11-14 — "links resolve"). A site path, with or without its /ar,
 * query and fragment dropped. Known pages: the home, /listing, /blogs, the trust and campaign pages, Original watches,
 * a brand with LIVE products, a landing page, a category or sub-category, a PUBLISHED article of the shop, a product the
 * shop shows. Read for a CLI run: each storefront's sets are built once per process.
 *
 * THE SHOP SERVES IT (CHECKUP L3, Michael 6 Dec 2026): a category link passes only if the shop answers it, by the shop's
 * own rule, read from its code (facetListing / listingSeo.resolveFacetFilters / slugs.js) and from what core gives it
 * (CompatCategories, the lists the shop's tables come from):
 *   /category/<s>  a depth-1 node of the shop's tables (active, in the menu, holding a visible product), its slug the
 *                  ENGLISH NAME slugged (toSlug - never the node's `slug` column), the legacy id when that is empty;
 *   /subtypes/<s>  the same for a depth-2 node; a depth-2 node is not a /category and the reverse;
 *   /listing?...   the query is no longer dropped: every filter must be one the shop reads and resolve to a value it
 *                  has, and the listing those filters give must hold at least one product (CompatListing, the code that
 *                  answers the shop's listing). A plain /listing is the full catalogue, as before.
 * The shop matches a slug partially too, then REDIRECTS to the clean one: the gate takes only the clean address.
 *
 * @phpstan-type Sets array{brand: array<string, true>, category: array<array-key, true>, subtype: array<array-key, true>, blog: array<string, true>, product: array<string, true>, gender: array<string, true>, brandId: array<string, int>, categoryId: array<array-key, int>, subtypeId: array<array-key, int>}
 */
final class SitePaths
{
    /** @var array<int, Sets> */
    private static array $sets = [];

    public static function exists(int $storefrontId, string $href): bool
    {
        $query = preg_match('/\?([^#]*)/', $href, $qm) === 1 ? $qm[1] : '';
        $path = (string) preg_replace('/[?#].*$/', '', $href);
        $path = $path === '/ar' ? '/' : (str_starts_with($path, '/ar/') ? substr($path, 3) : $path);
        $path = rtrim($path, '/') ?: '/';
        if ($path === '/listing' && trim($query) !== '') {
            return self::listingServes($storefrontId, $query);
        }
        if (in_array($path, ['/', '/listing', '/blogs', '/'.SearchExposure::ORIGINAL_WATCHES['slug'], ...CompatLocaleSitemap::TRUST_PAGES, ...CompatLocaleSitemap::CAMPAIGN_PAGES], true)) {
            return true;
        }
        $parts = explode('/', ltrim($path, '/'));
        $sets = self::sets($storefrontId);

        return match ($parts[0]) {
            'brand' => count($parts) === 2 ? isset($sets['brand'][$parts[1]]) : app(LandingPages::class)->find($storefrontId, implode('/', array_slice($parts, 1))) !== null,
            'category' => count($parts) === 2 && isset($sets['category'][rawurldecode($parts[1])]),
            'subtypes' => count($parts) === 2 && isset($sets['subtype'][rawurldecode($parts[1])]),
            'blog' => count($parts) === 2 && isset($sets['blog'][rawurldecode($parts[1])]),
            'product' => count($parts) === 2 && isset($sets['product'][rawurldecode($parts[1])]),
            default => false,
        };
    }

    /** Forget the per-process sets (tests, and a long run that writes articles). */
    public static function forget(): void
    {
        self::$sets = [];
        self::$services = [];
    }

    /** @var array<int, CompatServices> */
    private static array $services = [];

    /** the filters a /listing link may carry: the shop's URL names (src/utils/listingParams.js) that the gate can judge */
    public const LISTING_FILTERS = ['gender', 'brand', 'category', 'subType', 'grade', 'offers', 'minPrice', 'maxPrice', 'q', 'sort', 'page'];

    /**
     * Does the shop's listing hold anything for this query? Every key must be one of LISTING_FILTERS (a colour, a
     * material ... is refused: the gate cannot judge it yet, and a refused link is a reason to fix, not a dead page),
     * every value must resolve the way the shop resolves it (exactly - a partial slug is redirected by the shop), and
     * the listing must hold at least one product.
     */
    private static function listingServes(int $storefrontId, string $query): bool
    {
        $svc = self::$services[$storefrontId] ??= new CompatServices(app(StorefrontCache::class), app(InventoryService::class), CompatStorefront::pinned($storefrontId));
        $sets = self::sets($storefrontId);
        $filters = ['brands' => [], 'categories' => [], 'subTypes' => [], 'genders' => [], 'offers' => false, 'price' => [0.0, (float) CompatListing::PRICE_MAX],
            'dialColors' => [], 'bandColors' => [], 'materials' => [], 'movements' => [], 'shapes' => [], 'displayTypes' => [], 'grades' => []];
        $q = '';
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            $value = trim(urldecode($value));
            if (! in_array($key, self::LISTING_FILTERS, true) || $value === '') {
                return false;
            }
            switch ($key) {
                case 'gender':
                    if (! isset($sets['gender'][$value])) {
                        return false;
                    }
                    $filters['genders'][] = $value;
                    break;
                case 'brand':
                    $id = ctype_digit($value) ? (int) $value : ($sets['brandId'][LegacyRedirects::appSlug($value)] ?? null);
                    if ($id === null) {
                        return false;
                    }
                    $filters['brands'][] = $id;
                    break;
                case 'category':
                case 'subType':
                    $list = $key === 'category' ? 'categoryId' : 'subtypeId';
                    $id = ctype_digit($value) ? (int) $value : ($sets[$list][LegacyRedirects::appSlug($value)] ?? null);
                    if ($id === null) {
                        return false;
                    }
                    $filters[$key === 'category' ? 'categories' : 'subTypes'][] = $id;
                    break;
                case 'grade':
                    if (! ctype_digit($value)) {
                        return false;
                    }
                    $filters['grades'][] = (int) $value;
                    break;
                case 'offers':
                    $filters['offers'] = $value === 'true';
                    break;
                case 'minPrice':
                case 'maxPrice':
                    if (! is_numeric($value)) {
                        return false;
                    }
                    $filters['price'][$key === 'minPrice' ? 0 : 1] = (float) $value;
                    break;
                case 'page':
                    if (! ctype_digit($value) || (int) $value < 1) {
                        return false;
                    }
                    break;
                case 'q':
                    $q = $value;
                    break;
            }
        }

        return $svc->listing->query($filters, $q, 'default', 1, 1)['total'] > 0;
    }

    /** @return Sets */
    private static function sets(int $storefrontId): array
    {
        if (isset(self::$sets[$storefrontId])) {
            return self::$sets[$storefrontId];
        }
        $out = ['brand' => [], 'category' => [], 'subtype' => [], 'blog' => [], 'product' => [], 'gender' => [], 'brandId' => [], 'categoryId' => [], 'subtypeId' => []];
        $live = DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
            ->where('sp.storefront_id', $storefrontId)->where('sp.is_visible', 1)->where('p.is_active', 1)->whereNull('p.deleted_at');
        BrandsOff::exclude($live, $storefrontId);   // 12 Dec 2026: a brand switched off here has no page here
        foreach ((clone $live)->join('catalog_brands as b', 'b.id', '=', 'p.brand_id')->distinct()->pluck('b.slug') as $slug) {
            $out['brand'][Coerce::str($slug)] = true;
        }
        // the shop's own tables (CHECKUP L3): depth 1 -> /category, depth 2 -> /subtypes, the English name slugged, the first
        // node (by legacy id) taking a slug two share - LegacyRedirects::nodeHref reads the shop's code the same way
        $tree = new CompatCategories($storefrontId);
        foreach (['category' => $tree->categoryTypes(), 'subtype' => $tree->subTypes()] as $kind => $nodes) {
            foreach ($nodes as $node) {
                $slug = LegacyRedirects::appSlug($tree->name($node, 'en') ?? $tree->name($node, 'ar') ?? '');
                $slug = $slug === '' ? (string) CompatCategories::legacyIdOf($node) : $slug;
                if (! isset($out[$kind][$slug])) {
                    $out[$kind][$slug] = true;
                    $out[$kind.'Id'][$slug] = CompatCategories::legacyIdOf($node);
                }
            }
        }
        // what /listing?gender= and ?brand= resolve against: the English gender names and the brands' slugged English names
        foreach (DB::table('catalog_gender_translations')->where('locale', 'en')->pluck('name') as $name) {
            $out['gender'][Coerce::str($name)] = true;
        }
        foreach (DB::table('catalog_brand_translations')->where('locale', 'en')->get(['brand_id', 'name']) as $b) {
            $slug = LegacyRedirects::appSlug(Row::str($b, 'name'));
            if ($slug !== '' && ! isset($out['brandId'][$slug])) {
                $out['brandId'][$slug] = Row::int($b, 'brand_id');
            }
        }
        foreach (DB::table('core_blogs')->where('storefront_id', $storefrontId)->whereNotNull('published_at')->pluck('slug') as $slug) {
            $out['blog'][Coerce::str($slug)] = true;
        }
        // a product: the shop's own slug, and (Watchizer's product page) the English title's slug
        foreach ((clone $live)->leftJoin('catalog_product_translations as t', function (\Illuminate\Database\Query\JoinClause $j): void {
            $j->on('t.product_id', '=', 'p.id')->where('t.locale', '=', 'en');
        })->get(['sp.slug', 't.title']) as $r) {
            $out['product'][Row::str($r, 'slug')] = true;
            $title = Row::nstr($r, 'title');
            if ($title !== null) {
                $out['product'][LegacySlug::make($title)] = true;
            }
        }

        return self::$sets[$storefrontId] = $out;
    }
}
