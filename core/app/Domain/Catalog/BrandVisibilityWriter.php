<?php

namespace App\Domain\Catalog;

use App\Domain\Activity\ActivityLog;
use App\Domain\Content\SitePaths;
use App\Storefront\BrandsOff;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use Illuminate\Support\Facades\DB;

/**
 * "SHOWN ON WATCHIZER" / "SHOWN ON BRAND FASHION" - the one writer of a brand's switch per shop (Michael, 12 Dec 2026;
 * what a switched-off brand loses is {@see BrandsOff}).
 *
 * A switch changes ONE shop: that shop's row in `storefront_brands_off` and that shop's caches (the flush is also what
 * makes that shop drop its pages - the cache stamp). The other shop is not read or written. Every change is in the
 * activity log - who, when, the old and the new value. NO IndexNow, either way (Michael): the pages answer 404 while the
 * brand is off and come back by themselves; the sitemaps follow at once, the Google and Meta feeds at their next hourly
 * run.
 */
final class BrandVisibilityWriter
{
    public function __construct(private readonly StorefrontCache $cache) {}

    /** @return bool whether anything changed (the same value twice writes nothing and logs nothing) */
    public function set(int $brandId, int $storefrontId, bool $shown, ?int $actorId): bool
    {
        $changed = DB::transaction(function () use ($brandId, $storefrontId, $shown, $actorId): bool {
            $wasOff = DB::table(BrandsOff::TABLE)->where('storefront_id', $storefrontId)->where('brand_id', $brandId)->lockForUpdate()->exists();
            if ($wasOff === ! $shown) {
                return false;
            }
            if ($shown) {
                DB::table(BrandsOff::TABLE)->where('storefront_id', $storefrontId)->where('brand_id', $brandId)->delete();
            } else {
                DB::table(BrandsOff::TABLE)->insert([
                    'storefront_id' => $storefrontId, 'brand_id' => $brandId, 'switched_off_by' => $actorId, 'created_at' => now(),
                ]);
            }
            $code = Coerce::str(DB::table('storefronts')->where('id', $storefrontId)->value('code'));
            $field = 'shown_on_'.($code !== '' ? $code : (string) $storefrontId);
            ActivityLog::record(
                'catalog_brands', $brandId, ActivityLog::UPDATED,
                before: [$field => ! $wasOff ? true : false],
                after: [$field => $shown],
                label: self::label($brandId),
                storefrontId: $storefrontId,
            );

            return true;
        });
        if ($changed) {
            BrandsOff::forget();
            SitePaths::forget();
            $this->cache->flush($storefrontId);
        }

        return $changed;
    }

    private static function label(int $brandId): ?string
    {
        $name = DB::table('catalog_brand_translations')->where('brand_id', $brandId)->orderByRaw("FIELD(locale, 'en', 'ar')")->value('name');

        return is_string($name) && $name !== '' ? $name : Coerce::nstr(DB::table('catalog_brands')->where('id', $brandId)->value('slug'));
    }
}
