<?php

namespace App\Console\Commands;

use App\Compat\CatalogWarmer;
use App\Domain\Catalog\SearchExposure;
use App\Domain\Content\DataBlocks;
use App\Storefront\CategoryTree;
use App\Storefront\StorefrontCache;
use Illuminate\Console\Command;

/**
 * Rebuild each active storefront's listing index and catalogue now (see CatalogWarmer). Runs every
 * 5 minutes from routes/console.php, inside the TTL, so a shopper never pays the rebuild.
 *
 *   php artisan catalog:warm                  # every active storefront
 *   php artisan catalog:warm --storefront=1   # just one
 */
final class CatalogWarmCommand extends Command
{
    protected $signature = 'catalog:warm {--storefront=* : only these storefront ids}';

    protected $description = "Rebuild the storefronts' listing index, category tree and (when cold) sitemaps before a shopper or crawler has to";

    /**
     * What this command may use at least, in MB (2026-12-04). Measured on a copy of production's data: 65 MB on a
     * normal run, 135 MB on a run that has to build Brand Fashion's sitemap (after a flush, a deploy or its expiry).
     * PHP's own default is 128M: there the cold run died in the sitemap stage, nothing was cached, and EVERY later run
     * was the cold one again - half a minute of the heaviest work every five minutes, and slow answers around it.
     */
    public const MEMORY_FLOOR_MB = 512;

    public function handle(CatalogWarmer $warmer): int
    {
        self::atLeastMemory(self::MEMORY_FLOOR_MB);
        $only = array_values(array_map('intval', array_filter((array) $this->option('storefront'), 'is_numeric')));
        // What search engines and AI are shown of each product (2026-11-14, SearchExposure): every save keeps it, and
        // this catches what no save touched (a bulk price change). Only changed rows are written; a change flushes the
        // shops' caches so the pages, the listings and the sitemaps below read it.
        $exposure = app(SearchExposure::class)->refreshAll();
        $this->line(sprintf('search exposure: %d changed (%d hidden, %d restricted)', $exposure['changed'], $exposure['hidden'], $exposure['restricted']));
        if ($exposure['changed'] > 0) {
            foreach ($warmer->activeStorefronts() as $sf) {
                app(StorefrontCache::class)->flush($sf);
            }
        }

        $ids = $only !== [] ? array_values(array_intersect($warmer->activeStorefronts(), $only)) : $warmer->activeStorefronts();
        foreach ($ids === [] ? [] : $warmer->warm($ids) as $id => $ms) {
            $this->line(sprintf('storefront %d: listing index rebuilt in %d ms', $id, (int) round($ms)));
        }
        // The category tree of EVERY active storefront, every run (2026-11-12 incident: only storefront 1's listing
        // was warmed, the tree expired hourly and its cold build stampeded). Every 5 minutes against a 1-hour TTL:
        // a shopper never meets an expired tree.
        foreach ($warmer->treeStorefronts($only) as $id) {
            $t = microtime(true);
            $tree = CategoryTree::warm($id);
            $this->line($tree === null
                ? sprintf('storefront %d: category tree — a request is building it now (left to it)', $id)
                : sprintf('storefront %d: category tree rebuilt in %d ms (%d nodes)', $id, (int) round((microtime(true) - $t) * 1000), count((array) ($tree['nodes'] ?? []))));
        }
        // Each active shop's sitemaps, where they are not cached (2026-11-14): built here, not in Google's request.
        foreach ($warmer->warmSitemaps($only) as $id => $locales) {
            $this->line(sprintf('storefront %d: sitemaps ready (%s)', $id, implode(', ', array_map(fn (string $l, int $ms): string => "{$l} {$ms} ms", array_keys($locales), $locales))));
        }
        // The live data blocks of each shop's newest articles, where they are not cached (SEO Phase 3, 2026-11-14).
        foreach ($warmer->treeStorefronts($only) as $id) {
            $built = app(DataBlocks::class)->warmNewest($id);
            if ($built > 0) {
                $this->line(sprintf('storefront %d: data blocks of %d article(s) resolved', $id, $built));
            }
        }
        // Peak memory of the run — so the cron's warm can be watched against PHP's memory_limit (L8).
        $this->line(sprintf('peak memory: %.1f MB', memory_get_peak_usage() / 1048576));

        return self::SUCCESS;
    }

    /** Raise PHP's memory_limit to at least this many MB for this run. Never lowers it; no limit (-1) stays no limit. */
    public static function atLeastMemory(int $mb): void
    {
        $raise = self::raisedLimit((string) ini_get('memory_limit'), $mb);
        if ($raise !== null) {
            ini_set('memory_limit', $raise);
        }
    }

    /** The value to set for a limit that is under $mb MB ("128M", "1G", bytes), or null when it is enough or there is none. */
    public static function raisedLimit(string $now, int $mb): ?string
    {
        $now = trim($now);
        if ($now === '' || $now === '-1') {
            return null;
        }
        $bytes = (int) $now * match (strtolower(substr($now, -1))) {
            'g' => 1073741824,
            'm' => 1048576,
            'k' => 1024,
            default => 1,
        };

        return $bytes < $mb * 1048576 ? $mb.'M' : null;
    }
}
