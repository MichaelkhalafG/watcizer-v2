<?php

use App\Domain\Gifts\GiftOffer;
use App\Domain\Gifts\GiftOfferWriter;
use App\Domain\Inventory\Actor;
use App\Domain\Inventory\StockWriteGuard;
use App\Domain\Notifications\OrderEmailData;
use App\Domain\Notifications\OrderMailer;
use App\Domain\Orders\OrderFulfilment;
use App\Domain\Orders\UnpaidOrders;
use App\Domain\Payment\CallbackPolicy;
use App\Domain\Pickup\Pickup;
use App\Domain\Pickup\PickupStores;
use App\Mail\PaymentAlertAdmin;
use App\Models\Storefront\StorefrontPaymentProvider;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\BrandFashionPaymob as BF;
use App\Domain\Payment\ReturnTicket;
use Tests\Support\PaymentFixture;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\StorefrontMailboxFixture;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;

/*
 * PAYMOB FOR BRAND FASHION, ON ITS OWN ACCOUNT (release F, 30 Dec 2026; the plan's section 7). Made-up keys, a fake
 * Paymob, every other outside request an error. Orders through the shop's own routes, callbacks signed by the fixture.
 */

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    StorefrontMailboxFixture::recipients(1, ['ops@watchizer.test']);
    StorefrontMailboxFixture::recipients(2, ['ops@brandfashion.test']);
    BF::fake();
});

/** @return array<mixed> the one intention sent to Paymob */
function pbfIntention(): array
{
    $sent = Http::recorded(fn (ClientRequest $r): bool => str_contains($r->url(), '/intention/'));
    expect($sent->count())->toBe(1);
    /** @var array{0: ClientRequest, 1: mixed} $pair */
    $pair = $sent->first();

    return ['auth' => $pair[0]->header('Authorization')[0] ?? null] + T::arr($pair[0]->data());
}

// ── 1-3. the signature, the secret of each shop, the shop ────────────────────────────────────────

it('accepts a good signature on each shop and refuses a wrong, missing or changed one, writing nothing', function (string $code, int $sf) {
    BF::contract(sf: $sf);
    $order = PaymentFixture::order(100, $sf);

    $good = PaymentFixture::processedCallback(PaymentFixture::orderNumber($order), 10000, true, BF::SECRET, 910001, 7001);
    $changed = $good['body'];
    data_set($changed, 'obj.amount_cents', 1);
    foreach ([['?hmac='.str_repeat('0', 128), $good['body']], ['', $good['body']], ['?hmac='.$good['hmac'], $changed]] as [$query, $body]) {
        postJson("/api/pay/{$code}/paymob/callback{$query}", T::arr($body))->assertStatus(403);
    }
    expect(BF::state($order))->toBe(['status' => 'pending', 'attempts' => 0, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 0]);

    postJson("/api/pay/{$code}/paymob/callback?hmac=".$good['hmac'], $good['body'])->assertOk();
    expect(BF::state($order)['status'])->toBe('processing');
})->with([['watchizer', 1], ['brandfashion', 2]]);

it('never accepts one shop\'s secret, order or address for the other', function () {
    PaymentFixture::paymob(1, 'watchizer-made-up-hmac');
    BF::contract();
    $wz = PaymentFixture::order(100, 1);
    $bf = PaymentFixture::order(100, 2);

    // the other shop's secret
    BF::notice($bf, 910011, secret: 'watchizer-made-up-hmac')->assertStatus(403);
    BF::notice($wz, 910012, secret: BF::SECRET, code: 'watchizer')->assertStatus(403);
    // the right secret for the address, and an order of the other shop
    BF::notice($wz, 910013)->assertStatus(403);
    BF::notice($bf, 910014, secret: 'watchizer-made-up-hmac', code: 'watchizer')->assertStatus(403);
    expect(BF::state($wz)['attempts'] + BF::state($bf)['attempts'])->toBe(0)
        ->and(BF::state($wz)['status'])->toBe('pending')->and(BF::state($bf)['status'])->toBe('pending');

    // Brand Fashion's address on Watchizer's own API host does not exist
    $cb = PaymentFixture::processedCallback(PaymentFixture::orderNumber($bf), 10000, true, BF::SECRET, 910015, 7001);
    postJson('https://api.watchizereg.com/api/pay/brandfashion/paymob/callback?hmac='.$cb['hmac'], $cb['body'])->assertStatus(404);
    expect(BF::state($bf)['attempts'])->toBe(0);
});

// ── 4. Watchizer ─────────────────────────────────────────────────────────────────────────────────

it('sends Watchizer\'s orders to Watchizer\'s account exactly as before, whatever Brand Fashion has', function (bool $brandFashion) {
    $contract = PaymentFixture::paymob(1, 'watchizer-made-up-hmac');
    $contract->update(['settings' => ['callback_base' => 'https://api.watchizereg.com']]);
    $method = BF::method($contract, 'card', '4988969');
    if ($brandFashion) {
        BF::method(BF::contract());
        BF::method(BF::contract(test: true), 'wallet', '7002');
    }
    $id = BF::idOf(BF::order(BF::product(1), $method, code: 'watchizer')->assertCreated());

    $sent = pbfIntention();
    $billing = T::arr($sent['billing_data']);
    expect($sent['auth'])->toBe('Bearer test-secret-key')
        ->and($sent['payment_methods'])->toBe([4988969])
        ->and($sent['amount'])->toBe(BF::minor($id))
        ->and($sent['notification_url'])->toBe('https://api.watchizereg.com/api/pay/watchizer/paymob/callback')
        ->and(T::str($sent['redirection_url']))->toMatch('~^https://api\.watchizereg\.com/api/pay/watchizer/paymob/return/'.ReturnTicket::PATTERN.'$~')
        ->and(array_keys($sent))->toBe(['auth', 'amount', 'currency', 'payment_methods', 'special_reference', 'items', 'billing_data', 'extras', 'redirection_url', 'notification_url'])
        ->and($billing['phone_number'])->toBe('01055556666')
        ->and(DB::table('orders')->where('id', $id)->value('payment_test_by'))->toBeNull();
})->with([false, true]);

// ── 5-6. paid, failed, never paid ────────────────────────────────────────────────────────────────

it('sends Brand Fashion\'s order with its own key, id and address; the notice and the return pay it once, with one e-mail', function () {
    $method = BF::method(BF::contract());
    $product = BF::product();
    $before = BF::stock($product);
    $res = BF::order($product, $method)->assertCreated();
    $id = BF::idOf($res);

    $sent = pbfIntention();
    expect($sent['auth'])->toBe('Bearer '.BF::KEY)
        ->and($sent['payment_methods'])->toBe([7001])
        ->and($sent['amount'])->toBe(BF::minor($id))
        ->and($sent['notification_url'])->toBe('https://api.brandfashionegy.com/api/pay/brandfashion/paymob/callback')
        ->and(T::str($res->json('data.redirect_url')))->toContain('clientSecret=cs_7001')
        ->and(T::str($res->json('data.redirect_url')))->toContain(urlencode(BF::PUBLIC_KEY));

    BF::notice($id, 910021)->assertOk();
    $landing = T::str(BF::back($id, 910021)->assertRedirect()->headers->get('Location'));
    expect($landing)->toContain('brandfashionegy.com')->and($landing)->toContain('status=paid');
    BF::notice($id, 910021)->assertOk();
    $order = T::row(DB::table('orders')->where('id', $id)->first(['status', 'paid_via_provider', 'paid_via_method']));
    expect(T::str($order->status))->toBe('processing')
        ->and(T::str($order->paid_via_provider))->toBe('paymob')
        ->and(T::str($order->paid_via_method))->toBe('card')
        ->and(BF::state($id)['attempts'])->toBe(1)
        ->and(BF::mails($id, OrderMailer::KIND_CUSTOMER))->toHaveCount(1)
        ->and(BF::stock($product))->toBe($before - 1);
});

it('keeps a declined order waiting so that a retry pays it, and cancels a never-paid one once, stock back once', function () {
    $method = BF::method(BF::contract());
    $product = BF::product();
    $before = BF::stock($product);

    $retried = BF::idOf(BF::order($product, $method)->assertCreated());
    BF::notice($retried, 910031, success: false)->assertOk();
    expect(BF::state($retried)['status'])->toBe('pending');
    BF::notice($retried, 910032)->assertOk();
    expect(BF::state($retried)['status'])->toBe('processing');

    $left = BF::idOf(BF::order($product, $method)->assertCreated());
    expect(BF::stock($product))->toBe($before - 2);
    DB::table('orders')->where('id', $left)->update(['created_at' => now()->subHours(6)]);
    expect(app(UnpaidOrders::class)->cancel($left, UnpaidOrders::EXPIRED))->toBeTrue()
        ->and(app(UnpaidOrders::class)->cancel($left, UnpaidOrders::EXPIRED))->toBeFalse()
        ->and(BF::state($left)['status'])->toBe('cancelled')
        ->and(BF::stock($product))->toBe($before - 1);
});

// ── 7. refunds and voids ─────────────────────────────────────────────────────────────────────────

/**
 * What Paymob sends for a refund as a transaction of its own.
 *
 * @return array<string, mixed>
 */
function pbfOwn(int $parent, bool $void = false): array
{
    return ['has_parent_transaction' => true, 'parent_transaction' => $parent, 'is_refund' => ! $void, 'is_void' => $void];
}

it('tells the team once about a refund or a void, in either form or both, and changes neither order nor stock', function (string $code, int $sf, bool $void, string $forms, float $part) {
    $contract = BF::contract(sf: $sf);
    $contract->update(['settings' => ['callback_base' => 'https://api.brandfashionegy.com']]);
    $id = BF::idOf(BF::order(BF::product($sf), BF::method($contract), code: $code)->assertCreated());
    BF::notice($id, 910041, code: $code)->assertOk();
    $paid = BF::state($id);
    $back = (int) round(BF::minor($id) * $part);

    $own = fn () => BF::notice($id, 910042, true, $back, pbfOwn(910041, $void), code: $code)->assertOk();
    $same = fn () => BF::notice($id, 910041, true, null, $void ? ['is_voided' => true] : ['is_refunded' => true, 'refunded_amount_cents' => $back], code: $code)->assertOk();
    foreach (explode('+', $forms) as $form) {
        $form === 'own' ? $own() : $same();
        $form === 'own' ? $own() : $same();     // each delivered twice, as providers do
    }

    $after = BF::state($id);
    expect($after['status'])->toBe('processing')
        ->and($after['stock_moves'])->toBe($paid['stock_moves'])
        ->and($after['findings'])->toBe(1)
        ->and($after['alerts'])->toBe(1)
        ->and(DB::table('payment_statuses')->where('order_id', $id)->where('success', 'true')->count())->toBe(1);
    $finding = T::row(DB::table('payment_reconciliation_findings')->where('order_id', $id)->first());
    expect(T::str($finding->kind))->toBe(CallbackPolicy::KIND_REVERSAL)
        ->and(T::str($finding->outcome))->toBe($void ? 'voided' : 'refunded')
        ->and(T::int($finding->amount_cents))->toBe($back);
})->with([
    ['brandfashion', 2, false, 'own', 1.0], ['brandfashion', 2, false, 'same', 1.0], ['brandfashion', 2, false, 'own+same', 1.0], ['brandfashion', 2, false, 'same+own', 1.0],
    ['brandfashion', 2, false, 'own+same', 0.5], ['brandfashion', 2, false, 'same+own', 0.5],
    ['brandfashion', 2, true, 'own', 1.0], ['brandfashion', 2, true, 'same', 1.0], ['brandfashion', 2, true, 'own+same', 1.0], ['brandfashion', 2, true, 'same+own', 1.0],
    ['watchizer', 1, false, 'own+same', 1.0],
]);

it('tells about a second partial refund too, and never about a refund that Paymob refused', function () {
    $id = BF::idOf(BF::order(BF::product(), BF::method(BF::contract()))->assertCreated());
    BF::notice($id, 910051)->assertOk();
    BF::notice($id, 910052, true, 1000, pbfOwn(910051))->assertOk();
    BF::notice($id, 910051, true, null, ['is_refunded' => true, 'refunded_amount_cents' => 1000])->assertOk();
    BF::notice($id, 910051, true, null, ['is_refunded' => true, 'refunded_amount_cents' => 2500])->assertOk();
    BF::notice($id, 910053, true, 1500, pbfOwn(910051))->assertOk();
    expect(DB::table('payment_reconciliation_findings')->where('order_id', $id)->orderBy('id')->pluck('amount_cents')->map(fn (mixed $v): int => T::int($v))->all())->toBe([1000, 1500])
        ->and(BF::state($id)['alerts'])->toBe(2);

    BF::notice($id, 910054, false, 500, pbfOwn(910051))->assertOk();
    expect(BF::state($id)['alerts'])->toBe(2)->and(BF::state($id)['status'])->toBe('processing');
});

it('shows a refund on the orders screen and in its own words in the e-mail, and never as a sale in the settlement file', function () {
    $id = BF::idOf(BF::order(BF::product(), BF::method(BF::contract()))->assertCreated());
    BF::notice($id, 910061)->assertOk();
    BF::notice($id, 910062, true, null, pbfOwn(910061))->assertOk();

    actingAs(Staff::admin());
    $props = Props::of(get('/manage/orders')->assertOk());
    $ids = fn (string $key): array => array_map(fn (mixed $r): int => T::int(T::arr($r)['order_id']), array_values(T::arr(T::arr($props[$key])['rows'])));
    expect($ids('refund_alerts'))->toContain($id)->and($ids('money_alerts'))->not->toContain($id);

    $csv = get('/manage/orders/export/settlement?storefront_id=2')->assertOk()->streamedContent();
    $number = PaymentFixture::orderNumber($id);
    $lines = array_values(array_filter(explode("\n", $csv), fn (string $l): bool => str_contains($l, $number)));
    expect($lines)->toHaveCount(2)
        ->and(implode("\n", array_filter($lines, fn (string $l): bool => str_contains($l, '910062'))))->toContain('refunded')
        ->and(implode("\n", array_filter($lines, fn (string $l): bool => str_contains($l, '910061'))))->toContain('success');

    $payload = T::arr(json_decode(T::str(DB::table('integration_outbox')->where('aggregate_id', $id)->where('payload', 'like', '%payment_alert_admin%')->value('payload')), true));
    $data = OrderEmailData::for($id) ?? [];
    $mail = (new PaymentAlertAdmin($data + ['alert' => $payload['alert'] ?? null]));
    $html = $mail->render();
    expect($html)->toContain('Money was refunded to the customer')->and($html)->not->toContain('was charged')->and($mail->subject)->toContain('استرجاع مبلغ');
});

// ── 8. what is offered ───────────────────────────────────────────────────────────────────────────

it('offers only Brand Fashion\'s enabled methods, card once, to the provider that comes first; a stale page is refused politely', function () {
    $mf = BF::method(BF::myFatoorah(), 'card', 'vm', 1);
    $paymob = BF::contract();
    $card = BF::method($paymob, 'card', '7001', 0);
    $off = T::int(PaymentFixture::method($paymob, 'valu', '7003', 3, enabled: false)->getAttribute('id'));

    $list = T::arr(getJson('/api/v2/brandfashion/payment-methods')->assertOk()->json('data'));
    $online = array_values(array_filter($list, fn (mixed $m): bool => in_array(T::arr($m)['method'], ['card', 'valu', 'wallet', 'kiosk'], true)));
    expect(array_map(fn (mixed $m): array => [T::arr($m)['id'], T::arr($m)['method']], $online))->toBe([[$card, 'card']])
        ->and(json_encode($list))->not->toContain('"test"')->and(json_encode($list))->not->toContain('paymob');

    $orders = DB::table('orders')->count();
    foreach ([$mf, $off, 999999] as $stale) {
        $res = BF::order(BF::product(), $stale)->assertStatus(422);
        expect($res->json('error'))->toBe('payment_method_unavailable')->and(T::str($res->json('messages.en')))->toContain('nothing was charged');
    }
    expect(DB::table('orders')->count())->toBe($orders);
    Http::assertNothingSent();

    // the other way round: the MyFatoorah row first, and the money goes there
    DB::table('storefront_payment_methods')->where('id', $card)->update(['sort' => 9]);
    $id = BF::idOf(BF::order(BF::product(), $mf)->assertCreated());
    expect(T::str(DB::table('orders')->where('id', $id)->value('payment_started_provider')))->toBe('myfatoorah');
});

// ── 9. switching back ────────────────────────────────────────────────────────────────────────────

it('still settles a late Paymob payment and MyFatoorah\'s after the Paymob methods are switched off', function () {
    BF::method(BF::myFatoorah(), 'card', 'vm', 5);
    $contract = BF::contract();
    $card = BF::method($contract, 'card', '7001', 1);
    $id = BF::idOf(BF::order(BF::product(), $card)->assertCreated());
    DB::table('storefront_payment_methods')->where('storefront_payment_provider_id', $contract->getAttribute('id'))->update(['is_enabled' => 0]);

    BF::notice($id, 910071)->assertOk();
    expect(BF::state($id)['status'])->toBe('processing');

    $mf = PaymentFixture::order(1234.50, 2);
    Http::fake(['https://apitest.myfatoorah.test/v2/GetPaymentStatus' => Http::response(['IsSuccess' => true, 'Data' => [
        'InvoiceId' => 5551, 'InvoiceStatus' => 'Paid', 'InvoiceValue' => 1234.5, 'CustomerReference' => PaymentFixture::orderNumber($mf),
        'UserDefinedField' => '{"order_id":77,"storefront_id":2,"method":"vm"}',
        'InvoiceTransactions' => [['PaymentId' => 'PAY-F', 'TransactionStatus' => 'Succss', 'PaymentGateway' => 'VISA/MASTER']],
    ]])]);
    get('/api/pay/brandfashion/myfatoorah/callback?paymentId=PAY-F')->assertRedirect();
    $row = T::row(DB::table('orders')->where('id', $mf)->first(['status', 'paid_via_provider']));
    expect([T::str($row->status), T::str($row->paid_via_provider)])->toBe(['processing', 'myfatoorah']);
});

// ── 10. a missing key ────────────────────────────────────────────────────────────────────────────

it('does not offer Paymob while a key is missing, and shows no key anywhere', function (string $missing) {
    $contract = BF::contract();
    $card = BF::method($contract);
    $keys = ['secret_key' => BF::KEY, 'public_key' => BF::PUBLIC_KEY, 'hmac_secret' => BF::SECRET];
    unset($keys[$missing]);
    $contract->update(['credentials' => $keys]);

    $logged = '';
    Log::listen(function (MessageLogged $m) use (&$logged): void {
        $logged .= $m->message.json_encode($m->context);
    });
    $list = T::str(getJson('/api/v2/brandfashion/payment-methods')->assertOk()->getContent());
    $refused = T::str(BF::order(BF::product(), $card)->assertStatus(422)->getContent());
    actingAs(Staff::developer());
    $page = T::str(get('/manage/storefronts/2/payments')->assertOk()->getContent());
    expect($list)->not->toContain('"method":"card"');
    foreach ([BF::KEY, BF::PUBLIC_KEY, BF::SECRET] as $secret) {
        foreach ([$list, $refused, $page, $logged] as $text) {
            expect(str_contains($text, $secret))->toBeFalse();
        }
    }
    Http::assertNothingSent();
})->with(['secret_key', 'public_key', 'hmac_secret']);

// ── a pickup paid online ─────────────────────────────────────────────────────────────────────────

it('takes a pickup paid online through Paymob: reserved, paid, never waiting for a call', function () {
    DB::table(PickupStores::TABLE)->where('storefront_id', 2)->update(['hours_en' => 'Daily 11-23', 'hours_ar' => 'يوميًا']);
    Pickup::setEnabled(2, true, 'Brand Fashion');
    $store = PickupStores::forStorefront(2, activeOnly: true)[0]['id'];
    $method = BF::method(BF::contract());
    $product = BF::product();
    $price = T::float(DB::table('storefront_product')->where('storefront_id', 2)->where('product_id', $product)->selectRaw('COALESCE(effective_sale_price, effective_price) as p')->value('p'));
    $res = BF::order($product, $method, extra: ['fulfilment' => 'pickup', 'pickup_store_id' => $store, 'total' => $price])->assertCreated();
    $id = BF::idOf($res);
    BF::notice($id, 910081)->assertOk();
    expect(BF::state($id)['status'])->toBe('processing')
        ->and(T::int(DB::table('order_pickups')->where('order_id', $id)->value('pay_at_store')))->toBe(0)
        ->and(DB::table('pickup_checks')->where('order_id', $id)->count())->toBe(0);
});

it('sends the gift order\'s own total and pays it: the gift is a line at zero, its stock held and given back with the order', function () {
    $watch = BF::product();
    $perfume = T::int(DB::table('catalog_products as p')->join('storefront_product as sp', 'sp.product_id', '=', 'p.id')
        ->where('sp.storefront_id', 2)->where('sp.is_visible', 1)->where('p.is_active', 1)->whereNull('p.deleted_at')->where('p.id', '!=', $watch)
        ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id'))
        ->orderBy('p.id')->value('p.id'));
    DB::table('catalog_products')->where('id', $watch)->update(['family' => 'watch']);
    DB::table('catalog_products')->where('id', $perfume)->update(['family' => 'perfume']);
    StockWriteGuard::allow(fn () => DB::table('catalog_products')->where('id', $perfume)->update(['stock_express' => 3, 'stock_market' => 0]));
    DB::table('storefront_product')->where('product_id', $watch)->update(['effective_price' => 4000, 'effective_sale_price' => null]);
    app(GiftOfferWriter::class)->save(2, GiftOffer::TEXTS + ['is_active' => true, 'starts_at' => null, 'ends_at' => null, 'threshold' => 3000, 'stock_mode' => 'both'], [$perfume], null);

    $id = BF::idOf(BF::order($watch, BF::method(BF::contract()), gift: $perfume)->assertCreated());
    $gift = DB::table('order_items')->where('order_id', $id)->where('product_id', $perfume)->get();
    expect($gift)->toHaveCount(1)->and(T::float(T::row($gift[0])->piece_price))->toBe(0.0)->and(BF::stock($perfume))->toBe(2)
        ->and(pbfIntention()['amount'])->toBe(BF::minor($id));
    BF::notice($id, 910091)->assertOk();
    expect(BF::state($id)['status'])->toBe('processing');
    app(OrderFulfilment::class)->cancel($id, Actor::system(), 'test');
    expect(BF::stock($perfume))->toBe(3);
});

it('has no Paymob contract on Brand Fashion until one is entered on the dashboard', function () {
    expect(StorefrontPaymentProvider::query()->where('storefront_id', 2)->where('provider', 'paymob')->exists())->toBeFalse();
});
