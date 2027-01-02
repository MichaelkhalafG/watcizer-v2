<?php

// Closure-based console commands are registered here. Application commands live in
// app/Console/Commands (e.g. core:transform, wave 1). Scheduled jobs are defined in
// bootstrap/app.php once the shared-hosting cron path (§5.2.1) is wired.

use Illuminate\Support\Facades\Schedule;

/*
| Wave 3 schedule. Both are cheap, indexed and idempotent, so a missed tick costs nothing and a
| doubled tick changes nothing. They are registered here rather than in bootstrap/app.php so the
| shared-hosting cron entry stays a single `schedule:run` (§5.2.1).
*/

/*
| THE SPREAD (2026-12-06, B3): the every-5 and every-10 jobs start on minute offsets 1-4 (never on :00/:05), seo:gate at
| :37 and cache:prune-expired at :33, so no minute starts more than 8 artisan processes (the five every-minute jobs
| included) - the deploy minute of 5 Dec had about 15 starting in the same second at :00 and 11 at :25. A job's
| command string is unchanged (Modes::PAUSED matches on it). Before/after: checkpoints/2026-12-05_followup/b3.
*/

// Legacy defect #6: an order cancelled anywhere — the Blade dashboard, a hand-edited row, a
// future customer-cancel button — gives its reserved stock back within a minute (deviation D-20).
Schedule::command('inventory:reconcile-cancellations')->everyMinute()->withoutOverlapping();

/*
| Unpaid card orders (2026-09-26). A shopper who leaves Paymob's page without paying produces no
| callback, so this is the only thing that gives their reserved stock back. Same cron entry.
*/
Schedule::command('orders:expire-unpaid')->everyMinute()->withoutOverlapping();

/*
| Pickup reservations (click & collect, 2026-11-14): a pay-at-the-store pickup not collected by its collect-by time is
| released and its stock returned. Claimed per row, so it is idempotent. Same cron entry.
*/
Schedule::command('orders:expire-pickups')->cron('3-59/5 * * * *')->withoutOverlapping();     // every 5 min at :03, :08 ... (B3 spread)

/*
| Test orders (30 Dec 2026, TestOrders): placed by a dashboard user through a payment contract in TEST mode. Cancelled by
| themselves two hours after they were placed (four when still unpaid), and their stock returned. No test order: one
| indexed read and nothing else.
*/
Schedule::command('orders:cancel-tests')->cron('2-59/10 * * * *')->withoutOverlapping();     // every 10 min at :02, :12 ... (B3 spread)

// The Morabaa connector does not exist yet, so the outbox is drained by a no-op consumer to keep
// the table bounded (study §4.2). The `mail` channel is deliberately never drained.
Schedule::command('integration:drain --channel=morabaa')->hourly()->withoutOverlapping();

/*
| Order e-mail (prerequisite (a), 2026-09-13). Sending is INLINE by default — the customer's
| confirmation arrives while they are still on the thank-you page — so on a healthy host this tick
| finds nothing due and costs one indexed query. It exists for the unhealthy one: a relay that
| refused, a network that blinked, a process killed mid-send. Every such message is a `pending`
| row with a backoff, and this is what retries it.
|
| `--reclaim` returns rows left `sending` by a killed process. `withoutOverlapping` because a
| tick that runs long must not be joined by the next one; the row CLAIM would refuse the double
| send anyway, which is the belt behind this brace.
|
| It rides the `schedule:run` entry wave 3 already needs for the cancellation reconciler, so
| switch night adds no new crontab line (§5.2.1).
*/
Schedule::command('mail:drain --reclaim')->everyMinute()->withoutOverlapping();

/*
| Bulk mail — restock alerts, and the re-engagement campaign (2026-10-01). Every five minutes,
| within the day's bulk budget only (MAIL_DAILY_CAP − MAIL_TRANSACTIONAL_RESERVE − sent today), so
| order mail above keeps its reserve. Stock alerts past keeping are pruned daily at 03:20, after
| the 03:00 backup.
*/
Schedule::command('bulk-mail:drain')->cron('2-59/5 * * * *')->withoutOverlapping();           // every 5 min at :02, :07 ... (B3), one minute after campaigns:dispatch
// the abandoned-cart e-mail (2026-11-24): hourly; nothing happens on a shop whose switch is off (the default)
Schedule::command('cart-reminders run')->hourlyAt(10)->withoutOverlapping();
// the e-mail campaigns (2026-11-24): every five minutes, ONE throttled batch per shop into the bulk outbox
Schedule::command('campaigns:dispatch')->cron('1-59/5 * * * *')->withoutOverlapping();        // every 5 min at :01, :06 ... (B3)
Schedule::command('stock-alerts:prune')->dailyAt('03:20');

/*
| The weekly re-engagement e-mail (2026-10-01): prices watched daily (so "unchanged for 14 days" is
| a fact), the run planned Monday 10:00 with the team's preview, and sent from the hourly tick once
| its 24 hours have passed — unless the storefront is paused on the dashboard by then.
*/
Schedule::command('reengagement prices')->dailyAt('02:45');
Schedule::command('reengagement plan')->timezone('Africa/Cairo')->weeklyOn(1, '10:00')->withoutOverlapping();   // Monday 10:00 CAIRO (B4)
Schedule::command('reengagement send')->hourly()->withoutOverlapping();

// The invariant that makes the ledger trustworthy: Σ quantity_delta = the stock column. Reports
// only; a re-base is a deliberate `--fix` run by a human who has read the drift.
Schedule::command('inventory:verify')->dailyAt('03:30');

/*
| Nightly database backup (wave 4D, developer decision 2026-09-15).
|
| 03:00, half an hour before `inventory:verify`, so a night that goes wrong leaves the dump taken
| BEFORE the verifier's findings rather than after them. It rides the same one-minute
| `schedule:run` cron entry as everything above, so switch night adds no crontab line.
|
| `withoutOverlapping` because a dump that runs long must not be joined by the next night's — two
| mysqldumps against one shared host is how a backup becomes the outage.
|
| NOT encrypted, by decision: a key in `.env` beside the dump on the same host protects nothing.
| The real controls are in the command — outside the web root, 0600, retention, and a log line
| every run so a silent failure is visible. See `CoreBackupCommand` and study §5.6.
*/
Schedule::command('core:backup --keep=7')->dailyAt('03:00')->withoutOverlapping();

/*
| Revoked-token housekeeping (M1t, storefront Phase 1, 2026-09-21).
|
| Daily at 03:15 — between the backup (03:00) and `inventory:verify` (03:30), so the night's dump
| is taken BEFORE this deletes anything and a mistake here is recoverable from it.
|
| A pruned row can never sign anybody out or back in: its token is already past `exp`, so the clock
| refuses it before revocation is consulted at all. Without the tick the table grows one row per
| sign-out for ever. It rides the same one-minute `schedule:run` entry as everything above.
*/
Schedule::command('tokens:prune')->dailyAt('03:15');

/*
| Guest carts (2026-09-28, C3). The legacy app pruned them; its cron line goes with the legacy site.
| 03:20 — after the backup (03:00), so a mistake is recoverable from that night's dump. Idle = no
| activity on the cart or any of its lines for 30 days; signed-in carts are never touched.
*/
Schedule::command('carts:prune')->dailyAt('03:20')->withoutOverlapping();

/*
| Meta Conversions API (B2, 2026-09-29): the card Purchase events. The payment callback sends each one
| right after its commit; this tick retries any Meta did not accept, with a backoff. Does nothing
| while META_CAPI_TOKEN is empty.
*/
Schedule::command('meta:drain')->everyMinute()->withoutOverlapping();

/*
| TikTok Events API (2026-11-28): Watchizer's CompletePayment and AddToCart. A request only QUEUES them; this tick is
| the only place they are sent, so TikTok can never slow a page, a cart or a payment callback. Does nothing while
| TIKTOK_EVENTS_TOKEN is empty.
*/
Schedule::command('tiktok:drain')->everyMinute()->withoutOverlapping();

/*
| The listing index (2026-09-28, CatalogWarmer). It lives 10 minutes (`compat.ttl.all_product`)
| and takes ~1 s to build; rebuilt every 5 it never expires under a shopper, and the stock it
| sorts by is never more than 5 minutes old. A write that makes it stale rebuilds it at once
| (`compat.warm_on_write`); this tick covers everything else. Same `schedule:run` entry.
*/
Schedule::command('catalog:warm')->cron('4-59/5 * * * *')->withoutOverlapping();              // every 5 min at :04, :09 ... (B3)

/*
| Expired cache files (2026-10-09, backlog C-GROW). Every version bump strands a whole storefront
| generation on disk, and Laravel's FileStore deletes an expired file only when its key is read —
| which an old generation's never is. This deletes files whose own expiry stamp is over an hour past
| (never a live-generation file; ExpiredCachePrune). Nightly at 03:33 while only Watchizer is warmed;
| HOURLY as soon as COMPAT_WARM_STOREFRONTS lists a second storefront, because a bump then writes
| ~8,740 files instead of ~978 (measured 2026-10-09) — the cadence follows the setting, so switching
| Brand Fashion's warm on cannot forget it. It CONTAINS the growth; the fix is narrower invalidation
| (backlog C-NARROW).
*/
$cachePrune = Schedule::command('cache:prune-expired --force')->withoutOverlapping();
count(config()->array('compat.warm_storefronts', [])) > 1 ? $cachePrune->hourlyAt(33) : $cachePrune->dailyAt('03:33');   // :33 (B3)

/*
| The Meta catalogue feeds (2026-10-10, config/feeds.php). Hourly at :40 — clear of the prune at :33 —
| each configured storefront's file is rewritten from the warm's listing index and chunked product
| reads, and replaced only when its content changed. The URL serves that file and never builds it, so
| a missed tick leaves the previous hour's feed in place. Meta's own scheduled fetch can be hourly.
*/
Schedule::command('feeds:meta')->hourlyAt(40)->withoutOverlapping();

/*
| The Google Merchant feeds (2026-11-11, D-9): the same lines as the Meta feed, renamed to Google's
| columns. Hourly at :45, after the Meta run, without overlapping. A storefront with no token: nothing.
*/
Schedule::command('feeds:google')->hourlyAt(45)->withoutOverlapping();
// THE AD CATALOG (2 Jan 2027): every minute, only what was asked for on its page or what a campaign's start or end made old
Schedule::command('feeds:due')->everyMinute()->withoutOverlapping();
// THE PUBLIC PRODUCT FEED (2026-11-17): read-only data for assistants, every active shop, linked from /llms.txt
Schedule::command('feeds:public')->hourlyAt(50)->withoutOverlapping();

/*
| IndexNow (SEO Phase 1, 2026-11-14): the addresses product, article and page-text saves queued, sent in batches every ten
| minutes. Nothing is sent until INDEXNOW_ENABLED=true (after go-live); until then the queue only fills.
*/
Schedule::command('indexnow:flush')->cron('1-59/10 * * * *')->withoutOverlapping();           // every 10 min at :01, :11 ... (B3)

// THE 404 MONITOR (SEO Phase 1, 2026-11-14): paths nobody asked for in 90 days leave the dashboard's list.
Schedule::command('seo:prune-not-found')->dailyAt('04:20')->withoutOverlapping();

// THE QUALITY GATE over page texts (SEO Phase 2, 2026-11-14): a landing page is indexed only once its copy passed in both
// languages; a saved text loses its verdict and is checked again here within the hour.
Schedule::command('seo:gate')->hourlyAt(37)->withoutOverlapping();   // :37 (B3); it flushes a shop only when a verdict changed there

// THE BLOG ENGINE (SEO Phase 3, 2026-11-14): scheduled articles go live when their time (UTC) comes, unless the shop's
// publishing is paused on the dashboard; failures are retried the next run and held after five.
Schedule::command('blog:publish-due')->cron('2-59/10 * * * *')->withoutOverlapping();         // every 10 min at :02, :12 ... (B3)
// LIVING ARTICLES (SEO Phase 3): every night the articles' data blocks are re-resolved; a real change dates and announces
// the article (at most 20 a shop a night), stale prose is flagged needs-update. 04:40, after the backup and the prunes.
Schedule::command('blog:refresh-blocks')->dailyAt('04:40')->withoutOverlapping();
// THE HEROES (2026-11-17): an article without a picture, or whose automatic hero's product has since been kept from
// search or removed, gets one by the rule (BlogHero); the team's choices and every valid hero are left as they are.
Schedule::command('blog:heroes --apply')->dailyAt('04:55')->withoutOverlapping();

// VERIFIED REVIEWS (SEO Phase 5): the review links of orders delivered a few days ago; e-mailed only while
// REVIEW_REQUESTS_ENABLED is on (the team can always send a link on WhatsApp from the Reviews screen).
Schedule::command('reviews:request')->timezone('Africa/Cairo')->dailyAt('09:05')->withoutOverlapping();   // 09:05 CAIRO (B4), clear of blog:week's 09:00 (B3)

// SEO MEASUREMENT AND SAFETY (SEO Phase 5): the daily safety check of automatic publishing (a short queue alerts; a sharp
// search fall pauses, once Search Console is connected) and the weekly report of every shop, Mondays.
Schedule::command('blog:safety')->timezone('Africa/Cairo')->dailyAt('08:30')->withoutOverlapping();   // 08:30 CAIRO (B4)
Schedule::command('seo:weekly-report')->timezone('Africa/Cairo')->weeklyOn(1, '07:07')->withoutOverlapping();   // Monday 07:07 CAIRO (B4; :07 = B3)
// QUICK WINS (2026-12-04): the searches each shop is shown for at positions 8 to 20, kept for the dashboard's home (the
// page itself never calls Google). Does nothing until Search Console is connected.
Schedule::command('seo:quick-wins')->dailyAt('06:40')->withoutOverlapping();
// CAIRO CLOCK (B4, 2026-12-06): the jobs whose time the TEAM reads - the review links (09:05), the re-engagement plan
// (Monday 10:00), the safety check (08:30), the weekly report (Monday 07:07), the week reminder (09:00) - run on the
// Cairo clock, summer time included. The night jobs (backup 03:00, the prunes, inventory:verify, the blog blocks and
// heroes, reengagement prices, quick-wins) stay on UTC: 05:00-07:00 in Cairo, still quiet, and nobody reads their minute.
// ARTICLES WEEK BY WEEK (Michael, 2026-11-14): on day 6 of a publishing week, a reminder when next week is not written.
Schedule::command('blog:week reminder')->timezone('Africa/Cairo')->dailyAt('09:00')->withoutOverlapping();

/*
| THE MODES (2026-12-04, App\Domain\Modes\Modes). Testing Mode pauses the jobs that change orders or stock or send a
| message; Emergency Mode pauses the expiry of unpaid online orders and the marketing messages. Which lines, exactly, is
| Modes::PAUSED - one list, read here for EVERY entry above, so a job added later is paused by adding its name there.
| A paused job is skipped, not queued: it runs at its next tick after the mode is off, and each of them is written to
| catch up (they work from what is due, not from the tick). Keep this block LAST.
*/
foreach (Schedule::events() as $event) {
    $event->skip(fn (): bool => \App\Domain\Modes\Modes::pausesScheduled((string) $event->command));
}
