<?php

namespace App\Console\Commands;

use App\Transform\LegacySource;
use App\Transform\Row;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * core:checksum — a content digest of the legacy set, the clean set, or both, plus one combined
 * sha1. Read-only. The rehearsal protocol uses it to prove that a run left every legacy table
 * byte-identical and that a second real run left every clean table byte-identical.
 *
 * Two methods, chosen per table:
 *
 *  • `CHECKSUM TABLE` for ordinary tables — fast, and stable for them.
 *  • an explicit column digest for tables carrying a GENERATED (virtual) column.
 *
 * The second method exists because rehearsal #2 caught `CHECKSUM TABLE` returning two different
 * values for `storefront_category_product` while its 928 rows were provably identical column by
 * column: the table gained a virtual column in M1d (`primary_guard`), and MariaDB's row-image
 * checksum follows the physical layout, which a rolled-back insert (every test suite run) leaves
 * different. A digest that reads the real columns in primary-key order cannot drift that way.
 */
final class CoreChecksumCommand extends Command
{
    protected $signature = 'core:checksum {--set=legacy : legacy | frozen | clean | all} {--json : machine-readable output}';

    protected $description = 'Content digest of the legacy and/or clean tables (read-only)';

    /**
     * The shared COMMERCE tables (study §2.6). They live in the legacy set for historical reasons
     * — the transform still writes none of them — but from wave 3 the CORE application writes
     * them: a cart, an order, an address or a payment status created through the compat layer
     * lands here, and `offers.stock` is decremented here by `InventoryService::adjustOffer()`.
     *
     * So "the legacy tables did not change" stopped being true for these six the moment the
     * checkout moved, and a rehearsal that runs the harness (which really places orders) must
     * compare the FROZEN set instead. `--set=legacy` still digests all 65 and is still what the
     * transform asserts before and after its own run.
     *
     * "Legacy" names the tables' origin, not a live application: the legacy app was retired on
     * 2026-09-29 and deleted from the server. These sets are core's data now; the harness that
     * moves the commerce set boots the repo copy of the old app locally (2026-10-12).
     *
     * @var list<string>
     */
    public const SHARED_COMMERCE_TABLES = [
        'addresses', 'carts', 'cart_items', 'orders', 'order_items', 'payment_statuses', 'offers',
        /*
         * Joined 2026-09-15, when the shipping screen was built (wave 4D). `shipping_cities` and
         * its translations were in the FROZEN set — the tables core promises never to write — and
         * that promise had to end the moment the dashboard became the only editor of the delivery
         * price. Listing them here is the honest bookkeeping, not a loosening: a table core writes
         * cannot also be a table whose digest is asserted unchanged end to end.
         */
        'shipping_cities', 'shipping_city_translations',
        /*
         * `users` JOINED 2026-09-21, storefront Phase 1.
         *
         * Core wrote nothing here until the dashboard was given two operations (AGENTS §2.18), and
         * even then a dashboard login/logout left the table byte-identical — which is why it could
         * stay in the FROZEN set while `DashboardAccounts` was the only writer. Phase 1 ends that:
         * customers register, edit their own details and change their own passwords through core,
         * so the table now moves in normal use, on the busiest path the application has.
         *
         * Leaving it frozen would mean a rehearsal reporting a successful registration as a broken
         * invariant, which is how a real alarm gets trained away. The discipline moves with it:
         * every write goes through `App\Domain\Access\UserWrites`, whose `REASONS` constant names
         * each permitted operation and is measured against the code by `UserWritesTest`.
         */
        'users',
    ];

    /** @var list<string> */
    /**
     * Core-owned tables whose content is AUTHORED IN THE DASHBOARD, not produced by the transform.
     *
     * **These are never dropped.** Switch night's drop-and-rebuild (study §3.4 step 3b) exists to
     * throw away transform OUTPUT and rebuild it from legacy; a row a human typed into the
     * dashboard has no legacy source to rebuild from, so dropping it is pure data loss at the worst
     * possible moment. Wave 4A found this the hard way: `storefronts` was in the drop list, so the
     * storefront-settings screen's every save — name, domain, locales, currency, settings JSON, the
     * per-storefront logo — would have vanished on the night the team went live.
     *
     * The rule this list encodes (AGENTS §2.20, decided 2026-09-11): **if the dashboard authors it,
     * it is not in the drop list.** That covers `storefronts` and `storefront_banners` today,
     * `core_user_roles` (which would have locked every administrator out), and the payment
     * provider/method tables when 4C builds them (§3.9.1).
     *
     * `storefronts` is the one table BOTH sides touch: the transform `ensure()`s row 1 exists so a
     * fresh install has a storefront, and the dashboard owns its columns afterwards — which is why
     * `StorefrontSeeder::ensure()` is insert-only for those columns (§2.9.6).
     *
     * @var list<string>
     */
    public const DASHBOARD_TABLES = [
        'storefronts', 'storefront_banners', 'core_user_roles',
        /*
         * The payments seam joins this list in wave 4C (AGENTS §2.20, study §3.9).
         *
         * These three tables hold something no transform can regenerate: the merchant's CONTRACTS
         * — encrypted credentials, integration ids, the labels the customer reads and the order the
         * admin dragged them into. Dropping them on switch night would take the storefront's
         * ability to accept money with it, and re-entering credentials at 02:00 from a portal
         * nobody is logged into is not a recovery plan. They are authored in the dashboard and
         * only in the dashboard, so they belong beside `storefronts` and `core_user_roles` rather
         * than beside transform output.
         */
        'storefront_payment_providers', 'storefront_payment_methods',
        'storefront_payment_method_translations',
        /*
         * The storefront's MAILBOX (W3, 2026-10-13): the SMTP contract with the encrypted password,
         * the envelope, the per-mailbox budget and the order recipients. Dashboard-authored, no
         * legacy source — the same argument as the payment contract above it.
         */
        'storefront_mailboxes',
        // An unresolved money finding must not be erased by a rebuild (review 🔴-1): it is the
        // record that a callback needs a human, and switch night drops and rebuilds everything
        // in CLEAN_TABLES.
        'payment_reconciliation_findings',
        /*
         * Promotions join the list in wave 4D (M1l, study §3.16.9 resolution 🔴-3).
         *
         * A rule, its storefronts, its conditions, its rewards and its skip counters are all typed
         * by an admin and have no legacy source, so a rebuild would delete a promotion the shop is
         * running — and `promotion_rule_id` on the order lines it already granted would point at
         * nothing. `promotion_rule_skips` is here for the same reason in a weaker form: the count
         * of times a gift was missed is evidence about the shop's stocking, not transform output.
         */
        'promotion_rules', 'promotion_rule_storefront', 'promotion_rule_conditions',
        'promotion_rule_rewards', 'promotion_rule_skips',
        /*
         * What a MONEY reward took off an order, and which rule took it (M1r, wave 4D).
         *
         * On the list for the same reason as the rules above it, and one more: it describes an
         * ORDER. Orders are legacy rows a rebuild never touches, so a discount record dropped on
         * switch night would leave those orders permanently unexplained — an order whose lines sum
         * to 500 and whose total reads 475, with nothing left to say why.
         */
        'promotion_order_discounts',
        // M1u (2026-10-30): which items a rule targets, its redemptions (usage limits) and the discount per order line —
        // typed by an admin or describing an order, so preserved for the same reasons as the rows above
        'promotion_rule_scopes', 'promotion_redemptions', 'promotion_order_discount_lines',
        // M1v (2026-10-30): a bulk price change and the price each product had, so the batch can be undone
        'core_price_batches', 'core_price_batch_items',
        // M1y (2026-10-30): the brand and category pages' texts, typed in the dashboard and keyed by slug/path so the
        // switch-night rebuild of the brand and category tables cannot touch them
        'core_seo_texts',
        // 2026-11-05 (the twelve updates): the timed campaigns and their products with the start quantities the
        // progress bar is computed from (Part 2), and each payment method's badge picture (Part 7) — typed and
        // uploaded in the dashboard, no legacy source; a recorded start quantity can never be reconstructed
        'storefront_campaigns', 'storefront_campaign_products', 'storefront_payment_badges',
        /*
         * Since 2026-11-07: `storefront_wheel_spins` — every spin of the wheel: the phone it was played with, the
         * prize, the single-use code, the order that used it. Written by SHOPPERS, with no source anywhere else; a
         * rebuild that dropped it would void every code a customer is holding. And since 2026-11-08
         * `storefront_wheel_prizes` — the segments the team authors on the dashboard (label, type, value, odds, colour).
         */
        'storefront_wheel_spins', 'storefront_wheel_prizes', 'storefront_wheel_referrals',
        /*
         * Since 2026-11-14 (click & collect): `storefront_pickup_stores` — the stores the team authors per storefront; and
         * `order_pickups` — each pickup order's reservation: the store as the customer was told, the code, the promised
         * ready window and every step's time. A rebuild must not erase a promise made to a customer.
         */
        'storefront_pickup_stores', 'order_pickups',
        /*
         * The operator's own dashboard preferences (M1m, wave 4D).
         *
         * Small, and on the list for the same reason as everything above it: a human typed it and
         * no transform can regenerate it. Losing it on switch night would only revert everyone's
         * dashboard to Arabic — but §2.20 draws the line at "authored in the dashboard", not at
         * "important enough to miss", and the day this table grows a second column that line will
         * already be in the right place.
         */
        'core_user_preferences',
        /*
         * The activity log (M1o, wave 4D).
         *
         * A record of what HUMANS did. No transform can regenerate a line of it, and a rebuild that
         * erased it would erase the history of the rebuild itself — including who changed the price
         * that somebody is asking about. It is the one table here whose value is entirely in being
         * old, so it is the last one that may ever be dropped.
         */
        'core_activity_log',
        /*
         * Articles join the list in wave 4D (item 14, developer 2026-09-18).
         *
         * An admin types every word, the legacy `blogs` tables are empty and have no slug, no
         * published flag and no SEO fields, and no transform reads or writes these. A rebuild that
         * dropped them would delete the shop's articles and the URLs they are published under.
         */
        'core_blogs', 'core_blog_translations',
        /*
         * Revoked customer tokens (M1t, storefront Phase 1, 2026-09-21).
         *
         * The odd one out by NAME — no human types a row here — and squarely inside the line this
         * list actually draws, which is "no transform can regenerate it". `payment_reconciliation_
         * findings` and `core_activity_log` are here on the same footing. Dropping this table on
         * switch night would sign every signed-out customer back in, quietly, for up to thirty days.
         */
        'core_revoked_tokens',
        /*
         * Password-reset tokens (M1u, storefront Phase 1, 2026-09-21).
         *
         * On the list for its FUNCTION rather than its value: this list is what
         * `RebuildSurvivesTest` reads to require a `hasTable` guard on every table that
         * survives `core:drop-clean`, and this one does. The rows themselves are genuinely
         * disposable — a token lives sixty minutes — and saying so is better than inventing
         * an importance the table does not have.
         */
        'core_password_resets',
        /*
         * Per-customer token epochs — "log out everywhere" (M1v, 2026-09-22).
         *
         * Here for the same reason as `core_revoked_tokens`, one level wider: dropping this
         * would silently RE-VALIDATE every token a customer had invalidated, including the
         * ones a password reset was performed to kill.
         */
        'core_user_token_epochs',
        /*
         * Social identities (M1w, 2026-09-22) — which Google account belongs to which shop
         * account. No legacy source once core owns the mapping, and dropping it would
         * disconnect every social login at once.
         */
        'core_social_identities',
        /*
         * Order signals (M1x, B2, 2026-09-29) — the shopper's browser at `add_order`, which the
         * card Purchase sent from the payment callback needs. Describes orders; no legacy source.
         */
        'core_order_signals',
        /*
         * Home-page rails (M1y, C-1 stage 4 slice C, 2026-09-29) — which rails the home page shows,
         * in what order, with what titles. Authored in the dashboard; no legacy source.
         */
        'storefront_home_rails',
        /*
         * Stock alerts and the daily mail count (M1z, 2026-10-01) — shoppers' "e-mail me when it's
         * back" requests, and how many messages went out today (it paces bulk mail so transactional
         * mail keeps its reserve). No legacy source for either.
         */
        'core_stock_alerts', 'core_mail_daily',
        /*
         * The weekly re-engagement e-mail (M2a, 2026-10-01): the last-seen core owns, the price-age
         * watch, unsubscribes (honoured forever), the per-storefront pause/audience switch, and
         * each run with who got which products. None has a legacy source.
         */
        'core_customer_seen', 'core_price_watch', 'core_marketing_optouts',
        'core_reengagement_settings', 'core_reengagement_runs', 'core_reengagement_sends',
        /*
         * Verified reviews (SEO Phase 5, 2026-11-14): the request per delivered order (its hashed link) and what the
         * customer wrote, with the photos and the team's approval. Written by customers and the team; no transform can
         * regenerate a word of it.
         */
        'review_requests', 'product_reviews',
        // the scans of each branch's in-store review address (2026-11-17): counted from visitors, no other source
        'storefront_review_scans',
        /*
         * The abandoned-cart e-mail and the e-mail campaigns (2026-11-24): personal codes, unsubscribe links, the per-shop
         * settings, the guests' checkout e-mails, the reminders sent, the campaigns with their recipients, and uploaded
         * lists. Written by the team, the shops and their customers; no legacy source.
         */
        'core_personal_codes', 'core_unsubscribe_links', 'core_cart_reminder_settings', 'core_checkout_contacts', 'core_cart_reminders',
        'core_email_campaigns', 'core_email_campaign_recipients', 'core_email_lists', 'core_email_list_rows',
        /*
         * The Christmas release (2026-11-29). Each shop's season, chosen by the developer on the Seasons page: dropping
         * it would switch a running season off on switch night.
         */
        'storefront_seasons',
        // Cart add-ons (2026-11-29): the team's add-ons, the carts' ticks, and each order's own copy of what it was
        // charged for - dropping order_addons would turn a paid gift wrap into an unexplained delivery figure.
        'storefront_addons', 'storefront_addon_choices', 'order_addons',
        // The gift guide (2026-11-29): its tiles and the team's gift picks.
        'storefront_gift_tiles', 'storefront_gift_picks',
        // The gift offer (29 Dec 2026): each shop's offer, the carts' chosen perfume, and each order's gift-to-watch link.
        'storefront_gift_offers', 'storefront_gift_choices', 'storefront_gift_unit_choices', 'order_gifts',
        // Pickups awaiting confirmation (29 Dec 2026): each new pay-at-store pickup's confirmation state.
        'pickup_checks',
        // Product groups (2 Jan 2027): the groups, their products and their address on each shop, made on the Variants page.
        'catalog_product_groups', 'catalog_product_group_members', 'storefront_product_groups',
        // The ad catalog (2 Jan 2027): its choices, rules, search-rule switch and build history.
        'storefront_ad_catalog_items', 'storefront_ad_catalog_rules', 'storefront_ad_catalog_builds', 'storefront_ad_catalog_settings',
    ];

    /**
     * Every table core owns: transform output PLUS dashboard-authored. This is the set for
     * "may core write this?" and for a digest that covers the whole clean side.
     *
     * @var list<string>
     */
    public const CORE_TABLES = [...self::CLEAN_TABLES, ...self::DASHBOARD_TABLES];

    /**
     * Transform OUTPUT — the tables §3.4 step 3b drops and rebuilds. Dashboard-authored tables are
     * deliberately absent; see {@see self::DASHBOARD_TABLES}.
     *
     * @var list<string>
     */
    public const CLEAN_TABLES = [
        'catalog_brands', 'catalog_brand_translations', 'catalog_grades', 'catalog_grade_translations',
        'catalog_colors', 'catalog_color_translations', 'catalog_sizes', 'catalog_size_translations',
        'catalog_units', 'catalog_unit_translations', 'catalog_materials', 'catalog_material_translations',
        'catalog_shapes', 'catalog_shape_translations', 'catalog_movement_types', 'catalog_movement_type_translations',
        'catalog_closure_types', 'catalog_closure_type_translations', 'catalog_display_types', 'catalog_display_type_translations',
        'catalog_features', 'catalog_feature_translations', 'catalog_genders', 'catalog_gender_translations',
        'catalog_products', 'catalog_product_translations', 'catalog_product_watch_specs', 'catalog_product_images',
        'catalog_product_feature', 'catalog_product_gender', 'catalog_product_color', 'catalog_product_variants',
        'catalog_product_search', 'storefront_product', 'storefront_categories',
        'storefront_category_translations', 'storefront_category_product', 'storefront_redirects',
        'inventory_movements', 'integration_outbox', 'core_transform_id_map',
    ];

    public function handle(): int
    {
        $set = $this->option('set');
        $set = is_string($set) ? $set : 'legacy';
        $tables = match ($set) {
            'legacy' => LegacySource::TABLES,
            'frozen' => self::frozenTables(),
            'clean' => self::CORE_TABLES,
            'transform' => self::CLEAN_TABLES,
            'dashboard' => self::DASHBOARD_TABLES,
            'all' => array_merge(LegacySource::TABLES, self::CORE_TABLES),
            default => null,
        };
        if ($tables === null) {
            $this->error("--set must be legacy, frozen, clean, transform, dashboard or all (got [$set]).");

            return self::INVALID;
        }

        $result = self::compute($tables);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->table(['table', 'rows', 'checksum', 'method'], array_map(fn (array $r) => [$r['table'], $r['rows'], $r['checksum'], $r['method']], $result['tables']));
        $this->info("combined sha1 ({$set}, ".count($tables).' tables): '.$result['digest']);

        return self::SUCCESS;
    }

    /**
     * The legacy tables NOTHING in core may write: the 65 minus the shared commerce ones. This
     * is the set a rehearsal asserts unchanged end to end once the run includes a harness pass.
     *
     * @return list<string>
     */
    public static function frozenTables(): array
    {
        return array_values(array_diff(LegacySource::TABLES, self::SHARED_COMMERCE_TABLES));
    }

    /**
     * @param  list<string>  $tables
     * @return array{digest: string, tables: list<array{table: string, rows: int, checksum: string, method: string}>}
     */
    public static function compute(array $tables): array
    {
        $db = DB::connection();
        $generated = self::generatedColumnTables($db, $tables);
        $rows = [];
        $parts = [];
        foreach ($tables as $table) {
            $name = str_replace('`', '', $table);
            $count = Row::int((object) ['n' => $db->table($table)->count()], 'n');
            if (isset($generated[$name])) {
                $checksum = 'md5:'.self::columnDigest($db, $name, $generated[$name]);
                $method = 'columns';
            } else {
                $row = $db->selectOne('CHECKSUM TABLE `'.$name.'`');
                $checksum = is_object($row) && property_exists($row, 'Checksum') && is_scalar($row->Checksum) ? (string) $row->Checksum : 'n/a';
                $method = 'CHECKSUM TABLE';
            }
            $rows[] = ['table' => $table, 'rows' => $count, 'checksum' => $checksum, 'method' => $method];
            $parts[] = "$table:$count:$checksum";
        }

        return ['digest' => sha1(implode('|', $parts)), 'tables' => $rows];
    }

    /**
     * Tables (of the given set) that carry at least one GENERATED column, mapped to their REAL
     * columns in ordinal order. A generated column is a pure function of the real ones, so
     * leaving it out loses nothing and removes the storage-layout sensitivity.
     *
     * @param  list<string>  $tables
     * @return array<string, list<string>>
     */
    private static function generatedColumnTables(Connection $db, array $tables): array
    {
        if ($tables === []) {
            return [];
        }
        $names = array_values(array_unique(array_map(fn (string $t) => str_replace('`', '', $t), $tables)));
        $rows = $db->table('information_schema.COLUMNS')
            ->select(['TABLE_NAME', 'COLUMN_NAME', 'EXTRA', 'ORDINAL_POSITION'])
            ->where('TABLE_SCHEMA', $db->getDatabaseName())
            ->whereIn('TABLE_NAME', $names)
            ->orderBy('TABLE_NAME')->orderBy('ORDINAL_POSITION')
            ->get();

        $real = [];
        $hasGenerated = [];
        foreach ($rows as $row) {
            $table = Row::str($row, 'TABLE_NAME');
            $column = Row::str($row, 'COLUMN_NAME');
            if (str_contains(strtoupper(Row::nstr($row, 'EXTRA') ?? ''), 'GENERATED')) {
                $hasGenerated[$table] = true;

                continue;
            }
            $real[$table][] = $column;
        }

        $out = [];
        foreach (array_keys($hasGenerated) as $table) {
            $out[$table] = $real[$table] ?? [];
        }

        return $out;
    }

    /**
     * md5 of every row's real columns, in primary-key order (falling back to every column when a
     * table has no primary key). Streamed with a cursor and hashed incrementally, so the digest
     * costs one pass and no memory, and does not depend on GROUP_CONCAT limits.
     *
     * @param  list<string>  $columns
     */
    private static function columnDigest(Connection $db, string $table, array $columns): string
    {
        if ($columns === []) {
            return md5('');
        }
        $order = self::primaryKeyColumns($db, $table);
        $order = $order === [] ? $columns : $order;

        $query = $db->table($table)->select($columns);
        foreach ($order as $column) {
            $query->orderBy($column);
        }

        $hash = hash_init('md5');
        foreach ($query->cursor() as $row) {
            $values = [];
            foreach ($columns as $column) {
                $value = property_exists($row, $column) ? $row->{$column} : null;
                $values[] = $value === null ? "\0NULL" : (is_scalar($value) ? (string) $value : '?');
            }
            hash_update($hash, implode("\x1f", $values)."\x1e");
        }

        return hash_final($hash);
    }

    /** @return list<string> */
    private static function primaryKeyColumns(Connection $db, string $table): array
    {
        $rows = $db->table('information_schema.STATISTICS')
            ->select(['COLUMN_NAME'])
            ->where('TABLE_SCHEMA', $db->getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', 'PRIMARY')
            ->orderBy('SEQ_IN_INDEX')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = Row::str($row, 'COLUMN_NAME');
        }

        return $out;
    }
}
