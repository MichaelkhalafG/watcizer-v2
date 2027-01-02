<?php

use App\Console\Commands\CoreChecksumCommand;
use App\Models\Storefront\Storefront;
use Database\Seeders\StorefrontSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\LedgerState;
use Tests\Support\Scratch;

/*
 * The rule the 2026-09-11 decision settled (AGENTS §2.20): a table whose content is AUTHORED IN
 * THE DASHBOARD is never in the drop list.
 *
 * Switch night's drop-and-rebuild exists to throw away transform OUTPUT and rebuild it from
 * legacy. A row a human typed has no legacy source, so dropping it is data loss — and it would
 * happen at the worst possible moment, on the night the team goes live.
 *
 * Wave 4A found both halves of this the hard way, and both halves are pinned below: the DROP
 * (`storefronts` was in the list) and the OVERWRITE (`StorefrontSeeder::ensure()` rewrote every
 * column on every transform run, so the settings screen's saves would have been reverted by the
 * next rehearsal even without a drop).
 */

it('keeps every dashboard-authored table out of the drop list', function () {
    // `toContain($needle, $more)` takes MORE NEEDLES, never a message. Under `->not->` the
    // original assertion happened to stay correct (it asserted the absence of both the table AND
    // the sentence, and the table is the one that matters), but it read as a message and was not
    // one — corrected 2026-09-11 while auditing the same trap in wave 4B.
    //
    // It is written as an INTERSECTION rather than a loop of `in_array` for two reasons: it names
    // every offender at once instead of stopping at the first, and a per-table `in_array` over two
    // constant lists is something PHPStan can answer at analysis time, which made it report the
    // assertion as impossible — a test whose result the analyser already knows is not a test.
    $overlap = array_values(array_intersect(
        CoreChecksumCommand::DASHBOARD_TABLES,
        CoreChecksumCommand::CLEAN_TABLES,
    ));

    expect($overlap)->toBe(
        [],
        'these tables are authored in the dashboard: dropping them on switch night destroys human work — '
        .implode(', ', $overlap),
    );
});

it('names EVERY table the dashboard authors, in order, so adding one is a deliberate edit', function () {
    /*
     * A change to this list is a decision, so it fails a test rather than passing silently — which
     * is exactly what happened on 2026-09-13 when the findings table was added.
     *
     * Wave 4C added the three payments tables (§3.9.1): they hold the merchant's CONTRACTS —
     * encrypted credentials, integration ids, customer-facing labels and the order the admin
     * dragged them into — and no transform can regenerate any of it. Dropping them on switch
     * night would take the storefront's ability to take money with it.
     *
     * The review's 🔴-1 added `payment_reconciliation_findings` for the same reason in a different
     * currency: an unresolved finding is the record that a callback and an order disagree about
     * MONEY and that nobody has judged it yet. A rebuild that erased it would erase the only
     * evidence that a refund, a double charge or a decline-after-payment ever arrived.
     */
    /*
     * Fourteen since M1o (2026-09-15): `core_activity_log` — who changed what, and what it was
     * before. It is the one table on this list whose entire value is in being OLD, so it is the
     * last one that may ever be dropped: a rebuild that erased it would erase the history of the
     * rebuild itself, including the answer to whatever question prompted somebody to look.
     *
     * Thirteen since M1m (2026-09-14): `core_user_preferences` — the dashboard language an
     * operator chose. It is the smallest row on this list and it is here for the same reason as
     * the largest: a human typed it and no transform can regenerate it.
     *
     * Twelve since wave 4D (M1l): the five promotion tables joined the list on 2026-09-13
     * (study §3.16.9 resolution 🔴-3). A rule, its storefronts, its conditions, its rewards and
     * its skip counters are all typed by an admin and have no legacy source, so a rebuild would
     * delete a promotion the shop is running — and the `promotion_rule_id` on the order lines it
     * already granted would point at nothing.
     *
     * FIFTEEN since M1r added `promotion_order_discounts` — what a money reward took off an order
     * and which rule took it. It is on the list for the reasons above and one more: it describes an
     * ORDER, and orders are legacy rows a rebuild never touches. Dropping the discount record would
     * leave those orders permanently unexplained — a total of 475 against lines of 500, with
     * nothing left to say why.
     *
     * The list is pinned BY NAME on purpose: adding a table here must be a deliberate edit to this
     * assertion, because the alternative is a table quietly joining the never-dropped set and
     * nobody noticing until switch night proves it should not have.
     */
    expect(CoreChecksumCommand::DASHBOARD_TABLES)->toBe([
        'storefronts', 'storefront_banners', 'core_user_roles',
        'storefront_payment_providers', 'storefront_payment_methods',
        'storefront_payment_method_translations',
        /*
         * THIRTY-ONE since M2f (W3, 2026-10-13): `storefront_mailboxes` — the SMTP contract with the
         * encrypted password, the envelope, the per-mailbox budget, the order recipients. Beside the
         * payment contract, which it argues from.
         */
        'storefront_mailboxes',
        'payment_reconciliation_findings',
        'promotion_rules', 'promotion_rule_storefront', 'promotion_rule_conditions',
        'promotion_rule_rewards', 'promotion_rule_skips',
        'promotion_order_discounts',
        'promotion_rule_scopes', 'promotion_redemptions', 'promotion_order_discount_lines',
        'core_price_batches', 'core_price_batch_items',
        'core_seo_texts',
        /*
         * Since 2026-11-05 (the twelve updates): `storefront_campaigns` + `storefront_campaign_products` — a timed
         * campaign and its selection with the STARTING stock of each product, recorded once when the sale goes
         * live; the progress bar is computed from it and nothing can reconstruct it afterwards. And
         * `storefront_payment_badges` — the picture the team uploaded for each payment method.
         */
        'storefront_campaigns', 'storefront_campaign_products', 'storefront_payment_badges',
        // Since 2026-11-07: the wheel's spins — a shopper's code and the order that used it; nothing can rebuild them.
        // Since 2026-11-08: the wheel's prizes — typed on the dashboard.
        'storefront_wheel_spins', 'storefront_wheel_prizes', 'storefront_wheel_referrals',
        // Since 2026-11-14 (click & collect): the stores the team authors, and each pickup order's reservation.
        'storefront_pickup_stores', 'order_pickups',
        'core_user_preferences',
        'core_activity_log',
        // Articles join the list in item 14 (2026-09-18). Core-owned because the legacy
        // `blogs` tables are empty and carry no slug, no published flag and no SEO fields —
        // and a rebuild that dropped these would delete the shop's writing.
        'core_blogs', 'core_blog_translations',
        /*
         * SEVENTEEN since M1t (storefront Phase 1, 2026-09-21): `core_revoked_tokens`.
         *
         * Nobody types a row here, so it reads as the odd one out — but the line this list draws
         * is "no transform can regenerate it", which is why the reconciliation findings and the
         * activity log are already on it. A revocation has no legacy source. Dropping the table
         * would sign every signed-out customer back in, silently, for the rest of their token's
         * thirty days, and the only symptom would be a session nobody can explain.
         */
        'core_revoked_tokens',
        /*
         * EIGHTEEN since M1u (storefront Phase 1, 2026-09-21): `core_password_resets`.
         *
         * Here for its FUNCTION, not its value — this list is what `RebuildSurvivesTest`
         * reads to require a `hasTable` guard on every table that survives the drop, and a
         * bare `Schema::create` would kill switch night's `migrate` step. The rows are
         * disposable: a reset token lives sixty minutes and the worst case is a customer
         * asking for another link.
         */
        'core_password_resets',
        /*
         * NINETEEN since M1v (2026-09-22): `core_user_token_epochs`, the "log out
         * everywhere" record. Dropping it would re-validate every token a customer had
         * invalidated — including the ones a password reset existed to kill.
         */
        'core_user_token_epochs',
        /*
         * TWENTY since M1w (2026-09-22): `core_social_identities`. The mapping from a
         * provider account to a shop account has no legacy source once core owns it, and a
         * rebuild that dropped it would disconnect every social login at once.
         */
        'core_social_identities',
        /*
         * TWENTY-ONE since M1x (B2, 2026-09-29): `core_order_signals` — the shopper's browser
         * (user agent, IP, Meta's browser ids) at `add_order`, which the card `Purchase` sent from
         * the payment callback needs and cannot get anywhere else. It describes ORDERS, which a
         * rebuild never touches; dropping it would strip every unpaid card order of its signals.
         */
        'core_order_signals',
        /*
         * TWENTY-TWO since M1y (C-1 stage 4 slice C, 2026-09-29): `storefront_home_rails` — the
         * home page's rails and their order, set from the dashboard. A rebuild that dropped it
         * would put the home page back to whatever the seed says and lose every edit.
         */
        'storefront_home_rails',
        /*
         * TWENTY-FOUR since M1z (2026-10-01): `core_stock_alerts` (shoppers waiting for a product to
         * come back) and `core_mail_daily` (today's mail count, which paces bulk mail). Dropping the
         * first would silently forget everyone who asked to be told.
         */
        'core_stock_alerts', 'core_mail_daily',
        /*
         * THIRTY since M2a (2026-10-01): the re-engagement e-mail's six tables. Dropping
         * `core_marketing_optouts` would mail people who unsubscribed — the one thing it must never do.
         */
        'core_customer_seen', 'core_price_watch', 'core_marketing_optouts',
        'core_reengagement_settings', 'core_reengagement_runs', 'core_reengagement_sends',
        /*
         * Verified reviews (SEO Phase 5, 2026-11-14): `review_requests` and `product_reviews`. Customers wrote them; a
         * rebuild that dropped them would delete every review and the link of every request still open.
         */
        'review_requests', 'product_reviews',
        // each branch's in-store review scans (2026-11-17, release part 3)
        'storefront_review_scans',
        /*
         * The abandoned-cart e-mail and the e-mail campaigns (2026-11-24): nine tables. Dropping `core_personal_codes`
         * would let a used code work again; dropping the reminders would e-mail the same cart twice.
         */
        'core_personal_codes', 'core_unsubscribe_links', 'core_cart_reminder_settings', 'core_checkout_contacts', 'core_cart_reminders',
        'core_email_campaigns', 'core_email_campaign_recipients', 'core_email_lists', 'core_email_list_rows',
        // The Christmas release (2026-11-29): each shop's season. Dropping it would switch a running season off.
        'storefront_seasons',
        // Cart add-ons (2026-11-29): order_addons is each order's own copy of what it was charged for.
        'storefront_addons', 'storefront_addon_choices', 'order_addons',
        // The gift guide (2026-11-29): its tiles and the team's gift picks.
        'storefront_gift_tiles', 'storefront_gift_picks',
        // The gift offer (29 Dec 2026): the offers, the carts' choices, each order's gift-to-watch link.
        'storefront_gift_offers', 'storefront_gift_choices', 'storefront_gift_unit_choices', 'order_gifts',
        // Pickups awaiting confirmation (29 Dec 2026): dropping it would leave unconfirmed pickups open for ever.
        'pickup_checks',
        // Product groups and the ad catalog (2 Jan 2027): a rebuild would unlink every group and forget what ads may show.
        'catalog_product_groups', 'catalog_product_group_members', 'storefront_product_groups',
        'storefront_ad_catalog_items', 'storefront_ad_catalog_rules', 'storefront_ad_catalog_builds', 'storefront_ad_catalog_settings',
    ]);

    foreach (CoreChecksumCommand::DASHBOARD_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeTrue("{$table} does not exist, so the exclusion above is about nothing");
    }
});

it('still covers dashboard tables in the core digest, so a silent change is visible', function () {
    // Excluded from the DROP list, not from the CHECKSUM: a rehearsal must still be able to see
    // that something changed on the clean side.
    foreach (CoreChecksumCommand::DASHBOARD_TABLES as $table) {
        expect(CoreChecksumCommand::CORE_TABLES)->toContain($table);
    }
    foreach (CoreChecksumCommand::CLEAN_TABLES as $table) {
        expect(CoreChecksumCommand::CORE_TABLES)->toContain($table);
    }

    expect(CoreChecksumCommand::compute(CoreChecksumCommand::DASHBOARD_TABLES)['digest'])->toBeString();
});

it('does NOT overwrite dashboard-owned storefront columns when the transform ensures the row', function () {
    $storefront = Storefront::query()->findOrFail(Storefront::WATCHIZER_ID);
    $storefront->forceFill([
        'name' => 'Watchizer — edited in the dashboard',
        'domain' => 'edited.example',
        'currency' => 'USD',
        'locales' => ['ar'],
        'default_locale' => 'ar',
        'is_active' => false,
    ])->save();

    // What step 14 does on every run.
    StorefrontSeeder::ensure(StorefrontSeeder::WATCHIZER);

    $after = Storefront::query()->findOrFail(Storefront::WATCHIZER_ID);
    expect($after->name)->toBe('Watchizer — edited in the dashboard')
        ->and($after->domain)->toBe('edited.example')
        ->and($after->currency)->toBe('USD')
        ->and($after->locales)->toBe(['ar'])
        ->and($after->is_active)->toBeFalse();
});

it('still INSERTS storefront 1 on a fresh install, at its deterministic id', function () {
    // The other half of insert-only: skipping the update must not skip the insert. Deleting the
    // row inside this transaction simulates a fresh install (FKs to it are re-pointed by M2 and
    // nothing references it in the rows we touch here).
    DB::table('storefront_product')->where('storefront_id', Storefront::WATCHIZER_ID)->delete();
    DB::table('storefront_category_product')->where('storefront_id', Storefront::WATCHIZER_ID)->delete();
    DB::table('storefront_categories')->where('storefront_id', Storefront::WATCHIZER_ID)->delete();
    DB::table('storefront_redirects')->where('storefront_id', Storefront::WATCHIZER_ID)->delete();
    DB::table('core_user_roles')->whereNotNull('storefront_id')->delete();
    DB::table('storefronts')->where('id', Storefront::WATCHIZER_ID)->delete();
    // Storefront 1 only: Brand Fashion (id 2) is seeded too and is not what this test is about.
    expect(Storefront::query()->whereKey(Storefront::WATCHIZER_ID)->count())->toBe(0);

    $created = StorefrontSeeder::ensure(StorefrontSeeder::WATCHIZER);

    expect($created->id)->toBe(Storefront::WATCHIZER_ID)
        ->and($created->code)->toBe('watchizer')
        ->and($created->currency)->toBe('EGP')
        ->and($created->is_active)->toBeTrue();
});

it('runs the transform with storefronts preserved: the row survives and reconciliation passes', function () {
    LedgerState::skipIfDirty();

    $storefront = Storefront::query()->findOrFail(Storefront::WATCHIZER_ID);
    $storefront->forceFill(['name' => 'Edited before the transform'])->save();

    expect(Artisan::call('core:transform', ['--force' => true, '--output' => Scratch::dir('dashboard-tables')]))->toBe(0);

    expect(Artisan::output())->toContain('ALL COUNTS RECONCILE')
        ->and(Storefront::query()->findOrFail(Storefront::WATCHIZER_ID)->name)->toBe('Edited before the transform');
});
