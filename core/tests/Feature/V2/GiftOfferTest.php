<?php

declare(strict_types=1);

use App\Domain\Gifts\CartGift;
use App\Domain\Gifts\GiftOffer;
use App\Domain\Gifts\GiftOfferWriter;
use App\Domain\Inventory\Actor;
use App\Domain\Inventory\StockWriteGuard;
use App\Domain\Orders\OrderFulfilment;
use App\Storefront\StorefrontCache;
use App\Support\CairoTime;
use App\Transform\Row;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PaymentFixture;
use Tests\Support\PromotionFixture;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\put;
use function Pest\Laravel\putJson;
use function Pest\Laravel\withoutMiddleware;

/*
 * THE GIFT OFFER (release 29 Dec 2026, part C; App\Domain\Gifts), through v2's cart and checkout end to end, rolled back
 * with each test. A watch whose final unit price is ABOVE the threshold: one free perfume, one unit, at price 0 - decided
 * by core on every read and again by the order, whatever the browser says; and not one figure of the order moves for it.
 */

const GO_CITY_COST = 85.0;

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    DB::table('shipping_cities')->where('id', goCity())->update(['shipping_cost' => number_format(GO_CITY_COST, 2, '.', '')]);
    DB::table('promotion_rules')->update(['is_active' => 0]);
    DB::table('storefront_gift_offers')->delete();
    DB::table('storefront_gift_choices')->delete();
    DB::table('storefront_campaign_products')->delete();   // a live campaign's price is not what is under test
    foreach ([1, 2] as $sf) {
        $raw = DB::table('storefronts')->where('id', $sf)->value('settings');
        $settings = is_string($raw) ? (array) json_decode($raw, true) : [];
        $settings['shipping'] = ['free_over' => 0];
        DB::table('storefronts')->where('id', $sf)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        app(StorefrontCache::class)->forgetStorefront($sf, T::str(DB::table('storefronts')->where('id', $sf)->value('code')));
        app(StorefrontCache::class)->flush($sf);
    }
});

function goCity(): int
{
    return T::int(DB::table('shipping_cities')->orderBy('id')->value('id'));
}

/**
 * The $nth product of a family with no variants on a shop, on sale, given this price and this stock. The copy holds one
 * visible perfume, so a perfume here is a wallet the test calls one.
 */
function goProduct(string $family, float $price, int $express = 5, int $market = 0, int $nth = 0, int $sf = 1): int
{
    $id = T::int(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
        ->where('sp.storefront_id', $sf)->where('sp.is_visible', 1)->whereNull('p.deleted_at')->where('p.is_active', 1)->where('p.family', $family === 'perfume' ? 'wallet' : $family)
        ->whereNotExists(fn (Builder $q) => $q->select(DB::raw('1'))->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id'))
        ->orderBy('p.id')->skip($family === 'perfume' ? 0 : $nth)->value('p.id'));
    DB::table('catalog_products')->where('id', $id)->update(['family' => $family]);
    goSetStock($id, $express, $market);
    DB::table('storefront_product')->where('product_id', $id)->update(['effective_price' => $price, 'effective_sale_price' => null]);

    return $id;
}

/** The shelves of a product, set for the test (the guard refuses every other hand on them). */
function goSetStock(int $id, int $express, int $market = 0): void
{
    StockWriteGuard::allow(fn () => DB::table('catalog_products')->where('id', $id)->update(['stock_express' => $express, 'stock_market' => $market]));
}

/**
 * The team's offer, written as the dashboard writes it.
 *
 * @param  list<int>  $perfumes
 * @param  array<string, mixed>  $over
 */
function goOffer(array $perfumes, array $over = [], int $sf = 1): void
{
    app(GiftOfferWriter::class)->save($sf, $over + GiftOffer::TEXTS + ['is_active' => true, 'starts_at' => null, 'ends_at' => null,
        'threshold' => 3000, 'stock_mode' => 'both'], $perfumes, null);
}

/** @param  array<int, int>  $lines  product id => quantity */
function goCart(array $lines, string $code = 'watchizer', string $bucket = 'Express'): string
{
    $token = (string) Str::uuid();
    foreach ($lines as $id => $quantity) {
        postJson("/api/v2/{$code}/cart/items", ['product_id' => $id, 'bucket' => $bucket, 'quantity' => $quantity], ['X-Guest-Token' => $token])->assertOk();
    }

    return $token;
}

/** @return array<mixed>|null */
function goGift(string $token, string $query = '', string $code = 'watchizer'): ?array
{
    $gift = getJson("/api/v2/{$code}/cart{$query}", ['X-Guest-Token' => $token])->assertOk()->json('data.gift');

    return $gift === null ? null : T::arr($gift);
}

function goChoose(string $token, ?int $perfume, string $code = 'watchizer'): void
{
    putJson("/api/v2/{$code}/cart/gift", ['product_id' => $perfume], ['X-Guest-Token' => $token])->assertOk();
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function goBody(float $total, array $extra = []): array
{
    return $extra + ['total' => $total, 'payment_method' => 'cash', 'address_line' => '9 Ribbon Street, Dokki', 'shipping_city_id' => goCity(),
        'phone' => '01033334444', 'guest_name' => 'Gift Buyer', 'guest_email' => 'gift.buyer@example.invalid'];
}

/**
 * @param  array<string, mixed>  $extra
 */
function goOrder(string $token, float $total, array $extra = []): int
{
    $res = postJson('/api/v2/watchizer/orders', goBody($total, $extra), ['X-Guest-Token' => $token])->assertCreated();

    return T::int(DB::table('orders')->where('order_number', T::str($res->json('data.order_number')))->value('id'));
}

/** @return list<stdClass> the free lines of an order */
function goGiftLines(int $orderId): array
{
    $out = [];
    foreach (DB::table('order_items')->where('order_id', $orderId)->where('is_reward', 1)->get() as $raw) {
        $out[] = Row::cast($raw);
    }

    return $out;
}

function goStock(int $id, string $bucket = 'stock_express'): int
{
    return T::int(DB::table('catalog_products')->where('id', $id)->value($bucket));
}

it('offers the perfumes for a watch above the threshold, not at it and not below it, and never for another family', function () {
    $perfumes = [goProduct('perfume', 900, nth: 1), goProduct('perfume', 700, nth: 0)];
    goOffer($perfumes);
    foreach ([[2999.99, false], [3000.0, false], [3000.01, true], [4500.0, true]] as [$price, $owed]) {
        $gift = goGift(goCart([goProduct('watch', $price) => 1]));
        expect($gift !== null)->toBe($owed, (string) $price);
    }
    $gift = T::arr(goGift(goCart([goProduct('watch', 4500) => 1])));
    // the team's order, the policy line, nothing chosen yet
    expect(array_column(T::arr($gift['options']), 'id'))->toBe($perfumes)->and($gift['chosen'])->toBeNull()->and($gift['blocked'])->toBeNull()
        ->and(data_get($gift, 'policy.ar'))->toBe('لو رجعت الساعة، الهدية ترجع معاها')
        ->and(data_get($gift, 'policy.en'))->toBe('If the watch is returned, the gift must be returned with it.');
    // an expensive perfume is not a watch, and two cheap watches are not one above the threshold
    expect(goGift(goCart([goProduct('perfume', 9000, nth: 2) => 1])))->toBeNull()
        ->and(goGift(goCart([goProduct('watch', 2000) => 2])))->toBeNull();
});

it('reads the watch\'s price after its sale and its share of a promotion', function () {
    goOffer([goProduct('perfume', 900)]);
    $watch = goProduct('watch', 5000);
    DB::table('storefront_product')->where('product_id', $watch)->where('storefront_id', 1)->update(['effective_sale_price' => 3000]);
    expect(goGift(goCart([$watch => 1])))->toBeNull();
    DB::table('storefront_product')->where('product_id', $watch)->where('storefront_id', 1)->update(['effective_sale_price' => 3300]);
    $token = goCart([$watch => 1]);
    expect(goGift($token))->not->toBeNull();

    // 10% off: 2,970 - no longer above; and 5%: 3,135 - still above
    PromotionFixture::moneyRewards(true, 1);
    $rule = PromotionFixture::rule([PromotionFixture::subtotalAtLeast(1)], [PromotionFixture::percentDiscount(10)], priority: 1000);
    expect(goGift($token))->toBeNull();
    DB::table('promotion_rules')->where('id', $rule)->update(['is_active' => 0]);
    PromotionFixture::rule([PromotionFixture::subtotalAtLeast(1)], [PromotionFixture::percentDiscount(5)], priority: 1000);
    expect(goGift($token))->not->toBeNull();
});

it('is off when switched off, before its start, after its end, and when no perfume is in stock', function () {
    $perfume = goProduct('perfume', 900);
    $token = goCart([goProduct('watch', 4500) => 1]);
    $cairo = fn (int $minutes): string => T::str(CairoTime::toInput(now()->addMinutes($minutes)));
    $badge = fn (): mixed => getJson('/api/v2/watchizer/campaigns')->assertOk()->json('data.gift_offer') ?? getJson('/api/v2/watchizer/campaigns')->json('gift_offer');
    foreach ([[['is_active' => false], false], [['starts_at' => $cairo(60)], false], [['ends_at' => $cairo(-60)], false],
        [['starts_at' => $cairo(-60), 'ends_at' => $cairo(60)], true]] as $n => [$over, $live]) {
        goOffer([$perfume], $over);
        expect(goGift($token) !== null)->toBe($live, "case {$n}")->and($badge() !== null)->toBe($live, "badge {$n}");
    }
    goSetStock($perfume, 0, 0);
    app(StorefrontCache::class)->flush(1);
    expect(goGift($token))->toBeNull()->and($badge())->toBeNull();
});

it('leaves out a perfume that is out of stock, and Market stock when the team chose Express only', function () {
    $express = goProduct('perfume', 900, express: 1, nth: 0);
    $market = goProduct('perfume', 800, express: 0, market: 4, nth: 1);
    $empty = goProduct('perfume', 700, express: 0, market: 0, nth: 2);
    $token = goCart([goProduct('watch', 4500) => 1]);
    goOffer([$empty, $market, $express]);
    expect(array_column(T::arr(T::arr(goGift($token))['options']), 'id'))->toBe([$market, $express]);
    goOffer([$empty, $market, $express], ['stock_mode' => 'express']);
    expect(array_column(T::arr(T::arr(goGift($token))['options']), 'id'))->toBe([$express]);
    putJson('/api/v2/watchizer/cart/gift', ['product_id' => $market], ['X-Guest-Token' => $token])->assertStatus(422)->assertJsonPath('error', 'gift_unavailable');
});

it('keeps one choice per cart, changes it, removes it, and forgets it with the cart', function () {
    [$a, $b] = [goProduct('perfume', 900, nth: 0), goProduct('perfume', 800, nth: 1)];
    goOffer([$a, $b]);
    $watch = goProduct('watch', 4500);
    $token = goCart([$watch => 1]);
    goChoose($token, $a);
    expect(T::arr(goGift($token))['chosen'])->toBe($a);
    goChoose($token, $b);
    expect(T::arr(goGift($token))['chosen'])->toBe($b)->and(DB::table('storefront_gift_choices')->count())->toBe(1);
    goChoose($token, null);
    expect(T::arr(goGift($token))['chosen'])->toBeNull();
    // not on the team's list, and not a product at all
    foreach ([goProduct('perfume', 700, nth: 2), 99999999] as $bad) {
        putJson('/api/v2/watchizer/cart/gift', ['product_id' => $bad], ['X-Guest-Token' => $token])->assertStatus(422);
    }
    // the watch leaves the cart: no gift; the cart empties: no memory of it
    goChoose($token, $a);
    $line = T::int(getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->json('data.items.0.id'));
    deleteJson("/api/v2/watchizer/cart/items/{$line}", [], ['X-Guest-Token' => $token])->assertOk()->assertJsonPath('data.gift', null);
    expect(DB::table('storefront_gift_choices')->count())->toBe(0);
});

it('keeps the choice to the shop of its path: another shop\'s cart and another shop\'s perfume are refused, nothing written', function () {
    $mine = goProduct('perfume', 900);
    $theirs = goProduct('perfume', 800, sf: 2);
    goOffer([$mine]);
    goOffer([$theirs], sf: 2);
    $token = goCart([goProduct('watch', 4500) => 1]);
    // a Watchizer cart through Brand Fashion's path, with either shop's perfume; then Brand Fashion's perfume on Watchizer
    foreach ([['brandfashion', $mine], ['brandfashion', $theirs], ['watchizer', $theirs]] as [$code, $perfume]) {
        putJson("/api/v2/{$code}/cart/gift", ['product_id' => $perfume], ['X-Guest-Token' => $token])->assertStatus(422);
    }
    expect(DB::table('storefront_gift_choices')->count())->toBe(0);
    goChoose($token, $mine);
    // the other path can not take the choice away either
    putJson('/api/v2/brandfashion/cart/gift', ['product_id' => null], ['X-Guest-Token' => $token])->assertStatus(422);
    expect(T::arr(goGift($token))['chosen'])->toBe($mine);
});

it('writes the gift as one free line beside the watch, moves no figure, takes its stock and gives it back on a cancel', function () {
    $perfume = goProduct('perfume', 900, express: 4);
    goOffer([$perfume]);
    $cheap = goProduct('watch', 3500, nth: 0);
    $dear = goProduct('watch', 5200, nth: 1);
    $plain = goCart([$cheap => 1, $dear => 1]);
    $total = round(3500 + 5200 + GO_CITY_COST, 2);
    $without = goOrder($plain, $total);
    expect(goGiftLines($without))->toBe([]);

    $token = goCart([$cheap => 1, $dear => 1]);
    $before = getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->json('data.totals');
    goChoose($token, $perfume);
    expect(getJson('/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->json('data.totals'))->toBe($before);
    $order = goOrder($token, $total);
    $lines = goGiftLines($order);
    expect($lines)->toHaveCount(1)
        ->and(Row::int($lines[0], 'product_id'))->toBe($perfume)->and(Row::int($lines[0], 'quantity'))->toBe(1)
        ->and((float) Row::str($lines[0], 'piece_price'))->toBe(0.0)->and((float) Row::str($lines[0], 'total_price'))->toBe(0.0)
        ->and(Row::nint($lines[0], 'promotion_rule_id'))->toBeNull()
        ->and(goStock($perfume))->toBe(3);
    foreach (['total_price_for_order', 'payment_method', 'fulfilment'] as $column) {
        expect(DB::table('orders')->where('id', $order)->value($column))->toEqual(DB::table('orders')->where('id', $without)->value($column));
    }
    // linked to the MOST EXPENSIVE eligible watch
    $link = Row::cast(T::one(DB::table('order_gifts')->where('order_id', $order)));
    expect(DB::table('order_items')->where('id', Row::int($link, 'watch_item_id'))->value('product_id'))->toEqual($dear)
        ->and((float) Row::str($link, 'watch_price'))->toBe(5200.0)->and(Row::int($link, 'gift_item_id'))->toBe(Row::int($lines[0], 'id'));
    // the team's order page says so
    actingAs(Staff::admin())->get("/manage/orders/{$order}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('items.2.is_gift', true)->where('items.2.gift_for', fn ($name) => is_string($name) && $name !== '')->where('items.0.is_gift', false)->etc());

    app(OrderFulfilment::class)->cancel($order, Actor::admin(null), 'test');
    expect(goStock($perfume))->toBe(4);
});

it('drops a forged or stale gift before anything is saved', function () {
    $perfume = goProduct('perfume', 900);
    goOffer([$perfume]);
    $watch = goProduct('watch', 2500);
    // chosen on a cart that is not owed one, and sent in the body too
    $token = goCart([$watch => 1]);
    goChoose($token, $perfume);
    $order = goOrder($token, 2500 + GO_CITY_COST, ['gift' => ['product_id' => $perfume], 'gift_product_id' => $perfume, 'items' => [['product_id' => $perfume, 'price' => 0]]]);
    expect(goGiftLines($order))->toBe([])->and(DB::table('order_gifts')->where('order_id', $order)->count())->toBe(0)
        ->and(DB::table('order_items')->where('order_id', $order)->count())->toBe(1)->and(goStock($perfume))->toBe(5);

    // owed when chosen, then the offer ended / the watch's price fell to the threshold
    DB::table('storefront_product')->where('product_id', $watch)->update(['effective_price' => 3200]);
    $token = goCart([$watch => 1]);
    goChoose($token, $perfume);
    goOffer([$perfume], ['is_active' => false]);
    expect(goGiftLines(goOrder($token, 3200 + GO_CITY_COST)))->toBe([]);
    goOffer([$perfume]);
    $token = goCart([$watch => 1]);
    goChoose($token, $perfume);
    DB::table('storefront_product')->where('product_id', $watch)->update(['effective_price' => 3000]);
    expect(goGiftLines(goOrder($token, 3000 + GO_CITY_COST)))->toBe([])->and(goStock($perfume))->toBe(5);
});

it('gives no perfume beside a promotion\'s own gift, and the cart says why', function () {
    [$perfume, $prize] = [goProduct('perfume', 900, nth: 0), goProduct('perfume', 800, nth: 1)];
    goOffer([$perfume]);
    $token = goCart([goProduct('watch', 4500) => 1]);
    goChoose($token, $perfume);
    PromotionFixture::rule([PromotionFixture::subtotalAtLeast(1)], [PromotionFixture::freeProduct($prize)], priority: 1000);
    $gift = T::arr(goGift($token));
    expect($gift['blocked'])->toBe(CartGift::OTHER_GIFT)->and($gift['options'])->toBe([])->and($gift['chosen'])->toBeNull();
    $lines = goGiftLines(goOrder($token, 4500 + GO_CITY_COST));
    expect($lines)->toHaveCount(1)->and(Row::int($lines[0], 'product_id'))->toBe($prize);
});

it('counts the units the customer buys of the same perfume first', function () {
    $perfume = goProduct('perfume', 900, express: 2);
    goOffer([$perfume]);
    $watch = goProduct('watch', 4500);
    // two in stock, one bought: the second is the gift
    $token = goCart([$watch => 1, $perfume => 1]);
    goChoose($token, $perfume);
    $order = goOrder($token, 4500 + 900 + GO_CITY_COST);
    expect(goGiftLines($order))->toHaveCount(1)->and(goStock($perfume))->toBe(0)
        ->and((float) T::str(DB::table('order_items')->where('order_id', $order)->where('is_reward', 0)->where('product_id', $perfume)->value('total_price')))->toBe(900.0);
    // two in stock, both bought: nothing left to give
    goSetStock($perfume, 2);
    expect(goGift(goCart([$watch => 1, $perfume => 2])))->toBeNull();
});

it('lets one of two orders have the last perfume, tells the other once, and takes its next press without a gift', function () {
    $perfume = goProduct('perfume', 900, express: 1);
    goOffer([$perfume]);
    $watch = goProduct('watch', 4500);
    [$first, $second] = [goCart([$watch => 1]), goCart([$watch => 1])];
    goChoose($first, $perfume);
    goChoose($second, $perfume);
    expect(goGiftLines(goOrder($first, 4500 + GO_CITY_COST)))->toHaveCount(1);
    $orders = DB::table('orders')->count();
    postJson('/api/v2/watchizer/orders', goBody(4500 + GO_CITY_COST), ['X-Guest-Token' => $second])->assertStatus(422)
        ->assertJsonPath('error', 'gift_sold_out')->assertJsonStructure(['messages' => ['en', 'ar']]);
    expect(DB::table('orders')->count())->toBe($orders)->and(goStock($perfume))->toBe(0);
    expect(goGiftLines(goOrder($second, 4500 + GO_CITY_COST)))->toBe([]);

    // the same, when the other order takes it BETWEEN this order's check and its reservation
    goSetStock($perfume, 1);
    $third = goCart([$watch => 1]);
    goChoose($third, $perfume);
    $armed = true;
    DB::listen(function (QueryExecuted $q) use (&$armed, $perfume): void {
        if ($armed && str_starts_with($q->sql, 'insert into `order_items`')) {
            $armed = false;
            goSetStock($perfume, 0);
        }
    });
    postJson('/api/v2/watchizer/orders', goBody(4500 + GO_CITY_COST), ['X-Guest-Token' => $third])->assertStatus(422)->assertJsonPath('error', 'gift_sold_out');
    expect(DB::table('storefront_gift_choices')->count())->toBe(0);
});

it('sends the payment gateway the same amount with a gift as without one, and no line items', function () {
    $provider = PaymentFixture::paymob();
    DB::table('storefront_payment_providers')->where('id', $provider->getAttribute('id'))->update(['settings' => json_encode(['callback_base' => 'https://api.watchizereg.com'])]);
    $method = PaymentFixture::method($provider, 'card', '111');
    Http::fake(['*/intention/' => fn (ClientRequest $r) => Http::response(['client_secret' => 'cs_gift', 'id' => 'intent_gift'], 200)]);
    $perfume = goProduct('perfume', 900);
    goOffer([$perfume]);
    $watch = goProduct('watch', 4500);
    $sent = [];
    foreach ([null, $perfume] as $choice) {
        $token = goCart([$watch => 1]);
        goChoose($token, $choice);
        $order = goOrder($token, 4500 + GO_CITY_COST, ['payment_method' => 'card', 'payment_method_id' => $method->getAttribute('id')]);
        expect(goGiftLines($order))->toHaveCount($choice === null ? 0 : 1);
        $last = T::arr(Http::recorded()->last())[0];
        $data = $last instanceof ClientRequest ? T::arr($last->data()) : [];
        $sent[] = [$data['amount'] ?? null, $data['items'] ?? null];
    }
    expect($sent[1])->toBe($sent[0])->and($sent[0])->toBe([458500, []]);
});

it('gives the team a page of its own: the entry team saves it, only the shop\'s perfumes, and every change is logged', function () {
    $perfume = goProduct('perfume', 900);
    $form = ['is_active' => true, 'starts_at' => '2026-12-29T10:00', 'ends_at' => '2027-01-10T23:59', 'threshold' => '3500', 'stock_mode' => 'express', 'products' => [$perfume]] + GiftOffer::TEXTS;
    actingAs(Staff::dataEntry());
    get('/manage/storefronts/1/gift-offer')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Manage/GiftOffer/Index')
        ->where('offer.threshold', '3000.00')->where('offer.stock_mode', 'both')->where('offer.is_active', false)->etc());
    put('/manage/storefronts/1/gift-offer', $form)->assertRedirect()->assertSessionHasNoErrors();
    $row = GiftOffer::settings(1);
    // typed in Cairo, stored on the storage clock
    expect($row['threshold'])->toBe('3500.00')->and($row['stock_mode'])->toBe('express')->and($row['product_ids'])->toBe([$perfume])
        ->and($row['starts_at'])->toBe(CairoTime::fromInput('2026-12-29T10:00'))->and(GiftOffer::settings(2)['is_active'])->toBeFalse();
    expect(DB::table('core_activity_log')->where('subject_type', 'storefront_gift_offers')->count())->toBe(1);
    // a watch is refused, and an offer that is on needs a perfume
    put('/manage/storefronts/1/gift-offer', ['products' => [goProduct('watch', 4000)]] + $form)->assertSessionHasErrors('products');
    put('/manage/storefronts/1/gift-offer', ['products' => []] + $form)->assertSessionHasErrors('products');
    // the picker answers perfumes only, with both shelves
    $found = T::arr(getJson("/manage/storefronts/1/gift-offer/products?ids={$perfume},".goProduct('watch', 4000))->assertOk()->json('data'));
    expect(array_column($found, 'id'))->toBe([$perfume])->and(data_get($found, '0.stock_express'))->toBe(5);
});
