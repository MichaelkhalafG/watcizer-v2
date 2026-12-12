<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Core's own 429s, COUNTED (2026-12-06, item 13): per API host (= per shop), per bucket (the shop's server or a
 * visitor's address) and per UTC minute. Burst A of 5 Dec left nothing to read: core logged nothing for a 429.
 *
 * One log line when a minute's count REACHES 1, 10, 100, 1000 or 10000 - at most five lines a bucket a minute, so a
 * crawler cannot fill laravel.log - with the counts only: never an address, a path or a query. The counter is a cache
 * key kept three minutes. Never throws: a 429 answer must not become a 500 because the cache or the log failed.
 */
final class ThrottleLog
{
    /** @var list<int> */
    public const MILESTONES = [1, 10, 100, 1000, 10000];

    public static function record(Request $request): void
    {
        try {
            $bucket = StorefrontServerKey::matches($request) ? 'server' : 'visitor';
            $host = strtolower($request->getHost());
            $minute = now()->utc()->format('Y-m-d H:i');
            $key = 'throttle429:'.sha1($host.'|'.$bucket.'|'.$minute);
            Cache::add($key, 0, 180);
            $n = Cache::increment($key);
            if (is_int($n) && in_array($n, self::MILESTONES, true)) {
                Log::warning(sprintf('api 429 host=%s bucket=%s minute=%sZ count reached %d', $host, $bucket, $minute, $n));
            }
        } catch (Throwable) {
            // counting is a nicety; the 429 itself is what matters
        }
    }
}
