<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use App\Storefront\StorefrontUrls;
use App\Support\Coerce;
use Illuminate\Support\Facades\Cache;

/**
 * QUICK WINS (2026-12-04): the searches a shop is ALMOST on page one for. A query shown at positions 8 to 20 already
 * has Google's interest; a better title, a clearer first paragraph or one internal link to that page is the cheapest
 * traffic there is. The dashboard's home lists them per shop: query, page, impressions, clicks, position.
 *
 * The dashboard never calls Google: `seo:quick-wins` (daily) asks Search Console for the last 28 days it has, keeps the
 * list in the cache, and the page reads that copy. Not connected, or no answer: the copy is left as it is and the page
 * says which of the two it is. A cache flush empties the card until the next daily run.
 */
final class QuickWins
{
    /** Positions 8 to 20, both ends included: the bottom of page one and page two. */
    public const FROM_POSITION = 8.0;

    public const TO_POSITION = 20.0;

    /** Fewer impressions than this in the window is noise, not a win. */
    public const MIN_IMPRESSIONS = 10;

    public const ROWS = 20;

    public const DAYS = 28;

    /** Search Console's figures settle after about three days. */
    public const LAG_DAYS = 3;

    private static function key(int $storefrontId): string
    {
        return 'seo:quick-wins:'.$storefrontId;
    }

    /**
     * Ask Search Console and keep the list. Returns the number of rows kept, or null when there was no answer (not
     * connected, or a failure that SearchData logged): the copy the page reads is then left untouched.
     */
    public static function refresh(int $storefrontId): ?int
    {
        $to = now()->subDays(self::LAG_DAYS);
        $from = $to->copy()->subDays(self::DAYS - 1);
        $rows = SearchData::gscQueries(StorefrontUrls::frontend($storefrontId), $from->format('Y-m-d'), $to->format('Y-m-d'));
        if ($rows === null) {
            return null;
        }
        $picked = self::pick($rows);
        Cache::forever(self::key($storefrontId), [
            'at' => now()->toIso8601String(),
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'rows' => $picked,
        ]);

        return count($picked);
    }

    /**
     * The kept list, as the page shows it. Null when no run has answered yet.
     *
     * @return array{at: string, from: string, to: string, rows: list<array{query: string, page: string, clicks: int, impressions: int, position: float}>}|null
     */
    public static function read(int $storefrontId): ?array
    {
        $kept = Cache::get(self::key($storefrontId));
        if (! is_array($kept)) {
            return null;
        }
        $rows = [];
        foreach (Coerce::arr($kept['rows'] ?? []) as $row) {
            $r = Coerce::arr($row);
            $rows[] = [
                'query' => Coerce::str($r['query'] ?? ''),
                'page' => Coerce::str($r['page'] ?? ''),
                'clicks' => Coerce::int($r['clicks'] ?? 0),
                'impressions' => Coerce::int($r['impressions'] ?? 0),
                'position' => Coerce::float($r['position'] ?? 0),
            ];
        }

        return ['at' => Coerce::str($kept['at'] ?? ''), 'from' => Coerce::str($kept['from'] ?? ''), 'to' => Coerce::str($kept['to'] ?? ''), 'rows' => $rows];
    }

    /**
     * The rows worth showing: position 8 to 20, enough impressions, the most seen first.
     *
     * @param  list<array{query: string, page: string, clicks: int, impressions: int, position: float}>  $rows
     * @return list<array{query: string, page: string, clicks: int, impressions: int, position: float}>
     */
    public static function pick(array $rows): array
    {
        $kept = array_values(array_filter($rows, fn (array $r): bool => $r['query'] !== '' && $r['page'] !== ''
            && $r['position'] >= self::FROM_POSITION && $r['position'] <= self::TO_POSITION
            && $r['impressions'] >= self::MIN_IMPRESSIONS));
        // the most seen first; on a tie the one nearer to page one, then the query, so the order never flickers
        usort($kept, fn (array $a, array $b): int => [$b['impressions'], $a['position'], $a['query'], $a['page']] <=> [$a['impressions'], $b['position'], $b['query'], $b['page']]);

        return array_slice($kept, 0, self::ROWS);
    }
}
