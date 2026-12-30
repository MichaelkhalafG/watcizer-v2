<?php

namespace App\Support\Database;

/**
 * THE CEILING ON NEW CONNECTIONS OF SHOP READS (29 Dec 2026, W2). The host refuses what goes over 20 new connections a
 * second for the whole account, which two other projects and our own orders, payments and jobs share. Every shop read
 * therefore takes a turn here before it connects: `slots_per_second` turns a second, `slots_burst` of them at once
 * after a quiet moment. A turn further away than the caller may wait is refused without touching the database, and the
 * reader serves its last good copy, or the shop its own.
 *
 * One small file under an exclusive lock, held for microseconds: the time of the next free turn. If the file cannot be
 * used the connect goes ahead - this protects the database, it must never be a reason for a shop to be down.
 */
final class ConnectSlots
{
    /** @param  int  $maxWaitMs  the longest wait for a turn; false = no turn within it (nothing was taken) */
    public static function take(int $maxWaitMs): bool
    {
        $rate = config('storefront.reads.slots_per_second');
        $burst = config('storefront.reads.slots_burst');
        $rate = is_int($rate) ? $rate : 10;
        $burst = is_int($burst) ? max(1, $burst) : 5;
        if ($rate <= 0) {
            return true;                                        // switched off
        }
        $h = @fopen(self::path(), 'c+');
        if ($h === false) {
            return true;
        }
        try {
            if (! flock($h, LOCK_EX)) {
                return true;
            }
            $now = microtime(true);
            $next = (float) stream_get_contents($h);
            if ($next > $now + 60) {
                $next = $now;                                   // a clock that was set back: start again
            }
            $turn = max($next, $now - ($burst - 1) / $rate);
            $wait = max(0.0, $turn - $now);
            if ($wait * 1000 > $maxWaitMs) {
                return false;
            }
            rewind($h);
            ftruncate($h, 0);
            fwrite($h, sprintf('%.6F', $turn + 1 / $rate));
            fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        if ($wait > 0) {
            usleep((int) round($wait * 1_000_000));
        }

        return true;
    }

    /** The database did not answer a connect: the next turn is this far away, so a hundred requests do not each wait to learn it. */
    public static function pause(int $seconds): void
    {
        @file_put_contents(self::path(), sprintf('%.6F', microtime(true) + $seconds), LOCK_EX);
    }

    public static function path(): string
    {
        return storage_path('framework/cache/shop-read-slots');
    }
}
