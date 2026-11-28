<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2;

use App\Http\Controllers\Controller;
use App\Storefront\StorefrontCache;
use App\Storefront\StorefrontContext;
use Illuminate\Http\JsonResponse;

/**
 * `GET /api/v2/{storefront}/cache-stamp` — the stamp a storefront app's page cache checks every few seconds (2026-11-28,
 * Michael's M3; {@see StorefrontCache::stamp()}): a different answer means something its pages show has changed, and the
 * app drops every page it holds. A hash and nothing else - nothing about what changed. Never cached (no-store), so a
 * dashboard edit reaches the shops at their next check. Under /api/v2/, so the API host's allow-list is unchanged.
 */
final class CacheStampController extends Controller
{
    public function show(StorefrontContext $ctx, StorefrontCache $cache): JsonResponse
    {
        return response()->json(['data' => ['stamp' => $cache->stamp($ctx->id())]])
            ->header('Cache-Control', 'no-store, private');
    }
}
