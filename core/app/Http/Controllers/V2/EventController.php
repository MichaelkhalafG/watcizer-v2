<?php

declare(strict_types=1);

namespace App\Http\Controllers\V2;

use App\Domain\Analytics\TikTokEvents;
use App\Http\Controllers\Controller;
use App\Storefront\StorefrontContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /api/v2/{storefront}/events` — the product page's ViewContent and the checkout's InitiateCheckout, sent by
 * Watchizer's pixels.js with navigator.sendBeacon (2026-11-28, Michael's M2 (a); {@see TikTokEvents::browserEvent()}).
 *
 * A beacon sends text/plain (no CORS preflight) and reads no answer, so the body is read as JSON whatever its type, at
 * most MAX_BYTES, and the answer is ALWAYS 204 — valid or not, queued or not, token or not: nothing here tells a caller
 * what was done with it. Throttled per address and in all (`tiktok-events`, AppServiceProvider). Under /api/v2/, so the
 * API host's allow-list (runbook §4.1.1, the `!^/api/v2/` line) lets it through unchanged. Not under http.cache.
 */
final class EventController extends Controller
{
    /** a ViewContent is about 150 bytes, an InitiateCheckout of 20 lines under 1 KB */
    public const MAX_BYTES = 2048;

    public function store(Request $request, StorefrontContext $ctx, TikTokEvents $tiktok): Response
    {
        $length = $request->headers->get('Content-Length');
        if ($length === null || (int) $length <= self::MAX_BYTES) {
            $raw = $request->getContent();
            $body = strlen($raw) <= self::MAX_BYTES ? json_decode($raw, true) : null;
            if (is_array($body)) {
                $tiktok->browserEvent($request, $ctx->id(), $body);
            }
        }

        return response()->noContent();
    }
}
