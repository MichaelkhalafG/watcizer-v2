<?php

namespace App\Http\Middleware;

use App\Storefront\StorefrontCache;
use App\Support\Database\ShopReads;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns the shop-read mode on for the public reads of a shop (29 Dec 2026, W2; what it does is in ShopReads). A LIST of
 * what is in, never of what is out: a route that is not named here behaves exactly as before. The cart, the checkout, the
 * payment methods and badges, pickup, placing an order, accounts, sign-in, the wheel's spins and every write are not named.
 */
final class ShopRead
{
    /** @var list<string> */
    public const READS = [
        'api/v2/*/meta', 'api/v2/*/categories', 'api/v2/*/categories/*', 'api/v2/*/products', 'api/v2/*/products/*',
        'api/v2/*/home', 'api/v2/*/menu', 'api/v2/*/sitemap.xml', 'api/v2/*/sitemaps/*', 'api/v2/*/feed',
        'api/v2/*/campaigns', 'api/v2/*/redirect', 'api/v2/*/cache-stamp', 'api/v2/*/season',
        // not a catalogue read, but the same kind: one row, read only, asked by many waiting pages (2 Jan 2027)
        'api/v2/*/orders/*/payment',
        'api/catalog/*', 'api/products/*', 'api/all_product_rating',
    ];

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodCacheable() || ! $request->is(...self::READS)) {
            return $next($request);
        }
        StorefrontCache::forgetServedStale();
        ShopReads::begin();
        try {
            $response = $next($request);
        } finally {
            ShopReads::end();
        }
        if (StorefrontCache::servedStale() && $response->getStatusCode() < 400) {
            // a copy given while the new one is built: nobody may keep it
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->remove('ETag');
            $response->headers->set('X-Core-Copy', 'last-good');
        }

        return $response;
    }
}
