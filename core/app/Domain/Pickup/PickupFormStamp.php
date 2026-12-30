<?php

declare(strict_types=1);

namespace App\Domain\Pickup;

/**
 * WHEN THE CHECKOUT WAS OPENED, signed (release 29 Dec 2026, part D). It rides in the pickup answer the page already
 * loads and comes back with the order, so core knows how long the form took without trusting the browser's own clock.
 * An unreadable or missing stamp is only ever a mark on the reservation, never a refusal: a page left open during the
 * release has none.
 */
final class PickupFormStamp
{
    /** Filled faster than this many seconds: marked "filled too fast". */
    public const FAST_SECONDS = 4;

    public static function issue(int $storefrontId, ?int $at = null): string
    {
        $at ??= now()->getTimestamp();

        return $at.'.'.self::sign($storefrontId, $at);
    }

    /** Seconds since the stamp was issued for this shop, or null when it is missing, forged or from the future. */
    public static function age(int $storefrontId, ?string $stamp): ?int
    {
        if ($stamp === null || preg_match('/^(\d{10})\.([0-9a-f]{32})$/', $stamp, $m) !== 1 || ! hash_equals(self::sign($storefrontId, (int) $m[1]), $m[2])) {
            return null;
        }
        $age = now()->getTimestamp() - (int) $m[1];

        return $age < 0 ? null : $age;
    }

    private static function sign(int $storefrontId, int $at): string
    {
        $key = config('app.key');

        return substr(hash_hmac('sha256', "pickup-form:{$storefrontId}:{$at}", is_string($key) ? $key : ''), 0, 32);
    }
}
