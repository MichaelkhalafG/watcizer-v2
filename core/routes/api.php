<?php

use App\Domain\Customers\CustomerMail;
use App\Http\Controllers\Compat\AccountCompatController;
use App\Http\Controllers\Compat\CartCompatController;
use App\Http\Controllers\Compat\CartRecoveryController;
use App\Http\Controllers\Compat\CatalogCompatController;
use App\Http\Controllers\Compat\CheckoutCompatController;
use App\Http\Controllers\Compat\GoneController;
use App\Http\Controllers\Compat\ProxyController;
use App\Http\Controllers\Compat\RatingCompatController;
use App\Http\Controllers\Compat\StockAlertController;
use App\Http\Controllers\Customer\CustomerAuthController;
use App\Http\Controllers\Customer\CustomerPasswordController;
use App\Http\Controllers\Customer\CustomerProfileController;
use App\Http\Controllers\Customer\CustomerSocialController;
use App\Http\Controllers\Customer\CustomerVerificationController;
use App\Http\Controllers\Payment\PaymentCallbackController;
use App\Http\Controllers\V2\AccountController;
use App\Http\Controllers\V2\AuthController;
use App\Http\Controllers\V2\CacheStampController;
use App\Http\Controllers\V2\CampaignController;
use App\Http\Controllers\V2\CartController;
use App\Http\Controllers\V2\CartReminderController;
use App\Http\Controllers\V2\CategoryController;
use App\Http\Controllers\V2\EventController;
use App\Http\Controllers\V2\HomeController;
use App\Http\Controllers\V2\MenuController;
use App\Http\Controllers\V2\MetaController;
use App\Http\Controllers\V2\NotFoundController;
use App\Http\Controllers\V2\OfferController;
use App\Http\Controllers\V2\OrderController;
use App\Http\Controllers\V2\PaymentBadgeController;
use App\Http\Controllers\V2\PaymentMethodController;
use App\Http\Controllers\V2\ProductController;
use App\Http\Controllers\V2\RedirectController;
use App\Http\Controllers\V2\RelatedController;
use App\Http\Controllers\V2\ReviewController;
use App\Http\Controllers\V2\FeedController;
use App\Http\Controllers\V2\PaymentCheckController;
use App\Http\Controllers\V2\SeasonController;
use App\Http\Controllers\V2\SitemapController;
use App\Http\Controllers\V2\PickupController;
use App\Http\Controllers\V2\WheelController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| /api — three surfaces, one truth underneath (CLEAN_CORE_STUDY §1, §3.3)
|--------------------------------------------------------------------------
| 1. /api/v2/{storefront}/…   native v2 read API (clean tables, both storefronts)
| 2. /api/{legacy path}       compat: legacy JSON from clean tables (Watchizer only)
| 3. /api/{anything else}     reverse proxy to the legacy application
*/

// ── 1. v2 ──────────────────────────────────────────────────────────────────
Route::prefix('v2/{storefront}')->middleware(['storefront', 'http.cache'])->where(['storefront' => '[a-z0-9_-]+'])->group(function (): void {
    Route::get('meta', [MetaController::class, 'show']);
    Route::get('categories', [CategoryController::class, 'tree']);
    Route::get('categories/{path}', [CategoryController::class, 'show'])->where('path', '[a-z0-9\-]+(?:/[a-z0-9\-]+)*');
    Route::get('products', [ProductController::class, 'index']);
    Route::get('products/{slug}', [ProductController::class, 'show'])->where('slug', '[^/]+');
    // V2-READ-HALF step 1 (2026-10-17): the PDP's two rails and the home page, on v2 shapes (compat's rules, unedited).
    Route::get('products/{slug}/related', [RelatedController::class, 'show'])->where('slug', '[^/]+');
    Route::get('home', [HomeController::class, 'show']);
    // The mega menu's data (Part 4, 2026-11-05): categories with picture tiles, popular brands, a featured product.
    Route::get('menu', [MenuController::class, 'show']);
    Route::get('sitemap.xml', [SitemapController::class, 'index']);
    // THE PUBLIC PRODUCT FEED (2026-11-17): the file feeds:public wrote, served; each shop serves it at /feeds/products.json
    Route::get('feed', [FeedController::class, 'show']);
    Route::get('sitemaps/{locale}/{file}.xml', [SitemapController::class, 'chunk'])->where(['locale' => '[a-z]{2}', 'file' => '[a-z0-9\-]+']);
});

// The checkout's payment methods: v2, but NOT under http.cache — its ten minutes plus an hour of
// stale would keep a switched-off method on the checkout for that long (PaymentMethodController).
Route::prefix('v2/{storefront}')->middleware('storefront')->where(['storefront' => '[a-z0-9_-]+'])->group(function (): void {
    Route::get('payment-methods', [PaymentMethodController::class, 'index']);
    // The badges of those same methods, for the footer, the cart and the checkout (Part 7, 2026-11-05):
    // derived from the list above, so a method switched off stops being advertised (PaymentBadgeController).
    Route::get('payment-badges', [PaymentBadgeController::class, 'index']);
    // The OFFERS the storefront is running — the dashboard's promotions (round 5, 2026-10-18); not under
    // http.cache for the same reason: an offer switched off must leave the page at once (OfferController).
    Route::get('offers', [OfferController::class, 'index']);
    // The LIVE timed campaigns — Hot Deals and Flash Sale — with the server's clock (Part 2, 2026-11-05). Not under
    // http.cache for the same reason again: a countdown is wrong by the second, and an ended sale must leave at once.
    Route::get('campaigns', [CampaignController::class, 'index']);

    // The REDIRECT reader (2026-11-11, D-17): an old URL → its new one, from `storefront_redirects`. Asked by the
    // storefront app's middleware for old-looking paths only. Not under http.cache: the map is re-run on switch day.
    Route::get('redirect', [RedirectController::class, 'show']);
    // THE 404 MONITOR (SEO Phase 1, 2026-11-14): a shop's SERVER reports a page it answered 404 for — refused without the
    // storefront server key, so no browser can write the dashboard's list (NotFoundController).
    Route::post('not-found', [NotFoundController::class, 'store']);
    // TIKTOK'S BROWSER-MOMENT EVENTS (2026-11-28, M2): the product page's ViewContent and the checkout's InitiateCheckout,
    // sent by Watchizer's pixels.js with a beacon; core prices and queues them (EventController). Throttled per address
    // and in all (`tiktok-events`). Under /api/v2/, so the API host's allow-list is unchanged.
    Route::post('events', [EventController::class, 'store'])->middleware('throttle:tiktok-events');
    // THE SHOPS' PAGE CACHE STAMP (2026-11-28, M3): asked by each storefront server every few seconds; a new answer drops
    // the pages it holds (CacheStampController). Three cache reads, never cached itself.
    Route::get('cache-stamp', [CacheStampController::class, 'show']);
    // WHAT A SHOP'S SEASON LAYER DRAWS (2026-11-29): the season, its end, the first cart add-on, the gift guide's tiles
    // and the gift picks (SeasonController). Asked by the shops' servers only while a season is on. Read only.
    Route::get('season', [SeasonController::class, 'show']);
    // VERIFIED REVIEWS (SEO Phase 5, 2026-11-14): the products behind a review link of THIS shop, and a review saved
    // pending for the team's approval (ReviewController). Throttled per address like the old rating form (`rating`).
    Route::get('reviews/request/{token}', [ReviewController::class, 'request'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:wheel-spin');
    Route::post('reviews', [ReviewController::class, 'store'])->middleware('throttle:rating');
    // REVIEWS FROM EVERYONE (2026-11-17): a review from a product page without a login (Turnstile, limits per e-mail,
    // device and address, held for a link or a phone number), and a branch's in-store address, which counts its scans
    Route::post('reviews/guest', [ReviewController::class, 'guest'])->middleware('throttle:rating');
    Route::get('review-link/{key}', [ReviewController::class, 'link'])->where('key', '[a-z0-9-]{2,32}')->middleware('throttle:wheel-spin');
    // the Reviews tab's "Show more" (2026-11-18): one page of a product's approved reviews, read only
    Route::get('products/{product}/reviews', [ReviewController::class, 'forProduct'])->whereNumber('product');

    // SPIN THE WHEEL (2026-11-07): the segments and the switch, a spin (the prize is decided HERE), and the spin a phone
    // already made. Under /api/v2/, so the API host's allow-list (runbook §4.1.1) and ApiAllowListTest are unchanged.
    // The two spin routes are throttled per address (AppServiceProvider `wheel-spin`); the wheel's own limits are a
    // spin per phone and per device per campaign (App\Domain\Wheel\Wheel).
    Route::get('wheel', [WheelController::class, 'show']);
    Route::post('wheel/spin', [WheelController::class, 'spin'])->middleware('throttle:wheel-spin');
    Route::get('wheel/spin', [WheelController::class, 'lookup'])->middleware('throttle:wheel-spin');
    // a spin is SAVED to an account (2026-11-09 evening, every prize since 2026-11-10): the signed-in customer claims this
    // round's spin of their phone (an invite is activated by it); the account page lists every spin saved to it
    Route::post('wheel/claim', [WheelController::class, 'claim'])->middleware('throttle:wheel-spin');
    Route::get('wheel/mine', [WheelController::class, 'mine']);
    // PICK UP IN STORE (2026-11-14): the switch, the active stores and the ready windows, for the checkout page. Read-only.
    Route::get('pickup', [PickupController::class, 'show']);
    // B7 S1 (round 5, 2026-10-18): the v2 CART of the storefront in the path — variant-aware, beside compat's cart and
    // never through it. Never cached (CartController): one shopper's cart is never served to another.
    Route::get('cart', [CartController::class, 'show']);
    Route::post('cart/items', [CartController::class, 'store']);
    Route::patch('cart/items/{item}', [CartController::class, 'update'])->whereNumber('item');
    Route::delete('cart/items/{item}', [CartController::class, 'destroy'])->whereNumber('item');
    // cart add-ons (2026-11-29): tick or untick one (gift wrapping and whatever the team adds); once per order
    Route::put('cart/addons/{addon}', [CartController::class, 'addon'])->whereNumber('addon');
    // the free perfume of the gift offer (29 Dec 2026): which one, or none
    Route::put('cart/gift', [CartController::class, 'gift']);
    // the abandoned-cart e-mail (2026-11-24): a guest's checkout e-mail on its cart, and the e-mail button's signed cart
    // link; both throttled (`cart-reminder`), private, uncached (V2 CartReminderController)
    Route::post('checkout/contact', [CartReminderController::class, 'contact'])->middleware('throttle:cart-reminder');
    Route::post('cart/restore', [CartReminderController::class, 'restore'])->middleware('throttle:cart-reminder');
    // B7 S2 (round 6): the v2 CHECKOUT — the order from the shopper's v2 cart on the path's storefront, which it
    // always writes. Its own limiter (`v2-order`), never compat's `add-order`.
    Route::post('orders', [OrderController::class, 'store'])->middleware('throttle:v2-order');
    // "Is this order paid yet?" (2 Jan 2027): yes or no, for the page that waits for a payment's confirmation. Its own
    // limiter answers "not yet" before a connection is opened, and the shopper's general allowance is not spent on it.
    Route::get('orders/{ticket}/payment', [PaymentCheckController::class, 'show'])->where('ticket', '[A-Za-z0-9-]{1,120}')
        ->middleware('throttle:payment-check')->withoutMiddleware('throttle:api');
    // The night run (2026-10-19, audit a1): the signed-in customer's orders on THIS storefront — compat's me/orders
    // lists every shop's (users are shared). Private, never cached (AccountController).
    Route::get('me/orders', [AccountController::class, 'orders']);
    // L3 (2026-10-19): the social sign-in providers this storefront can actually run — a shop whose own Google
    // project is not configured draws no Google button (AuthController). Not under http.cache: credentials set on
    // the server show within a minute.
    Route::get('auth/providers', [AuthController::class, 'providers']);
});

// ── 2. compat (legacy paths, legacy shapes) ───────────────────────────────
Route::middleware('api.code')->group(function (): void {
    /*
     * PRIVATE, not public (2026-09-29). These were `public` (legacy parity), and Hostinger's CDN in
     * front of api.watchizereg.com stores public responses — ONE copy per URL: it drops Laravel's
     * `Vary: Origin`. Whichever request filled the copy decided the CORS header for everyone for the
     * max-age: the storefront's own server-side fetch sends no Origin, gets no
     * Access-Control-Allow-Origin, and every browser then failed CORS ("No
     * 'Access-Control-Allow-Origin' header") until the copy expired. Measured live: a request from
     * www.watchizereg.com got `Access-Control-Allow-Origin: https://watchizereg.com` back from a
     * cache HIT. `private` keeps the browser's own cache and ETag and forbids shared caches. A
     * deliberate divergence from the legacy headers (compat:diff compares Cache-Control).
     */
    // meta + shipping: the legacy cache holds Eloquent models, so these still localise per request (F-18).
    Route::middleware(['cache.headers:private;max_age=1800;etag', 'legacy.locale'])->group(function (): void {
        Route::get('catalog/meta', [CatalogCompatController::class, 'meta']);
        Route::get('show_shipping_city', [CatalogCompatController::class, 'shippingCities']);
    });
    /*
     * HOME and NAV get a SHORT window (2026-10-21), in their OWN group — not nested inside the 600 one,
     * because nested `cache.headers` groups accumulate and the outer value wins (measured: a nested 60
     * still served `max-age=600`).
     *
     * These are the two compat reads an operator edits from the dashboard and then immediately checks on
     * the shop — the rails screen, the menu. An HTTP cache window is the one cache no
     * `StorefrontCache::flush()` can reach: once a response has left with `max-age=600`, every browser and
     * proxy holding it keeps it for ten minutes and nothing server-side can take it back. That is longer
     * than the storefront's own 5-minute staleTime and far longer than anyone waits before deciding the
     * dashboard is broken. 60 s keeps the thundering-herd protection and costs a minute of staleness.
     */
    Route::middleware('cache.headers:private;max_age=60;etag')->group(function (): void {
        Route::get('catalog/home', [CatalogCompatController::class, 'home']);
        Route::get('catalog/nav', [CatalogCompatController::class, 'nav']);
    });
    Route::middleware('cache.headers:private;max_age=600;etag')->group(function (): void {
        // `all_product` was RETIRED (L8 / E5, 2026-10-06): no storefront or dashboard called it, and a
        // whole-catalogue build is an out-of-memory risk on 7,579 products. It now answers 410 via the
        // `gone` list below, as `all_product_image` does (also uncalled).
        // Storefront-only (C-1 stage 2): the header menu's catalogue facts, built leanly from the catalogue.
        // Storefront-only (C-1 stage 3): the listing with its facet counts, and product cards by id.
        Route::get('catalog/listing', [CatalogCompatController::class, 'listing']);
        Route::get('catalog/cards', [CatalogCompatController::class, 'cards']);
        // C-1 stage 4: the product page's related products and the cart's suggestions, scored here.
        Route::get('catalog/related', [CatalogCompatController::class, 'related']);
        // C-1 stage 4: one product for the product page, by URL slug or id.
        Route::get('catalog/product', [CatalogCompatController::class, 'product']);
        // C-1 stage 4, slice C: the home page's rails (dashboard-ordered) with their cards.
        /*
         * HOME and NAV get a SHORT window (2026-10-21). They are the two compat reads an operator edits
         * from the dashboard and then immediately looks at the shop to check — the rails screen, the menu.
         *
         * An HTTP cache window is the one cache no `StorefrontCache::flush()` can reach: once a response
         * has left with `max-age=600`, every browser and proxy holding it keeps it for ten minutes and
         * nothing server-side can take it back. Ten minutes is longer than the storefront's own 5-minute
         * staleTime and far longer than anyone will wait before deciding the dashboard is broken.
         *
         * 60 s keeps the thundering-herd protection these endpoints were given it for, and costs at most a
         * minute of staleness after an edit. The catalogue reads above keep 600: nobody edits a product and
         * stares at the listing the same second.
         */
        // Articles, per storefront (2026-10-01): the published list, and one by slug.
        Route::get('catalog/blogs', [CatalogCompatController::class, 'blogs']);
        Route::get('catalog/blog', [CatalogCompatController::class, 'blog']);
        Route::get('products/by-name/{name}', [CatalogCompatController::class, 'showByName']);
        // Registered but never called by the storefront (§3.3 last row) — retired before the id route.
        Route::get('products/{product}/variants', GoneController::class);
        Route::get('products/{product}/variants/summary', GoneController::class);
        Route::get('products/{id}', [CatalogCompatController::class, 'show']);
    });

    // Ratings (B1, 2026-10-01): written by the shopper, so the browser must not keep a copy unasked.
    // Under max_age=600 a shopper who had just rated saw the list WITHOUT their review on the next page
    // for ten minutes (measured, rating_check). no-cache + ETag: the browser revalidates, a 304 if unchanged.
    Route::get('all_product_rating', [CatalogCompatController::class, 'allProductRating'])
        ->middleware('cache.headers:private;no_cache;etag');

    // "E-mail me when it's back" (2026-10-01): a signed-in customer with one tap (bearer token), a
    // guest with an address. Not cached (a write), throttled per IP. On the API host's allow-list.
    Route::post('stock-alerts', [StockAlertController::class, 'subscribe'])->middleware('throttle:stock-alert');

    // Bring back a card order that expired unpaid (2026-10-05): the signed link's payload. Writes
    // nothing, never cached, throttled per IP. On the API host's allow-list (cart/recover).
    Route::post('cart/recover', CartRecoveryController::class)->middleware('throttle:cart-recover');

    // ── cart, checkout and account (wave 3) ───────────────────────────────
    // Never HTTP-cached: the legacy app puts every guest.cart / auth:api endpoint in its own
    // group for exactly that reason, and a cached cart would be one shopper's cart served to
    // the next. `compat.guest` mints and echoes the X-Guest-Token; `compat.auth` is the core
    // equivalent of `auth:api`, validating the legacy JWT with the shared secret.
    Route::middleware('compat.guest')->group(function (): void {
        /*
         * ── Locale NEGOTIATED on the two writes here whose errors reach the shopper (2026-09-23) ──────────────────
         *
         * The legacy host sets the locale from Accept-Language on EVERY request (default `en`, hard-
         * coded in its config/app.php) and ships `lang/ar/validation.php`: an Arabic phone gets
         * Arabic field errors under the checkout inputs, anything else English (`Checkout.jsx`
         * renders `errors[field][0]`). Outside this group core answered in `APP_LOCALE`, which is
         * `ar` on the server since 2026-09-20 (the dashboard's Arabic front door) — so after the
         * flip EVERY shopper, English browser included, would have got Arabic field errors. That
         * came AFTER the last compat:diff run, which is why no harness case had caught it: the
         * header-less `address:invalid`, `cart:remove:*` and `checkout:no-address` cases would all
         * have failed the next re-diff.
         *
         * Only the routes whose RESPONSE carries the validator's text are here. `add_to_cart`
         * validates too, but legacy catches `\Exception` around it and answers a 500 with a ref, so
         * no field text ever reaches the client and the locale changes nothing it can see (compat
         * reproduces that, see CartCases `cart:add:invalid`). `delete_cart`, `me/cart` and
         * `cart/validate` produce nothing locale-dependent in core. Negotiating on any of those
         * would add risk and change nothing.
         * Nothing PERSISTED depends on it either: the method list LEFT JOINs its labels with a
         * fallback, the mail path reads no locale, and the order's city name is pinned to `en`.
         *
         * What is NOT byte-identical: core's Arabic phrasing for a few rules (`exists`, `integer`,
         * some attribute names) differs from legacy's file — same language, same status, same field
         * keys. Sanctioned as D-25 in DeviationRules rather than copying legacy's strings into a
         * file the dashboard shares.
         */
        Route::post('add_to_cart', [CartCompatController::class, 'add']);
        Route::middleware('legacy.locale')->group(function (): void {
            Route::post('remove_from_cart', [CartCompatController::class, 'remove']);
            // Throttled per endpoint (security audit, Finding 2): each accepted call reserves stock.
            Route::post('add_order', [CheckoutCompatController::class, 'addOrder'])->middleware('throttle:add-order');
        });
        Route::delete('delete_cart/{id}', [CartCompatController::class, 'destroy']);
        Route::get('me/cart', [CartCompatController::class, 'show']);
        Route::post('cart/validate', [CartCompatController::class, 'validateCart']);
    });
    /*
     * ── customer accounts (storefront Phase 1, piece 3, 2026-09-21) ──────────────────────────
     *
     * These were PROXIED to the legacy host for the whole compat period, and they are the reason
     * Phase 2 could not simply be an environment flip: the storefront cannot be pointed at this
     * database while its accounts are created on another one. A customer who registered over there
     * would hold a token whose `sub` does not exist here, and every authenticated call would answer
     * 401 with nothing to explain it.
     *
     * Both spellings are registered because both exist on the legacy host and the storefront uses
     * each: `Login.jsx` posts `/login`, `ForgotPassword.jsx` posts `/auth/forgot-password`, and
     * `AuthCallback.jsx` reads `/auth/me`. Same controller, same behaviour — the prefix is an
     * accident of how the legacy routes grew, not a distinction.
     */
    Route::post('login', [CustomerAuthController::class, 'login']);
    // Per-endpoint throttle (review 🟠-4 / 🟡-11): registration creates an account AND sends mail
    // from the shop's own domain, so the global 60/min is not a ceiling anyone would have chosen.
    Route::post('register', [CustomerAuthController::class, 'register'])
        ->middleware('throttle:customer-register');
    Route::post('logout', [CustomerAuthController::class, 'logout']);
    Route::post('auth/login', [CustomerAuthController::class, 'login']);
    // Social sign-in START (piece 5). Keeps the API key: `SocialButtons.jsx` fetches this and
    // then navigates itself, so the flow is stateless and there is no server session anywhere.
    Route::get('auth/{provider}/redirect', [CustomerSocialController::class, 'redirect'])
        ->where('provider', '[a-z]{2,20}');
    Route::post('auth/register', [CustomerAuthController::class, 'register'])
        ->middleware('throttle:customer-register');

    // Password reset (piece 4). Unauthenticated by nature: the customer is here because they
    // cannot sign in. The token is the credential, and the broker verifies it against
    // `core_password_resets` — never the legacy table, which the legacy app still uses.
    // `forgot` is throttled by the broker itself (one link per address per minute). `reset` had
    // nothing but the global 60/min in front of a one-hour token — see AppServiceProvider.
    Route::post('auth/forgot-password', [CustomerPasswordController::class, 'forgot']);
    Route::post('auth/reset-password', [CustomerPasswordController::class, 'reset'])
        ->middleware('throttle:customer-reset');

    Route::middleware('compat.auth')->group(function (): void {
        Route::get('auth/me', [CustomerAuthController::class, 'me']);
        Route::post('auth/logout', [CustomerAuthController::class, 'logout']);
        Route::post('auth/resend-verification', [CustomerVerificationController::class, 'resend']);
        Route::post('updateProfile', [CustomerProfileController::class, 'update']);
        Route::post('updatePassword', [CustomerProfileController::class, 'password']);
        Route::delete('me/avatar', [CustomerProfileController::class, 'removeAvatar']);
    });

    Route::middleware('compat.auth')->group(function (): void {
        Route::post('cart/merge', [CartCompatController::class, 'merge']);
        // The account reads carry the same locale negotiation as show_shipping_city: the legacy
        // RouteServiceProvider calls LaravelLocalization::setLocale() on every request, so the
        // nested shipping-city name follows the request locale there too (F-18).
        Route::middleware('legacy.locale')->group(function (): void {
            Route::get('me/orders', [AccountCompatController::class, 'orders']);
            Route::get('me/addresses', [AccountCompatController::class, 'addresses']);
        });
        Route::delete('me/addresses/{id}', [AccountCompatController::class, 'deleteAddress']);
        // A product rating (B1, 2026-10-01): signed-in only, one per customer per product, the second
        // replaces the first. Not cached (a write), throttled per IP. On the API host's allow-list.
        Route::post('add_product_rating', [RatingCompatController::class, 'add'])->middleware('throttle:rating');
    });
    // Negotiated for the same reason as the three cart/checkout writes above: it validates, and
    // the legacy host answers its field errors in the shopper's Accept-Language.
    Route::post('add_address', [AccountCompatController::class, 'addAddress'])->middleware('legacy.locale');

    /** @var list<string> $gone */
    $gone = config()->array('compat.gone');
    foreach ($gone as $path) {
        Route::get($path, GoneController::class);
    }
});
/*
 * ── social sign-in CALLBACK (storefront Phase 1, piece 5) ────────────────────────────
 *
 * OUTSIDE the `api.code` group, and it has to be: the browser arrives here from Google, and no
 * third-party redirect carries an `Api-Code` header this application invented. The legacy routes
 * file puts its own callback outside `CheckApi` in the same words.
 *
 * What stands in the header's place is the provider's own signed exchange — Socialite trades the
 * `code` with Google over TLS using the client secret, and a caller who cannot complete that
 * exchange receives nothing. The response is always a REDIRECT to the storefront, never JSON: this
 * is a page a person is looking at.
 */
Route::get('auth/{provider}/callback', [CustomerSocialController::class, 'callback'])
    ->where('provider', '[a-z]{2,20}')
    ->name('customer.social.callback');

/*
 * ── e-mail verification (storefront Phase 1, piece 4) ─────────────────────────────────
 *
 * OUTSIDE the `api.code` group, and it has to be: this URL is clicked by a person in their mail
 * client, and no mail client sends an `Api-Code` header this application invented. The legacy
 * routes file puts its own verification route outside `CheckApi` for the same stated reason.
 *
 * What stands in the header's place is `signed`, which is a stronger check than a shared public
 * key: the signature is computed from this application's `APP_KEY` and cannot be forged by anybody
 * who merely knows the customer's e-mail address — which is all the `{hash}` segment proves.
 */
Route::get('auth/verify-email/{id}/{hash}', [CustomerVerificationController::class, 'verify'])
    ->middleware('signed')
    ->where('id', '[0-9]+')
    ->where('hash', '[0-9a-f]{40}')
    ->name(CustomerMail::VERIFY_ROUTE);

/*
 * ── payment callbacks (wave 4C, study §3.9.2) ────────────────────────────────────────────────
 *
 * The only unauthenticated routes on this host, and they cannot be otherwise: a payment provider
 * cannot send an `Api-Code` header this application invented. The SIGNATURE is the authentication,
 * verified against the resolved contract's own secret — so two storefronts holding two Paymob
 * accounts cannot validate each other's callbacks.
 *
 * The scoped route is the one every NEW storefront, provider and method is registered with. The
 * alias below is Watchizer's existing Paymob URL, kept permanently, because that URL lives in the
 * merchant portal against an integration id and changing it has no atomic cutover: a transaction in
 * flight at that moment would call back to the old address, leaving money taken and an order with
 * nobody to confirm it. Both run the SAME four checks in the SAME controller.
 */
/*
 * GET **and POST** (review G2b). Paymob delivers a callback twice and by two different methods:
 *
 *   - `redirection_url` — the SHOPPER'S BROWSER returning, a GET with the twenty signed fields
 *     flattened into the query string;
 *   - `notification_url` — the PROCESSED callback, a server-to-server POST whose JSON body nests
 *     the same fields under `obj.*`, with the `hmac` on the query string.
 *
 * Registering GET only meant the processed callback got a 405 and the order depended entirely on
 * the shopper coming back — and a shopper who closes the tab after paying is exactly the case the
 * processed callback exists for. Both methods run the SAME four checks in the same controller;
 * `CompatCheckout::paymobField()` already reads both payload shapes, which is why this is a route
 * line and not a second handler.
 */
Route::match(['get', 'post'], 'pay/{storefront}/{provider}/callback', [PaymentCallbackController::class, 'handle'])
    ->where('storefront', '[a-z0-9-]{2,32}')
    ->where('provider', '[a-z0-9_]{2,32}')
    ->name('pay.callback');

// THE SHOPPER'S WAY BACK (2 Jan 2027): the same handler, with the payment's signed ticket (its order and language) at the
// end. Under /api/pay/, so the API host's allow-list is unchanged. The providers' servers keep calling the route above.
Route::match(['get', 'post'], 'pay/{storefront}/{provider}/return/{ticket}', [PaymentCallbackController::class, 'handleReturn'])
    ->where('storefront', '[a-z0-9-]{2,32}')
    ->where('provider', '[a-z0-9_]{2,32}')
    ->where('ticket', '[A-Za-z0-9-]{1,120}')
    ->name('pay.return');

/*
 * Watchizer's ORIGINAL Paymob URL, kept because it lives in Paymob's merchant portal. It resolves
 * (storefront 1, paymob) and runs the same four checks as the scoped route — the contract has held
 * its credentials since switch night (runbook §3A, 2026-09-24), so this is what every call here
 * gets. The fall-through to the wave-3 handler inside `alias()` runs only if that contract is
 * disabled or emptied, and with production's `PAYMOB_*` keys empty it can only refuse: it is a dead
 * branch A2 removes (backlog PAY-GENERIC). Whether anything still calls this URL depends on the
 * portal, which the developer repointed at the scoped route on 2026-10-12; core's own intentions
 * carry the scoped URL and never consult it. See PaymentCallbackController::alias().
 * (Corrected 2026-10-12; this comment described the pre-switch state as "today".)
 */
Route::match(['get', 'post'], 'callback_payment', [PaymentCallbackController::class, 'alias'])->name('pay.callback.alias');

Route::any('categories/{any}', GoneController::class)->where('any', '.*');

// ── 3. proxy (everything else under /api that is not v2) ──────────────────
Route::any('{path}', ProxyController::class)->where('path', '(?!v2/).*');
