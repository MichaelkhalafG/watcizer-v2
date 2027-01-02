<?php

declare(strict_types=1);

namespace App\Domain\AdCatalog;

use App\Domain\Campaigns\CampaignPrices;
use App\Feeds\GoogleFeed;
use App\Feeds\MetaFeed;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * BUILDS THE TWO FILES AND KEEPS THEIR HISTORY (2 Jan 2027): the hourly runs, "Refresh the catalog now" and a campaign
 * that starts or ends all come through here. One build of a file at a time; a failed one leaves the last good file in
 * place and its error on the page.
 */
final class AdCatalogBuilder
{
    public const KEEP_DAYS = 30;

    /** A build takes seconds; one that holds this longer is dead. */
    private const LOCK_SECONDS = 600;

    public function __construct(private readonly MetaFeed $meta, private readonly GoogleFeed $google) {}

    /**
     * @param  'meta'|'google'  $feed
     * @param  'schedule'|'refresh'|'campaign'  $cause
     * @return array{products: int, bytes: int, changed: bool, ms: float, over_limit: list<array{id: int, field: string, length: int, limit: int}>, path: string, stock?: array{express: int, market: int, out: int}, no_mpn?: int}|null null = the same file is being built now
     */
    public function build(string $feed, string $code, string $cause, ?int $userId = null): ?array
    {
        $cfg = $feed === 'meta' ? MetaFeed::config($code) : GoogleFeed::config($code);
        if ($cfg === null) {
            throw new RuntimeException("No {$feed} feed is configured for storefront [{$code}].");
        }
        $lock = Cache::lock("ad-catalog:{$feed}:{$code}", self::LOCK_SECONDS);
        if (! $lock->get()) {
            return null;
        }
        $id = 0;
        try {
            $id = (int) DB::table('storefront_ad_catalog_builds')->insertGetId([
                'storefront_id' => $cfg['storefront_id'], 'feed' => $feed, 'cause' => $cause,
                'prices' => CampaignPrices::liveKey($cfg['storefront_id']), 'started_at' => now(), 'user_id' => $userId,
            ]);
            $r = $feed === 'meta' ? $this->meta->generate($code) : $this->google->generate($code);
            DB::table('storefront_ad_catalog_builds')->where('id', $id)->update([
                'finished_at' => now(), 'items' => $r['products'], 'bytes' => $r['bytes'], 'changed' => $r['changed'], 'warnings' => count($r['over_limit']),
            ]);
            DB::table('storefront_ad_catalog_builds')->where('started_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

            return $r;
        } catch (Throwable $e) {
            if ($id > 0) {
                DB::table('storefront_ad_catalog_builds')->where('id', $id)->update(['finished_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 500)]);
            }
            Log::channel('scheduled')->error("ad catalog: {$feed} {$code} failed, the last good file is kept: ".$e->getMessage());

            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Every minute (`feeds:due`): build what was asked for, and what a campaign's start or end made old.
     *
     * @return list<string> one line per build
     */
    public function due(): array
    {
        $out = [];
        $codes = array_values(array_unique([...MetaFeed::configured(), ...GoogleFeed::configured()]));
        foreach ($codes as $code) {
            $sf = Coerce::int(DB::table('storefronts')->where('code', $code)->value('id'));
            $row = DB::table('storefront_ad_catalog_settings')->where('storefront_id', $sf)->first(['rebuild_at', 'rebuild_by']);
            $asked = $row === null ? null : Row::nstr($row, 'rebuild_at');
            $feeds = array_values(array_filter(['meta', 'google'], fn (string $f): bool => in_array($code, $f === 'meta' ? MetaFeed::configured() : GoogleFeed::configured(), true)));
            $live = CampaignPrices::liveKey($sf);
            // against the LAST build, a failed one too: what failed is not tried every minute, the hourly run tries again
            $old = array_values(array_filter($feeds, function (string $feed) use ($sf, $live): bool {
                $last = DB::table('storefront_ad_catalog_builds')->where('storefront_id', $sf)->where('feed', $feed)->orderByDesc('id')->value('prices');

                return $last !== null && $last !== $live;
            }));
            if ($asked === null && $old === []) {
                continue;
            }
            // cleared before the build: a change made while it runs asks again
            DB::table('storefront_ad_catalog_settings')->where('storefront_id', $sf)->where('rebuild_at', $asked)->update(['rebuild_at' => null]);
            $busy = false;
            foreach ($asked !== null ? $feeds : $old as $feed) {
                try {
                    $r = $this->build($feed, $code, $asked !== null ? 'refresh' : 'campaign', $asked !== null && $row !== null ? Row::nint($row, 'rebuild_by') : null);
                    $busy = $busy || $r === null;
                    $out[] = $r === null ? "{$code} {$feed}: being built already" : "{$code} {$feed}: {$r['products']} products, ".($r['changed'] ? 'written' : 'unchanged');
                } catch (Throwable $e) {
                    $out[] = "{$code} {$feed}: FAILED, the last good file is kept: ".$e->getMessage();
                }
            }
            if ($busy && $asked !== null) {
                // the running build may have started before the change: once more in a minute
                DB::table('storefront_ad_catalog_settings')->where('storefront_id', $sf)->whereNull('rebuild_at')->update(['rebuild_at' => $asked]);
            }
        }

        return $out;
    }
}
