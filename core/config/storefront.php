<?php

/*
|--------------------------------------------------------------------------
| v2 read API (CLEAN_CORE_STUDY §3.5 native shapes, §5 performance, §6.4 sitemaps)
|--------------------------------------------------------------------------
*/

return [
    // Base of the media URLs. Uploads_Images is served by the API host since storefront Phase 2
    // (2026-09-22); the legacy host answers 410, so it is never the default (AssetHostDefaultsTest).
    'asset_base' => (string) env('STOREFRONT_ASSET_BASE', 'https://api.watchizereg.com'),

    'listing' => [
        'per_page' => 24,
        'max_per_page' => 96,
        'count_cap' => 10001,      // COUNT(*) is bounded (§5.1): the header never counts a 20k category
        'indexed_subtree' => 500,  // subtrees larger than this page through an index-ordered scan (ProductListing::PLANS)
        'related' => 8,
    ],

    'sitemap' => [
        'chunk' => 5000,
    ],

    // Application-cache TTLs in seconds (§5.2 table).
    'ttl' => [
        'storefront' => 600,
        'meta' => 3600,
        'tree' => 3600,
        'lookups' => 3600,
        'count' => 600,
        'product' => 3600,
        'sitemap' => 21600,
    ],

    /*
    | The limits of a shop's public reads (W2, 29 Dec 2026; App\Support\Database\ShopReads and ConnectSlots). The host
    | allows 20 new connections a second for the whole account: shop reads take at most 10, and 5 of them at once.
    | slots_per_second = 0 switches the ceiling off.
    */
    'reads' => [
        'connect_seconds' => 3,
        'read_seconds' => 6,              // a little over statement_seconds: only a server that stopped answering gets here
        'pause_seconds' => 3,             // after a connect that was never answered, no new one for this long
        'statement_seconds' => 5,
        'request_seconds' => 12,
        'build_wait_seconds' => 8,        // how long a request without a copy waits for the one that builds it
        'slots_per_second' => (int) env('SHOP_READ_CONNECTIONS_PER_SECOND', 10),
        'slots_burst' => 5,
        'slot_wait_ms' => 4000,
        'slot_wait_covered_ms' => 300,    // when a copy can be served instead
        'one_connection' => true,
    ],

    // How many "is this order paid yet?" questions a second reach the database, from all waiting pages together (2 Jan 2027).
    'payment_checks_per_second' => 3,

    'http_cache' => [
        // PRIVATE since 2026-10-19 (the deploy rehearsal — measured on production): Hostinger's CDN keeps ONE copy per
        // URL and ignores `Vary: Origin`, so a `public, s-maxage=600` answer carried the CORS header of whichever request
        // filled the copy — NONE when the storefront's own server (no Origin) read it first — and every browser read of
        // that URL then failed. The 2026-09-29 compat fix (NoSharedCacheTest), applied to v2: the browser keeps its cache
        // and the ETag (304s still answer); the CDN keeps nothing. Was: 'max-age=60, public, s-maxage=600,
        // stale-while-revalidate=3600'. Brand Fashion's app is the only one whose browser reads this group.
        'control' => 'max-age=60, private',   // Symfony emits directives in this (sorted) order
    ],
];
