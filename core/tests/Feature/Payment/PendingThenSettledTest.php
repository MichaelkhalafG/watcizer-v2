<?php

use App\Domain\Notifications\OrderEmailData;
use App\Domain\Notifications\OrderMailer;
use App\Domain\Orders\UnpaidOrders;
use App\Domain\Payment\CallbackPolicy;
use App\Domain\Payment\MyFatoorahProvider;
use App\Domain\Payment\TestPass;
use App\Mail\PaymentAlertAdmin;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BrandFashionPaymob as BF;
use Tests\Support\PaymentFixture;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\StorefrontMailboxFixture;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withoutMiddleware;

/*
 * ONE TRANSACTION TOLD TWICE: "pending", then what became of it, under the same id (30 Dec 2026). A wallet or a kiosk does
 * this. The second message was taken for a repeat, so the money arrived and the order stayed unpaid. Now it finishes the
 * attempt on record, through the same signature, shop, order and amount checks - and never pays anything twice.
 */

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    StorefrontMailboxFixture::recipients(1, ['ops@watchizer.test']);
    StorefrontMailboxFixture::recipients(2, ['ops@brandfashion.test']);
    BF::fake();
});

const PTS_PENDING = ['pending' => true];

/** An unpaid order for one unit, through the shop's own route, on a live or a test contract. */
function ptsOrder(string $code = 'brandfashion', int $sf = 2, bool $test = false, ?int $product = null): int
{
    $contract = BF::contract(test: $test, sf: $sf);
    $headers = $test ? [TestPass::HEADER => TestPass::issue(T::int(Staff::developer()->getAuthIdentifier()), $sf).'.'.str_repeat('b', 48)] : [];

    return BF::idOf(BF::order($product ?? BF::product($sf), BF::method($contract, 'wallet'), $headers, $code)->assertCreated());
}

/** @return array{success: string, outcome: string, amount: int} the one attempt on record under this id */
function ptsAttempt(int $tx): array
{
    $row = T::row(T::one(DB::table('payment_statuses')->where('provider', 'paymob')->where('pay_transaction_id', (string) $tx)));

    return ['success' => T::str($row->success), 'outcome' => T::str($row->outcome), 'amount' => T::int($row->amount_cents)];
}

dataset('shops and contracts', [
    'Brand Fashion, live' => ['brandfashion', 2, false], 'Brand Fashion, test' => ['brandfashion', 2, true],
    'Watchizer, live' => ['watchizer', 1, false], 'Watchizer, test' => ['watchizer', 1, true],
]);

it('pays the order when a pending payment succeeds: once, with one e-mail, whatever is repeated after it', function (string $code, int $sf, bool $test) {
    $product = BF::product($sf);
    $before = BF::stock($product);
    $id = ptsOrder($code, $sf, $test, $product);

    BF::notice($id, 930001, false, null, PTS_PENDING, code: $code)->assertOk();
    BF::notice($id, 930001, false, null, PTS_PENDING, code: $code)->assertOk()->assertJson(['message' => 'Already processed']);
    expect(BF::state($id))->toBe(['status' => 'pending', 'attempts' => 1, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 1])
        ->and(ptsAttempt(930001)['outcome'])->toBe('pending');

    BF::notice($id, 930001, code: $code)->assertOk()->assertJson(['message' => 'ok']);
    $paid = ['status' => 'processing', 'attempts' => 1, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 1];
    $order = T::row(DB::table('orders')->where('id', $id)->first());
    expect(BF::state($id))->toBe($paid)
        ->and(ptsAttempt(930001))->toBe(['success' => 'true', 'outcome' => 'success', 'amount' => BF::minor($id)])
        ->and(T::str($order->paid_via_provider))->toBe('paymob')->and(T::str($order->paid_via_method))->toBe('wallet')
        ->and($order->payment_test_by !== null)->toBe($test);

    // success twice, then a late "pending" and a late "failed" for the same transaction: nothing moves
    BF::notice($id, 930001, code: $code)->assertOk()->assertJson(['message' => 'Already processed']);
    BF::notice($id, 930001, false, null, PTS_PENDING, code: $code)->assertOk()->assertJson(['message' => 'Already processed']);
    BF::notice($id, 930001, false, code: $code)->assertOk()->assertJson(['message' => 'Already processed']);
    expect(BF::state($id))->toBe($paid)
        ->and(ptsAttempt(930001)['success'])->toBe('true')
        ->and(BF::mails($id, OrderMailer::KIND_CUSTOMER))->toHaveCount(1)
        ->and(BF::stock($product))->toBe($before - 1);
})->with('shops and contracts');

it('checks signature, shop, order and amount on the second message as on the first', function (string $code, int $sf, bool $test) {
    $id = ptsOrder($code, $sf, $test);
    BF::notice($id, 930011, false, null, PTS_PENDING, code: $code)->assertOk();
    $open = [BF::state($id), ptsAttempt(930011)];

    // a wrong signature, and a "success" written over a message that was signed as pending
    BF::notice($id, 930011, secret: 'wrong', code: $code)->assertStatus(403);
    $cb = PaymentFixture::processedCallback(PaymentFixture::orderNumber($id), BF::minor($id), false, BF::SECRET, 930011, 7001, PTS_PENDING);
    $forged = $cb['body'];
    data_set($forged, 'obj.pending', false);
    data_set($forged, 'obj.success', true);
    Pest\Laravel\postJson("/api/pay/{$code}/paymob/callback?hmac=".$cb['hmac'], T::arr($forged))->assertStatus(403);

    // a good signature, but the unsigned reference names another order: of this shop, or of the other one
    $minor = BF::minor($id);
    foreach ([[$sf, 403], [$sf === 1 ? 2 : 1, 403]] as [$shop, $status]) {
        $other = PaymentFixture::order($minor / 100, $shop);
        BF::notice($other, 930011, minor: $minor, code: $code)->assertStatus($status);
        expect(BF::state($other))->toBe(['status' => 'pending', 'attempts' => 0, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 0]);
    }
    expect([BF::state($id), ptsAttempt(930011)])->toBe($open);

    // a pound less: on record for a person, never paid, and never paid by a repeat
    BF::notice($id, 930011, minor: $minor - 100, code: $code)->assertOk();
    BF::notice($id, 930011, minor: $minor, code: $code)->assertOk()->assertJson(['message' => 'Already processed']);
    expect(BF::state($id))->toBe(['status' => 'pending', 'attempts' => 1, 'findings' => 1, 'alerts' => 1, 'stock_moves' => 1])
        ->and(ptsAttempt(930011)['success'])->toBe('false')
        ->and(DB::table('payment_reconciliation_findings')->where('order_id', $id)->value('kind'))->toBe(CallbackPolicy::KIND_AMOUNT);
})->with('shops and contracts');

it('keeps the order waiting when a pending payment fails, and never turns that failed attempt into a paid one', function (string $code, int $sf, bool $test) {
    $id = ptsOrder($code, $sf, $test);
    BF::notice($id, 930021, false, null, PTS_PENDING, code: $code)->assertOk();
    BF::notice($id, 930021, false, code: $code)->assertOk();
    $failed = ['status' => 'pending', 'attempts' => 1, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 1];
    expect(BF::state($id))->toBe($failed)->and(ptsAttempt(930021)['outcome'])->toBe('failed');

    // the failed transaction is final, signed or not
    BF::notice($id, 930021, secret: 'wrong', code: $code)->assertStatus(403);
    BF::notice($id, 930021, code: $code)->assertOk()->assertJson(['message' => 'Already processed']);
    expect(BF::state($id))->toBe($failed)->and(ptsAttempt(930021)['success'])->toBe('false');

    // a new try of the shopper pays it, as before
    BF::notice($id, 930022, code: $code)->assertOk();
    expect(BF::state($id)['status'])->toBe('processing')->and(BF::state($id)['findings'])->toBe(0);
})->with('shops and contracts');

it('tells about a refund after such a success once, and never pays again', function (string $code, int $sf, bool $test) {
    $id = ptsOrder($code, $sf, $test);
    BF::notice($id, 930031, false, null, PTS_PENDING, code: $code)->assertOk();
    BF::notice($id, 930031, code: $code)->assertOk();
    $refund = ['is_refunded' => true, 'refunded_amount_cents' => BF::minor($id)];
    BF::notice($id, 930031, true, null, $refund, code: $code)->assertOk();
    BF::notice($id, 930031, true, null, $refund, code: $code)->assertOk();
    BF::notice($id, 930031, code: $code)->assertOk()->assertJson(['message' => 'Already processed']);

    expect(BF::state($id))->toBe(['status' => 'processing', 'attempts' => 1, 'findings' => 1, 'alerts' => 1, 'stock_moves' => 1])
        ->and(DB::table('payment_reconciliation_findings')->where('order_id', $id)->value('kind'))->toBe(CallbackPolicy::KIND_REVERSAL)
        ->and(BF::mails($id, OrderMailer::KIND_CUSTOMER))->toHaveCount(1);
})->with('shops and contracts');

it('never pays a payment that was refunded or voided before its success arrived', function (string $code, int $sf, bool $void, bool $own) {
    $id = ptsOrder($code, $sf);
    BF::notice($id, 930041, false, null, PTS_PENDING, code: $code)->assertOk();
    $own
        ? BF::notice($id, 930042, true, null, ['has_parent_transaction' => true, 'parent_transaction' => 930041, 'is_refund' => ! $void, 'is_void' => $void], code: $code)->assertOk()
        : BF::notice($id, 930041, true, null, $void ? ['is_voided' => true] : ['is_refunded' => true, 'refunded_amount_cents' => BF::minor($id)], code: $code)->assertOk();
    expect(BF::state($id)['findings'])->toBe(1);

    BF::notice($id, 930041, code: $code)->assertOk();
    BF::notice($id, 930041, code: $code)->assertOk();
    expect(BF::state($id)['status'])->toBe('pending')
        ->and(BF::state($id)['stock_moves'])->toBe(1)
        ->and(DB::table('payment_statuses')->where('order_id', $id)->where('success', 'true')->count())->toBe(0)
        ->and(DB::table('orders')->where('id', $id)->value('paid_via_provider'))->toBeNull()
        ->and(BF::mails($id, OrderMailer::KIND_CUSTOMER))->toBe([])
        // the refund as its own transaction leaves the late success to tell: one alert more, once
        ->and(BF::state($id)['findings'])->toBe($own ? 2 : 1);
})->with([['brandfashion', 2], ['watchizer', 1]])->with(['refund' => false, 'void' => true])->with(['same id' => false, 'own id' => true]);

it('never pays an order twice: a waiting payment that succeeds after another one paid is told to the team, not applied', function (string $code, int $sf, bool $test) {
    $id = ptsOrder($code, $sf, $test);
    BF::notice($id, 930051, false, null, PTS_PENDING, code: $code)->assertOk();
    BF::notice($id, 930052, code: $code)->assertOk();
    $order = DB::table('orders')->where('id', $id)->first();
    BF::notice($id, 930051, code: $code)->assertOk();
    BF::notice($id, 930051, code: $code)->assertOk();

    expect(BF::state($id))->toBe(['status' => 'processing', 'attempts' => 2, 'findings' => 1, 'alerts' => 1, 'stock_moves' => 1])
        ->and(DB::table('orders')->where('id', $id)->first())->toEqual($order)
        ->and(ptsAttempt(930051))->toBe(['success' => 'false', 'outcome' => 'success', 'amount' => BF::minor($id)])
        ->and(DB::table('payment_reconciliation_findings')->where('order_id', $id)->value('kind'))->toBe(CallbackPolicy::KIND_NOT_APPLIED)
        ->and(BF::mails($id, OrderMailer::KIND_CUSTOMER))->toHaveCount(1);
})->with('shops and contracts');

it('shows that second payment at the head of the orders screen and says it in the e-mail in its own words', function () {
    $id = ptsOrder();
    BF::notice($id, 930061, false, null, PTS_PENDING)->assertOk();
    BF::notice($id, 930062)->assertOk();
    BF::notice($id, 930061)->assertOk();

    actingAs(Staff::admin());
    $rows = T::arr(T::arr(Props::of(get('/manage/orders')->assertOk())['money_alerts'])['rows']);
    $mine = array_values(array_filter($rows, fn (mixed $r): bool => T::int(T::arr($r)['order_id']) === $id));
    expect($mine)->toHaveCount(1)->and(T::arr($mine[0])['kind'])->toBe(CallbackPolicy::KIND_NOT_APPLIED);
    get("/manage/orders/{$id}")->assertOk();
    $payload = T::arr(json_decode(T::str(DB::table('integration_outbox')->where('aggregate_id', $id)->where('payload', 'like', '%payment_alert_admin%')->value('payload')), true));
    $html = (new PaymentAlertAdmin((OrderEmailData::for($id) ?? []) + ['alert' => $payload['alert'] ?? null]))->render();
    expect($html)->toContain('already paid by another transaction')->and($html)->toContain('مدفوع بعملية أخرى');
});

it('brings back an order that expired while its payment was pending, once', function () {
    $product = BF::product();
    $before = BF::stock($product);
    $id = ptsOrder(product: $product);
    BF::notice($id, 930071, false, null, PTS_PENDING)->assertOk();
    DB::table('orders')->where('id', $id)->update(['created_at' => now()->subHours(6)]);
    expect(app(UnpaidOrders::class)->cancel($id, UnpaidOrders::EXPIRED))->toBeTrue()->and(BF::stock($product))->toBe($before);

    BF::notice($id, 930071)->assertOk();
    BF::notice($id, 930071)->assertOk()->assertJson(['message' => 'Already processed']);
    expect(BF::state($id)['status'])->toBe('processing')
        ->and(ptsAttempt(930071)['success'])->toBe('true')
        ->and(BF::stock($product))->toBe($before - 1);
});

it('sends the shopper to "being confirmed" while it is pending and to "paid" when their own return brings the success', function () {
    $id = ptsOrder();
    $landing = fn (bool $success, bool $pending = false): string => T::str(BF::back($id, 930081, $success, $pending ? ['pending' => 'true'] : [])->assertRedirect()->headers->get('Location'));
    expect($landing(false, true))->toContain('status=pending')
        ->and($landing(true))->toContain('status=paid')
        ->and($landing(true))->toContain('status=paid')
        ->and(BF::state($id))->toBe(['status' => 'processing', 'attempts' => 1, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 1]);
});

it('puts the payment in the settlement file on the day the money came in, once', function () {
    $id = ptsOrder();
    BF::notice($id, 930091, false, null, PTS_PENDING)->assertOk();
    DB::table('payment_statuses')->where('pay_transaction_id', '930091')->update(['created_at' => now()->subDays(2)]);
    BF::notice($id, 930091)->assertOk();

    actingAs(Staff::admin());
    $file = fn (int $back): string => get('/manage/orders/export/settlement?from='.now()->subDays($back)->toDateString().'&to='.now()->addDays(1 - $back)->toDateString())->assertOk()->streamedContent();
    expect(substr_count($file(0), '930091'))->toBe(1)->and($file(3))->not->toContain('930091');
});

it('writes a success the database could not take onto the pending attempt, so that the order is not cancelled as unpaid', function () {
    $id = ptsOrder();
    BF::notice($id, 930101, false, null, PTS_PENDING)->assertOk();
    CallbackPolicy::recordLostCallback('paymob', $id, 'pending', CallbackPolicy::OUTCOME_SUCCESS, [
        'order_id' => $id, 'provider' => 'paymob', 'pay_transaction_id' => '930101', 'amount_cents' => BF::minor($id), 'success' => 'true', 'outcome' => CallbackPolicy::OUTCOME_SUCCESS,
    ], new QueryException('mariadb', 'x', [], new RuntimeException('Deadlock found')));

    expect(BF::state($id)['attempts'])->toBe(1)->and(ptsAttempt(930101)['outcome'])->toBe('success')
        ->and(app(UnpaidOrders::class)->cancel($id, UnpaidOrders::EXPIRED))->toBeFalse();
});

it('finishes a pending MyFatoorah payment in the same way', function () {
    BF::myFatoorah();
    $id = PaymentFixture::order(1234.50, 2);
    $invoice = new ArrayObject(['state' => 'Pending']);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['*/v2/GetPaymentStatus' => function () use ($invoice, $id) {
        return Http::response(['IsSuccess' => true, 'Data' => ['InvoiceId' => 5551, 'InvoiceStatus' => $invoice['state'], 'InvoiceValue' => 1234.5, 'CustomerReference' => PaymentFixture::orderNumber($id),
            'InvoiceTransactions' => [['PaymentId' => 'PAY-9', 'TransactionStatus' => $invoice['state'] === 'Paid' ? 'Succss' : 'InProgress']]]]);
    }]);
    get('/api/pay/brandfashion/myfatoorah/callback?paymentId=PAY-9')->assertRedirect();
    expect(BF::state($id)['status'])->toBe('pending');
    $invoice['state'] = 'Paid';
    get('/api/pay/brandfashion/myfatoorah/callback?paymentId=PAY-9')->assertRedirect();
    get('/api/pay/brandfashion/myfatoorah/callback?paymentId=PAY-9')->assertRedirect();
    expect(BF::state($id))->toBe(['status' => 'processing', 'attempts' => 1, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 0])
        ->and(DB::table('orders')->where('id', $id)->value('paid_via_provider'))->toBe(MyFatoorahProvider::KEY);
});
