<?php

declare(strict_types=1);

namespace App\Domain\Seasons;

use App\Domain\Activity\ActivityLog;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use App\Transform\Row;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE SEASON OF A SHOP (the Christmas release, 2026-11-29; Michael).
 *
 * Each shop has ONE chosen season - `none`, or one of {@see self::SEASONS} - and an optional window that switches it on
 * and off by itself. The shops read the season that is ACTIVE NOW from core (the cache-stamp answer) and put it on
 * `<html data-season>`; with `none` they render exactly as they always did.
 *
 *     active  =  chosen season, unless a start is set and has not come, or an end is set and has passed
 *
 * ── Adding a season ────────────────────────────────────────────────────────────────────────────
 * One entry in {@see self::SEASONS} (its code and its two names) is all core needs: the Seasons page offers it, the
 * save accepts it and the shops are told it. What it LOOKS like is the shops' work (their season layer).
 *
 * ── The dates ──────────────────────────────────────────────────────────────────────────────────
 * Typed and shown in Africa/Cairo (the shops' time), stored in UTC. The start is inclusive and the end exclusive: a
 * season from 1 December 00:00 to 8 January 00:00 is on for the whole of 7 January and off at midnight.
 *
 * ── How a change reaches the shops ──────────────────────────────────────────────────────────────
 * The active season is part of {@see StorefrontCache::stamp()}. A save flushes the storefront (like every dashboard
 * edit); a window's start or end changes the stamp at that second with nobody doing anything. Either way each shop
 * drops its cached pages at its next stamp check (at most ten seconds) and renders them with the new season.
 *
 * The chosen row is held in the cache for ever under a key with no version in it and forgotten by save(): the stamp is
 * asked every few seconds by every shop process, so it must not cost a query.
 */
final class Seasons
{
    public const NONE = 'none';

    public const TIMEZONE = 'Africa/Cairo';

    /**
     * Every season a shop can be put in, with the name the dashboard shows. `none` is not listed: it is the absence.
     *
     * @var array<string, array{en: string, ar: string}>
     */
    public const SEASONS = [
        'xmas' => ['en' => 'Christmas', 'ar' => 'الكريسماس'],   // i18n-exempt: a season's own name in each language, shown as data
    ];

    /** @return list<string> every value the season column may hold */
    public static function codes(): array
    {
        return [self::NONE, ...array_keys(self::SEASONS)];
    }

    /** The season that is on for this shop at `$now` (default: this second): a code of SEASONS, or `none`. */
    public static function active(int $storefrontId, ?CarbonInterface $now = null): string
    {
        $row = self::chosen($storefrontId);
        if ($row['season'] === self::NONE || ! isset(self::SEASONS[$row['season']])) {
            return self::NONE;
        }
        $ts = ($now ?? now())->getTimestamp();
        if ($row['starts_at'] !== null && $ts < $row['starts_at']) {
            return self::NONE;
        }
        if ($row['ends_at'] !== null && $ts >= $row['ends_at']) {
            return self::NONE;
        }

        return $row['season'];
    }

    /**
     * What the developer chose for this shop: the season and its window as UTC timestamps (null = open). No row: none.
     *
     * @return array{season: string, starts_at: int|null, ends_at: int|null}
     */
    public static function chosen(int $storefrontId): array
    {
        $held = Cache::get(self::cacheKey($storefrontId));
        if (is_array($held) && is_string($held['season'] ?? null)) {
            return ['season' => $held['season'], 'starts_at' => Coerce::nint($held['starts_at'] ?? null), 'ends_at' => Coerce::nint($held['ends_at'] ?? null)];
        }
        $raw = DB::table('storefront_seasons')->where('storefront_id', $storefrontId)->first(['season', 'starts_at', 'ends_at']);
        $out = ['season' => self::NONE, 'starts_at' => null, 'ends_at' => null];
        if ($raw !== null) {
            $row = Row::cast($raw);
            $out = [
                'season' => Row::str($row, 'season'),
                'starts_at' => self::utcTimestamp(Row::nstr($row, 'starts_at')),
                'ends_at' => self::utcTimestamp(Row::nstr($row, 'ends_at')),
            ];
        }
        Cache::forever(self::cacheKey($storefrontId), $out);

        return $out;
    }

    /**
     * Save a shop's season. `$startsAt` / `$endsAt` are Cairo wall-clock times as the form sends them
     * (`2026-12-01T00:00`), or null. Refuses an unknown season and an end that is not after its start. The shop's
     * caches are flushed, so its pages follow at the next stamp check.
     *
     * @return array{season: string, starts_at: int|null, ends_at: int|null}
     */
    public static function save(int $storefrontId, string $season, ?string $startsAt, ?string $endsAt, ?int $userId = null): array
    {
        if (! in_array($season, self::codes(), true)) {
            throw new InvalidArgumentException("[{$season}] is not a season.");
        }
        $start = self::fromCairo($startsAt);
        $end = self::fromCairo($endsAt);
        if ($start !== null && $end !== null && $end->lessThanOrEqualTo($start)) {
            throw new InvalidArgumentException('The season must end after it starts.');
        }
        $before = self::chosen($storefrontId);

        $values = [
            'season' => $season,
            'starts_at' => $start?->format('Y-m-d H:i:s'),
            'ends_at' => $end?->format('Y-m-d H:i:s'),
            'updated_by' => $userId,
            'updated_at' => now(),
        ];
        if (DB::table('storefront_seasons')->where('storefront_id', $storefrontId)->exists()) {
            DB::table('storefront_seasons')->where('storefront_id', $storefrontId)->update($values);
        } else {
            DB::table('storefront_seasons')->insert(['storefront_id' => $storefrontId, 'created_at' => now()] + $values);
        }
        Cache::forget(self::cacheKey($storefrontId));
        app(StorefrontCache::class)->flush($storefrontId);

        $after = self::chosen($storefrontId);
        ActivityLog::record('storefront_seasons', $storefrontId, ActivityLog::UPDATED, self::logFields($before), self::logFields($after),
            label: $season, storefrontId: $storefrontId);

        return $after;
    }

    /** A UTC timestamp as the Cairo wall-clock value an `<input type="datetime-local">` holds, or null. */
    public static function toCairo(?int $timestamp): ?string
    {
        return $timestamp === null ? null : CarbonImmutable::createFromTimestampUTC($timestamp)->setTimezone(self::TIMEZONE)->format('Y-m-d\TH:i');
    }

    /** The key the chosen row is held under (no version in it: only save() forgets it). */
    public static function cacheKey(int $storefrontId): string
    {
        return "sf:{$storefrontId}:season";
    }

    private static function fromCairo(?string $value): ?CarbonImmutable
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $at = CarbonImmutable::createFromFormat($format, $value, self::TIMEZONE);
            if ($at instanceof CarbonImmutable && $at->format($format) === $value) {
                return $at->setTimezone('UTC');
            }
        }
        throw new InvalidArgumentException("[{$value}] is not a date and time.");
    }

    private static function utcTimestamp(?string $stored): ?int
    {
        if ($stored === null || $stored === '') {
            return null;
        }
        $at = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $stored, 'UTC');

        return $at instanceof CarbonImmutable ? $at->getTimestamp() : null;
    }

    /**
     * @param  array{season: string, starts_at: int|null, ends_at: int|null}  $row
     * @return array<string, string>
     */
    private static function logFields(array $row): array
    {
        return [
            'season' => $row['season'],
            'starts_at' => self::toCairo($row['starts_at']) ?? '-',
            'ends_at' => self::toCairo($row['ends_at']) ?? '-',
        ];
    }
}
