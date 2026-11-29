<?php

use App\Compat\CompatCart;
use App\Domain\Addons\AddonWriter;
use App\Domain\Addons\CartAddons;
use App\Domain\Orders\OrderTotals;
use App\Domain\Payment\MyFatoorahProvider;
use App\Domain\Pickup\Pickup;
use App\Domain\Pickup\PickupStores;
use App\Domain\Promotions\PromotionDiscounts;
use App\Models\Storefront\StorefrontPaymentProvider;
use App\Storefront\StorefrontCache;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\PaymentFixture;
use Tests\Support\PromotionFixture;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\withoutMiddleware;

/*
 * CART ADD-ONS (the Christmas release, 2026-11-29; App\Domain\Addons\CartAddons), through v2's cart and checkout end to
 * end, rolled back with each test. What the cart shows and remembers; the money rule
 *
 *     order total = max(0, goods + delivery − discount) + the ticked add-ons
 *
 * with free shipping and every discount decided on the goods alone; the order's own copy of what it was charged for;
 * and the amount EVERY payment method is sent - cash, WhatsApp, pay at the store, each online Paymob method, and
 * MyFatoorah - which is the order's total, add-ons included. Nothing here reaches a provider (Http::fake).
 */

const CA_CITY_COST = 85.0;

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    DB::table('shipping_cities')->where('id', caCity())->update(['shipping_cost' => number_format(CA_CITY_COST, 2, '.', '')]);
    // the copy's own add-ons (none on production's export; a developer's copy may hold some) are out of every test
    DB::table('storefront_addon_choices')->delete();
    DB::table('storefront_addons')->delete();
    // free shipping far away unless a test sets it
    caThreshold(1, 0);
    caThreshold(2, 0);
});

function caCity(): int
{
    return T::int(DB::table('shipping_cities')->orderBy('id')->value('id'));
}

function caThreshold(int $storefrontId, float|int $over): void
{
    $raw = DB::table('storefronts')->where('id', $storefrontId)->value('settings');
    $settings = is_string($raw) ? (array) json_decode($raw, true) : [];
    $settings['shipping'] = ['free_over' => $over];
    DB::table('storefronts')->where('id', $storefrontId)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    app(StorefrontCache::class)->forgetStorefront($storefrontId, T::str(DB::table('storefronts')->where('id', $storefrontId)->value('code')));
}

/**
 * The $nth visible, in-stock product of a shop with no variants, and the price it is charged at.
 *
 * @return array{id: int, price: float}
 */
function caProduct(int $storefrontId = 1, int $nth = 0): array
{
    $row = T::row(DB::table('storefront_product as sp')
        ->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
        ->where('sp.storefront_id', $storefrontId)->where('sp.is_visible', 1)
        ->whereNull('p.deleted_at')->where('p.is_active', 1)->where('p.stock_express', '>=', 3)
        ->whereNotExists(fn (Builder $q) => $q->select(DB::raw('1'))->from('catalog_product_variants as v')->whereColumn('v.product_id', 'sp.product_id'))
        ->orderBy('sp.product_id')->skip($nth)
        ->first(['sp.product_id', 'sp.effective_price', 'sp.effective_sale_price']));

    return ['id' => Row::int($row, 'product_id'), 'price' => CompatCart::catalogPrice(Row::money($row, 'effective_price'), Row::nmoney($row, 'effective_sale_price'))];
}

/** An add-on of a shop, written as the dashboard writes it. */
function caAddon(int $storefrontId, float $price, string $en = 'Gift wrapping', string $ar = 'تغليف الهدايا', bool $active = true, int $sort = 1): int
{
    return app(AddonWriter::class)->create($storefrontId, ['name_en' => $en, 'name_ar' => $ar, 'line_en' => 'One wrap for the whole order',
        'line_ar' => 'تغليفة واحدة للطلب كله', 'image_path' => null, 'price' => $price, 'is_active' => $active, 'sort_order' => $sort], null);
}

/**
 * A guest's cart on a shop with one unit of the product; its token.
 *
 * @param  array{id: int, price: float}  $product
 */
function caCart(string $code, array $product): string
{
    $token = (string) Str::uuid();
    postJson("/api/v2/{$code}/cart/items", ['product_id' => $product['id'], 'bucket' => 'Express', 'quantity' => 1], ['X-Guest-Token' => $token])->assertOk();

    return $token;
}

/** @return array<mixed> the cart after ticking (or unticking) one add-on */
function caTick(string $code, string $token, int $addon, bool $on = true): array
{
    return T::arr(putJson("/api/v2/{$code}/cart/addons/{$addon}", ['on' => $on], ['X-Guest-Token' => $token])->assertOk()->json('data'));
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function caBody(float $total, string $method = 'cash', array $extra = []): array
{
    return $extra + ['total' => $total, 'payment_method' => $method, 'address_line' => '9 Ribbon Street, Dokki', 'shipping_city_id' => caCity(),
        'phone' => '01033334444', 'guest_name' => 'Addon Buyer', 'guest_email' => 'addon.buyer@example.invalid'];
}

function caOrderId(string $number): int
{
    return T::int(DB::table('orders')->where('order_number', $number)->value('id'));
}

function caTotalOf(int $orderId): float
{
    return round(T::float(DB::table('orders')->where('id', $orderId)->value('total_price_for_order')), 2);
}

/** list − sale − promotion + delivery + add-ons = total, to the piastre */
function caAddsUp(OrderTotals $t): bool
{
    return abs(round($t->list - $t->saleDiscount - $t->promotion + $t->shipping + $t->addonsTotal, 2) - $t->total) < 0.005;
}

it('shows a shop\'s active add-ons in the team\'s order, ticks and unticks one, and never counts it in the goods', function () {
    $wrap = caAddon(1, 60.0, sort: 2);
    $flowers = caAddon(1, 250.0, 'Flowers', 'ورد', sort: 1);
    caAddon(1, 10.0, 'Switched off', 'متوقفة', active: false);
    $other = caAddon(2, 45.0);
    $p = caProduct();

    // before any cart exists the answer still says what the shop offers (the product page's notice reads it)
    $empty = T::arr(getJson('/api/v2/watchizer/cart')->assertOk()->json('data'));
    expect(array_column(T::arr($empty['addons']), 'id'))->toBe([$flowers, $wrap])
        ->and(data_get($empty, 'totals.addons'))->toBe(['lines' => [], 'total' => 0]);

    $token = caCart('watchizer', $p);
    $cart = T::arr(getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->json('data'));
    expect(array_column(T::arr($cart['addons']), 'chosen'))->toBe([false, false])
        ->and(data_get($cart, 'addons.1.name'))->toBe(['en' => 'Gift wrapping', 'ar' => 'تغليف الهدايا'])
        ->and(data_get($cart, 'addons.1.line.en'))->toBe('One wrap for the whole order')
        ->and(T::float(data_get($cart, 'addons.1.price')))->toBe(60.0);
    $subtotal = T::float(data_get($cart, 'totals.subtotal'));
    $shipping = data_get($cart, 'totals.shipping');

    $ticked = caTick('watchizer', $token, $wrap);
    expect(array_column(T::arr($ticked['addons']), 'chosen'))->toBe([false, true])
        ->and(T::float(data_get($ticked, 'totals.addons.total')))->toBe(60.0)
        ->and(data_get($ticked, 'totals.addons.lines.0.id'))->toBe($wrap)
        ->and(data_get($ticked, 'totals.addons.lines.0.name.ar'))->toBe('تغليف الهدايا')
        // the goods and the free-shipping answer are what they were: an add-on is in neither
        ->and(T::float(data_get($ticked, 'totals.subtotal')))->toBe($subtotal)
        ->and(data_get($ticked, 'totals.shipping'))->toBe($shipping);
    // ticking twice is one tick; both together are two lines, in the team's order
    caTick('watchizer', $token, $wrap);
    $both = caTick('watchizer', $token, $flowers);
    expect(DB::table('storefront_addon_choices')->count())->toBe(2)
        ->and(array_column(T::arr(data_get($both, 'totals.addons.lines')), 'id'))->toBe([$flowers, $wrap])
        ->and(T::float(data_get($both, 'totals.addons.total')))->toBe(310.0);
    $one = caTick('watchizer', $token, $flowers, false);
    expect(T::float(data_get($one, 'totals.addons.total')))->toBe(60.0);

    // refusals: another shop's add-on, one that does not exist, one switched off, and a cart with nothing in it
    foreach ([$other, 99999999] as $bad) {
        putJson("/api/v2/watchizer/cart/addons/{$bad}", ['on' => true], ['X-Guest-Token' => $token])->assertStatus(422)->assertJsonPath('error', 'addon_unavailable');
    }
    putJson("/api/v2/watchizer/cart/addons/{$wrap}", [], ['X-Guest-Token' => $token])->assertStatus(422);
    putJson("/api/v2/watchizer/cart/addons/{$wrap}", ['on' => true], ['X-Guest-Token' => (string) Str::uuid()])->assertStatus(422)->assertJsonPath('error', 'cart_empty');
    expect(DB::table('storefront_addon_choices')->count())->toBe(1);
});

it('remembers a tick across requests, and forgets it when the cart empties or the add-on is switched off or removed', function () {
    $wrap = caAddon(1, 60.0);
    $p = caProduct();
    $token = caCart('watchizer', $p);
    caTick('watchizer', $token, $wrap);
    // a later visit with the same cart: still ticked
    $again = T::arr(getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->json('data'));
    expect(data_get($again, 'addons.0.chosen'))->toBeTrue()->and(T::float(data_get($again, 'totals.addons.total')))->toBe(60.0);

    // the last line removed: nothing ticked any more, and adding a product again does not bring it back
    $line = T::int(data_get($again, 'items.0.id'));
    $emptied = T::arr(deleteJson("/api/v2/watchizer/cart/items/{$line}", [], ['X-Guest-Token' => $token])->assertOk()->json('data'));
    expect(T::float(data_get($emptied, 'totals.addons.total')))->toBe(0.0)->and(DB::table('storefront_addon_choices')->count())->toBe(0);
    postJson('/api/v2/watchizer/cart/items', ['product_id' => $p['id'], 'bucket' => 'Express', 'quantity' => 1], ['X-Guest-Token' => $token])->assertOk();
    expect(data_get(getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->json('data'), 'addons.0.chosen'))->toBeFalse();

    // switched off by the team: out of the cart at once, its tick gone
    caTick('watchizer', $token, $wrap);
    app(AddonWriter::class)->update(1, $wrap, ['name_en' => 'Gift wrapping', 'name_ar' => 'تغليف الهدايا', 'line_en' => null, 'line_ar' => null,
        'image_path' => null, 'price' => 60, 'is_active' => false, 'sort_order' => 1], null);
    $off = T::arr(getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->json('data'));
    expect($off['addons'])->toBe([])->and(T::float(data_get($off, 'totals.addons.total')))->toBe(0.0)
        ->and(DB::table('storefront_addon_choices')->count())->toBe(0);

    // removed by the team while ticked
    $second = caAddon(1, 30.0, 'Card', 'كارت');
    caTick('watchizer', $token, $second);
    expect(app(AddonWriter::class)->delete(1, $second))->toBeTrue()->and(app(AddonWriter::class)->delete(2, $wrap))->toBeFalse();
    expect(DB::table('storefront_addon_choices')->count())->toBe(0)
        ->and(T::arr(getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->json('data'))['addons'])->toBe([]);
});

it('charges a ticked add-on as its own line on a cash order, refuses a total without it, and keeps the order\'s own copy', function () {
    $wrap = caAddon(1, 60.0);
    $p = caProduct();
    $token = caCart('watchizer', $p);
    caTick('watchizer', $token, $wrap);
    $goods = round($p['price'] + CA_CITY_COST, 2);

    // the total the page would send had it ignored the add-on: refused, with the server's number
    $refused = postJson('/api/v2/watchizer/orders', caBody($goods), ['X-Guest-Token' => $token])->assertStatus(422)->assertJsonPath('error', 'total_mismatch');
    expect(T::float($refused->json('server_total')))->toBe(round($goods + 60, 2));
    expect(DB::table('order_addons')->count())->toBe(0);

    $res = postJson('/api/v2/watchizer/orders', caBody($goods + 60), ['X-Guest-Token' => $token])->assertCreated();
    $orderId = caOrderId(T::str($res->json('data.order_number')));
    expect(caTotalOf($orderId))->toBe(round($goods + 60, 2))
        ->and(T::float($res->json('data.total')))->toBe(round($goods + 60, 2))
        ->and($res->json('data.addons'))->toBe([['name' => ['en' => 'Gift wrapping', 'ar' => 'تغليف الهدايا'], 'price' => 60]]);
    $row = T::row(DB::table('order_addons')->where('order_id', $orderId)->first());
    expect(T::int($row->addon_id))->toBe($wrap)->and(T::str($row->name_en))->toBe('Gift wrapping')->and(T::str($row->name_ar))->toBe('تغليف الهدايا')
        ->and(T::float($row->price))->toBe(60.0);
    // the cart and its ticks are gone with the order
    expect(DB::table('storefront_addon_choices')->count())->toBe(0);

    $totals = OrderTotals::of($orderId);
    expect($totals)->not->toBeNull();
    assert($totals instanceof OrderTotals);
    expect($totals->shipping)->toBe(CA_CITY_COST)->and($totals->addonsTotal)->toBe(60.0)->and($totals->unexplained())->toBe(0.0)
        ->and($totals->addons)->toBe([['name' => ['en' => 'Gift wrapping', 'ar' => 'تغليف الهدايا'], 'price' => 60.0]])
        ->and(caAddsUp($totals))->toBeTrue();

    // the team renames it, reprices it, then removes it: the order still says what it was charged for
    app(AddonWriter::class)->update(1, $wrap, ['name_en' => 'Luxury wrap', 'name_ar' => 'تغليف فاخر', 'line_en' => null, 'line_ar' => null,
        'image_path' => null, 'price' => 95, 'is_active' => true, 'sort_order' => 1], null);
    app(AddonWriter::class)->delete(1, $wrap);
    $after = OrderTotals::of($orderId);
    assert($after instanceof OrderTotals);
    expect($after->addons)->toBe($totals->addons)->and($after->shipping)->toBe(CA_CITY_COST)->and(caTotalOf($orderId))->toBe(round($goods + 60, 2));
});

it('places an order with no add-on exactly as before: no line, no row, the same total', function () {
    caAddon(1, 60.0);
    $p = caProduct();
    $token = caCart('watchizer', $p);
    $res = postJson('/api/v2/watchizer/orders', caBody(round($p['price'] + CA_CITY_COST, 2)), ['X-Guest-Token' => $token])->assertCreated();
    $orderId = caOrderId(T::str($res->json('data.order_number')));
    $totals = OrderTotals::of($orderId);
    assert($totals instanceof OrderTotals);
    expect($res->json('data.addons'))->toBe([])->and(DB::table('order_addons')->where('order_id', $orderId)->count())->toBe(0)
        ->and($totals->addons)->toBe([])->and($totals->addonsTotal)->toBe(0.0)->and($totals->shipping)->toBe(CA_CITY_COST)->and(caAddsUp($totals))->toBeTrue();
});

it('never counts an add-on toward free shipping, and still charges it on an order that ships free', function () {
    $wrap = caAddon(1, 60.0);
    $p = caProduct();
    // the goods are one pound short of the threshold; with the add-on they would pass it: delivery is still charged
    caThreshold(1, $p['price'] + 1);
    $token = caCart('watchizer', $p);
    $cart = caTick('watchizer', $token, $wrap);
    expect(data_get($cart, 'totals.shipping.free'))->toBeFalse()->and(T::float(data_get($cart, 'totals.shipping.remaining')))->toBe(1.0);
    $res = postJson('/api/v2/watchizer/orders', caBody(round($p['price'] + CA_CITY_COST + 60, 2)), ['X-Guest-Token' => $token])->assertCreated();
    $short = OrderTotals::of(caOrderId(T::str($res->json('data.order_number'))));
    assert($short instanceof OrderTotals);
    expect($short->freeShipping)->toBeFalse()->and($short->shipping)->toBe(CA_CITY_COST)->and($short->addonsTotal)->toBe(60.0);

    // the goods reach the threshold: delivery is free, the add-on is not
    caThreshold(1, $p['price']);
    $token = caCart('watchizer', $p);
    caTick('watchizer', $token, $wrap);
    $refused = postJson('/api/v2/watchizer/orders', caBody(round($p['price'] + CA_CITY_COST + 60, 2)), ['X-Guest-Token' => $token])->assertStatus(422);
    expect(T::float($refused->json('server_total')))->toBe(round($p['price'] + 60, 2));
    $res = postJson('/api/v2/watchizer/orders', caBody(round($p['price'] + 60, 2)), ['X-Guest-Token' => $token])->assertCreated();
    $free = OrderTotals::of(caOrderId(T::str($res->json('data.order_number'))));
    assert($free instanceof OrderTotals);
    expect($free->freeShipping)->toBeTrue()->and($free->shipping)->toBe(0.0)->and($free->addonsTotal)->toBe(60.0)->and($free->total)->toBe(round($p['price'] + 60, 2))
        ->and(caAddsUp($free))->toBeTrue();
});

it('never lets a discount reduce an add-on: it comes off the goods and the delivery, and the add-on is added whole', function () {
    $wrap = caAddon(1, 60.0);
    $p = caProduct();
    PromotionFixture::moneyRewards(true, 1);
    PromotionFixture::rule([PromotionFixture::subtotalAtLeast(1)], [PromotionFixture::fixedDiscount(50)], priority: 1000);
    $token = caCart('watchizer', $p);
    $cart = caTick('watchizer', $token, $wrap);
    // the cart's preview takes 50 off the goods; the add-on line is untouched
    expect(T::float(data_get($cart, 'totals.promotion.discount')))->toBe(50.0)->and(T::float(data_get($cart, 'totals.addons.total')))->toBe(60.0);

    $res = postJson('/api/v2/watchizer/orders', caBody(round($p['price'] + CA_CITY_COST + 60, 2)), ['X-Guest-Token' => $token])->assertCreated();
    $orderId = caOrderId(T::str($res->json('data.order_number')));
    expect(caTotalOf($orderId))->toBe(round($p['price'] + CA_CITY_COST - 50 + 60, 2));
    $t = OrderTotals::of($orderId);
    assert($t instanceof OrderTotals);
    expect($t->promotion)->toBe(50.0)->and($t->shipping)->toBe(CA_CITY_COST)->and($t->addonsTotal)->toBe(60.0)->and(caAddsUp($t))->toBeTrue();

    // a discount of the whole goods (100%): what is left is the delivery and the add-on, in full
    DB::table('promotion_rules')->update(['is_active' => 0]);
    PromotionFixture::rule([PromotionFixture::subtotalAtLeast(1)], [PromotionFixture::percentDiscount(100)], priority: 2000);
    $q = caProduct(1, 1);
    $token = caCart('watchizer', $q);
    caTick('watchizer', $token, $wrap);
    $res = postJson('/api/v2/watchizer/orders', caBody(round($q['price'] + CA_CITY_COST + 60, 2)), ['X-Guest-Token' => $token])->assertCreated();
    $orderId = caOrderId(T::str($res->json('data.order_number')));
    $discount = T::float(PromotionDiscounts::forOrder($orderId)['amount'] ?? 0);
    expect($discount)->toBeGreaterThan(0.0)
        ->and(caTotalOf($orderId))->toBe(round(max(0.0, $q['price'] + CA_CITY_COST - $discount) + 60, 2))
        ->and(caTotalOf($orderId))->toBeGreaterThanOrEqual(60.0);
    $t = OrderTotals::of($orderId);
    assert($t instanceof OrderTotals);
    expect($t->addonsTotal)->toBe(60.0)->and(caAddsUp($t))->toBeTrue();
});

it('sends EVERY online Paymob method the order\'s total, add-on included, as one amount and no line items', function () {
    $provider = PaymentFixture::paymob();
    DB::table('storefront_payment_providers')->where('id', $provider->getAttribute('id'))->update(['settings' => json_encode(['callback_base' => 'https://api.watchizereg.com'])]);
    Http::fake(['*/intention/' => fn (ClientRequest $r) => Http::response(['client_secret' => 'cs_addon', 'id' => 'intent_addon'], 200)]);
    $wrap = caAddon(1, 60.0);
    $rows = [];
    foreach (DB::table('storefront_payment_methods as m')->join('storefront_payment_providers as pp', 'pp.id', '=', 'm.storefront_payment_provider_id')
        ->where('pp.storefront_id', 1)->where('pp.provider', 'paymob')->where('m.is_enabled', 1)->orderBy('m.sort')->get(['m.id', 'm.method']) as $raw) {
        $rows[] = ['id' => Row::int(Row::cast($raw), 'id'), 'method' => Row::str(Row::cast($raw), 'method')];
    }
    expect(count($rows))->toBeGreaterThanOrEqual(1);
    $methods = [];
    foreach ($rows as $n => $row) {
        $p = caProduct(1, $n);
        $token = caCart('watchizer', $p);
        caTick('watchizer', $token, $wrap);
        $expected = round($p['price'] + CA_CITY_COST + 60, 2);
        // a method's own order limits are not what is under test: a total outside them is refused before any write
        $res = postJson('/api/v2/watchizer/orders', caBody($expected, 'card', ['payment_method_id' => $row['id']]), ['X-Guest-Token' => $token]);
        if ($res->status() === 422 && in_array($res->json('error'), ['method_limit', 'payment_method_unavailable'], true)) {
            continue;
        }
        $res->assertCreated();
        $orderId = caOrderId(T::str($res->json('data.order_number')));
        $sent = Http::recorded()->last();
        $intention = T::arr(T::arr($sent)[0] instanceof ClientRequest ? T::arr($sent)[0]->data() : []);
        expect(caTotalOf($orderId))->toBe($expected, $row['method'])
            ->and(T::int($intention['amount'] ?? 0))->toBe((int) round($expected * 100), $row['method'])
            ->and($intention['items'] ?? null)->toBe([], $row['method'])
            ->and(DB::table('order_addons')->where('order_id', $orderId)->count())->toBe(1);
        $methods[] = $row['method'];
    }
    // the card itself is always among them
    expect($methods)->toContain('card');
    expect(count($methods))->toBe(Http::recorded()->count());
});

it('charges the add-on on a WhatsApp order and on a pickup paid at the store, where there is no delivery at all', function () {
    $wrap = caAddon(1, 60.0);
    $p = caProduct();
    $token = caCart('watchizer', $p);
    caTick('watchizer', $token, $wrap);
    $res = postJson('/api/v2/watchizer/orders', caBody(round($p['price'] + CA_CITY_COST + 60, 2), 'whatsapp'), ['X-Guest-Token' => $token])->assertCreated();
    expect(caTotalOf(caOrderId(T::str($res->json('data.order_number')))))->toBe(round($p['price'] + CA_CITY_COST + 60, 2));

    // Brand Fashion, pick up in store, paid at the store: goods + its own add-on, nothing for delivery
    $bfWrap = caAddon(2, 45.0);
    DB::table(PickupStores::TABLE)->where('storefront_id', 2)->update(['hours_en' => 'Daily 11:00–23:00', 'hours_ar' => 'يوميًا ١١ ص – ١١ م']);
    Pickup::setEnabled(2, true, 'Brand Fashion');
    $method = T::int(DB::table('storefront_payment_methods as m')->join('storefront_payment_providers as pp', 'pp.id', '=', 'm.storefront_payment_provider_id')
        ->where('pp.storefront_id', 2)->where('pp.provider', 'store')->where('m.method', 'store')->value('m.id'));
    DB::table('storefront_payment_methods')->where('id', $method)->update(['is_enabled' => true]);
    $store = PickupStores::forStorefront(2, activeOnly: true)[0]['id'];
    $b = caProduct(2);
    $token = caCart('brandfashion', $b);
    $cart = caTick('brandfashion', $token, $bfWrap);
    expect(T::float(data_get($cart, 'totals.addons.total')))->toBe(45.0);
    $res = postJson('/api/v2/brandfashion/orders', ['total' => round($b['price'] + 45, 2), 'payment_method' => 'cash', 'payment_method_id' => $method,
        'fulfilment' => 'pickup', 'pickup_store_id' => $store, 'phone' => '01012345678', 'guest_name' => 'Pickup Buyer', 'guest_email' => 'pickup.addon@example.invalid'],
        ['X-Guest-Token' => $token])->assertCreated();
    $orderId = caOrderId(T::str($res->json('data.order_number')));
    $t = OrderTotals::of($orderId);
    assert($t instanceof OrderTotals);
    expect(caTotalOf($orderId))->toBe(round($b['price'] + 45, 2))->and($t->shipping)->toBe(0.0)->and($t->addonsTotal)->toBe(45.0)->and(caAddsUp($t))->toBeTrue()
        ->and(T::int(DB::table('orders')->where('id', $orderId)->value('storefront_id')))->toBe(2);
    // the slip the store keeps with the parcel lists the add-on with the items
    $slip = T::str(actingAs(Staff::admin())->get("/manage/orders/{$orderId}/pickup/slip")->assertOk()->getContent());
    expect(str_contains($slip, 'Gift wrapping'))->toBeTrue()->and(str_contains($slip, 'تغليف الهدايا'))->toBeTrue()->and(str_contains($slip, '45.00'))->toBeTrue();
});

it('sends MyFatoorah the order\'s total, add-on included, as the invoice value', function () {
    config(['services.myfatoorah.base_url' => 'https://apitest.myfatoorah.test']);
    $provider = StorefrontPaymentProvider::query()->updateOrCreate(['storefront_id' => 2, 'provider' => MyFatoorahProvider::KEY],
        ['is_enabled' => true, 'credentials' => ['api_key' => 'mf-test-key', 'webhook_secret' => 'mf-test-webhook'], 'settings' => ['callback_base' => 'https://api.brandfashionegy.com']]);
    // one method row serves a method key per shop: any other contract's card row on this copy steps aside for the test
    DB::table('storefront_payment_methods')->where('method', 'card')
        ->whereIn('storefront_payment_provider_id', DB::table('storefront_payment_providers')->where('storefront_id', 2)->where('id', '!=', $provider->getAttribute('id'))->select('id'))
        ->update(['is_enabled' => 0]);
    $method = PaymentFixture::method($provider, 'card', 'vm');
    Http::fake([
        'https://apitest.myfatoorah.test/v2/InitiatePayment' => Http::response(['IsSuccess' => true, 'Data' => ['PaymentMethods' => [
            ['PaymentMethodId' => 2, 'PaymentMethodCode' => 'vm', 'PaymentMethodEn' => 'VISA/MASTER', 'CurrencyIso' => 'EGP'],
        ]]]),
        'https://apitest.myfatoorah.test/v2/ExecutePayment' => Http::response(['IsSuccess' => true, 'Data' => ['InvoiceId' => 7771, 'PaymentURL' => 'https://demo.myfatoorah.test/pay/addon']]),
    ]);
    $wrap = caAddon(2, 45.0);
    $b = caProduct(2);
    $token = caCart('brandfashion', $b);
    caTick('brandfashion', $token, $wrap);
    $expected = round($b['price'] + CA_CITY_COST + 45, 2);
    $res = postJson('/api/v2/brandfashion/orders', caBody($expected, 'card', ['payment_method_id' => $method->getAttribute('id')]), ['X-Guest-Token' => $token]);
    $res->assertCreated();
    expect($res->json('data.redirect_url'))->toBe('https://demo.myfatoorah.test/pay/addon');
    $orderId = caOrderId(T::str($res->json('data.order_number')));
    $values = [];
    foreach (Http::recorded() as $pair) {
        $request = T::arr($pair)[0];
        if ($request instanceof ClientRequest && str_ends_with($request->url(), '/v2/ExecutePayment')) {
            $values[] = T::float($request->data()['InvoiceValue'] ?? 0);
            expect(array_key_exists('InvoiceItems', $request->data()))->toBeFalse();
        }
    }
    expect($values)->toBe([$expected])->and(caTotalOf($orderId))->toBe($expected);
});

it('reports the order\'s total, add-on included, as the value of the server\'s purchase events (the rule they already used)', function () {
    $wrap = caAddon(1, 60.0);
    $p = caProduct();
    $token = caCart('watchizer', $p);
    caTick('watchizer', $token, $wrap);
    $expected = round($p['price'] + CA_CITY_COST + 60, 2);
    config(['services.tiktok_events.token' => 'test-token-abc123', 'services.tiktok_events.pixel_id' => 'TESTPIXEL']);
    $res = postJson('/api/v2/watchizer/orders', caBody($expected), ['X-Guest-Token' => $token])->assertCreated();
    $orderId = caOrderId(T::str($res->json('data.order_number')));
    $event = T::arr(json_decode(T::str(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->value('payload')), true));
    // CompletePayment's value is orders.total_price_for_order; its contents are the PRODUCT lines only
    expect(T::float(data_get($event, 'properties.value')))->toBe($expected)
        ->and(count(T::arr(data_get($event, 'properties.contents'))))->toBe(1);
    Http::assertNothingSent();
});

it('leaves no tick behind when carts:prune removes an idle guest cart', function () {
    $wrap = caAddon(1, 60.0);
    $token = caCart('watchizer', caProduct());
    caTick('watchizer', $token, $wrap);
    $cartId = T::int(DB::table('carts')->where('guest_token', $token)->value('id'));
    DB::table('carts')->where('id', $cartId)->update(['updated_at' => now()->subDays(400), 'created_at' => now()->subDays(400)]);
    DB::table('cart_items')->where('cart_id', $cartId)->update(['updated_at' => now()->subDays(400), 'created_at' => now()->subDays(400)]);
    Artisan::call('carts:prune');
    expect(DB::table('carts')->where('id', $cartId)->exists())->toBeFalse()
        ->and(DB::table('storefront_addon_choices')->where('cart_id', $cartId)->count())->toBe(0);
    expect(CartAddons::chosen(1, $cartId))->toBe([]);
});
