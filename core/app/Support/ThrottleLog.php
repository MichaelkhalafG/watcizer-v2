<?php

namespace App\Support;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Core's own 429s, COUNTED (2026-12-06, item 13): per API host (= per shop), per bucket (the shop's server or a
 * visitor's address) and per UTC minute. Burst A of 5 Dec left nothing to read: core logged nothing for a 429.
 *
 * One log line when a minute's count REACHES 1, 10, 100, 1000 or 10000 - at most five lines a bucket, limit and kind a minute, so
 * a crawler cannot fill the disk - with the counts only: never an address, a path or a query. The counter is a cache key
 * kept three minutes. The lines go to their own daily file (channel `throttle`, storage/logs/api-429-<date>.log, 30 days):
 * production's main log takes errors only and dropped them all until 29 Dec 2026.
 *
 * `limit=order`: the order routes' own limit refused it (10 a minute, 60 an hour). `limit=general`: anything else, above all
 * the 60 a minute every request shares; an order request refused by the shared 60 is `general`.
 * `kind=order`: the refused request was one that places an order, whichever limit refused it. `kind=other`: anything else.
 *
 * Never throws: a 429 answer must not become a 500 because the cache or the log failed.
 */
final class ThrottleLog
{
    /** @var list<int> */
    public const MILESTONES = [1, 10, 100, 1000, 10000];

    /** The routes that place an order name one of these limits (routes/api.php). */
    private const ORDER_LIMITS = ['throttle:v2-order', 'throttle:add-order'];

    public static function record(Request $request, ?Throwable $refusal = null): void
    {
        try {
            $bucket = StorefrontServerKey::matches($request) ? 'server' : 'visitor';
            $host = strtolower($request->getHost());
            $minute = now()->utc()->format('Y-m-d H:i');
            $kind = self::isOrder($request) ? 'order' : 'other';
            $limit = $kind === 'order' && $refusal instanceof HttpResponseException ? 'order' : 'general';
            $key = 'throttle429:'.sha1($host.'|'.$bucket.'|'.$limit.'|'.$kind.'|'.$minute);
            Cache::add($key, 0, 180);
            $n = Cache::increment($key);
            if (is_int($n) && in_array($n, self::MILESTONES, true)) {
                Log::channel('throttle')->warning(sprintf('api 429 host=%s bucket=%s limit=%s kind=%s minute=%sZ count reached %d', $host, $bucket, $limit, $kind, $minute, $n));
            }
        } catch (Throwable) {
            // counting is a nicety; the 429 itself is what matters
        }
    }

    /**
     * Does this request place an order? Its route carries one of the order limits. Which limit then said no: the named limits
     * answer with their own response (AppServiceProvider::tooMany), which reaches the handler as an HttpResponseException; the
     * shared 60 a minute throws a ThrottleRequestsException, on every route.
     */
    private static function isOrder(Request $request): bool
    {
        $route = $request->route();
        foreach ($route instanceof Route ? $route->gatherMiddleware() : [] as $middleware) {
            if (in_array($middleware, self::ORDER_LIMITS, true)) {
                return true;
            }
        }

        return false;
    }
}
