<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Storefront\StorefrontRedirect;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * For the UNDO of the product groups' release (2 Jan 2027): the code before it knows no group, so a group's address would
 * answer 404. `--to-products` writes, for every group shown on a shop, a TEMPORARY redirect (302) from its address to its
 * default product - or, when that one is not shown, to its first product that is. `--back` removes exactly those rows.
 * Neither option touches a group, a product or any other redirect. Without an option it only says what it would write.
 */
final class GroupAddressesCommand extends Command
{
    /** The rows `--to-products` writes and `--back` removes. */
    public const SOURCE = 'group_undo';

    protected $signature = 'catalog:group-addresses {--to-products} {--back}';

    protected $description = 'Undo helper: lead every product group address to its default product for now, or take that back';

    public function handle(): int
    {
        if ($this->option('back')) {
            $this->line('group addresses back: '.DB::table('storefront_redirects')->where('source', self::SOURCE)->delete().' temporary redirects removed');

            return self::SUCCESS;
        }
        $write = (bool) $this->option('to-products');
        $n = 0;
        $none = 0;
        foreach (DB::table('storefront_product_groups as s')->join('catalog_product_groups as g', 'g.id', '=', 's.group_id')
            ->where('s.is_visible', 1)->orderBy('s.id')->get(['s.storefront_id', 's.slug', 's.group_id', 'g.default_product_id']) as $r) {
            $sf = Row::int($r, 'storefront_id');
            $to = Coerce::nstr(DB::table('catalog_product_group_members as m')->join('storefront_product as sp', 'sp.product_id', '=', 'm.product_id')
                ->join('catalog_products as p', 'p.id', '=', 'm.product_id')
                ->where('m.group_id', Row::int($r, 'group_id'))->where('sp.storefront_id', $sf)->where('sp.is_visible', 1)->where('p.is_active', 1)->whereNull('p.deleted_at')
                ->orderByRaw('m.product_id = ? DESC', [Row::nint($r, 'default_product_id') ?? 0])->orderBy('m.position')->value('sp.slug'));
            $from = Row::str($r, 'slug');
            if ($to === null || $to === '') {
                $none++;

                continue;
            }
            $n++;
            $this->line("storefront {$sf}: /product/{$from} -> /product/{$to}");
            if ($write) {
                StorefrontRedirect::query()->updateOrCreate(
                    ['storefront_id' => $sf, 'from_hash' => StorefrontRedirect::hashPath('/product/'.$from)],
                    ['from_path' => '/product/'.$from, 'to_path' => '/product/'.$to, 'status' => 302, 'source' => self::SOURCE],
                );
            }
        }
        $this->line(($write ? 'written: ' : 'would write: ').$n.($none > 0 ? ", without a product on the shop: {$none}" : ''));

        return self::SUCCESS;
    }
}
