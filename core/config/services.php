<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Paymob
    |--------------------------------------------------------------------------
    | Mirrors backend/config/services.php. The KEYS ARE DEVELOPER-HANDLED and are never written
    | into this repo (AGENTS §3): every one is an env() read with no default, and with them unset
    | the checkout's card branch takes the same "credentials not configured" path the legacy code
    | takes — a 422, never a silent success. `payment_methods` is the legacy integration-id list,
    | moved out of the controller so it is configuration rather than three magic numbers.
    */
    /*
    |--------------------------------------------------------------------------
    | Social sign-in (storefront Phase 1, piece 5, 2026-09-22)
    |--------------------------------------------------------------------------
    | Mirrors backend/config/services.php. **The secrets are developer-handled and are never
    | written into this repo** (AGENTS §3): every one is an `env()` read with no default, and with
    | them unset `CustomerSocial` refuses the provider by name rather than starting a flow that
    | cannot finish.
    |
    | `redirect` is read WHOLE from the environment rather than built from `APP_URL`, exactly as the
    | legacy config does and for the reason its comment gives: the value must match what is
    | registered in the provider's console byte for byte, and concatenating a base with a path is
    | how a doubled slash silently invalidates every callback.
    |
    | These URIs point at THIS host and must be registered alongside — not instead of — the legacy
    | ones until the storefront is repointed, or a customer mid-flow at the cutover lands on a URI
    | the provider does not know.
    */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('MICROSOFT_REDIRECT_URI'),
        'tenant' => env('MICROSOFT_TENANT_ID', 'common'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Social sign-in PER STOREFRONT (backlog L3, developer decision 2026-10-19)
    |--------------------------------------------------------------------------
    | A storefront listed here, by `storefronts.code`, signs its shoppers in with ITS OWN Google
    | project and sends Google ITS OWN callback: its API host + `/api/auth/google/callback`
    | (`CustomerSocial::callbackUrl()` — Brand Fashion's is
    | `https://api.michaelkhalaf.com/api/auth/google/callback`), so the customer comes back to the shop
    | they started on. There is no redirect key: the URI is derived, and it is the value the project's
    | console must list byte for byte.
    |
    | A storefront NOT listed, or listed with the id or the secret empty (half a pair is none):
    |   - the DEFAULT storefront (`compat.storefront_id`, Watchizer) signs in on `services.google` above,
    |     through exactly the code path it used before this block existed;
    |   - any other storefront is NOT CONFIGURED: core refuses to start its flow and v2
    |     `auth/providers` does not list Google, so its login page shows no Google button. Never another
    |     shop's project — a Brand Fashion shopper sent through Watchizer's comes back on Watchizer.
    |
    | Developer-handled secrets, never committed (AGENTS §3). After setting them: `php artisan config:cache`.
    */
    'social_storefronts' => [
        'brandfashion' => [
            'google' => [
                'client_id' => env('BRANDFASHION_GOOGLE_CLIENT_ID'),
                'client_secret' => env('BRANDFASHION_GOOGLE_CLIENT_SECRET'),
            ],
        ],
    ],

    /*
    | Paymob, the GLOBAL account — retired (A2, developer 2026-10-12). Payment credentials live per
    | storefront in `storefront_payment_providers`; the wave-3 intention builder that read
    | `secret_key`/`public_key`/`payment_methods` from here is deleted, so there is nothing left for
    | a storefront without a contract to fall through to. Only `hmac_secret` remains, for the
    | wave-3 callback handler the legacy alias falls through to while Watchizer's contract is not
    | live (never, on production) — it refuses with an empty secret.
    */
    /*
     * MyFatoorah (Brand Fashion, 2026-11-12): only the API HOST lives here — the key and the webhook secret are the
     * storefront contract's encrypted credentials (dashboard → Payments). No default on purpose: a live key on the test
     * host (or the reverse) fails like an outage, so an unset host refuses to start a payment. Test:
     * https://apitest.myfatoorah.com — live (Egypt): the base URL MyFatoorah's portal gives the account.
     */
    'myfatoorah' => [
        'base_url' => env('MYFATOORAH_BASE_URL'),
    ],

    'paymob' => [
        'hmac_secret' => env('PAYMOB_HMAC_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Meta Conversions API (B2, 2026-09-29)
    |--------------------------------------------------------------------------
    | The server-side `Purchase` for a CARD order, sent when the payment callback confirms the money
    | (runbook §11.1: the browser never learns a card payment cleared). ONE pixel — the new one; the
    | incumbent is not ours to administer. Swapping the token is this one .env line + config:cache.
    |
    | `test_event_code` set = every event goes to Events Manager → Test events and counts nowhere.
    | Unset it to go live. Check everything with `php artisan meta:capi-check` (never prints the token).
    */
    'meta_capi' => [
        'token' => (string) env('META_CAPI_TOKEN', ''),
        'pixel_id' => (string) env('META_CAPI_PIXEL_ID', '1614877760150035'),
        'graph_version' => (string) env('META_GRAPH_API_VERSION', 'v23.0'),
        'test_event_code' => (string) env('META_CAPI_TEST_EVENT_CODE', ''),
        // token / pixel_id above are WATCHIZER's (the primary). Every other shop has its OWN pair here, from the core
        // server's .env only (D-25, Michael 2026-11-12): a shop's orders go only to its own pair, and a shop whose pair
        // is incomplete sends nothing (MetaConversions::pair). Never committed, never logged, never on a screen.
        'storefronts' => [
            'brandfashion' => [
                'token' => (string) env('META_CAPI_BRANDFASHION_TOKEN', ''),
                'pixel_id' => (string) env('META_CAPI_BRANDFASHION_PIXEL_ID', ''),
            ],
        ],
        'timeout' => 10,
        // Retry ladder (minutes) for a send Meta did not accept; after the last rung the row is `failed`.
        'backoff_minutes' => [1, 5, 15, 60, 240],
        // Tests only: they run inside a transaction, where a real flush leaves rows to meta:drain.
        'send_inside_transaction' => false,
    ],

    // TikTok Events API (2026-11-28, App\Domain\Analytics\TikTokEvents): server only, ONE pixel and ONE token PER SHOP
    // (2026-11-29). The tokens live in the core server's .env and nowhere else (set-tiktok-pixel.sh reads them with
    // read -rs); a shop with no token or no pixel queues and sends nothing. The pixel id is public (it is what a browser
    // pixel would carry). The test event code sends every event to Events Manager's Test events tab instead of the
    // live data.
    'tiktok_events' => [
        // token / pixel_id are WATCHIZER's (the primary): its two .env lines are the ones written on 28 and 29 Nov
        'token' => (string) env('TIKTOK_EVENTS_TOKEN', ''),
        'pixel_id' => (string) (env('TIKTOK_EVENTS_PIXEL_ID') ?: 'DC5VV6RC77U0A5LSSF4G'),   // an empty line in .env keeps Watchizer's
        // every other shop has its OWN pair, from the .env only; no built-in pixel: without both lines the shop is off
        'storefronts' => [
            'brandfashion' => [
                'token' => (string) env('TIKTOK_EVENTS_BRANDFASHION_TOKEN', ''),
                'pixel_id' => (string) env('TIKTOK_EVENTS_BRANDFASHION_PIXEL_ID', ''),
            ],
        ],
        'test_event_code' => (string) env('TIKTOK_EVENTS_TEST_EVENT_CODE', ''),
        'endpoint' => 'https://business-api.tiktok.com/open_api/v1.3/event/track/',
        'timeout' => 10,
        // Retry ladder (minutes) for a send TikTok did not accept; after the last rung the row is `failed`.
        'backoff_minutes' => [1, 5, 15, 60, 240],
    ],
];
