<?php

namespace App\Domain\Catalog;

use App\Domain\Activity\ActivityLog;
use App\Domain\Seo\IndexNow;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * THE TRASH (Michael, 12 Dec 2026): the deleted products, and the one way out of the catalogue for good.
 *
 * A delete is the soft delete it always was ({@see ProductWriter::archive()}): the row stays, order lines, the stock
 * ledger and the legacy id map keep pointing at it, and a restore brings it back. A PERMANENT delete removes the row
 * and what is only the product's own (its texts, pictures, specs, variants, shop placements - the foreign keys
 * cascade), and it is refused while anything else still points at it: an order line above all (Michael's rule: only a
 * product that has never been in any order), and also the stock ledger, a cart, a campaign, a promotion rule, a
 * price batch, a banner, a gift pick, a wheel prize or spin, an offer, a home rail, a mail campaign. Removing any of
 * those would change money or customer data, so the answer is a refusal that names what holds it - never a delete
 * that takes them with it. Customer reviews (product_ratings) hold it too: they are not the team's to throw away.
 */
final class ProductTrash
{
    /** @var array<string, bool> the columns has() has looked up */
    private static array $columns = [];

    /** table => column, a plain product id (a row there blocks the permanent delete) */
    public const BLOCKING = [
        'order_items' => 'product_id',
        'promotion_order_discount_lines' => 'product_id',
        'inventory_movements' => 'product_id',
        'cart_items' => 'product_id',
        'storefront_campaign_products' => 'product_id',
        'promotion_rule_conditions' => 'product_id',
        'promotion_rule_rewards' => 'product_id',
        'core_price_batch_items' => 'product_id',
        'storefront_banners' => 'product_id',
        'storefront_gift_picks' => 'product_id',
        'offers' => 'main_product_id',
        'storefront_wheel_spins' => 'gift_product_id',
        'product_ratings' => 'product_id',
    ];

    /** table => column, a LIST of product ids (JSON array or comma list) */
    public const BLOCKING_LISTS = [
        'storefront_home_rails' => 'product_ids',
        'storefront_wheel_prizes' => 'gift_product_ids',
        'offers' => 'gift_product_ids',
        'core_email_campaigns' => 'product_ids',
        'core_reengagement_settings' => 'manual_product_ids',
    ];

    /** rows that only mean something while the product exists: removed with it (no foreign key cascades them) */
    public const REMOVED_WITH_IT = [
        'core_stock_alerts' => 'product_id',
        'wishlist_items' => 'product_id',
        'core_price_watch' => 'product_id',
        'catalog_product_group_members' => 'product_id',       // it leaves its group (2 Jan 2027)
        'storefront_ad_catalog_items' => 'product_id',
    ];

    public function __construct(private readonly StorefrontCache $cache) {}

    /**
     * What still points at the product: table => rows. Empty = it may be deleted for good.
     *
     * @return array<string, int>
     */
    public static function blockers(int $productId): array
    {
        return self::blockersFor([$productId])[$productId] ?? [];
    }

    /**
     * The same for a page of the trash, in one query per table.
     *
     * @param  list<int>  $productIds
     * @return array<int, array<string, int>> only the products something points at
     */
    public static function blockersFor(array $productIds): array
    {
        $out = [];
        if ($productIds === []) {
            return $out;
        }
        foreach (self::BLOCKING as $table => $column) {
            if (! self::has($table, $column)) {
                continue;
            }
            $counts = DB::table($table)->whereIn($column, $productIds)->groupBy($column)
                ->selectRaw("`{$column}` as pid, COUNT(*) as n")->get();
            foreach ($counts as $c) {
                $out[Coerce::int($c->pid)][$table] = Coerce::int($c->n);
            }
        }
        foreach (self::BLOCKING_LISTS as $table => $column) {
            if (! self::has($table, $column)) {
                continue;
            }
            // a cheap text pre-filter, then each list is read: "12" must not match 112 or 120
            $rows = DB::table($table)->where(function (Builder $q) use ($column, $productIds): void {
                foreach ($productIds as $id) {
                    $q->orWhere($column, 'like', '%'.$id.'%');
                }
            })->pluck($column);
            foreach ($rows as $raw) {
                foreach (array_intersect($productIds, self::ids($raw)) as $id) {
                    $out[$id][$table] = ($out[$id][$table] ?? 0) + 1;
                }
            }
        }

        return $out;
    }

    /**
     * Delete one product for good. Only from the trash (deleted_at set), only with nothing pointing at it.
     *
     * @throws RuntimeException when it is not in the trash or something still points at it (nothing is written)
     */
    public function purge(int $productId): void
    {
        DB::transaction(function () use ($productId): void {
            $row = DB::table('catalog_products')->where('id', $productId)->lockForUpdate()->first(['id', 'deleted_at', 'wa_code', 'sku']);
            if ($row === null) {
                throw new RuntimeException('not found');
            }
            if (($row->deleted_at ?? null) === null) {
                throw new RuntimeException('not in the trash');
            }
            $blockers = self::blockers($productId);
            if ($blockers !== []) {
                throw new RuntimeException('held: '.implode(', ', array_keys($blockers)));
            }
            $label = DB::table('catalog_product_translations')->where('product_id', $productId)
                ->orderByRaw("FIELD(locale, 'ar', 'en')")->value('title');
            $storefronts = [];
            foreach (DB::table('storefront_product')->where('product_id', $productId)->pluck('storefront_id') as $sf) {
                $storefronts[] = Coerce::int($sf);
            }
            if ($storefronts === []) {
                foreach (DB::table('storefronts')->where('is_active', true)->pluck('id') as $sf) {
                    $storefronts[] = Coerce::int($sf);
                }
            }
            // IndexNow BEFORE the placement rows go: the page answers 410 from now on (queued, as for a delete)
            app(IndexNow::class)->queueProduct($productId, 'product deleted for good');

            foreach (self::REMOVED_WITH_IT as $table => $column) {
                if (self::has($table, $column)) {
                    DB::table($table)->where($column, $productId)->delete();
                }
            }
            DB::table('catalog_products')->where('id', $productId)->delete();

            ActivityLog::record(
                'catalog_products', $productId, ActivityLog::DELETED,
                before: ['permanently_deleted' => false, 'wa_code' => $row->wa_code ?? null, 'sku' => $row->sku ?? null],
                after: ['permanently_deleted' => true],
                label: is_string($label) && $label !== '' ? $label : null,
            );
            foreach (array_unique($storefronts) as $sf) {
                $this->cache->forgetProduct($sf, $productId);
                $this->cache->flush($sf);
            }
        });
    }

    /** @return list<int> */
    private static function ids(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        $list = is_array($decoded) ? $decoded : explode(',', $raw);
        $out = [];
        array_walk_recursive($list, function (mixed $v) use (&$out): void {
            if (is_int($v) || (is_string($v) && ctype_digit(trim($v)))) {
                $out[] = (int) $v;
            }
        });

        return $out;
    }

    /** a table or column a test database (or an older production) may not have is skipped, never a 500 */
    private static function has(string $table, string $column): bool
    {
        $key = $table.'.'.$column;
        if (! array_key_exists($key, self::$columns)) {
            self::$columns[$key] = \Illuminate\Support\Facades\Schema::hasColumn($table, $column);
        }

        return self::$columns[$key];
    }
}
