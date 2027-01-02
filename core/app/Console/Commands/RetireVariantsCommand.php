<?php

namespace App\Console\Commands;

use App\Domain\Catalog\RetireVariants;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `catalog:retire-variants` - the release of 2 Jan 2027, step "retire the old options", and its undo.
 *
 *   (nothing)      checks and lists; exit 1 when the release must stop
 *   --apply        the same checks inside the transaction, then retires every live option
 *   --undo         lists what the team typed on these products since; --undo --confirm puts the options back
 *
 * The state before is saved in storage/app/retired-variants.json, the only copy `--undo` can work from.
 */
class RetireVariantsCommand extends Command
{
    protected $signature = 'catalog:retire-variants {--apply} {--undo} {--confirm} {--list= : also write the products, before and after, to this CSV}
        {--expected= : the approved list (default database/data/retired-variants.json); "none" = no list}
        {--state= : where the state before is saved (default storage/app/retired-variants.json)}';

    protected $description = 'Retire the old colour and size options (or put them back)';

    public function handle(RetireVariants $variants, StorefrontCache $cache): int
    {
        $file = Coerce::str($this->option('state')) ?: storage_path('app/retired-variants.json');
        if ((bool) $this->option('undo')) {
            return $this->undo($variants, $cache, $file);
        }
        $expected = $this->expected();
        $products = $variants->products();
        $this->report($products);
        $problems = $variants->problems($products, $expected);
        foreach ($problems as $line) {
            $this->error($line);
        }
        if ($problems !== []) {
            $this->error(count($problems).' problem(s): STOP. Nothing was changed.');

            return self::FAILURE;
        }
        if (! (bool) $this->option('apply')) {
            $this->info('CHECK OK. Nothing was changed.');

            return self::SUCCESS;
        }
        if ($products === []) {
            $this->info('RETIRED 0 rows: nothing is left to retire.');

            return self::SUCCESS;
        }
        try {
            $done = $variants->retire($expected, function (array $state) use ($file): void {
                // never over an older copy: a second run after a restore must not lose the first one
                if (is_file($file)) {
                    rename($file, $file.'.'.date('YmdHis'));
                }
                if (file_put_contents($file, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) === false) {
                    throw new RuntimeException("The state before could not be saved in {$file}.");
                }
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            $this->error('STOP. Nothing was changed.');

            return self::FAILURE;
        }
        $this->flush($cache);
        $this->info("RETIRED {$done['rows']} rows of {$done['products']} products; {$done['units']} units are off sale. State before: {$file}");

        return self::SUCCESS;
    }

    private function undo(RetireVariants $variants, StorefrontCache $cache, string $file): int
    {
        $state = is_file($file) ? Coerce::arr(json_decode((string) file_get_contents($file), true)) : [];
        if (Coerce::arr($state['products'] ?? null) === []) {
            $this->error("No state to go back to in {$file}. Nothing was changed.");

            return self::FAILURE;
        }
        $typed = $variants->typedSince($state);
        $lines = ['product id,sku,Express typed since,Market typed since'];
        foreach ($typed as $p) {
            $lines[] = "{$p['product_id']},{$p['sku']},{$p['express']},{$p['market']}";
            $this->warn("typed since: product {$p['product_id']} {$p['sku']}: Express {$p['express']}, Market {$p['market']}");
        }
        file_put_contents($file.'.typed-since.csv', implode("\n", $lines)."\n");
        $this->line(count($typed).' product(s) hold stock entered since; the list is in '.$file.'.typed-since.csv');
        if (! (bool) $this->option('confirm')) {
            $this->info('Nothing was changed. Run again with --confirm to take that stock off and put the options back.');

            return self::SUCCESS;
        }
        $done = $variants->undo($state);
        $this->flush($cache);
        $this->info("BACK {$done['rows']} rows of {$done['products']} products; {$done['units']} units.");

        return self::SUCCESS;
    }

    /** @return list<int>|null */
    private function expected(): ?array
    {
        $path = Coerce::str($this->option('expected')) ?: database_path('data/retired-variants.json');
        if ($path === 'none') {
            return null;
        }
        if (! is_file($path)) {
            throw new RuntimeException("The approved list is missing: {$path}");
        }

        return Coerce::intList(json_decode((string) file_get_contents($path), true));
    }

    /** @param  array<int, array{product_id: int, sku: string, title: string, deleted: bool, express: int, market: int, own: int, rows: list<array{id: int, label: string, active: bool, express: int, market: int, delta: float, ledger: array{express: int, market: int}}>}>  $products */
    private function report(array $products): void
    {
        $csv = ['product id,sku,title,deleted,Express before,Market before,Express after,Market after,options'];
        $rows = $units = $changing = 0;
        foreach ($products as $p) {
            $rows += count($p['rows']);
            $sum = $p['express'] + $p['market'];
            $units += $p['deleted'] ? 0 : $sum;
            $changing += ! $p['deleted'] && $sum > 0 ? 1 : 0;
            $csv[] = implode(',', [$p['product_id'], $p['sku'], '"'.str_replace('"', '""', $p['title']).'"', $p['deleted'] ? 'yes' : '', $p['express'], $p['market'], 0, 0, count($p['rows'])]);
        }
        $this->line("options: {$rows} rows of ".count($products)." products; {$changing} products on sale go from {$units} units to 0");
        $list = Coerce::str($this->option('list'));
        if ($list !== '') {
            file_put_contents($list, "\xEF\xBB\xBF".implode("\n", $csv)."\n");
            $this->line('list: '.$list);
        }
    }

    private function flush(StorefrontCache $cache): void
    {
        foreach (Coerce::intList(DB::table('storefronts')->pluck('id')) as $id) {
            $cache->flush($id);
        }
    }
}
