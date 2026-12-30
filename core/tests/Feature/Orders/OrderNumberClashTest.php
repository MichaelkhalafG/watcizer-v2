<?php

declare(strict_types=1);

use App\Domain\Gifts\GiftOffer;
use App\Domain\Gifts\GiftOfferWriter;
use App\Domain\Inventory\StockWriteGuard;
use App\Domain\Orders\OrderNumberClash;
use App\Domain\Pickup\Pickup;
use App\Domain\Pickup\PickupChecks;
use App\Domain\Pickup\PickupFormStamp;
use App\Domain\Pickup\PickupStores;
use App\Storefront\StorefrontCache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\PaymentFixture;
use Tests\Support\T;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\withoutMiddleware;

/*
 * ONE AUTOMATIC RETRY FOR THE ORDER-NUMBER CLASH (29 Dec 2026; OrderNumberClash, StorefrontCheckout::placeOne). The clash is
 * made here inside one process: MariaDB's own 1062 by a row that takes the number between the read and the insert, and its
 * 1020 as the driver raises it. Two REAL checkouts in two processes are raced outside this suite, which rolls every test back
 * and so cannot hold two transactions at once.
 */

const ONC_READ = 'MAX(CAST(order_number AS UNSIGNED))';

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    DB::table('shipping_cities')->where('id', oncCity())->update(['shipping_cost' => '85.00']);
    DB::table('promotion_rules')->update(['is_active' => 0]);
    DB::table('storefront_gift_offers')->delete();
    DB::table('storefront_campaign_products')->delete();
    foreach ([1, 2] as $sf) {
        $raw = DB::table('storefronts')->where('id', $sf)->value('settings');
        $settings = is_string($raw) ? (array) json_decode($raw, true) : [];
        $settings['shipping'] = ['free_over' => 0];
        DB::table('storefronts')->where('id', $sf)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        app(StorefrontCache::class)->forgetStorefront($sf, T::str(DB::table('storefronts')->where('id', $sf)->value('code')));
        app(StorefrontCache::class)->flush($sf);
    }
});

function oncCity(): int
{
    return T::int(DB::table('shipping_cities')->orderBy('id')->value('id'));
}

/** The $nth plain product of a shop, made this family at this price, with five units. */
function oncProduct(int $sf, string $family, float $price, int $nth = 0): int
{
    $id = T::int(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
        ->where('sp.storefront_id', $sf)->where('sp.is_visible', 1)->whereNull('p.deleted_at')->where('p.is_active', 1)->where('p.family', 'watch')
        ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id'))
        ->orderBy('p.id')->skip($nth)->value('p.id'));
    DB::table('catalog_products')->where('id', $id)->update(['family' => $family]);
    StockWriteGuard::allow(fn () => DB::table('catalog_products')->where('id', $id)->update(['stock_express' => 5, 'stock_market' => 0]));
    DB::table('storefront_product')->where('product_id', $id)->update(['effective_price' => $price, 'effective_sale_price' => null]);

    return $id;
}

function oncCart(string $code, int $product): string
{
    $token = (string) Str::uuid();
    postJson("/api/v2/{$code}/cart/items", ['product_id' => $product, 'bucket' => 'Express', 'quantity' => 1], ['X-Guest-Token' => $token])->assertOk();

    return $token;
}

/**
 * @param  array<string, mixed>  $extra
 * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
 */
function oncPlace(string $code, string $token, float $total, array $extra = []): TestResponse
{
    return postJson("/api/v2/{$code}/orders", $extra + ['total' => $total, 'payment_method' => 'cash', 'address_line' => '9 Ribbon Street, Dokki',
        'shipping_city_id' => oncCity(), 'phone' => '01033334444', 'guest_name' => 'Clash Buyer', 'guest_email' => 'clash.buyer@example.invalid'], ['X-Guest-Token' => $token]);
}

function oncError(int $code, string $message, string $sql): QueryException
{
    $pdo = new PDOException("SQLSTATE[HY000]: General error: {$code} {$message}");
    $pdo->errorInfo = ['HY000', $code, $message];

    return new QueryException('mariadb', $sql, [], $pdo);
}

/**
 * Break the first $times statements that hold $needle with this error; the returned counter is how often one was reached.
 *
 * @return ArrayObject<string, int>
 */
function oncBreak(string $needle, int $times, int $code, string $message = 'the test breaks this statement'): ArrayObject
{
    /** @var ArrayObject<string, int> $seen */
    $seen = new ArrayObject(['n' => 0]);
    DB::listen(function (QueryExecuted $q) use ($seen, $needle, $times, $code, $message): void {
        if (str_contains($q->sql, $needle)) {
            $seen['n'] = T::int($seen['n']) + 1;
            if ($seen['n'] <= $times) {
                throw oncError($code, $message, $q->sql);
            }
        }
    });

    return $seen;
}

/** @return array<string, int> everything an attempt could leave behind */
function oncRows(): array
{
    $out = [];
    foreach (['orders', 'order_items', 'addresses', 'inventory_movements', 'order_gifts', 'order_pickups', PickupChecks::TABLE, 'core_order_signals'] as $table) {
        $out[$table] = DB::table($table)->count();
    }

    return $out;
}

/**
 * @param  array<string, int>  $before
 * @return array<string, int> what was added, the unchanged tables left out
 */
function oncAdded(array $before): array
{
    $out = [];
    foreach (oncRows() as $table => $n) {
        if ($n !== $before[$table]) {
            $out[$table] = $n - $before[$table];
        }
    }

    return $out;
}

function oncStock(int $product): int
{
    return T::int(DB::table('catalog_products')->where('id', $product)->value('stock_express'));
}

it('places the order once more when the other order took the number, with everything written once', function (string $how) {
    $watch = oncProduct(1, 'watch', 4500);
    $perfume = oncProduct(1, 'perfume', 900, 1);
    app(GiftOfferWriter::class)->save(1, GiftOffer::TEXTS + ['is_active' => true, 'starts_at' => null, 'ends_at' => null, 'threshold' => 3000, 'stock_mode' => 'both'], [$perfume], null);
    $token = oncCart('watchizer', $watch);
    putJson('/api/v2/watchizer/cart/gift', ['product_id' => $perfume], ['X-Guest-Token' => $token])->assertOk();
    $before = oncRows();
    $max = T::int(DB::table('orders')->selectRaw(ONC_READ.' as m')->value('m'));

    if ($how === '1020') {
        $seen = oncBreak(ONC_READ, 1, 1020, "Record has changed since last read in table 'orders'");
    } else {
        // another order's row takes the number after it was read: the insert is refused by MariaDB itself
        /** @var ArrayObject<string, int> $seen */
        $seen = new ArrayObject(['n' => 0]);
        DB::listen(function (QueryExecuted $q) use ($seen, $max): void {
            if (str_contains($q->sql, ONC_READ)) {
                $seen['n'] = T::int($seen['n']) + 1;
                if ($seen['n'] === 1) {
                    DB::table('orders')->insert(['total_price_for_order' => 1, 'payment_method' => 'cash', 'status' => 'processing', 'storefront_id' => 1,
                        'order_number' => str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT)]);
                }
            }
        });
    }
    $number = T::str(oncPlace('watchizer', $token, 4585)->assertCreated()->json('data.order_number'));

    expect($seen['n'])->toBe(2)->and((int) $number)->toBe($max + 1);
    $order = T::int(DB::table('orders')->where('order_number', $number)->value('id'));
    $added = oncAdded($before);
    expect($added['orders'] ?? 0)->toBe(1)->and($added['order_items'] ?? 0)->toBe(2)->and($added['addresses'] ?? 0)->toBe(1)
        ->and($added['order_gifts'] ?? 0)->toBe(1)->and($added['inventory_movements'] ?? 0)->toBe(2)
        ->and(DB::table('inventory_movements')->where('reference_type', 'orders')->where('reference_id', $order)->count())->toBe(2)
        ->and(oncStock($watch))->toBe(4)->and(oncStock($perfume))->toBe(4);
})->with(['1020', '1062']);

it('makes one reservation for a pickup that was placed again', function () {
    Pickup::setEnabled(2, true, 'Brand Fashion');
    $method = T::int(DB::table('storefront_payment_methods as m')->join('storefront_payment_providers as p', 'p.id', '=', 'm.storefront_payment_provider_id')
        ->where('p.storefront_id', 2)->where('p.provider', 'store')->where('m.method', 'store')->value('m.id'));
    DB::table('storefront_payment_methods')->where('id', $method)->update(['is_enabled' => true, 'settings' => null]);
    $watch = oncProduct(2, 'watch', 4500);
    $token = oncCart('brandfashion', $watch);
    $before = oncRows();
    $seen = oncBreak(ONC_READ, 1, 1020);
    oncPlace('brandfashion', $token, 4500, ['payment_method_id' => $method, 'fulfilment' => 'pickup', 'pickup_store_id' => PickupStores::forStorefront(2, activeOnly: true)[0]['id'],
        'phone' => '01027394058', 'device' => 'device-clash-0001', 'pickup_stamp' => PickupFormStamp::issue(2, now()->getTimestamp() - 60)])->assertCreated();
    $added = oncAdded($before);
    expect($seen['n'])->toBe(2)->and($added['orders'] ?? 0)->toBe(1)->and($added['order_pickups'] ?? 0)->toBe(1)
        ->and($added[PickupChecks::TABLE] ?? 0)->toBe(1)->and(oncStock($watch))->toBe(4);
});

it('asks the payment gateway once for a card order that was placed again', function () {
    $provider = PaymentFixture::paymob();
    DB::table('storefront_payment_providers')->where('id', $provider->getAttribute('id'))->update(['settings' => json_encode(['callback_base' => 'https://api.watchizereg.com'])]);
    $method = PaymentFixture::method($provider, 'card', '111');
    Http::fake(['*/intention/' => fn (ClientRequest $r) => Http::response(['client_secret' => 'cs_clash', 'id' => 'intent_clash'], 200)]);
    $watch = oncProduct(1, 'watch', 4500);
    $token = oncCart('watchizer', $watch);
    $before = oncRows();
    $seen = oncBreak(ONC_READ, 1, 1020);
    oncPlace('watchizer', $token, 4585, ['payment_method' => 'card', 'payment_method_id' => $method->getAttribute('id')])->assertCreated()->assertJsonStructure(['data' => ['redirect_url']]);
    expect($seen['n'])->toBe(2)->and(Http::recorded())->toHaveCount(1)->and(oncAdded($before)['orders'] ?? 0)->toBe(1)->and(oncStock($watch))->toBe(4);
});

it('tries once more and never twice, and leaves nothing behind when both fail', function () {
    Http::fake();
    $watch = oncProduct(1, 'watch', 4500);
    $token = oncCart('watchizer', $watch);
    $before = oncRows();
    $seen = oncBreak(ONC_READ, 99, 1020);
    oncPlace('watchizer', $token, 4585)->assertStatus(500)->assertJsonPath('error', 'server_error');
    expect($seen['n'])->toBe(2)->and(oncAdded($before))->toBe([])->and(oncStock($watch))->toBe(5)->and(Http::recorded())->toHaveCount(0)
        ->and(DB::table('cart_items')->join('carts', 'carts.id', '=', 'cart_items.cart_id')->where('carts.guest_token', $token)->count())->toBe(1);
});

it('never places an order again for any other error', function (string $needle, int $code, string $message) {
    $watch = oncProduct(1, 'watch', 4500);
    $token = oncCart('watchizer', $watch);
    $before = oncRows();
    $reads = oncBreak(ONC_READ, 0, 0);
    oncBreak($needle, 1, $code, $message);
    oncPlace('watchizer', $token, 4585)->assertStatus(500);
    expect($reads['n'])->toBe(1)->and(oncAdded($before))->toBe([])->and(oncStock($watch))->toBe(5);
})->with([
    'a deadlock on the number' => [ONC_READ, 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
    'a lock wait on the number' => [ONC_READ, 1205, 'Lock wait timeout exceeded; try restarting transaction'],
    'a changed row that is not the number' => ['insert into `order_items`', 1020, "Record has changed since last read in table 'catalog_products'"],
    'a duplicate in another index' => ['insert into `order_items`', 1062, "Duplicate entry '1' for key 'PRIMARY'"],
]);

it('knows the clash by its own error only', function () {
    $insert = 'insert into `orders` (`note`) values (?)';
    expect(OrderNumberClash::is(oncError(1062, "Duplicate entry '000900' for key 'orders_order_number_unique'", $insert)))->toBeTrue()
        ->and(OrderNumberClash::is(oncError(1062, "Duplicate entry 'orders_order_number_unique' for key 'orders_other_unique'", $insert)))->toBeFalse()
        ->and(OrderNumberClash::is(oncError(1020, 'Record has changed since last read', 'select * from `catalog_products` for update')))->toBeFalse()
        ->and(OrderNumberClash::is(new RuntimeException('1020 '.ONC_READ)))->toBeFalse();
});
