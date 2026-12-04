<?php

namespace App\Storefront;

use App\Domain\Campaigns\CampaignPrices;
use App\Domain\Modes\Modes;
use App\Domain\Seasons\Seasons;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Application cache with per-storefront version keys (CLEAN_CORE_STUDY §5.2 / §5.2.1).
 *
 * Every key embeds `v{n}` read from `sf:{id}:version`; flush() is one increment, so all
 * listing/tree/meta/sitemap keys of a storefront go stale at once on the file store, which
 * has no tags. Product DTOs are forgotten individually. The INVALIDATION_MAP below is the
 * contract "no cache key may be written without a listed event that forgets it": the unit
 * test tests/Unit/CacheInvalidationMapTest.php scans every remember() call in app/ against it.
 */
final class StorefrontCache
{
    /**
     * what => the domain events (dashboard writes, wave 4) that flush it.
     *
     * @var array<string, list<string>>
     */
    public const INVALIDATION_MAP = [
        'meta' => ['CategoryTreeChanged', 'LookupChanged', 'BannerChanged', 'StorefrontSettingsChanged', 'PlacementChanged', 'StorefrontProductChanged'],
        'tree' => ['CategoryTreeChanged', 'PlacementChanged', 'StorefrontProductChanged', 'ProductUpdated'],
        'lookups' => ['LookupChanged', 'CategoryTreeChanged'],
        'count' => ['PlacementChanged', 'StorefrontProductChanged', 'ProductUpdated', 'StockChanged'],
        // 2026-10-17: the per-result facet counts and price bounds of a listing (ProductListing::facets), cached under the
        // same filter hash as `count` — so they are forgotten by exactly the events that forget the count.
        'facets' => ['PlacementChanged', 'StorefrontProductChanged', 'ProductUpdated', 'StockChanged', 'LookupChanged'],
        // 2026-10-17: the v2 home (StorefrontHome): rails with v2 cards, deals, category entries, the banner — the
        // events of a listing index plus the banner's; the rails screen flushes the storefront on every write.
        'home' => ['PlacementChanged', 'StorefrontProductChanged', 'ProductUpdated', 'StockChanged', 'LookupChanged', 'CategoryTreeChanged', 'BannerChanged'],
        'product' => ['ProductUpdated', 'StockChanged', 'StorefrontProductChanged'],
        // 2026-10-30 (M1y): a brand or category page's own text, both languages (ProductListing::context). Written only by
        // the dashboard's Page texts screen and seo:seed-texts, and both flush the storefront after the write.
        'page_text' => ['PageTextChanged'],
        // 2026-11-14 (SEO Phase 2): the landing pages a storefront has — brand × gender / family with 6+ LIVE indexable
        // products, and whether each one's copy passed the quality gate (App\Domain\Seo\LandingPages); warmed by catalog:warm.
        'landing_pages' => ['ProductUpdated', 'StorefrontProductChanged', 'PlacementChanged', 'LookupChanged', 'PageTextChanged'],
        // 2026-11-14 (SEO Phase 3): an article's live data blocks resolved (App\Domain\Content\DataBlocks) — cards, LIVE
        // counts, price ranges; guarded, warmed by catalog:warm for the newest articles.
        'blog_blocks' => ['ProductUpdated', 'StockChanged', 'StorefrontProductChanged', 'PlacementChanged', 'LookupChanged', 'BlogChanged'],
        // 2026-11-05 (Part 4): the mega menu (StorefrontMenu) — per top-level category its sub-categories with a picture,
        // its most-stocked brands and one featured product; the same for each gender. Everything a listing index is
        // staled by, plus the tree's own events.
        'menu' => ['PlacementChanged', 'StorefrontProductChanged', 'ProductUpdated', 'StockChanged', 'LookupChanged', 'CategoryTreeChanged'],
        // 2026-11-05 (Part 2): a live campaign's cards and its ledger sums (StorefrontCampaigns), 60 seconds. WHICH
        // campaign is live is never cached. The campaigns page flushes the storefront on every write; a sale or a
        // restock reaches the bar within the TTL (2026-11-10: the bar counts from the last restock).
        'campaign' => ['CampaignChanged', 'PlacementChanged', 'StorefrontProductChanged', 'ProductUpdated', 'StockChanged'],
        'sitemap' => ['StorefrontProductChanged', 'CategoryTreeChanged', 'PlacementChanged', 'ProductUpdated'],
        'compat_names' => ['LookupChanged', 'CategoryTreeChanged'],
        'compat_meta' => ['CategoryTreeChanged', 'LookupChanged', 'BannerChanged', 'PlacementChanged', 'StorefrontProductChanged'],
        // `compat_all_product` and `compat_all_product_image` were RETIRED by L8 (2026-10-06): nothing
        // builds or caches the whole catalogue any more (the index and nav are built leanly, a listing
        // page reads its per-product `compat_card` entries), so they are gone from this map — which
        // makes the whole-catalogue cache structurally unwritable (key() refuses an unlisted family).
        // One product's card row + gallery (2026-09-28): a listing page reads 24 of these instead of
        // the whole catalogue. The events that stale a product's card.
        'compat_card' => ['ProductUpdated', 'StockChanged', 'StorefrontProductChanged', 'PlacementChanged', 'LookupChanged'],
        // The header menu's facts (C-1 stage 2), built leanly from the catalogue since L8: the same events.
        'compat_nav' => ['ProductUpdated', 'StockChanged', 'StorefrontProductChanged', 'PlacementChanged', 'LookupChanged'],
        // The listing index (C-1 stage 3), built leanly since L8, plus the brand names in compat_meta.
        'compat_listing' => ['ProductUpdated', 'StockChanged', 'StorefrontProductChanged', 'PlacementChanged', 'LookupChanged'],
        // 2026-11-14 (SEO Phase 1): a shop's sitemap per language (CompatLocaleSitemap), guarded and warmed by catalog:warm.
        // Products, slugs, placements, facet names and articles. A `compat_` family, so a campaign starting does not
        // re-key it (a sitemap carries no price).
        'compat_locale_sitemap' => ['ProductUpdated', 'StorefrontProductChanged', 'PlacementChanged', 'LookupChanged', 'CategoryTreeChanged', 'BlogChanged'],
    ];

    /**
     * Storefronts flushed during this request / command — warmed once it has answered
     * (`catalog:warm`'s after-write half, wired in AppServiceProvider).
     *
     * @var array<int, true>
     */
    private static array $flushed = [];

    /**
     * The storefronts flushed since the last call, and forget them.
     *
     * @return list<int>
     */
    public static function takeFlushed(): array
    {
        $ids = array_keys(self::$flushed);
        self::$flushed = [];

        return $ids;
    }

    public function version(int $storefrontId): int
    {
        $v = Cache::get($this->versionKey($storefrontId));

        return is_int($v) ? $v : 1;
    }

    /**
     * THE SHOPS' PAGE CACHE STAMP (2026-11-28, Michael's M3). Each storefront app holds its anonymous catalogue pages for
     * at most five minutes (its cache-handler.js) and asks this every few seconds: a different answer drops every page
     * it holds. It changes whenever anything a page shows can have changed - a flush (every dashboard write, an order,
     * a stock change), a product forgotten on its own (forgetProduct / forgetCard, which bump the edits counter), and a
     * priced campaign starting or ending (the live key). Three cache reads; never a query.
     *
     * THE SEASON (2026-11-29): the season that is on for the shop now (Seasons::active) is part of it, so a season's
     * own start or end drops the shops' pages at that second with no write by anybody. One more cache read (the chosen
     * row is held for ever; a query only the first time after a save). With no season on, the stamp is the one it
     * always was, character for character.
     */
    public function stamp(int $storefrontId): string
    {
        $edits = Cache::get(self::editsKeyFor($storefrontId));
        $season = Seasons::active($storefrontId);

        return substr(hash('sha256', $this->version($storefrontId).'|'.(is_int($edits) ? $edits : 0).'|'.CampaignPrices::liveKey($storefrontId)
            .($season === Seasons::NONE ? '' : '|season:'.$season)
            // EMERGENCY MODE (2026-12-04): the pages name the payment methods (the footer's badges), so the shops drop
            // them when it is switched on and again when it is switched off. With it off the stamp is what it was.
            .(Modes::on(Modes::EMERGENCY) ? '|emergency' : '')), 0, 20);
    }

    /** The counter forgetProduct() and forgetCard() bump (part of stamp()); kept forever, like the version. */
    public static function editsKeyFor(int $storefrontId): string
    {
        return "sf:{$storefrontId}:edits";
    }

    private function bumpEdits(int $storefrontId): void
    {
        $key = self::editsKeyFor($storefrontId);
        if (! Cache::has($key)) {
            Cache::forever($key, 0);
        }
        Cache::increment($key);
    }

    /** Bump the storefront version: every versioned key goes stale at once. */
    public function flush(int $storefrontId): int
    {
        $key = $this->versionKey($storefrontId);
        if (! Cache::has($key)) {
            Cache::forever($key, 1);
        }
        $v = Cache::increment($key);
        self::$flushed[$storefrontId] = true;

        return is_int($v) ? $v : $this->version($storefrontId);
    }

    /**
     * Forget one product's DTO on one storefront (ProductUpdated / StockChanged) — under EVERY campaign state the cached
     * windows can produce, not only the live one (2026-11-10): the page is held for an hour, so a copy held just before
     * a priced campaign started would otherwise come back at its end with the product as it was before the edit.
     */
    public function forgetProduct(int $storefrontId, int $productId): void
    {
        $this->key($storefrontId, 'product'); // refuses a family that is not in INVALIDATION_MAP
        $v = $this->version($storefrontId);
        foreach (CampaignPrices::liveKeys($storefrontId) as $live) {
            Cache::forget($this->compose($storefrontId, 'product', (string) $productId, $v, $live));
        }
        $this->bumpEdits($storefrontId);
    }

    /**
     * Forget one product's storefront CARD (the compat_card entry CompatListing::cards() reads — the
     * product page's row, with its rating average). A new rating needs only this and forgetProduct
     * (2026-09-30, K6): the listings' averages may lag until the next catalog:warm (5 min) or the
     * cache TTL (compat.ttl.all_product, 10 min), which nobody notices in a grid.
     */
    public function forgetCard(int $storefrontId, int $productId): void
    {
        Cache::forget($this->key($storefrontId, 'compat_card', config()->string('compat.pinned_locale').':'.$productId));
        $this->bumpEdits($storefrontId);
    }

    /**
     * The key `ResolveStorefront` caches the raw storefront ROW under.
     *
     * Declared here rather than inline in the middleware so the writer and the reader cannot drift:
     * before this existed the middleware was the only place that knew the shape, and the dashboard's
     * update path did not forget it because there was nothing to call (C-BUG-1).
     */
    public static function resolvedKey(string $code): string
    {
        return "sf:code:{$code}";
    }

    /** The key StorefrontHost caches the active shops' `[id => domain]` map under. */
    public const HOSTS_KEY = 'sf:hosts';

    /**
     * Everything that goes stale when a storefront's own settings change (C-BUG-1, 2026-09-17).
     *
     * ── Why two different invalidations, not one ────────────────────────────────────────────
     *
     * They cache different things and neither covers the other:
     *
     *  1. **The resolved ROW** (`sf:code:{code}`) is what `ResolveStorefront` reads on EVERY
     *     storefront request to decide the name, currency, locales and — the one that matters —
     *     whether the shop is active at all. It is a plain 10-minute `Cache::put`, with no version
     *     in its key, so bumping the version below does nothing to it. Measured before this fix:
     *     deactivating a storefront left it serving customers for up to ten more minutes.
     *
     *  2. **The versioned payloads** (`meta`, `tree`, `lookups`, …) embed `v{n}`. `meta` carries the
     *     shop's name, currency and locales, so a rename that only forgot the row above would still
     *     serve the old name from `meta` until its own TTL expired.
     *
     * `INVALIDATION_MAP` has listed `StorefrontSettingsChanged` against `meta` since it was written.
     * The contract was right; nothing fired it. This method is the firing.
     */
    public function forgetStorefront(int $storefrontId, string $code): int
    {
        Cache::forget(self::resolvedKey($code));
        // The host → storefront map (StorefrontHost) holds every active shop's domain: a domain or
        // is_active change must reach the host binding as fast as it reaches the row above.
        Cache::forget(self::HOSTS_KEY);
        Cache::forget(StorefrontUrls::CACHE_KEY);

        return $this->flush($storefrontId);
    }

    public function key(int $storefrontId, string $what, string $suffix = ''): string
    {
        if (! array_key_exists($what, self::INVALIDATION_MAP)) {
            throw new \InvalidArgumentException("Cache key family [$what] is not in StorefrontCache::INVALIDATION_MAP.");
        }
        $v = $this->version($storefrontId);
        // CAMPAIGN PRICES (2026-11-10): the name of the live priced campaigns is part of every storefront key, so every
        // cached card, product page, home and listing is a different entry the second a priced campaign starts or ends
        // (no cron, no query: CampaignPrices' cached windows). The compat families build their keys in keysFor() and are
        // not read by either shop; they keep their keys.
        $live = str_starts_with($what, 'compat') ? '' : CampaignPrices::liveKey($storefrontId);

        return $this->compose($storefrontId, $what, $suffix, $v, $live);
    }

    /** The one place a storefront key is spelled. */
    private function compose(int $storefrontId, string $what, string $suffix, int $version, string $live): string
    {
        return "sf:{$storefrontId}:{$what}".($suffix !== '' ? ":{$suffix}" : '').":v{$version}".($live !== '' ? ":{$live}" : '');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public function remember(int $storefrontId, string $what, string $suffix, int $ttl, Closure $build): mixed
    {
        /** @var T */
        return Cache::remember($this->key($storefrontId, $what, $suffix), $ttl, $build);
    }

    /** How long a guarded entry's LAST GOOD value is kept (the copy served while one request rebuilds). */
    public const LAST_GOOD_TTL = 86400;

    /** How long one build may hold the build lock before another request may take it over. */
    public const BUILD_LOCK_SECONDS = 120;

    /**
     * remember(), guarded against a STAMPEDE (2026-11-12 production incident: the tree's cache went empty after the
     * import and the switch flushed it, every request that missed it started its own 150-second build, and 93 copies
     * stopped both storefront APIs).
     *
     * - A hit is returned as before.
     * - On a miss, ONE request per storefront and entry takes the build lock and builds. It stores the value under the
     *   versioned key AND as the entry's LAST GOOD value: a key without the version, so a flush does not lose it.
     * - Every other request meanwhile gets that last good value at once. Only when there has never been one does it
     *   wait for the builder (at most BUILD_LOCK_SECONDS), and then it reads the builder's result.
     * - A store without locks keeps the old behaviour.
     *
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public function rememberGuarded(int $storefrontId, string $what, string $suffix, int $ttl, Closure $build): mixed
    {
        $key = $this->key($storefrontId, $what, $suffix);
        $hit = Cache::get($key);
        if ($hit !== null) {
            /** @var T */
            return $hit;
        }
        $lastKey = self::lastGoodKey($storefrontId, $what, $suffix);
        if (! Cache::getStore() instanceof LockProvider) {
            $value = $build();
            Cache::put($key, $value, $ttl);
            Cache::put($lastKey, $value, self::LAST_GOOD_TTL);

            return $value;
        }

        $lock = Cache::lock(self::buildLockKey($storefrontId, $what, $suffix), self::BUILD_LOCK_SECONDS);
        if (! $lock->get()) {
            $last = Cache::get($lastKey);
            if ($last !== null) {
                /** @var T */
                return $last;                                   // another request is building: the last good value now
            }
            try {
                $lock->block(self::BUILD_LOCK_SECONDS);         // never built before: wait for the one builder…
            } catch (LockTimeoutException $e) {
                throw new \RuntimeException("The [{$what}] of storefront {$storefrontId} is still being built — try again shortly.", 0, $e);
            }
        }
        try {
            $hit = Cache::get($key);                            // …whose result is usually there by now
            if ($hit !== null) {
                /** @var T */
                return $hit;
            }
            $value = $build();
            Cache::put($key, $value, $ttl);
            Cache::put($lastKey, $value, self::LAST_GOOD_TTL);

            return $value;
        } finally {
            $lock->release();
        }
    }

    /**
     * Build a guarded entry NOW under its build lock (the warm-up): the versioned value and the last good one. If
     * another process holds the lock (a request building it), this one leaves it to that process and returns null.
     *
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T|null
     */
    public function refreshGuarded(int $storefrontId, string $what, string $suffix, int $ttl, Closure $build): mixed
    {
        $key = $this->key($storefrontId, $what, $suffix);
        $lastKey = self::lastGoodKey($storefrontId, $what, $suffix);
        if (! Cache::getStore() instanceof LockProvider) {
            $value = $build();
            Cache::put($key, $value, $ttl);
            Cache::put($lastKey, $value, self::LAST_GOOD_TTL);

            return $value;
        }
        $lock = Cache::lock(self::buildLockKey($storefrontId, $what, $suffix), self::BUILD_LOCK_SECONDS);
        if (! $lock->get()) {
            return null;
        }
        try {
            $value = $build();
            Cache::put($key, $value, $ttl);
            Cache::put($lastKey, $value, self::LAST_GOOD_TTL);

            return $value;
        } finally {
            $lock->release();
        }
    }

    public static function lastGoodKey(int $storefrontId, string $what, string $suffix = ''): string
    {
        return "sf:{$storefrontId}:{$what}".($suffix !== '' ? ":{$suffix}" : '').':last-good';
    }

    public static function buildLockKey(int $storefrontId, string $what, string $suffix = ''): string
    {
        return "sf:{$storefrontId}:{$what}".($suffix !== '' ? ":{$suffix}" : '').':build';
    }

    /**
     * Build one entry NOW and store it, whether or not it is cached (the warm-up).
     *
     * The key is taken BEFORE the build: a write that bumps the version while this runs leaves the
     * result under the old key, which nothing reads, instead of passing it off as current.
     *
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public function refresh(int $storefrontId, string $what, string $suffix, int $ttl, Closure $build): mixed
    {
        $key = $this->key($storefrontId, $what, $suffix);
        $value = $build();
        Cache::put($key, $value, $ttl);

        return $value;
    }

    /**
     * Several entries of one family at once — the version is read ONCE, not per key.
     *
     * @param  list<string>  $suffixes
     * @return array<string, mixed> suffix => value, for the entries that are cached
     */
    public function many(int $storefrontId, string $what, array $suffixes): array
    {
        if ($suffixes === []) {
            return [];
        }
        $keys = $this->keysFor($storefrontId, $what, $suffixes);
        $found = Cache::many(array_values($keys));
        $out = [];
        foreach ($keys as $suffix => $key) {
            if (($found[$key] ?? null) !== null) {
                $out[$suffix] = $found[$key];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $values  suffix => value
     * @param  int|null  $version  store under this version — the one read BEFORE the values were
     *                             built, so a write that bumped it meanwhile leaves them unread
     *                             (as `refresh`); null = the current version
     */
    public function putMany(int $storefrontId, string $what, array $values, int $ttl, ?int $version = null): void
    {
        if ($values === []) {
            return;
        }
        $keys = $this->keysFor($storefrontId, $what, array_map('strval', array_keys($values)), $version);
        $byKey = [];
        foreach ($values as $suffix => $value) {
            $byKey[$keys[(string) $suffix]] = $value;
        }
        Cache::putMany($byKey, $ttl);
    }

    /**
     * The keys of several entries of one family under one version (read once) — public for the
     * expired-file prune, which must name the live generation exactly as the writers do.
     *
     * @param  list<string>  $suffixes
     * @return array<string, string> suffix => key
     */
    public function keysFor(int $storefrontId, string $what, array $suffixes, ?int $version = null): array
    {
        $this->key($storefrontId, $what); // refuses a family that is not in INVALIDATION_MAP
        $v = $version ?? $this->version($storefrontId);
        $keys = [];
        foreach ($suffixes as $suffix) {
            $keys[$suffix] = "sf:{$storefrontId}:{$what}:{$suffix}:v{$v}";
        }

        return $keys;
    }

    private function versionKey(int $storefrontId): string
    {
        return self::versionKeyFor($storefrontId);
    }

    /** The version counter's key — public so the expired-file prune names it from here, not a copy. */
    public static function versionKeyFor(int $storefrontId): string
    {
        return "sf:{$storefrontId}:version";
    }
}
