<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2;

use App\Domain\Addons\CartAddons;
use App\Domain\Gifts\GiftGuide;
use App\Domain\Seasons\Seasons;
use App\Http\Controllers\Controller;
use App\Storefront\ProductCards;
use App\Storefront\StorefrontContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * `GET /api/v2/{storefront}/season` — WHAT A SHOP'S SEASON LAYER DRAWS (the Christmas release, 2026-11-29). The shops
 * ask it only while a season is on (they learn that from the cache-stamp answer), once for a page render:
 *
 *   season       the season that is on now (`none`, or a code of Seasons::SEASONS)
 *   ends_at      when its window closes, in Africa/Cairo (`2027-01-08T00:00`), or null: the ticker names the date
 *   addon        the shop's first active cart add-on (its two names and its real price), or null: the product page's
 *                "gift wrapping available" notice shows only while one exists
 *   gift_guide   the gift guide's active tiles, in the team's order
 *   gift_picks   the ids of the team's gift picks that are on sale on the shop now (a card or a product page carries
 *                the tag when its product's id is here), and the cards of the first four
 *
 * Not under http.cache and answered no-store, like the stamp: every write behind it flushes the shop, whose pages are
 * then rendered again with a fresh answer. Under /api/v2/, so the API host's allow-list is unchanged. Read only.
 */
final class SeasonController extends Controller
{
    public function show(StorefrontContext $ctx, ProductCards $cards): JsonResponse
    {
        $sf = $ctx->id();
        $chosen = Seasons::chosen($sf);
        $offered = CartAddons::forCart($sf, null);
        $first = $offered[0] ?? null;
        $ends = $chosen['ends_at'] === null ? null : CarbonImmutable::createFromTimestampUTC($chosen['ends_at'])->setTimezone(Seasons::TIMEZONE)->format('Y-m-d\TH:i');

        return response()->json(['data' => [
            'season' => Seasons::active($sf),
            'ends_at' => Seasons::active($sf) === Seasons::NONE ? null : $ends,
            'addon' => $first === null ? null : ['id' => $first['id'], 'name' => $first['name'], 'price' => $first['price']],
            'gift_guide' => GiftGuide::activeTiles($sf),
            'gift_picks' => GiftGuide::picksForShop($sf, $cards),
        ]], 200, ['Cache-Control' => 'no-store, private'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
