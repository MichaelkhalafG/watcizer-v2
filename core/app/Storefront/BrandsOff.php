<?php

namespace App\Storefront;

use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BRANDS SWITCHED OFF PER SHOP (Michael, 12 Dec 2026; table `storefront_brands_off`, written only by
 * {@see \App\Domain\Catalog\BrandVisibilityWriter}).
 *
 * A brand switched off on a shop shows nothing there: its products leave every list (listings, search, filters,
 * related, Hot Deals, new arrivals, the home rails, the menu), its product pages and brand pages answer 404 (core says
 * "no such product/brand"; the shop's 404 carries noindex), its logo leaves the brand sliders, banners tied to it are
 * not served, and it leaves the shop's sitemaps and its Google and Meta feeds. The other shop is never read.
 *
 * WHAT IT DOES NOT TOUCH - the money path. A cart, a checkout or an order that holds a product of a switched-off brand
 * is unchanged: the cart and the campaign prices read {@see ProductCards::visibleOn()} / `base()`, which this class
 * does not change. The DISPLAY reads `listedOn()` / `listed()` instead, which are visibleOn + {@see self::exclude()}.
 *
 * Read fresh (a NOT EXISTS on the primary key), never cached on its own: the listings that use it are cached per
 * storefront version, and a switch flushes that storefront ({@see StorefrontCache::flush()}), which is also what
 * makes the shops drop their pages (the cache stamp). No table yet (a release whose migration has not run) = nothing
 * is off.
 */
final class BrandsOff
{
    public const TABLE = 'storefront_brands_off';

    /** @var array<int, list<int>> per storefront, for one request (a write clears it) */
    private static array $memo = [];

    private static ?bool $exists = null;

    /**
     * the brands switched off on this shop
     *
     * @return list<int>
     */
    public static function ids(int $storefrontId): array
    {
        if (! self::tableExists()) {
            return [];
        }
        if (! isset(self::$memo[$storefrontId])) {
            $ids = [];
            foreach (DB::table(self::TABLE)->where('storefront_id', $storefrontId)->pluck('brand_id') as $id) {
                $ids[] = Coerce::int($id);
            }
            sort($ids);
            self::$memo[$storefrontId] = $ids;
        }

        return self::$memo[$storefrontId];
    }

    public static function isOff(int $storefrontId, ?int $brandId): bool
    {
        return $brandId !== null && in_array($brandId, self::ids($storefrontId), true);
    }

    /** keep only the rows whose brand is shown on this shop (a product with no brand is always shown) */
    public static function exclude(Builder $query, int $storefrontId, string $brandColumn = 'p.brand_id'): Builder
    {
        if (! self::tableExists()) {
            return $query;
        }

        return $query->whereNotExists(function (Builder $q) use ($storefrontId, $brandColumn): void {
            $q->selectRaw('1')->from(self::TABLE.' as bo')
                ->where('bo.storefront_id', $storefrontId)
                ->whereColumn('bo.brand_id', $brandColumn);
        });
    }

    /**
     * Drop the rows of a brand list (`id` per row) that are off on this shop.
     *
     * @template T
     *
     * @param  array<int|string, T>  $rows
     * @return list<T>
     */
    public static function filterRows(array $rows, int $storefrontId, string $idKey = 'id'): array
    {
        $off = self::ids($storefrontId);
        $out = [];
        foreach ($rows as $row) {
            $read = $row;                                       // read through a copy: the row itself stays T
            $id = is_array($read) ? ($read[$idKey] ?? null) : (is_object($read) ? ($read->{$idKey} ?? null) : null);
            if ($off !== [] && is_numeric($id) && in_array((int) $id, $off, true)) {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * The brand a banner points at, or null when it cannot be told (a category, a listing, no link at all): its product,
     * or a /brand/<slug>[/...] or /product/<slug> link of this shop. Never a guess from the picture.
     */
    public static function brandOfBanner(int $storefrontId, ?int $productId, ?string $link): ?int
    {
        if ($productId !== null) {
            $b = DB::table('catalog_products')->where('id', $productId)->value('brand_id');

            return is_numeric($b) ? (int) $b : null;
        }
        $path = self::pathOf($link);
        if ($path === null) {
            return null;
        }
        if (preg_match('#^/brand/([^/?\#]+)#', $path, $m) === 1) {
            $b = DB::table('catalog_brands')->where('slug', strtolower(rawurldecode($m[1])))->value('id');

            return is_numeric($b) ? (int) $b : null;
        }
        if (preg_match('#^/product/([^/?\#]+)#', $path, $m) === 1) {
            $b = DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
                ->where('sp.storefront_id', $storefrontId)->where('sp.slug', rawurldecode($m[1]))->value('p.brand_id');

            return is_numeric($b) ? (int) $b : null;
        }

        return null;
    }

    /** a banner of this shop is served: not tied to a brand that is off here */
    public static function bannerShown(int $storefrontId, ?int $productId, ?string $link): bool
    {
        if (self::ids($storefrontId) === []) {
            return true;
        }

        return ! self::isOff($storefrontId, self::brandOfBanner($storefrontId, $productId, $link));
    }

    /**
     * The shop's ACTIVE banners that cannot be tied to any brand (no product, no brand or product link) - for the team to
     * check by eye when a brand is switched off: the picture may show it, and nothing here guesses from a picture.
     *
     * @return list<array{id: int, placement: string, image: string, link: ?string}>
     */
    public static function untiedBanners(int $storefrontId): array
    {
        $out = [];
        foreach (DB::table('storefront_banners')->where('storefront_id', $storefrontId)->where('is_active', 1)
            ->orderBy('placement')->orderBy('sort_order')->get(['id', 'placement', 'image_path', 'link_url', 'product_id']) as $b) {
            $productId = Row::nint($b, 'product_id');
            $link = Row::nstr($b, 'link_url');
            if (self::brandOfBanner($storefrontId, $productId, $link) !== null) {
                continue;
            }
            $out[] = ['id' => Row::int($b, 'id'), 'placement' => Row::str($b, 'placement'), 'image' => Row::str($b, 'image_path'), 'link' => $link];
        }

        return $out;
    }

    /** a write happened: the next read in this process reads the table again */
    public static function forget(): void
    {
        self::$memo = [];
        self::$exists = null;
    }

    private static function tableExists(): bool
    {
        return self::$exists ??= Schema::hasTable(self::TABLE);
    }

    /** the path of a banner link on this site ('/brand/x'), or null for another site, a phone link or nothing */
    private static function pathOf(?string $link): ?string
    {
        if ($link === null || trim($link) === '') {
            return null;
        }
        $link = trim($link);
        if (str_starts_with($link, '/')) {
            $path = $link;
        } else {
            $parsed = parse_url($link);
            if (! is_array($parsed) || ! isset($parsed['path'])) {
                return null;
            }
            $path = $parsed['path'];
        }

        return (string) preg_replace('#^/(en|ar)(?=/|$)#', '', $path);
    }
}
