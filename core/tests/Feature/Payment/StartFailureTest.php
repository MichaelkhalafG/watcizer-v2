<?php

use App\Domain\Activity\ActivityLog;
use App\Domain\Payment\CallbackPolicy;
use App\Domain\Payment\PaymobProvider;
use App\Domain\Payment\ProviderError;
use App\Domain\Payment\StartFailure;
use App\Storefront\StorefrontUrls;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\V2\ApiTestHelpers as H;
use Tests\Support\PaymentFixture;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withHeaders;
use function Pest\Laravel\withoutMiddleware;

/*
 * A PAYMENT THAT COULD NOT BE STARTED IS WRITTEN DOWN (2026-12-04).
 *
 * Production, 30 Nov to 3 Dec: 23 Watchizer orders were cancelled within two minutes of being placed, with no payment
 * attempt, no log line and an empty note on the stock that went back. Whatever Paymob answered was sent to the
 * shopper's browser and kept nowhere. Under test:
 *   1. every refused start (the provider answers an error, cannot be reached, returns no page) leaves a line in
 *      core's log and in the payments log, an attempt row `start_failed` with the HTTP status and the provider's own
 *      error made safe, the note `payment_start_failed` on the stock movements and the order's history, and shows on
 *      the dashboard; the order is cancelled and its units returned, as before;
 *   2. nothing of the customer's and no key is kept;
 *   3. the reference sent to Paymob is unique for ever (the number and the second), and the callback still finds the
 *      order by it.
 */

const SF_API_KEY = 'start-failure-test-key';
const SF_CALLBACK_BASE = 'https://api.watchizereg.com';

beforeEach(function () {
    H::flush();
    config(['compat.api_key' => SF_API_KEY]);
    withoutMiddleware(ThrottleRequests::class);
    $provider = PaymentFixture::paymob();
    DB::table('storefront_payment_providers')->where('id', $provider->getAttribute('id'))
        ->update(['settings' => json_encode(['callback_base' => SF_CALLBACK_BASE])]);
});

/** @return array{id: int, method: string, integration: string} storefront 1's card row */
function sfCard(): array
{
    $r = T::row(DB::table('storefront_payment_methods as m')
        ->join('storefront_payment_providers as p', 'p.id', '=', 'm.storefront_payment_provider_id')
        ->where('p.storefront_id', 1)->where('p.provider', 'paymob')->where('m.is_enabled', 1)->where('m.method', 'card')
        ->first(['m.id', 'm.method', 'm.integration_id']));

    return ['id' => Row::int($r, 'id'), 'method' => Row::str($r, 'method'), 'integration' => Row::str($r, 'integration_id')];
}

function sfProduct(int $nth = 0): int
{
    return T::int(DB::table('storefront_product as sp')
        ->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
        ->where('sp.storefront_id', 1)->where('sp.is_visible', 1)
        ->whereNull('p.deleted_at')->where('p.is_active', 1)->where('p.stock_express', '>=', 3)
        ->whereNotExists(fn (Builder $q) => $q->select(DB::raw('1'))->from('catalog_product_variants as v')
            ->whereColumn('v.product_id', 'sp.product_id'))
        ->orderBy('sp.product_id')->skip($nth)->value('sp.product_id'));
}

/**
 * A v2 card order on storefront 1, as the shop's checkout posts it.
 *
 * @return array{status: int, body: array<mixed>, order_id: int, order_number: string, total: float}
 */
function sfOrder(int $productId, string $tag): array
{
    $card = sfCard();
    $token = (string) Str::uuid();
    withHeaders(['X-Guest-Token' => $token])->postJson(H::base('cart/items'), ['product_id' => $productId, 'quantity' => 1])->assertOk();
    $details = [
        'address_line' => '5 Start Street, Smouha',
        'shipping_city_id' => T::int(DB::table('shipping_cities')->orderBy('id')->value('id')),
        'phone' => '01011112222',
        'guest_name' => 'Refused Shopper',
        'guest_email' => 'refused-'.$tag.'@example.invalid',
        'guest_phone' => '01011112222',
        'note' => '',
    ];
    $probe = withHeaders(['X-Guest-Token' => $token])->postJson(H::base('orders'), $details + ['payment_method' => 'card', 'payment_method_id' => $card['id'], 'total' => 1]);
    $total = T::float($probe->json('server_total'));
    $before = T::int(DB::table('orders')->max('id'));

    $response = withHeaders(['X-Guest-Token' => $token])->postJson(H::base('orders'), $details + ['payment_method' => 'card', 'payment_method_id' => $card['id'], 'total' => $total]);
    $order = T::row(DB::table('orders')->where('id', '>', $before)->orderByDesc('id')->first());

    return [
        'status' => $response->status(),
        'body' => T::arr($response->json()),
        'order_id' => Row::int($order, 'id'),
        'order_number' => Row::str($order, 'order_number'),
        'total' => $total,
    ];
}

it('writes down a start Paymob refused: the log, the attempt row, the note, the dashboard - and nothing of the customer', function () {
    Http::fake(['*/intention/' => Http::response([
        'detail' => 'An Order with ref: 000123 already exists',
        'code' => 'duplicate_reference',
        'billing_data' => ['email' => ['refused-dup@example.invalid is not a valid address']],
        'note' => 'call 01011112222 or write to someone@example.invalid',
    ], 400)]);
    /** @var list<array{message: string, context: array<mixed>}> $logged */
    $logged = [];
    Log::listen(function (MessageLogged $event) use (&$logged): void {
        if ($event->level === 'error' && str_starts_with($event->message, 'payment start failed')) {
            $logged[] = ['message' => $event->message, 'context' => $event->context];
        }
    });

    $productId = sfProduct(0);
    $stock = T::int(DB::table('catalog_products')->where('id', $productId)->value('stock_express'));
    $placed = sfOrder($productId, 'dup');

    // the shopper's answer is what it was
    expect($placed['status'])->toBe(422)
        ->and($placed['body']['error'] ?? null)->toBe('payment_not_started');

    // cancelled, the unit back, and the movement says why
    expect(T::str(DB::table('orders')->where('id', $placed['order_id'])->value('status')))->toBe('cancelled')
        ->and(T::int(DB::table('catalog_products')->where('id', $productId)->value('stock_express')))->toBe($stock);
    $release = T::row(DB::table('inventory_movements')->where('reference_id', $placed['order_id'])->where('reason', 'payment_failed')->first());
    expect(Row::nstr($release, 'note'))->toBe(StartFailure::NOTE);

    // the attempt row
    $attempt = T::row(DB::table('payment_statuses')->where('order_id', $placed['order_id'])->first());
    $detail = Row::str($attempt, 'detail');
    expect(Row::str($attempt, 'outcome'))->toBe(StartFailure::OUTCOME)
        ->and(Row::str($attempt, 'success'))->toBe('false')
        ->and(Row::str($attempt, 'provider'))->toBe('paymob')
        ->and(Row::nstr($attempt, 'method'))->toBe('card')
        ->and(Row::nint($attempt, 'storefront_payment_method_id'))->toBe(sfCard()['id'])
        ->and(str_contains($detail, 'HTTP 400'))->toBeTrue()
        ->and(str_contains($detail, 'An Order with ref: 000123 already exists'))->toBeTrue()
        ->and(str_contains($detail, 'duplicate_reference'))->toBeTrue();
    // nothing of the customer's, no key
    foreach (['example.invalid', '01011112222', 'Refused Shopper', 'Start Street', 'test-secret', 'test-public'] as $never) {
        expect(str_contains($detail, $never))->toBeFalse();
    }
    expect(str_contains($detail, 'billing_data.email.0: (refused; the text is withheld)'))->toBeTrue();

    // the order's history
    $history = T::row(DB::table(ActivityLog::TABLE)->where('subject_type', 'orders')->where('subject_id', $placed['order_id'])->orderByDesc('id')->first());
    expect(str_contains(Row::str($history, 'changes'), StartFailure::NOTE))->toBeTrue();

    // both logs, with the status and the provider's error and no customer data
    $first = $logged[0] ?? ['message' => '', 'context' => []];
    expect(count($logged))->toBe(2)                                   // core's log and the payments log
        ->and($first['context']['order_id'] ?? null)->toBe($placed['order_id'])
        ->and($first['context']['http_status'] ?? null)->toBe(400)
        ->and($first['context']['provider'] ?? null)->toBe('paymob')
        ->and($first['context']['method'] ?? null)->toBe('card')
        ->and(str_contains((string) json_encode($logged), 'example.invalid'))->toBeFalse()
        ->and(str_contains((string) json_encode($logged), '01011112222'))->toBeFalse();

    // the dashboard: the list's last attempt and the order's own page
    $admin = Staff::admin();
    $list = actingAs($admin)->get('/manage/orders?search='.$placed['order_number']);
    $list->assertOk();
    expect(str_contains((string) $list->getContent(), 'start_failed'))->toBeTrue();
    $page = actingAs($admin)->get('/manage/orders/'.$placed['order_id']);
    $page->assertOk();
    expect(str_contains(html_entity_decode((string) $page->getContent()), 'An Order with ref: 000123 already exists'))->toBeTrue();
});

it('writes down a start that never reached Paymob, and one that came back with no payment page', function () {
    Http::fake(['*/intention/' => Http::sequence()
        ->pushResponse(Http::response(['id' => 'intent_without_secret'], 201))
        ->whenEmpty(fn () => throw new ConnectionException('cURL error 7: Failed to connect to accept.paymob.com port 443'))]);

    $empty = sfOrder(sfProduct(0), 'empty');
    $row = T::row(DB::table('payment_statuses')->where('order_id', $empty['order_id'])->first());
    expect($empty['status'])->toBe(422)
        ->and(Row::str($row, 'outcome'))->toBe(StartFailure::OUTCOME)
        ->and(str_contains(Row::str($row, 'detail'), 'no client secret'))->toBeTrue()
        ->and(T::str(DB::table('orders')->where('id', $empty['order_id'])->value('status')))->toBe('cancelled');

    $down = sfOrder(sfProduct(1), 'down');
    $row = T::row(DB::table('payment_statuses')->where('order_id', $down['order_id'])->first());
    expect($down['status'])->toBe(422)
        ->and(Row::str($row, 'outcome'))->toBe(StartFailure::OUTCOME)
        ->and(str_contains(Row::str($row, 'detail'), 'could not be reached'))->toBeTrue()
        ->and(str_contains(Row::str($row, 'detail'), 'cURL error 7'))->toBeTrue()
        ->and(T::str(DB::table('orders')->where('id', $down['order_id'])->value('status')))->toBe('cancelled');
});

it('does not count a start failure as a declined payment, and never as a success', function () {
    Http::fake(['*/intention/' => Http::response(['detail' => 'refused'], 401)]);
    $placed = sfOrder(sfProduct(0), 'count');

    expect(DB::table('payment_statuses')->where('order_id', $placed['order_id'])->where('outcome', CallbackPolicy::OUTCOME_FAILED)->count())->toBe(0)
        ->and(DB::table('payment_statuses')->where('order_id', $placed['order_id'])->where('success', 'true')->count())->toBe(0)
        ->and(CallbackPolicy::outcomeOf(StartFailure::OUTCOME, 'false'))->toBe(StartFailure::OUTCOME);
});

it('sends Paymob a reference that is never used twice, and the callback still finds the order by it', function () {
    /** @var list<string> $sent */
    $sent = [];
    Http::fake(['*/intention/' => function (ClientRequest $request) use (&$sent) {
        $sent[] = T::str($request->data()['special_reference'] ?? '');

        return Http::response(['client_secret' => 'cs_ok', 'id' => 'intent_ok'], 201);
    }]);

    $placed = sfOrder(sfProduct(0), 'unique');
    expect($placed['status'])->toBe(201)->and($sent)->toHaveCount(1);
    $reference = $sent[0];
    expect(preg_match('/^'.preg_quote($placed['order_number'], '/').'-\d{10}$/', $reference))->toBe(1)
        ->and(PaymobProvider::orderNumberOf($reference))->toBe($placed['order_number'])
        // an older reference (the bare number), an id and a wave-3 reference read as they always did
        ->and(PaymobProvider::orderNumberOf('000123'))->toBe('000123')
        ->and(PaymobProvider::orderNumberOf('WZ-77'))->toBe('WZ-77')
        ->and(PaymobProvider::reference('000123'))->not->toBe('000123');

    // Paymob echoes the reference it was given: the order is found, paid and the shopper landed
    $card = sfCard();
    $cb = PaymentFixture::callback($reference, (int) round($placed['total'] * 100), success: true, transactionId: 881001, integrationId: $card['integration']);
    get('/api/pay/watchizer/paymob/callback?'.http_build_query($cb))
        ->assertRedirect(StorefrontUrls::paymentLanding(1, 'paid', $placed['order_number']));
    expect(T::str(DB::table('orders')->where('id', $placed['order_id'])->value('status')))->toBe('processing')
        ->and(T::str(DB::table('payment_statuses')->where('order_id', $placed['order_id'])->orderByDesc('id')->value('outcome')))->toBe(CallbackPolicy::OUTCOME_SUCCESS);
});

it('keeps field names and short messages of a provider error, masks e-mails and numbers, and cuts it short', function () {
    expect(ProviderError::summary(null, ''))->toBeNull()
        ->and(ProviderError::summary(null, '<html>Bad gateway</html>'))->toBe('a body that is not JSON (24 bytes)')
        ->and(ProviderError::summary(['Message' => 'Invalid data', 'ValidationErrors' => [['Name' => 'CustomerEmail', 'Error' => 'a@b.example is wrong']]]))
        ->toBe('Message: Invalid data; ValidationErrors.0.Name: CustomerEmail; ValidationErrors.0.Error: [e-mail] is wrong')
        ->and(ProviderError::mask('ring +20 101 111 2222 now'))->toBe('ring [number] now')
        ->and(mb_strlen((string) ProviderError::summary(array_fill(0, 40, str_repeat('x', 300)))))->toBeLessThanOrEqual(380);
});
