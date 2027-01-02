<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use App\Models\Storefront\StorefrontRedirect;
use App\Support\LegacySlug;
use App\Transform\Row;
use Illuminate\Support\Facades\DB;

/**
 * ONE ADDRESS, ONE PAGE (2 Jan 2027): a product group's page is /product/<name> too, so the two writers ask each other.
 *
 *  - a PRODUCT about to take an address asks {@see heldByGroup()}, a locking read: until its transaction ends, no group
 *    can be saved under that address (the lock covers the gap in `spg_shop_slug_unique`);
 *  - a GROUP is written first and then asks {@see takenByProduct()}, a locking read as well: it waits for a product being
 *    saved at that moment, sees it, and takes the next number.
 *
 * So two saves at once cannot end on one address. If a clash ever got through, the product's page wins (ProductDetail).
 */
final class GroupAddress
{
    /** A redirect written for a group: its old address, or the address of a deleted one. */
    public const SOURCE = 'group';

    public static function heldByGroup(int $storefrontId, string $slug): bool
    {
        $q = DB::table('storefront_product_groups')->where('storefront_id', $storefrontId)->where('slug', $slug);

        return (DB::transactionLevel() > 0 ? $q->lockForUpdate() : $q)->value('id') !== null;
    }

    /** A product of this shop has the address: shown, hidden or deleted. */
    public static function takenByProduct(int $storefrontId, string $slug): bool
    {
        return DB::table('storefront_product')->where('storefront_id', $storefrontId)->where('slug', $slug)->lockForUpdate()->value('id') !== null;
    }

    /** An old address that leads somewhere: never taken over, except a group's own earlier address. */
    public static function redirects(int $storefrontId, string $slug, ?string $ownSlug): bool
    {
        $row = DB::table('storefront_redirects')->where('storefront_id', $storefrontId)
            ->where('from_hash', StorefrontRedirect::hashPath('/product/'.$slug))->first(['to_path', 'source']);
        if ($row === null) {
            return false;
        }
        $r = Row::cast($row);

        return ! ($ownSlug !== null && Row::str($r, 'source') === self::SOURCE && Row::str($r, 'to_path') === '/product/'.$ownSlug);
    }

    /**
     * The addresses old links build from a product's English title ({@see TitleRedirects}), as a set. Read once per save.
     *
     * @return array<string, true>
     */
    public static function titleSlugs(): array
    {
        $out = [];
        foreach (DB::table('catalog_product_translations')->where('locale', 'en')->whereNotNull('title')->pluck('title') as $title) {
            $slug = is_string($title) ? LegacySlug::make($title) : '';
            if ($slug !== '') {
                $out[$slug] = true;
            }
        }

        return $out;
    }

    /** `/product/<from>` leads to `/product/<to>`, and everything that led to `<from>` leads to `<to>` in one step. */
    public static function lead(int $storefrontId, string $from, string $to): void
    {
        if ($from === '' || $to === '' || $from === $to) {
            return;
        }
        StorefrontRedirect::query()->updateOrCreate(
            ['storefront_id' => $storefrontId, 'from_hash' => StorefrontRedirect::hashPath('/product/'.$from)],
            ['from_path' => '/product/'.$from, 'to_path' => '/product/'.$to, 'status' => 301, 'source' => self::SOURCE],
        );
        DB::table('storefront_redirects')->where('storefront_id', $storefrontId)->where('source', self::SOURCE)
            ->where('to_path', '/product/'.$from)->update(['to_path' => '/product/'.$to, 'updated_at' => now()]);
        // a page is never led away from its own address
        DB::table('storefront_redirects')->where('storefront_id', $storefrontId)->where('source', self::SOURCE)
            ->where('from_hash', StorefrontRedirect::hashPath('/product/'.$to))->delete();
    }
}
