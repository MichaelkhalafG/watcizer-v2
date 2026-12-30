<?php

use App\Domain\Orders\UnpaidOrders;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\BrandFashionPaymob as BF;
use Tests\Support\PaymentFixture;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withoutMiddleware;

/*
 * WHICH PROVIDER AN ONLINE ORDER BELONGS TO (release F, the plan's part 9). `orders.payment_method` says 'paymob' for
 * every online order of either provider (the legacy enum); the screens and the export now name the provider the payment
 * was started on, or the one that paid it.
 */

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    BF::fake();
});

/** @return array{list: array<string, mixed>, page: array<mixed>, csv: string} one order as the dashboard shows it */
function pspSeen(int $id): array
{
    actingAs(Staff::admin());
    $row = array_values(array_filter(Props::rows(Props::table(get('/manage/orders')->assertOk())), fn (array $r): bool => $r['id'] === $id));
    $csv = get('/manage/orders?export=csv')->assertOk()->streamedContent();
    $line = array_values(array_filter(explode("\n", $csv), fn (string $l): bool => str_contains($l, PaymentFixture::orderNumber($id))));

    return ['list' => $row[0] ?? [], 'page' => T::arr(Props::of(get("/manage/orders/{$id}")->assertOk())['order']), 'csv' => $line[0] ?? ''];
}

it('names the provider an unpaid order was started on, and never Paymob for a MyFatoorah one', function (string $provider) {
    // both contracts exist, as on the live shop: the filter lists the providers a shop has
    [$paymob, $fatoorah] = [BF::contract(), BF::myFatoorah()];
    $contract = $provider === 'paymob' ? $paymob : $fatoorah;
    $id = BF::idOf(BF::order(BF::product(), BF::method($contract, 'card', $provider === 'paymob' ? '7001' : 'vm'))->assertCreated());
    $order = T::row(DB::table('orders')->where('id', $id)->first(['payment_method', 'payment_started_provider', 'payment_started_method', 'paid_via_provider']));
    expect([T::str($order->payment_method), T::str($order->payment_started_provider), T::str($order->payment_started_method), $order->paid_via_provider])->toBe(['paymob', $provider, 'card', null]);

    $seen = pspSeen($id);
    foreach ([$seen['list'], $seen['page']] as $shown) {
        expect($shown['started_provider'])->toBe($provider)->and($shown['started_method'])->toBe('card');
    }
    expect($seen['csv'])->toContain($provider.' (');
    if ($provider !== 'paymob') {
        expect($seen['csv'])->not->toContain('paymob');
    }
    // the filter finds it under its own provider only
    foreach (['paymob', 'myfatoorah'] as $asked) {
        $ids = array_map(fn (array $r): mixed => $r['id'], Props::rows(Props::table(get('/manage/orders?filters[provider]='.$asked)->assertOk())));
        expect(in_array($id, $ids, true))->toBe($asked === $provider);
    }
})->with(['paymob', 'myfatoorah']);

it('names the provider that PAID once it is paid', function () {
    $id = BF::idOf(BF::order(BF::product(), BF::method(BF::contract()))->assertCreated());
    BF::notice($id, 930001)->assertOk();
    $csv = pspSeen($id)['csv'];
    expect($csv)->toContain('paymob')->and($csv)->not->toContain('paymob (');
});

it('never blocks a payment when the note cannot be written', function () {
    $method = BF::method(BF::contract());
    $warned = [];
    Log::listen(function (MessageLogged $m) use (&$warned): void {
        $warned[] = $m->level;
    });
    DB::listen(function (QueryExecuted $q): void {
        if (str_starts_with($q->sql, 'update') && str_contains($q->sql, 'payment_started_provider')) {
            throw new RuntimeException('no room for the note');
        }
    });
    $res = BF::order(BF::product(), $method)->assertCreated();
    expect(T::str($res->json('data.redirect_url')))->toContain('cs_7001')->and($warned)->toContain('warning');
});

it('leaves expiry and a late payment as they were for an order that carries the note', function () {
    $product = BF::product();
    $before = BF::stock($product);
    $id = BF::idOf(BF::order($product, BF::method(BF::contract()))->assertCreated());
    DB::table('orders')->where('id', $id)->update(['created_at' => now()->subHours(6)]);
    expect(app(UnpaidOrders::class)->cancel($id, UnpaidOrders::EXPIRED))->toBeTrue()->and(BF::stock($product))->toBe($before);
    BF::notice($id, 930011)->assertOk();
    expect(BF::state($id)['status'])->toBe('processing')->and(BF::stock($product))->toBe($before - 1);
});
