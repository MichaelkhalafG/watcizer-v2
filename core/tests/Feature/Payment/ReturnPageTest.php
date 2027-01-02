<?php

use App\Domain\Notifications\OrderMailer;
use App\Domain\Payment\CallbackPolicy;
use App\Domain\Payment\MyFatoorahProvider;
use App\Domain\Payment\PaymobProvider;
use App\Domain\Payment\ReturnTicket;
use App\Models\Storefront\StorefrontPaymentProvider;
use App\Support\Database\ShopReads;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\V2\ApiTestHelpers as H;
use Tests\Support\BrandFashionPaymob as BF;
use Tests\Support\PaymentFixture;
use Tests\Support\T;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;

/*
 * THE PAYMENT'S RETURN PAGE (2 Jan 2027), MyFatoorah and Paymob, both shops: the shopper lands in the language the order
 * was placed in; a provider that does not answer is "being confirmed", with the order number, never "not completed"; and the
 * waiting page can ask core whether its order is paid. Nothing about HOW a payment is started, verified or settled changed:
 * the last tests hold the requests to the providers and the old addresses to what they were.
 */

const RP_MF = 'https://apitest.myfatoorah.test';
const RP_SITE = [1 => 'https://watchizereg.test', 2 => 'https://brandfashion.test'];
const RP_CODE = [1 => 'watchizer', 2 => 'brandfashion'];
const RP_API = [1 => 'https://api.watchizereg.com', 2 => 'https://api.brandfashionegy.com'];

/** What GetPaymentStatus answers next, per payment id; a closure throws or answers by itself. */
final class RpAnswers
{
    /** @var array<array-key, mixed> */
    public static array $of = [];
}

beforeEach(function () {
    H::flush();
    withoutMiddleware(ThrottleRequests::class);
    config(['compat.payment_return_url' => RP_SITE[1].'/']);
    DB::table('storefronts')->where('id', 2)->update(['settings' => json_encode(['urls' => ['payment_return' => RP_SITE[2].'/']])]);
    BF::fake();
    RpAnswers::$of = [];
    Http::fake([RP_MF.'/v2/GetPaymentStatus' => function (ClientRequest $r) {
        $a = RpAnswers::$of[T::str($r->data()['Key'] ?? null)] ?? null;

        return is_callable($a) ? $a() : Http::response(is_array($a) ? $a : ['IsSuccess' => false], is_array($a) ? 200 : 404);
    }]);
});

/**
 * An order placed on the shop's own checkout page, ready to come back from the provider.
 *
 * @return array{id: int, number: string, back: string, sf: int, provider: string}
 */
function rpOrder(string $provider, int $sf, ?string $language): array
{
    if ($provider === MyFatoorahProvider::KEY) {
        $contract = StorefrontPaymentProvider::query()->updateOrCreate(['storefront_id' => $sf, 'provider' => $provider],
            ['is_enabled' => true, 'credentials' => ['api_key' => 'mf-made-up', 'webhook_secret' => 'mf-made-up-wh'], 'settings' => ['callback_base' => RP_API[$sf]]]);
        $method = BF::method($contract, 'card', '2');
    } else {
        $contract = BF::contract(sf: $sf);
        $contract->update(['settings' => ['callback_base' => RP_API[$sf]]]);
        $method = BF::method($contract);
    }
    $id = BF::idOf(BF::order(BF::product($sf), $method, code: RP_CODE[$sf], extra: $language === null ? [] : ['language' => $language])->assertCreated());

    $sent = Http::recorded(fn (ClientRequest $r): bool => str_ends_with($r->url(), '/v2/ExecutePayment') || str_ends_with($r->url(), '/intention/'))->last();
    assert(is_array($sent));
    $url = T::str($sent[0]->data()[$provider === MyFatoorahProvider::KEY ? 'CallBackUrl' : 'redirection_url'] ?? null);
    expect($url)->toMatch('~^'.preg_quote(RP_API[$sf].'/api/pay/'.RP_CODE[$sf].'/'.$provider).'/return/'.ReturnTicket::PATTERN.'$~');

    return ['id' => $id, 'number' => PaymentFixture::orderNumber($id), 'back' => (string) parse_url($url, PHP_URL_PATH), 'sf' => $sf, 'provider' => $provider];
}

/**
 * What the provider says of this order's payment.
 *
 * @param  array{id: int, number: string, back: string, sf: int, provider: string}  $o
 */
function rpSays(array $o, string $outcome, int $tx, ?int $minor = null): void
{
    $minor ??= BF::minor($o['id']);
    if ($o['provider'] === PaymobProvider::KEY) {
        return;   // Paymob's answer IS the signed return
    }
    RpAnswers::$of[(string) $tx] = $outcome === 'no answer' ? fn () => throw new ConnectionException('timed out') : ['IsSuccess' => true, 'Data' => [
        'InvoiceId' => $tx + 1, 'InvoiceStatus' => $outcome === 'paid' ? 'Paid' : 'Pending', 'InvoiceValue' => $minor / 100, 'CustomerReference' => $o['number'],
        'UserDefinedField' => '{"method":"2"}',
        'InvoiceTransactions' => [['PaymentId' => (string) $tx, 'TransactionStatus' => ['paid' => 'Succss', 'failed' => 'Failed', 'cancelled' => 'Canceled', 'pending' => 'InProgress'][$outcome]]],
    ]];
}

/**
 * The shopper's browser, coming back.
 *
 * @param  array{id: int, number: string, back: string, sf: int, provider: string}  $o
 * @return TestResponse<Response>
 */
function rpBack(array $o, string $outcome, int $tx, ?int $minor = null): TestResponse
{
    rpSays($o, $outcome, $tx, $minor);
    if ($o['provider'] === MyFatoorahProvider::KEY) {
        return get($o['back'].'?paymentId='.$tx);
    }
    $q = PaymentFixture::callback($o['number'], $minor ?? BF::minor($o['id']), $outcome === 'paid', BF::SECRET, $tx, BF::INTEGRATION, $outcome === 'pending' ? ['pending' => 'true'] : []);

    return get($o['back'].'?'.http_build_query($outcome === 'no answer' ? ['id' => (string) $tx] : $q));
}

/**
 * The provider's server: MyFatoorah's webhook (signed), or Paymob's notice.
 *
 * @param  array{id: int, number: string, back: string, sf: int, provider: string}  $o
 * @return TestResponse<Response>
 */
function rpWebhook(array $o, string $outcome, int $tx, ?int $minor = null): TestResponse
{
    rpSays($o, $outcome, $tx, $minor);
    if ($o['provider'] === PaymobProvider::KEY) {
        return BF::notice($o['id'], $tx, $outcome === 'paid', $minor, $outcome === 'pending' ? ['pending' => true] : [], code: RP_CODE[$o['sf']]);
    }

    return postJson('/api/pay/'.RP_CODE[$o['sf']].'/myfatoorah/callback', ['Event' => 'TransactionsStatusChanged', 'Data' => ['PaymentId' => (string) $tx]],
        [MyFatoorahProvider::SIGNATURE_HEADER => base64_encode(hash_hmac('sha256', 'PaymentId='.$tx, 'mf-made-up-wh', true))]);
}

/** @param  array{id: int, number: string, back: string, sf: int, provider: string}  $o */
function rpLanding(array $o, string $lang, string $status, bool $numbered = true): string
{
    $code = basename($o['back']);

    return RP_SITE[$o['sf']].($lang === 'ar' ? '/ar' : '').'/order-confirmation?'.($numbered ? 'order='.$o['number'].'&' : '').'status='.$status.($status === 'pending' ? '&r='.$code : '');
}

/** @return array<string, mixed> the last body sent to an address of a provider */
function rpSent(string $path): array
{
    $sent = Http::recorded(fn (ClientRequest $r): bool => str_ends_with($r->url(), $path))->last();
    assert(is_array($sent));

    $out = [];
    foreach ($sent[0]->data() as $k => $v) {
        $out[(string) $k] = $v;
    }

    return $out;
}

/**
 * What the waiting page is told.
 *
 * @param  array{id: int, number: string, back: string, sf: int, provider: string}  $o
 */
function rpPaid(array $o): bool
{
    return getJson('/api/v2/'.RP_CODE[$o['sf']].'/orders/'.basename($o['back']).'/payment')->assertOk()->json('data.paid') === true;
}

dataset('rp providers', [MyFatoorahProvider::KEY, PaymobProvider::KEY]);
dataset('rp shops', ['Watchizer' => 1, 'Brand Fashion' => 2]);
dataset('rp languages', ['ar', 'en']);
dataset('rp outcomes', ['paid' => ['paid', 'paid'], 'failed' => ['failed', 'failed'], 'cancelled' => ['cancelled', 'failed'], 'pending' => ['pending', 'pending'], 'no answer' => ['no answer', 'pending']]);

it('lands the shopper in the language of the order, and settles exactly what it settled before', function (string $provider, int $sf, string $lang, string $says, string $shown) {
    $o = rpOrder($provider, $sf, $lang);
    $before = BF::state($o['id']);

    rpBack($o, $says, 88101)->assertRedirect(rpLanding($o, $lang, $shown));

    $after = BF::state($o['id']);
    expect($after['status'])->toBe($says === 'paid' ? 'processing' : 'pending')
        ->and($after['attempts'])->toBe($says === 'no answer' ? 0 : 1)
        ->and($after['findings'])->toBe(0)
        ->and($after['stock_moves'])->toBe($before['stock_moves'])
        ->and(count(BF::mails($o['id'], OrderMailer::KIND_CUSTOMER)))->toBe($says === 'paid' ? 1 : 0)
        ->and(rpPaid($o))->toBe($says === 'paid');
})->with('rp providers')->with('rp shops')->with('rp languages')->with('rp outcomes');

it('pays once whenever the webhook comes, and the waiting page learns it', function (string $provider, int $sf) {
    // before the return
    $o = rpOrder($provider, $sf, 'ar');
    rpWebhook($o, 'paid', 88201)->assertOk();
    rpBack($o, 'paid', 88201)->assertRedirect(rpLanding($o, 'ar', 'paid'));
    expect(BF::state($o['id']))->toMatchArray(['status' => 'processing', 'attempts' => 1, 'findings' => 0, 'stock_moves' => 1])
        ->and(count(BF::mails($o['id'], OrderMailer::KIND_CUSTOMER)))->toBe(1);

    // after it: the return got no answer (or "pending"), the page waits, the webhook pays, the page is told
    foreach (['no answer', 'pending'] as $i => $first) {
        $o = rpOrder($provider, $sf, 'en');
        rpBack($o, $first, 88210 + $i)->assertRedirect(rpLanding($o, 'en', 'pending'));
        expect(rpPaid($o))->toBeFalse();
        rpWebhook($o, 'paid', 88210 + $i)->assertOk();
        expect(rpPaid($o))->toBeTrue()
            ->and(BF::state($o['id']))->toMatchArray(['status' => 'processing', 'attempts' => 1, 'findings' => 0, 'stock_moves' => 1])
            ->and(count(BF::mails($o['id'], OrderMailer::KIND_CUSTOMER)))->toBe(1);
    }

    // a failed payment told by the webhook first: the record SAYS failed, so the page does
    $o = rpOrder($provider, $sf, 'ar');
    rpWebhook($o, 'failed', 88220)->assertOk();
    rpBack($o, 'failed', 88220)->assertRedirect(rpLanding($o, 'ar', 'failed'));
})->with('rp providers')->with('rp shops');

it('says "being confirmed" about a wrong amount, webhook first or not, never pays it, and alerts the team once', function (string $provider, int $sf, bool $webhookFirst) {
    $o = rpOrder($provider, $sf, 'ar');
    $wrong = BF::minor($o['id']) - 5000;
    if ($webhookFirst) {
        rpWebhook($o, 'paid', 88301, $wrong)->assertOk();
    }
    rpBack($o, 'paid', 88301, $wrong)->assertRedirect(rpLanding($o, 'ar', 'pending'));
    rpWebhook($o, 'paid', 88301, $wrong)->assertOk();

    expect(BF::state($o['id']))->toMatchArray(['status' => 'pending', 'attempts' => 1, 'findings' => 1, 'alerts' => 1])
        ->and(DB::table('payment_reconciliation_findings')->where('order_id', $o['id'])->value('kind'))->toBe(CallbackPolicy::KIND_AMOUNT)
        ->and(rpPaid($o))->toBeFalse();
})->with('rp providers')->with('rp shops')->with(['webhook first' => true, 'return first' => false]);

it('reads every kind of silence from MyFatoorah the same way, and refuses a webhook it cannot confirm as before', function () {
    $o = rpOrder(MyFatoorahProvider::KEY, 2, 'ar');
    foreach ([
        'timeout' => fn () => throw new ConnectionException('timed out'),
        'server error' => fn () => Http::response('down', 500),
        'refusal' => fn () => Http::response(['IsSuccess' => false, 'Message' => 'no'], 200),
        'not authorised' => fn () => Http::response(['IsSuccess' => false], 401),
        'empty' => fn () => Http::response('', 200),
        'no data' => fn () => Http::response(['IsSuccess' => true, 'Data' => null], 200),
    ] as $kind => $answer) {
        RpAnswers::$of['88401'] = $answer;
        expect([$kind, get($o['back'].'?paymentId=88401')->headers->get('Location')])->toBe([$kind, rpLanding($o, 'ar', 'pending')]);
    }
    get($o['back'])->assertRedirect(rpLanding($o, 'ar', 'pending'));                          // no payment id at all
    rpWebhook($o, 'no answer', 88401)->assertForbidden();                                     // MyFatoorah must try again
    expect(BF::state($o['id']))->toMatchArray(['status' => 'pending', 'attempts' => 0, 'findings' => 0]);

    // the contract was switched off meanwhile, and a fault of our own: neither is the provider saying "failed"
    DB::table('storefront_payment_providers')->where('storefront_id', 2)->where('provider', 'myfatoorah')->update(['is_enabled' => 0]);
    get($o['back'].'?paymentId=88401')->assertRedirect(rpLanding($o, 'ar', 'pending'));
    DB::table('storefront_payment_providers')->where('storefront_id', 2)->where('provider', 'myfatoorah')->update(['is_enabled' => 1, 'credentials' => 'not decryptable']);
    get($o['back'].'?paymentId=88401')->assertRedirect(rpLanding($o, 'ar', 'pending'));
});

it('a ticket proves nothing: changed, expired, another order\'s or another shop\'s', function () {
    $a = rpOrder(PaymobProvider::KEY, 2, 'ar');
    $b = rpOrder(PaymobProvider::KEY, 2, 'ar');
    $code = basename($a['back']);

    // no payment follows from a ticket alone
    get($a['back'])->assertRedirect(rpLanding($a, 'ar', 'pending'));
    expect(BF::state($a['id']))->toMatchArray(['status' => 'pending', 'attempts' => 0]);

    // changed: dropped, and the request is the ordinary callback it was before this release
    $bad = substr($code, 0, -1).(str_ends_with($code, '0') ? '1' : '0');
    get('/api/pay/brandfashion/paymob/return/'.$bad)->assertRedirect(RP_SITE[2].'/order-confirmation?status=failed');
    getJson("/api/v2/brandfashion/orders/{$bad}/payment")->assertNotFound()->assertJson(['data' => ['paid' => false]]);

    // another order's: the signed answer wins, and the page is not given a ticket that asks about the other order
    $paid = PaymentFixture::callback($b['number'], BF::minor($b['id']) - 5000, true, BF::SECRET, 88501, BF::INTEGRATION);
    get($a['back'].'?'.http_build_query($paid))->assertRedirect(RP_SITE[2].'/ar/order-confirmation?order='.$b['number'].'&status=pending');
    expect(BF::state($a['id'])['attempts'])->toBe(0);

    // another shop's
    DB::table('orders')->where('id', $a['id'])->update(['status' => 'processing', 'paid_via_provider' => 'paymob']);
    expect(rpPaid($a))->toBeTrue();
    getJson("/api/v2/watchizer/orders/{$code}/payment")->assertNotFound()->assertJson(['data' => ['paid' => false]]);
    expect(ReturnTicket::read($code, 1))->toBeNull()->and(ReturnTicket::read($code, 2))->not->toBeNull();

    // a cancelled order is not "paid", whatever it was
    DB::table('orders')->where('id', $a['id'])->update(['status' => 'cancelled']);
    expect(rpPaid($a))->toBeFalse();

    // a day later the code is no ticket any more
    Carbon::setTestNow(now()->addHours(25));
    getJson("/api/v2/brandfashion/orders/{$code}/payment")->assertNotFound();
    Carbon::setTestNow();
});

it('answers the waiting page with yes or no and nothing else, from one read, without asking the provider', function () {
    $o = rpOrder(MyFatoorahProvider::KEY, 2, 'ar');
    $asked = Http::recorded()->count();
    $queries = [];
    DB::listen(function ($q) use (&$queries): void {
        $queries[] = $q->sql;
    });
    $res = getJson('/api/v2/brandfashion/orders/'.basename($o['back']).'/payment')->assertOk();

    expect($res->json())->toBe(['data' => ['paid' => false]])
        ->and($res->headers->get('Cache-Control'))->toContain('no-store')
        ->and(Http::recorded()->count())->toBe($asked)
        ->and(array_values(array_filter($queries, fn (string $q): bool => str_contains($q, '`orders`'))))->toHaveCount(1)
        ->and(array_filter($queries, fn (string $q): bool => preg_match('/^(insert|update|delete)/i', $q) === 1))->toBe([])
        ->and(ShopReads::active())->toBeFalse();
});

it('holds the waiting pages down: over three a second the answer is "not yet", before the database', function () {
    app()->forgetInstance(ThrottleRequests::class);   // the beforeEach put a stand-in there
    $o = rpOrder(PaymobProvider::KEY, 2, 'ar');
    DB::table('orders')->where('id', $o['id'])->update(['status' => 'processing', 'paid_via_provider' => 'paymob']);
    Carbon::setTestNow(now()->startOfSecond());
    $url = '/api/v2/brandfashion/orders/'.basename($o['back']).'/payment';
    getJson($url);   // the storefront's row is cached now
    $reads = 0;
    DB::listen(function () use (&$reads): void {
        $reads++;
    });
    $answers = [];
    for ($i = 0; $i < 4; $i++) {
        $answers[] = getJson($url)->assertOk()->json('data.paid');
    }
    Carbon::setTestNow();

    expect($answers)->toBe([true, true, false, false])->and($reads)->toBe(2)
        ->and(RateLimiter::limiter('payment-check'))->not->toBeNull();
});

it('changes nothing in the start requests but the two return addresses; the webhook address and the old one stay', function (?string $language) {
    $o = rpOrder(PaymobProvider::KEY, 1, $language);
    $sent = rpSent('/intention/');
    expect(array_keys($sent))->toBe(['amount', 'currency', 'payment_methods', 'special_reference', 'items', 'billing_data', 'extras', 'redirection_url', 'notification_url'])
        ->and($sent['notification_url'])->toBe('https://api.watchizereg.com/api/pay/watchizer/paymob/callback')
        ->and($sent['amount'])->toBe(BF::minor($o['id']));

    $m = rpOrder(MyFatoorahProvider::KEY, 1, $language);
    $sent = rpSent('/v2/ExecutePayment');
    expect(array_diff(array_keys($sent), ['CustomerEmail']))->toBe(array_diff(['PaymentMethodId', 'InvoiceValue', 'CustomerName', 'CustomerReference', 'UserDefinedField', 'Language', 'CustomerEmail', 'MobileCountryCode', 'CustomerMobile', 'CallBackUrl', 'ErrorUrl'], ['CustomerEmail']))
        ->and($sent['CallBackUrl'])->toBe($sent['ErrorUrl'])
        ->and(strlen(T::str($sent['CallBackUrl'])))->toBeLessThan(254)
        ->and($sent['Language'])->toBe('AR');

    // no language told (a checkout page opened before the release): English, as before
    rpBack($m, 'paid', 88601)->assertRedirect(rpLanding($m, $language === 'ar' ? 'ar' : 'en', 'paid'));
    // a payment opened before the release comes back to the old address, and lands as it did
    rpSays($m, 'paid', 88602);
    get('/api/pay/watchizer/myfatoorah/callback?paymentId=88601')->assertRedirect(RP_SITE[1].'/order-confirmation?order='.$m['number'].'&status=paid');
    get('/api/pay/watchizer/myfatoorah/callback?paymentId=88699')->assertRedirect(RP_SITE[1].'/order-confirmation?status=failed');
})->with([null, 'ar', 'fr']);
