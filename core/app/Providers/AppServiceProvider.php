<?php

namespace App\Providers;

use App\Compat\CatalogWarmer;
use App\Domain\Access\Abilities;
use App\Domain\Access\Roles;
use App\Domain\Access\UserWriteGuard;
use App\Domain\Import\ImageCache;
use App\Domain\Inventory\StockWriteGuard;
use App\Domain\Payment\ProviderRegistry;
use App\Http\Controllers\V2\PaymentCheckController;
use App\Storefront\CategoryTree;
use App\Storefront\StorefrontCache;
use App\Support\Database\RetryingMariaDbConnector;
use App\Support\Database\RetryingMySqlConnector;
use App\Support\LegacyReadOnly;
use App\Support\StorefrontServerKey;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request: Roles memoises grants, and two instances would mean two
        // queries and — worse — two answers if a grant changed mid-request.
        $this->app->singleton(Roles::class);

        // The database CONNECT tried again on "could not reach / no room" (2026-12-06, item 2; ConnectRetry): Laravel
        // asks the container for `db.connector.<driver>` first. Only the connect - never a statement.
        $this->app->bind('db.connector.mariadb', RetryingMariaDbConnector::class);
        $this->app->bind('db.connector.mysql', RetryingMySqlConnector::class);

        /*
         * ONE image cache per process. `CoverImages` is built while the import command's
         * dependencies are resolved, which is before its options are parsed — so `--refresh-images`
         * has to reach the same instance afterwards, and only a singleton makes that true.
         */
        $this->app->singleton(ImageCache::class);

        /*
         * The payment provider registry (wave 4C, study §3.9.3). Bound here rather than
         * auto-resolved because its constructor takes the map: the container cannot guess it, and
         * a callback route that 500s on an unresolvable dependency would look like a provider
         * outage. One instance per request — the implementations are stateless.
         */
        $this->app->singleton(ProviderRegistry::class, fn (): ProviderRegistry => ProviderRegistry::default());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // N+1 discipline (CLEAN_CORE_STUDY §5.3): lazy loads throw outside production,
        // and silently discarded attributes throw everywhere.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes();

        // The database is SHARED with the legacy application in every environment,
        // including the local copy. migrate:fresh / migrate:refresh / migrate:reset /
        // db:wipe would drop the legacy tables, so they are prohibited unconditionally.
        DB::prohibitDestructiveCommands();

        // Per-IP limiter for every /api route (v2, compat and proxied): 60/min, the legacy app's
        // `throttle:api` value (review 🟡-7). A browser, a bot and a crawler each get their own 60.
        //
        // EXCEPT the storefront server (2026-09-30, option b): it renders every page for every
        // visitor from ONE address, so under the per-IP 60 the whole site had ~60 page views a minute
        // before pages failed. With the server-only secret it gets its own bucket, per server address,
        // at `compat.server_rate_per_minute` (1200). See App\Support\StorefrontServerKey.
        // PER SHOP since 2026-12-06 (item 1c): both shops' servers may share one address, and a crawler on one shop
        // used the other's 1200. Each shop asks core through its OWN API host (api.watchizereg.com,
        // api.brandfashionegy.com), so the host splits the bucket with no lookup.
        RateLimiter::for('api', fn (Request $request) => StorefrontServerKey::matches($request)
            ? Limit::perMinute(max(60, config()->integer('compat.server_rate_per_minute')))->by('storefront-server:'.strtolower($request->getHost()).':'.($request->ip() ?? 'unknown'))
            : Limit::perMinute(60)->by($request->ip() ?? 'unknown'));

        /*
         * ── Per-ENDPOINT limiters for the two unauthenticated writes (review 🟠-4 / 🟡-11) ───────
         *
         * The global 60/min is a fair-use ceiling for reads. It is far too loose for these two,
         * which is what 🟡-11 named:
         *
         *   • `auth/reset-password` takes a TOKEN. Sixty guesses a minute, indefinitely, against a
         *     credential that exists for an hour, is a guessing budget nobody granted. And unlike
         *     `login` there was no per-endpoint counter at all.
         *   • `register` CREATES an account and sends mail. At 60/min one IP can mint 3,600 accounts
         *     an hour and have this application send 3,600 e-mails from the shop's own domain —
         *     which is how a sender reputation is destroyed by somebody else.
         *
         * Keyed by IP, deliberately, not by e-mail. An e-mail key would let an attacker exhaust a
         * real customer's budget and lock them out of their own password reset — turning a
         * guessing defence into a denial-of-service against the person it protects. (`login` keys
         * on both because there the e-mail IS the thing being attacked one password at a time.)
         *
         * Two windows each: a burst limit for a script, and an hourly limit for a patient one. A
         * shared mobile NAT can legitimately produce a handful of registrations, so the hourly
         * figures are generous rather than tight; the point is a ceiling, not a gate.
         */
        RateLimiter::for('customer-reset', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(30)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);

        /*
         * `add_order` (security audit, Finding 2). Unauthenticated by nature, and every accepted
         * call RESERVES REAL STOCK through InventoryService and sends mail — so at the global 60/min
         * one IP could hold a product's whole stock hostage without paying for any of it. A shopper
         * places an order or two, and retries a few times after a validation error.
         */
        RateLimiter::for('add-order', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(60)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);

        // The v2 checkout (B7 S2, 2026-10-18): the same numbers on its OWN limiter — a named limiter's counter is keyed
        // by its name, so sharing `add-order` would make Brand Fashion's orders spend Watchizer's per-IP allowance.
        RateLimiter::for('v2-order', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(60)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);

        // "Is this order paid yet?" (2 Jan 2027): asked by every page that waits for a payment. Three a second for all of them
        // together and thirty a minute for one order; past that the answer is "not yet", without a database connection, and
        // the page asks again at its next turn. Not a 429: nothing is wrong, and core counts its 429s.
        RateLimiter::for('payment-check', fn (Request $request) => [
            Limit::perSecond(max(1, config()->integer('storefront.payment_checks_per_second')))->by('all')->response(static fn (): JsonResponse => PaymentCheckController::answer(false)),
            Limit::perMinute(30)->by('ticket:'.sha1($request->path()))->response(static fn (): JsonResponse => PaymentCheckController::answer(false)),
        ]);

        // "E-mail me when it's back" (2026-10-01): unauthenticated and it stores an address — a
        // shopper taps it once or twice; a script listing addresses does not get far.
        // The recovery link's payload (2026-10-05): a person opens it a few times; a script trying
        // tokens is stopped long before 128 bits matter.
        RateLimiter::for('cart-recover', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(60)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);
        // the abandoned-cart e-mail's two routes (2026-11-24): a checkout types its address once or twice; a script listing
        // addresses or trying links does not get far
        RateLimiter::for('cart-reminder', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(60)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);
        RateLimiter::for('stock-alert', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(30)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);

        // Product ratings (B1): a signed-in customer rates a handful of products, never dozens a minute.
        RateLimiter::for('rating', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(30)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);

        RateLimiter::for('customer-register', fn (Request $request) => [
            Limit::perMinute(3)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(20)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);

        /*
         * The wheel's spin and lookup (2026-11-07). Unauthenticated, and each accepted spin creates a code — but the
         * real limits are the wheel's own (one spin per phone and per device per campaign, Wheel::spin), because an
         * ad campaign's visitors arrive from Egyptian mobile carriers behind carrier-grade NAT, where hundreds of
         * real people share one address: a tight per-address limit would turn real visitors away. These figures are
         * a ceiling for a script, not a gate for people.
         */
        // TikTok's browser-moment events (2026-11-28, M2): a shopper views a few products a minute; past these a beacon is
        // dropped (429, which no beacon reads). The last limit is the whole shop's, so no crowd of addresses can flood
        // TikTok or the outbox either (TikTokEvents::BROWSER_QUEUE_CAP is the second guard).
        RateLimiter::for('tiktok-events', fn (Request $request) => [
            Limit::perMinute(30)->by('ip:'.($request->ip() ?? 'unknown'))->response(self::tooMany()),
            Limit::perHour(300)->by('ip-hour:'.($request->ip() ?? 'unknown'))->response(self::tooMany()),
            Limit::perMinute(600)->by('all')->response(self::tooMany()),
        ]);
        RateLimiter::for('wheel-spin', fn (Request $request) => [
            Limit::perMinute(20)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
            Limit::perHour(200)->by($request->ip() ?? 'unknown')->response(self::tooMany()),
        ]);

        // Wave 3: no statement outside InventoryService (or the transform, which opens its own
        // window) may write a stock column. Armed outside production, exactly as study §4.2
        // scopes it; production relies on the nightly `inventory:verify` reconciliation instead.
        if (! $this->app->isProduction()) {
            StockWriteGuard::arm();
        }

        /*
         * The `users` door, at the QUERY level (review 🟠-7).
         *
         * `UserWrites` was enforced in one place — `User::booted()` — so it covered Eloquent and
         * nothing else. `DB::table('users')->update([...])` and `DB::statement(...)` wrote the
         * table holding every customer account and every operator login without the model ever
         * seeing them.
         *
         * Armed EVERYWHERE, unlike the stock guard: `users` has no nightly reconciliation to fall
         * back on, the model guard it mirrors is armed in production too, and a census of `app/`
         * finds zero legitimate builder writes to this table — all seven call sites are reads. So
         * the only thing that can trip it is a bug.
         */
        UserWriteGuard::arm();

        // Wave 4A: dashboard abilities (admin | data-entry). Registered here rather than in a
        // policy so `can:` route middleware, `Gate::allows()` and the nav filter are one source.
        Abilities::register();

        /*
         * Two per-CONNECTION guards, armed as each connection is established.
         *
         * `LegacyReadOnly` has been here since the milestone audit. `UserWriteGuard::refuse()`
         * joins it because a `QueryExecuted` listener alone is an ALARM, not a door: that event
         * fires AFTER the statement, so a builder or raw write to `users` OUTSIDE a transaction
         * lands and is then reported. Measured (review 🟠-7): the row really changed, and the
         * throw only described it afterwards.
         *
         * `Connection::beforeExecuting()` runs before `runQueryCallback()`, so throwing there
         * prevents the statement outright. Both are kept: this one is the door, and the
         * `QueryExecuted` listener stays as the net for anything that reaches the driver by a
         * route these callbacks do not see.
         */
        Event::listen(function (ConnectionEstablished $event): void {
            if ($event->connectionName === 'legacy') {
                // The legacy connection is read-only at the SESSION level, so raw SQL cannot write
                // to a legacy table either (see App\Support\LegacyReadOnly for why the test suite
                // is the one bounded exception).
                if (! $this->app->runningUnitTests()) {
                    LegacyReadOnly::enforce($event->connection);
                }

                // `users` lives on the DEFAULT connection. The legacy one is refused wholesale by
                // the line above and needs no second opinion.
                return;
            }

            UserWriteGuard::refuse($event->connection);
        });

        /*
         * Any connection established BEFORE this listener existed never fires the event, so it is
         * armed directly here.
         *
         * `getConnections()` returns what the manager has ALREADY resolved — deliberately, rather
         * than `DB::connection()`, which would OPEN one. Forcing a database handshake in `boot()`
         * would put a connection on every request, including the ones that never touch the
         * database, to arm a guard those requests do not need. Normally this list is empty and the
         * listener above does all the work.
         */
        foreach (DB::getConnections() as $connection) {
            UserWriteGuard::refuse($connection);
        }

        /*
         * The listing index, rebuilt right after a write made it stale (2026-09-28, CatalogWarmer).
         * `terminating` runs once the response has been sent, so the dashboard user who saved does
         * not wait for it and the next shopper does not pay it. A failure here is logged and
         * forgotten: the next tap, or the 5-minute `catalog:warm`, builds the index anyway.
         */
        $this->app->terminating(function (): void {
            $ids = StorefrontCache::takeFlushed();
            if ($ids === []) {
                return;
            }
            /*
             * The CATEGORY TREE of each flushed storefront, rebuilt now (2026-11-12 incident: after the import and the
             * switch flushed both storefronts, every request rebuilt it at once). Under its build lock: a request
             * already building it is left to it. A failure is logged; the 5-minute catalog:warm builds it anyway.
             */
            try {
                $warmer = $this->app->make(CatalogWarmer::class);
                foreach ($warmer->treeStorefronts($ids) as $id) {
                    CategoryTree::warm($id);
                }
            } catch (\Throwable $e) {
                Log::warning('category tree warm-up after a write failed', ['storefronts' => $ids, 'error' => $e->getMessage()]);
            }
            if (! config()->boolean('compat.warm_on_write')) {
                return;
            }
            try {
                $warmer = $this->app->make(CatalogWarmer::class);
                $warmer->warm($warmer->allowed($ids));
            } catch (\Throwable $e) {
                Log::warning('catalog warm-up after a write failed', ['storefronts' => $ids, 'error' => $e->getMessage()]);
            }
        });
    }

    /**
     * The 429 the customer endpoints answer with.
     *
     * `{"error": ...}` and not the framework's `{"message": ...}`, because every other refusal
     * these routes give uses `error` and the storefront reads that key. A throttle that answers in
     * a different shape shows the shopper a blank failure.
     */
    private static function tooMany(): callable
    {
        return static fn (): JsonResponse => response()->json(
            ['error' => 'Too many attempts. Please try again later.'], 429,
        );
    }
}
