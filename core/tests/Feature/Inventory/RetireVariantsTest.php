<?php

use App\Domain\Inventory\InventoryService;
use App\Domain\Inventory\StockTarget;
use App\Domain\Inventory\StockWriteGuard;
use App\Domain\Orders\LatePayment;
use App\Storefront\StorefrontCart;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Staff;
use Tests\Support\T;
use Tests\Support\VariantFixture;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/**
 * THE OLD OPTIONS ARE RETIRED (2 Jan 2027): what the release does to the rows and the stock, what it refuses to do, how an
 * old order reads and comes back, and the undo with stock entered since.
 */
uses(DatabaseTransactions::class);

beforeEach(function () {
    // only the products of this file have live options: whatever the copy holds is retired first, as the release does
    StockWriteGuard::allow(fn () => DB::table('catalog_product_variants')->whereNull('retired_at')->update(['retired_at' => '2027-01-01 00:00:00', 'is_active' => 0]));
    StockWriteGuard::allow(fn () => DB::table('catalog_products')->whereIn('id', DB::table('catalog_product_variants')->select('product_id'))
        ->whereNotIn('id', DB::table('inventory_movements')->whereNull('variant_id')->select('product_id'))->update(['stock_express' => 0, 'stock_market' => 0, 'in_stock' => 0]));
});

/** @return array{string, callable(string): int} a state file of this test, and the command on it */
function rvRun(): array
{
    $file = str_replace('\\', '/', sys_get_temp_dir()).'/retired-'.bin2hex(random_bytes(6)).'.json';

    return [$file, fn (string $args): int => Artisan::call("catalog:retire-variants {$args} --expected=none --state=\"{$file}\"")];
}

/** @return list<string> every row of every table that retiring must not touch, as one checksum per table */
function rvOthers(int ...$except): array
{
    $ids = implode(',', $except);

    return [
        T::str(DB::scalar("SELECT SHA2(GROUP_CONCAT(CONCAT_WS('|',id,stock_express,stock_market,in_stock,is_active,selling_price,sale_price) ORDER BY id SEPARATOR ';'),256) FROM catalog_products WHERE id NOT IN ({$ids})")),
        T::str(DB::scalar("SELECT SHA2(GROUP_CONCAT(CONCAT_WS('|',id,effective_price,effective_sale_price,is_visible,slug) ORDER BY id SEPARATOR ';'),256) FROM storefront_product")),
        T::str(DB::scalar('SELECT CONCAT(COUNT(*),"|",SUM(quantity_delta),"|",MAX(id)) FROM inventory_movements')),
    ];
}

it('retires every option, deletes none, takes the product to 0, and touches nothing else', function () {
    DB::statement('SET SESSION group_concat_max_len = 100000000');
    $a = VariantFixture::synthetic(3, express: 5, market: 2);
    $b = VariantFixture::synthetic(2, express: 0, market: 0);
    DB::table('catalog_product_variants')->where('id', $a['variants'][2])->update(['is_active' => 0]);
    $rows = DB::table('catalog_product_variants')->count();
    $others = rvOthers($a['product'], $b['product']);
    [$file, $run] = rvRun();

    expect($run(''))->toBe(0)->and(Artisan::output())->toContain('options: 5 rows of 2 products; 1 products on sale go from 21 units to 0', 'Nothing was changed');
    expect(DB::table('catalog_product_variants')->whereNull('retired_at')->count())->toBe(5)->and(is_file($file))->toBeFalse();

    expect($run('--apply'))->toBe(0)->and(Artisan::output())->toContain('RETIRED 5 rows of 2 products; 21 units are off sale');
    expect(DB::table('catalog_product_variants')->count())->toBe($rows)
        ->and(DB::table('catalog_product_variants')->whereNull('retired_at')->count())->toBe(0)
        ->and(DB::table('catalog_product_variants')->where('is_active', 1)->count())->toBe(0)
        // the units stay on the row, for the log
        ->and(T::int(DB::table('catalog_product_variants')->where('id', $a['variants'][0])->value('stock_express')))->toBe(5)
        ->and((array) DB::table('catalog_products')->where('id', $a['product'])->first(['stock_express', 'stock_market', 'in_stock']))->toBe(['stock_express' => 0, 'stock_market' => 0, 'in_stock' => 0])
        ->and(rvOthers($a['product'], $b['product']))->toBe($others)
        ->and(StockTarget::productHasVariants($a['product']))->toBeFalse();
    $log = T::str(DB::table('core_activity_log')->where('subject_type', 'catalog_products')->where('subject_id', $a['product'])->orderByDesc('id')->value('changes'));
    expect(json_decode($log, true))->toMatchArray(['stock_express' => ['from' => 15, 'to' => 0], 'stock_market' => ['from' => 6, 'to' => 0]]);

    // twice is harmless, and keeps the first state file
    $kept = file_get_contents($file);
    expect($run('--apply'))->toBe(0)->and(Artisan::output())->toContain('nothing is left to retire')->and(file_get_contents($file))->toBe($kept);

    // the product takes stock of its own again, and the nightly check agrees on all of it
    app(InventoryService::class)->set(StockTarget::product($a['product']), 'express', 4, 'manual');
    expect(T::int(DB::table('catalog_products')->where('id', $a['product'])->value('in_stock')))->toBe(1);
    Artisan::call('inventory:verify --json');
    $verify = T::arr(json_decode(Artisan::output(), true));
    $mine = fn (string $key): array => array_values(array_filter(T::rows($verify[$key]), fn (array $r): bool => in_array($r['product_id'], [$a['product'], $b['product']], true)));
    expect($mine('drift'))->toBe([])->and($mine('mismatch'))->toBe([]);
});

it('stops and changes nothing on a price difference, unexpected stock, a log that disagrees, or a product off the approved list', function (string $what) {
    $a = VariantFixture::synthetic(2, express: 5, market: 0);
    $args = '--apply';
    StockWriteGuard::allow(fn (): int => match ($what) {
        'PRICE DIFFERENCE' => DB::table('catalog_product_variants')->where('id', $a['variants'][1])->update(['price_delta' => '50.00']),
        'STOCK OF ITS OWN' => DB::table('catalog_products')->where('id', $a['product'])->update(['stock_market' => 3]),
        'STOCK LOG' => DB::table('inventory_movements')->where('variant_id', $a['variants'][0])->update(['quantity_delta' => 4]),
        default => 0,
    });
    $file = str_replace('\\', '/', sys_get_temp_dir()).'/retired-'.bin2hex(random_bytes(6)).'.json';
    $list = $file.'.list';
    file_put_contents($list, json_encode($what === 'NOT ON THE APPROVED LIST' ? [1, 2] : [$a['product']]));
    $before = [DB::table('catalog_product_variants')->whereIn('id', $a['variants'])->get()->toJson(), DB::table('catalog_products')->where('id', $a['product'])->get()->toJson()];

    expect(Artisan::call("catalog:retire-variants {$args} --expected=\"{$list}\" --state=\"{$file}\""))->toBe(1)
        ->and(Artisan::output())->toContain($what, 'STOP. Nothing was changed.')
        ->and([DB::table('catalog_product_variants')->whereIn('id', $a['variants'])->get()->toJson(), DB::table('catalog_products')->where('id', $a['product'])->get()->toJson()])->toBe($before)
        ->and(is_file($file))->toBeFalse();
})->with(['PRICE DIFFERENCE', 'STOCK OF ITS OWN', 'STOCK LOG', 'NOT ON THE APPROVED LIST']);

it('the approved list in the code is the 29 products', function () {
    expect(T::arr(json_decode((string) file_get_contents(database_path('data/retired-variants.json')), true)))->toHaveCount(29);
});

it('an old order reads as before, its units come back to the retired row and to nowhere else, and the team is told', function () {
    $a = VariantFixture::converted(1, express: 9);
    $variant = $a['variants'][0];
    $order = VariantFixture::order($a['product'], $variant, 2);
    $service = app(InventoryService::class);
    $service->commitOrder($order, null, 1);
    $admin = Staff::admin();
    $item = fn (): array => T::rows(T::arr(T::arr(actingAs($admin)->get("/manage/orders/{$order}")->assertOk()->viewData('page'))['props'])['items'])[0];
    $before = $item();
    [, $run] = rvRun();
    expect($run('--apply'))->toBe(0);

    expect($item())->toBe($before)->and($before['variant'])->toBe('Converted size 1');
    actingAs($admin)->get("/manage/orders/{$order}")->assertInertia(fn (AssertableInertia $p) => $p->where('came_back', []));

    // the team gave the product stock of its own in the meantime: the return must not add to it
    $service->set(StockTarget::product($a['product']), 'express', 3, 'manual');
    Carbon::setTestNow(now()->addSeconds(5));
    $service->releaseOrder($order, 'order_cancel');
    expect(T::int(DB::table('catalog_product_variants')->where('id', $variant)->value('stock_express')))->toBe(9)
        ->and(T::int(DB::table('catalog_products')->where('id', $a['product'])->value('stock_express')))->toBe(3)
        ->and($service->ledgerQuantity(StockTarget::variant($a['product'], $variant), 'express'))->toBe(9);
    Carbon::setTestNow();
    actingAs($admin)->get("/manage/orders/{$order}")->assertInertia(fn (AssertableInertia $p) => $p->has('came_back', 1)
        ->where('came_back.0.units', 2)->where('came_back.0.name', 'Converted size 1')->where('came_back.0.product_id', $a['product']));

    // paid late: refused as any withdrawn product, no stock taken
    expect(fn () => $service->reinstateOrder($order))->toThrow(InvalidArgumentException::class, 'is not active');
    expect(T::int(DB::table('catalog_product_variants')->where('id', $variant)->value('stock_express')))->toBe(9)
        ->and(T::int(DB::table('catalog_products')->where('id', $a['product'])->value('stock_express')))->toBe(3)
        ->and(LatePayment::UNSELLABLE)->toBeString();
});

it('a cart or an open page that still names an old option is refused, and never becomes the plain product', function () {
    $a = VariantFixture::converted(1, express: 9);
    [, $run] = rvRun();
    expect($run('--apply'))->toBe(0);
    app(InventoryService::class)->set(StockTarget::product($a['product']), 'express', 5, 'manual');

    postJson('/api/v2/watchizer/cart/items', ['product_id' => $a['product'], 'variant_id' => $a['variants'][0], 'quantity' => 1])
        ->assertStatus(422)->assertJson(['error' => 'variant_unavailable']);

    $res = postJson('/api/v2/watchizer/cart/items', ['product_id' => $a['product'], 'quantity' => 1])->assertOk();
    $token = T::str($res->headers->get('X-Guest-Token'));
    DB::table('cart_items')->where('product_id', $a['product'])->where('cart_id', $res->json('data.id'))->update(['variant_id' => $a['variants'][0]]);
    getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->assertOk()
        ->assertJsonPath('data.items.0.problem', 'variant_unavailable')->assertJsonPath('data.items.0.unit_price', null)->assertJsonPath('data.totals.subtotal', 0);
    expect(app(StorefrontCart::class))->toBeObject();

    $slug = T::str(DB::table('storefront_product')->where('storefront_id', 1)->where('product_id', $a['product'])->value('slug'));
    getJson('/api/v2/watchizer/products/'.$slug)->assertOk()->assertJsonPath('product.variants', [])->assertJsonPath('product.base_variant_id', null)
        ->assertJsonPath('product.stock.express', 5);
});

it('the undo puts everything back, and takes off the stock entered since through the log', function () {
    $a = VariantFixture::synthetic(2, express: 5, market: 1);
    DB::table('catalog_product_variants')->where('id', $a['variants'][1])->update(['is_active' => 0]);
    $rows = fn (): string => DB::table('catalog_product_variants')->whereIn('id', $a['variants'])->get(['id', 'stock_express', 'stock_market', 'is_active', 'retired_at'])->toJson();
    $product = fn (): string => DB::table('catalog_products')->where('id', $a['product'])->get(['stock_express', 'stock_market', 'in_stock'])->toJson();
    $before = [$rows(), $product()];
    [$file, $run] = rvRun();
    expect($run('--apply'))->toBe(0);
    $service = app(InventoryService::class);
    $service->set(StockTarget::product($a['product']), 'express', 8, 'manual');
    $service->adjust(StockTarget::product($a['product']), 'express', -1, 'manual');

    expect($run('--undo'))->toBe(0)->and(Artisan::output())->toContain("typed since: product {$a['product']}", 'Express 7, Market 0', 'Nothing was changed')
        ->and(T::int(DB::table('catalog_products')->where('id', $a['product'])->value('stock_express')))->toBe(7);

    expect($run('--undo --confirm'))->toBe(0)->and(Artisan::output())->toContain('BACK 2 rows of 1 products; 12 units.');
    expect([$rows(), $product()])->toBe($before)
        ->and($service->ledgerQuantity(StockTarget::product($a['product']), 'express'))->toBe(0)
        ->and((string) file_get_contents($file.'.typed-since.csv'))->toContain("{$a['product']},,7,0");
    // and the old rule holds again: the product itself cannot be moved
    expect(fn () => $service->adjust(StockTarget::product($a['product']), 'express', 1, 'manual'))->toThrow(InvalidArgumentException::class);
    // a second undo finds nothing to do
    expect($run('--undo --confirm'))->toBe(0)->and(Artisan::output())->toContain('BACK 0 rows');
});

it('the undo refuses without the saved state', function () {
    [, $run] = rvRun();
    expect($run('--undo --confirm'))->toBe(1)->and(Artisan::output())->toContain('No state to go back to');
});
