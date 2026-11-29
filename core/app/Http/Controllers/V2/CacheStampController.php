<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2;

use App\Domain\Seasons\Seasons;
use App\Http\Controllers\Controller;
use App\Storefront\StorefrontCache;
use App\Storefront\StorefrontContext;
use Illuminate\Http\JsonResponse;

/**
 * `GET /api/v2/{storefront}/cache-stamp` — the stamp a storefront app's page cache checks every few seconds (2026-11-28,
 * Michael's M3; {@see StorefrontCache::stamp()}): a different answer means something its pages show has changed, and the
 * app drops every page it holds. A hash and nothing else - nothing about what changed. Never cached (no-store), so a
 * dashboard edit reaches the shops at their next check. Under /api/v2/, so the API host's allow-list is unchanged.
 *
 * THE SEASON (2026-11-29): the answer also names the season that is on for the shop now (`none`, or a code of
 * Seasons::SEASONS). It rides here, with the stamp it is part of, so a shop that drops its pages for a new stamp
 * renders them with the season of that same answer - never the one before it.
 */
final class CacheStampController extends Controller
{
    public function show(StorefrontContext $ctx, StorefrontCache $cache): JsonResponse
    {
        return response()->json(['data' => ['stamp' => $cache->stamp($ctx->id()), 'season' => Seasons::active($ctx->id())]])
            ->header('Cache-Control', 'no-store, private');
    }
}
