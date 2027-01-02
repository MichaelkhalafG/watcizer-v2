<?php

namespace App\Domain\Catalog;

use App\Domain\Activity\ActivityLog;
use App\Domain\Inventory\Actor;
use App\Domain\Inventory\InventoryService;
use App\Domain\Inventory\StockTarget;
use App\Domain\Inventory\StockWriteGuard;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * THE OLD OPTIONS, RETIRED AND BACK (2 Jan 2027) - run once by the release, by `catalog:retire-variants`.
 *
 * A product with options had no stock of its own, only the sum of its rows. Retired, a row stays in the database with its
 * name, its code and its units, for the old orders and the stock log; its product is a plain product again, with stock 0.
 * No unit moves, so no movement is written: the activity log gets one line per product instead.
 *
 * Nothing is changed when {@see problems()} finds anything, and the state before is written to a file first, which is what
 * {@see undo()} reads.
 */
final class RetireVariants
{
    public function __construct(private readonly InventoryService $inventory) {}

    /**
     * The products that have live options, with what they hold now.
     *
     * @return array<int, array{product_id: int, sku: string, title: string, deleted: bool, express: int, market: int, own: int, rows: list<array{id: int, label: string, active: bool, express: int, market: int, delta: float, ledger: array{express: int, market: int}}>}>
     */
    public function products(bool $lock = false): array
    {
        $out = [];
        $ids = Coerce::intList(DB::table('catalog_product_variants')->whereNull('retired_at')->distinct()->pluck('product_id'));
        sort($ids);
        $products = DB::table('catalog_products')->whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $products->lockForUpdate();
        }
        $titles = DB::table('catalog_product_translations')->whereIn('product_id', $ids)->where('locale', 'en')->pluck('title', 'product_id');
        $own = $this->ledger('product_id', $ids);
        foreach ($products->get(['id', 'sku', 'stock_express', 'stock_market', 'deleted_at']) as $raw) {
            $p = Row::cast($raw);
            $id = Row::int($p, 'id');
            $out[$id] = ['product_id' => $id, 'sku' => Row::nstr($p, 'sku') ?? '', 'title' => Coerce::str($titles[$id] ?? ''), 'deleted' => Row::nstr($p, 'deleted_at') !== null,
                'express' => Row::int($p, 'stock_express'), 'market' => Row::int($p, 'stock_market'), 'own' => array_sum($own[$id] ?? []), 'rows' => []];
        }
        $rows = DB::table('catalog_product_variants')->whereNull('retired_at')->orderBy('product_id')->orderBy('id');
        if ($lock) {
            $rows->lockForUpdate();
        }
        $rows = $rows->get(['id', 'product_id', 'label', 'is_active', 'price_delta', 'stock_express', 'stock_market'])->all();
        $moved = $this->ledger('variant_id', array_values(array_map(fn (object $r): int => Row::int($r, 'id'), $rows)));
        foreach ($rows as $r) {
            $id = Row::int($r, 'id');
            $productId = Row::int($r, 'product_id');
            if (! isset($out[$productId])) {
                throw new RuntimeException("Option {$id} belongs to product {$productId}, which is not in the catalogue.");
            }
            $out[$productId]['rows'][] = ['id' => $id, 'label' => Row::str($r, 'label'), 'active' => Row::bool($r, 'is_active'),
                'express' => Row::int($r, 'stock_express'), 'market' => Row::int($r, 'stock_market'), 'delta' => (float) Row::money($r, 'price_delta'),
                'ledger' => $moved[$id] ?? ['express' => 0, 'market' => 0]];
        }

        return $out;
    }

    /**
     * Why the release must stop, one line each; an empty list = it may go on.
     *
     * @param  array<int, array{product_id: int, sku: string, title: string, deleted: bool, express: int, market: int, own: int, rows: list<array{id: int, label: string, active: bool, express: int, market: int, delta: float, ledger: array{express: int, market: int}}>}>  $products
     * @param  list<int>|null  $expected  the products the approved list takes to 0; null = no list
     * @return list<string>
     */
    public function problems(array $products, ?array $expected): array
    {
        $out = [];
        foreach ($products as $p) {
            $name = "product {$p['product_id']} ({$p['sku']} {$p['title']})";
            $sum = ['express' => 0, 'market' => 0];
            foreach ($p['rows'] as $r) {
                $sum['express'] += $r['express'];
                $sum['market'] += $r['market'];
                if (abs($r['delta']) >= 0.005) {
                    $out[] = "PRICE DIFFERENCE: {$name}, option {$r['id']} {$r['label']}: {$r['delta']}";
                }
                if ($r['ledger'] !== ['express' => $r['express'], 'market' => $r['market']]) {
                    $out[] = "STOCK LOG: {$name}, option {$r['id']} {$r['label']}: holds {$r['express']}+{$r['market']}, the log says {$r['ledger']['express']}+{$r['ledger']['market']}";
                }
            }
            if ($sum !== ['express' => $p['express'], 'market' => $p['market']] || $p['own'] !== 0) {
                $out[] = "STOCK OF ITS OWN: {$name}: holds {$p['express']}+{$p['market']}, its options {$sum['express']}+{$sum['market']}, own movements {$p['own']}";
            }
            if ($expected !== null && ! $p['deleted'] && array_sum($sum) > 0 && ! in_array($p['product_id'], $expected, true)) {
                $out[] = "NOT ON THE APPROVED LIST: {$name}: ".array_sum($sum).' units would leave sale';
            }
        }

        return $out;
    }

    /**
     * Retire every live option, all or nothing. `$keep` receives the state before, and must have saved it when it returns.
     *
     * @param  list<int>|null  $expected
     * @param  callable(array<string, mixed>): void  $keep
     * @return array{products: int, rows: int, units: int}
     */
    public function retire(?array $expected, callable $keep): array
    {
        return DB::transaction(function () use ($expected, $keep): array {
            $products = $this->products(lock: true);
            $problems = $this->problems($products, $expected);
            if ($problems !== []) {
                throw new RuntimeException(implode("\n", $problems));
            }
            $done = ['products' => count($products), 'rows' => 0, 'units' => 0];
            if ($products === []) {
                return $done;
            }
            $at = now()->toDateTimeString();
            $keep(['retired_at' => $at, 'products' => array_values($products)]);
            foreach ($products as $p) {
                $ids = array_column($p['rows'], 'id');
                StockWriteGuard::allow(function () use ($p, $ids, $at): void {
                    DB::table('catalog_product_variants')->whereIn('id', $ids)->update(['retired_at' => $at, 'is_active' => 0]);
                    DB::table('catalog_products')->where('id', $p['product_id'])->update(['stock_express' => 0, 'stock_market' => 0, 'in_stock' => 0]);
                });
                $done['rows'] += count($ids);
                $done['units'] += $p['express'] + $p['market'];
                ActivityLog::record('catalog_products', $p['product_id'], ActivityLog::UPDATED,
                    ['stock_express' => $p['express'], 'stock_market' => $p['market'], 'options' => count($ids)],
                    ['stock_express' => 0, 'stock_market' => 0, 'options' => 0], 'The old options were retired (release of 2 Jan 2027)');
            }

            return $done;
        });
    }

    /**
     * What the team typed or sold on these products since: the code of before cannot hold it beside the options.
     *
     * @param  array<string, mixed>  $state
     * @return list<array{product_id: int, sku: string, express: int, market: int}>
     */
    public function typedSince(array $state): array
    {
        $ids = array_map(fn (mixed $p): int => Coerce::int(Coerce::arr($p)['product_id'] ?? null), array_values(Coerce::arr($state['products'] ?? null)));
        $out = [];
        foreach (DB::table('catalog_products')->whereIn('id', $ids)->where(fn (Builder $q) => $q->where('stock_express', '<>', 0)->orWhere('stock_market', '<>', 0))
            ->whereExists(fn (Builder $q) => $q->select(DB::raw('1'))->from('catalog_product_variants as v')->whereColumn('v.product_id', 'catalog_products.id')->whereNotNull('v.retired_at'))
            ->orderBy('id')->get(['id', 'sku', 'stock_express', 'stock_market']) as $p) {
            $out[] = ['product_id' => Row::int($p, 'id'), 'sku' => Row::nstr($p, 'sku') ?? '', 'express' => Row::int($p, 'stock_express'), 'market' => Row::int($p, 'stock_market')];
        }

        return $out;
    }

    /**
     * Put the options back as they were, all or nothing. Stock typed on the products since is taken off through the stock log
     * first. Units that came back to a row while it was retired are still on it, and count again.
     *
     * @param  array<string, mixed>  $state  what {@see retire()} saved
     * @return array{products: int, rows: int, units: int}
     */
    public function undo(array $state): array
    {
        return DB::transaction(function () use ($state): array {
            $done = ['products' => 0, 'rows' => 0, 'units' => 0];
            foreach ($this->typedSince($state) as $p) {
                foreach (['express' => $p['express'], 'market' => $p['market']] as $bucket => $units) {
                    if ($units !== 0) {
                        $this->inventory->adjust(StockTarget::product($p['product_id']), $bucket, -$units, 'adjustment', actor: Actor::system(),
                            note: 'undo of the 2 Jan 2027 release: the options are back');
                    }
                }
            }
            foreach (Coerce::arr($state['products'] ?? null) as $raw) {
                $p = Coerce::arr($raw);
                $productId = Coerce::int($p['product_id'] ?? null);
                DB::table('catalog_products')->where('id', $productId)->lockForUpdate()->value('id');
                $rows = 0;
                StockWriteGuard::allow(function () use ($p, $productId, &$rows): void {
                    foreach (Coerce::arr($p['rows'] ?? null) as $r) {
                        $r = Coerce::arr($r);
                        $rows += DB::table('catalog_product_variants')->where('id', Coerce::int($r['id'] ?? null))->whereNotNull('retired_at')
                            ->update(['retired_at' => null, 'is_active' => Coerce::bool($r['active'] ?? null) ? 1 : 0]);
                    }
                    if ($rows > 0) {
                        $sum = DB::table('catalog_product_variants')->where('product_id', $productId)->whereNull('retired_at')
                            ->selectRaw('COALESCE(SUM(stock_express), 0) AS e, COALESCE(SUM(stock_market), 0) AS m')->first();
                        DB::table('catalog_products')->where('id', $productId)->update(['stock_express' => Coerce::int($sum->e ?? null), 'stock_market' => Coerce::int($sum->m ?? null)]);
                    }
                });
                if ($rows === 0) {
                    continue;
                }
                $this->inventory->recomputeInStock($productId);
                $now = DB::table('catalog_products')->where('id', $productId)->first(['stock_express', 'stock_market']);
                $units = Coerce::int($now->stock_express ?? null) + Coerce::int($now->stock_market ?? null);
                $done['products']++;
                $done['rows'] += $rows;
                $done['units'] += $units;
                ActivityLog::record('catalog_products', $productId, ActivityLog::UPDATED, ['options' => 0], ['options' => $rows, 'stock' => $units],
                    'The old options are back (undo of the release of 2 Jan 2027)');
            }

            return $done;
        });
    }

    /**
     * Σ of the stock log per product (its own movements only) or per option.
     *
     * @param  'product_id'|'variant_id'  $by
     * @param  list<int>  $ids
     * @return array<int, array{express: int, market: int}>
     */
    private function ledger(string $by, array $ids): array
    {
        $q = DB::table('inventory_movements')->whereIn($by, $ids)->groupBy($by, 'bucket');
        if ($by === 'product_id') {
            $q->whereNull('variant_id');
        }
        $out = [];
        foreach ($q->get([$by, 'bucket', DB::raw('SUM(quantity_delta) AS units')]) as $raw) {
            $row = Row::cast($raw);
            $id = Row::int($row, $by);
            $out[$id] ??= ['express' => 0, 'market' => 0];
            $out[$id][Row::str($row, 'bucket') === 'market' ? 'market' : 'express'] = (int) (Row::nfloat($row, 'units') ?? 0.0);
        }

        return $out;
    }
}
