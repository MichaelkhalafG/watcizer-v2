<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Throwable;

/**
 * THE DASHBOARD'S CLOCK (2026-12-06, B4, Michael's decision): storage stays on the app clock (UTC on production -
 * database, app.timezone, logs, queue, scheduler internals, provider callbacks), and every time the team READS or TYPES
 * is Africa/Cairo, from the tz database (Egypt has summer time: never a fixed +2).
 *
 * One place for the three directions:
 *   show()        a stored time -> the Cairo wall clock, in the format the screen already used;
 *   dayStart/End  a date the team picked ("5 Dec") -> the stored-clock bounds of that CAIRO day, for a filter;
 *   fromInput()   a time the team typed (Cairo) -> the stored clock; toInput() the way back for a form.
 * The stored clock is read from config, never assumed, so a machine whose .env says Africa/Cairo converts nothing.
 * A value that does not parse is passed through as it came (a screen must never break on one bad row).
 */
final class CairoTime
{
    public const ZONE = 'Africa/Cairo';

    public static function storageZone(): string
    {
        $zone = config('app.timezone');

        return is_string($zone) && $zone !== '' ? $zone : 'UTC';
    }

    /** A stored time on the Cairo wall clock; null stays null, an unreadable value comes back unchanged. */
    public static function show(DateTimeInterface|string|null $stored, string $format = 'Y-m-d H:i:s'): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }
        try {
            $t = $stored instanceof DateTimeInterface
                ? CarbonImmutable::instance($stored)
                : CarbonImmutable::parse($stored, self::storageZone());

            return $t->setTimezone(self::ZONE)->format($format);
        } catch (Throwable) {
            return is_string($stored) ? $stored : null;
        }
    }

    /** The first stored-clock second of a Cairo calendar day ('Y-m-d'), as 'Y-m-d H:i:s'; null when it is not a date. */
    public static function dayStart(?string $cairoDate): ?string
    {
        $day = self::day($cairoDate);

        return $day?->startOfDay()->setTimezone(self::storageZone())->format('Y-m-d H:i:s');
    }

    /** The last stored-clock second of a Cairo calendar day ('Y-m-d'), as 'Y-m-d H:i:s'; null when it is not a date. */
    public static function dayEnd(?string $cairoDate): ?string
    {
        $day = self::day($cairoDate);

        return $day?->endOfDay()->setTimezone(self::storageZone())->format('Y-m-d H:i:s');
    }

    /** A time the team typed in Cairo ('Y-m-d H:i', 'Y-m-d\TH:i', with or without seconds) on the stored clock. */
    public static function fromInput(?string $cairo): ?string
    {
        if ($cairo === null || trim($cairo) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse(trim($cairo), self::ZONE)->setTimezone(self::storageZone())->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /** A stored time for an <input type="datetime-local"> on the Cairo clock. */
    public static function toInput(DateTimeInterface|string|null $stored): ?string
    {
        return self::show($stored, 'Y-m-d\TH:i');
    }

    /** Today's date on the Cairo calendar. */
    public static function today(): string
    {
        return Carbon::now(self::ZONE)->toDateString();
    }

    private static function day(?string $cairoDate): ?CarbonImmutable
    {
        if ($cairoDate === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($cairoDate)) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', trim($cairoDate), self::ZONE) ?: null;
        } catch (Throwable) {
            return null;
        }
    }
}
