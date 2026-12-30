<?php

use App\Domain\Notifications\OrderEmailData;
use App\Domain\Notifications\OrderMailer;
use App\Domain\Payment\CallbackPolicy;
use App\Domain\Payment\MyFatoorahProvider;
use App\Domain\Payment\TestPass;
use App\Mail\PaymentAlertAdmin;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;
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
 * TWO SEPARATE SUCCESSFUL PAYMENTS ON ONE ORDER (30 Dec 2026). The order is paid once, by the first; the second is on
 * record as it always was, and now the team is e-mailed and the order page marks it for a manual refund. An alert only.
 */

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    StorefrontMailboxFixture::recipients(1, ['ops@watchizer.test']);
    StorefrontMailboxFixture::recipients(2, ['ops@brandfashion.test']);
    BF::fake();
});

function spOrder(string $code = 'brandfashion', int $sf = 2, bool $test = false): int
{
    $contract = BF::contract(test: $test, sf: $sf);
    $headers = $test ? [TestPass::HEADER => TestPass::issue(T::int(Staff::developer()->getAuthIdentifier()), $sf).'.'.str_repeat('c', 48)] : [];

    return BF::idOf(BF::order(BF::product($sf), BF::method($contract), $headers, $code)->assertCreated());
}

/** @return array<string, mixed> what a second payment may not change */
function spFrozen(int $id): array
{
    $order = T::row(DB::table('orders')->where('id', $id)->first());

    return ['status' => $order->status, 'total' => $order->total_price_for_order, 'provider' => $order->paid_via_provider, 'method' => $order->paid_via_method, 'updated' => $order->updated_at,
        'moves' => DB::table('inventory_movements')->where('reference_id', $id)->count(), 'customer mails' => count(BF::mails($id, OrderMailer::KIND_CUSTOMER))];
}

dataset('sp shops', ['Brand Fashion, live' => ['brandfashion', 2, false], 'Brand Fashion, test' => ['brandfashion', 2, true],
    'Watchizer, live' => ['watchizer', 1, false], 'Watchizer, test' => ['watchizer', 1, true]]);

it('alerts the team once about the second payment, and moves nothing else', function (string $code, int $sf, bool $test) {
    $id = spOrder($code, $sf, $test);
    BF::notice($id, 940001, code: $code)->assertOk();
    BF::notice($id, 940001, code: $code)->assertOk();
    expect(BF::state($id))->toBe(['status' => 'processing', 'attempts' => 1, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 1]);
    $was = spFrozen($id);

    BF::notice($id, 940002, code: $code)->assertOk();
    BF::notice($id, 940002, code: $code)->assertOk();
    expect(BF::state($id))->toBe(['status' => 'processing', 'attempts' => 2, 'findings' => 1, 'alerts' => 1, 'stock_moves' => 1])->and(spFrozen($id))->toBe($was);
    $finding = T::row(DB::table('payment_reconciliation_findings')->where('order_id', $id)->first());
    expect($finding->kind)->toBe(CallbackPolicy::KIND_SECOND_PAYMENT)->and($finding->outcome)->toBe('success');

    // a third is a third refund: its own alert; the first one refunded afterwards is the old kind of finding
    BF::notice($id, 940003, code: $code)->assertOk();
    expect(BF::state($id)['findings'])->toBe(2)->and(spFrozen($id))->toBe($was);

    // the order page marks the two extra payments, and only them
    actingAs(Staff::admin())->get("/manage/orders/{$id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('attempts', fn (mixed $rows): bool => count(array_filter(T::arr(json_decode((string) json_encode($rows), true)), fn (mixed $a): bool => data_get($a, 'extra') === true)) === 2)->etc());
})->with('sp shops');

it('alerts on an order that has already shipped, and a failed or pending try beside the paid one is no second payment', function () {
    $id = spOrder();
    BF::notice($id, 940011)->assertOk();
    BF::notice($id, 940012, over: ['pending' => true], success: false)->assertOk();
    expect(DB::table('payment_reconciliation_findings')->where('order_id', $id)->where('kind', CallbackPolicy::KIND_SECOND_PAYMENT)->count())->toBe(0);
    DB::table('orders')->where('id', $id)->update(['status' => 'shipped']);
    BF::notice($id, 940013)->assertOk();
    expect(BF::state($id)['status'])->toBe('shipped')
        ->and(DB::table('payment_reconciliation_findings')->where('order_id', $id)->where('outcome', 'success')->count())->toBe(1);
});

it('sees the two across the providers: MyFatoorah first, Paymob after', function () {
    $id = spOrder();
    BF::myFatoorah();
    $paid = fn (string $payment, string $status): array => ['IsSuccess' => true, 'Data' => ['InvoiceId' => 8881, 'InvoiceStatus' => 'Paid', 'InvoiceValue' => BF::minor($id) / 100,
        'CustomerReference' => PaymentFixture::orderNumber($id), 'UserDefinedField' => PaymentFixture::orderNumber($id),
        'InvoiceTransactions' => [['PaymentId' => $payment, 'TransactionStatus' => $status, 'PaymentGateway' => 'VISA/MASTER', 'PaidCurrency' => 'EGP', 'PaidCurrencyValue' => (string) (BF::minor($id) / 100), 'Currency' => 'EGP', 'TransationValue' => (string) (BF::minor($id) / 100)]]]];
    $answers = ['7001' => $paid('7001', 'Succss'), '7002' => $paid('7002', 'Failed'), '7003' => $paid('7003', 'Succss')];
    Http::fake(['*/v2/GetPaymentStatus' => fn (ClientRequest $r) => Http::response($answers[T::str($r->data()['Key'] ?? null)])]);
    /** @return TestResponse<Response> */
    $back = fn (string $payment): TestResponse => get('/api/pay/brandfashion/'.MyFatoorahProvider::KEY.'/callback?paymentId='.$payment);

    $back('7001');
    expect(BF::state($id)['status'])->toBe('processing')->and(BF::state($id)['findings'])->toBe(0);
    $was = spFrozen($id);
    // a declined try on the invoice another try has paid: the invoice says "Paid", the customer was not charged again
    $back('7002');
    expect(BF::state($id)['findings'])->toBe(0);
    BF::notice($id, 940021)->assertOk();
    expect(BF::state($id)['findings'])->toBe(1)->and(BF::state($id)['alerts'])->toBe(1);
    $back('7003');
    expect(BF::state($id)['findings'])->toBe(2)->and(spFrozen($id))->toBe($was);
});

it('words the e-mail for a refund by hand, in both languages, and lists the order among the money alerts', function () {
    $id = spOrder();
    BF::notice($id, 940031)->assertOk();
    BF::notice($id, 940032)->assertOk();
    actingAs(Staff::admin());
    $rows = T::arr(T::arr(Props::of(get('/manage/orders')->assertOk())['money_alerts'])['rows']);
    $mine = array_values(array_filter($rows, fn (mixed $r): bool => T::int(T::arr($r)['order_id']) === $id));
    expect($mine)->toHaveCount(1)->and(T::arr($mine[0])['kind'])->toBe(CallbackPolicy::KIND_SECOND_PAYMENT);
    $payload = T::arr(json_decode(T::str(DB::table('integration_outbox')->where('aggregate_id', $id)->where('payload', 'like', '%payment_alert_admin%')->value('payload')), true));
    $html = (new PaymentAlertAdmin((OrderEmailData::for($id) ?? []) + ['alert' => $payload['alert'] ?? null]))->render();
    expect($html)->toContain('940032')->and($html)->toContain('940031')->and($html)->toMatch('/refund/i')->and($html)->toMatch('/مرتين|دفعة ثانية|عملية ثانية/u');
});
