<?php

use App\Domain\Access\DeveloperRole;
use App\Domain\Access\Roles;
use App\Domain\Analytics\DashboardMetrics;
use App\Domain\Analytics\MetaConversions;
use App\Domain\Analytics\TikTokEvents;
use App\Domain\Inventory\Actor;
use App\Domain\Notifications\OrderMailer;
use App\Domain\Orders\NewOrders;
use App\Domain\Orders\OrderFulfilment;
use App\Domain\Payment\TestPass;
use App\Models\Storefront\StorefrontPaymentProvider;
use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BrandFashionPaymob as BF;
use Tests\Support\PaymentFixture;
use Tests\Support\Props;
use Tests\Support\Shopper;
use Tests\Support\Staff;
use Tests\Support\StorefrontMailboxFixture;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\withoutMiddleware;

/*
 * A PAYMENT CONTRACT IN TEST MODE (release F, 30 Dec 2026). It changes WHO can see its methods and how the order is
 * marked, nothing else: the same writer, stock, start, callback, signature, amount and shop checks.
 */

const PTM_BROWSER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    StorefrontMailboxFixture::recipients(2, ['ops@brandfashion.test']);
    BF::fake();
});

/** @return array{X-Payment-Test: string} the header of a browser that holds this pass */
function ptmHeader(string $pass, string $browser = PTM_BROWSER): array
{
    return [TestPass::HEADER => $pass.'.'.$browser];
}

/** @return array{X-Payment-Test: string} */
function ptmTester(?User $user = null, int $sf = 2): array
{
    return ptmHeader(TestPass::issue(T::int(($user ?? Staff::developer())->getAuthIdentifier()), $sf));
}

/**
 * @param  array<string, string>  $headers
 * @return list<int> the ids the shop lists for this request
 */
function ptmListed(array $headers = [], string $code = 'brandfashion'): array
{
    return array_values(array_map(fn (mixed $m): int => T::int(T::arr($m)['id']), T::arr(getJson("/api/v2/{$code}/payment-methods", $headers)->assertOk()->json('data'))));
}

/** A test order placed by the developer, not paid yet. */
function ptmOrder(int $method, ?int $product = null): int
{
    return BF::idOf(BF::order($product ?? BF::product(), $method, ptmTester())->assertCreated());
}

// ── who sees and starts it ───────────────────────────────────────────────────────────────────────

it('never lists a test method for a guest or a signed-in customer, and refuses a forged order before anything is saved', function () {
    $method = BF::method(BF::contract(test: true));
    $customer = Staff::customer();
    $counts = fn (): array => array_map(fn (string $t): int => DB::table($t)->count(), ['orders', 'order_items', 'addresses', 'inventory_movements', 'integration_outbox', 'core_order_signals']);
    $before = $counts();
    $stock = BF::stock($product = BF::product());

    $tries = [
        'guest' => [],
        'made-up pass' => ptmHeader(str_repeat('ab', 24)),
        'not even a pass' => [TestPass::HEADER => 'true'],
        'a customer\'s pass' => ptmHeader(TestPass::issue(T::int($customer->getAuthIdentifier()), 2)),
        'staff without the right' => ptmHeader(TestPass::issue(T::int(Staff::dataEntry()->getAuthIdentifier()), 2)),
        'signed-in customer' => ['Authorization' => 'Bearer '.Shopper::withToken()[1]],
    ];
    foreach ($tries as $who => $headers) {
        expect(ptmListed($headers))->not->toContain($method);
        $res = BF::order($product, $method, $headers);
        expect($res->status())->toBe(422, $who)->and($res->json('error'))->toBe('payment_method_unavailable', $who);
    }
    expect($counts())->toBe($before)->and(BF::stock($product))->toBe($stock);
    Http::assertNothingSent();
});

it('does not start a test method through the older key, a missing id or compat, for anybody', function () {
    $method = BF::method(BF::contract(test: true));
    config(['compat.api_key' => 'ptm-key']);
    $orders = DB::table('orders')->count();
    foreach (['card', 'paymob', null, 'wallet'] as $posted) {
        foreach ([[], ptmTester()] as $headers) {
            $res = BF::order(BF::product(), $posted, $headers);
            expect($res->status())->toBe(422);
        }
    }
    expect(DB::table('orders')->count())->toBe($orders);
    Http::assertNothingSent();
    expect($method)->toBeGreaterThan(0);
});

it('lists it for the developer\'s own browser, marked, and starts it with the contract\'s own keys', function () {
    $method = BF::method(BF::contract(test: true));
    $header = ptmTester();
    $answer = getJson('/api/v2/brandfashion/payment-methods', $header)->assertOk();
    expect($answer->headers->get('Cache-Control'))->toContain('no-store')->and($answer->headers->get('Cache-Control'))->toContain('private');
    $row = array_values(array_filter(T::arr($answer->json('data')), fn (mixed $m): bool => T::arr($m)['id'] === $method));
    expect($row)->toHaveCount(1)->and(T::arr($row[0])['test'] ?? null)->toBeTrue();

    $res = BF::order(BF::product(), $method, $header)->assertCreated();
    $id = BF::idOf($res);
    $sent = Http::recorded(fn (ClientRequest $r): bool => str_contains($r->url(), '/intention/'));
    expect($sent->count())->toBe(1)
        ->and(T::str($res->json('data.redirect_url')))->toContain('cs_7001')
        ->and(T::int(DB::table('orders')->where('id', $id)->value('payment_test_by')))->toBe(T::int(Staff::developer()->getAuthIdentifier()))
        ->and(ptmListed())->not->toContain($method);
});

it('keeps the pass to one browser, one shop, one hour, the right of its owner, and their session', function () {
    $method = BF::method(BF::contract(test: true));
    $developer = Staff::developer();
    $id = T::int($developer->getAuthIdentifier());

    $pass = TestPass::issue($id, 2);
    expect(DB::table(TestPass::TABLE)->where('token_hash', $pass)->exists())->toBeFalse()
        ->and(ptmListed(ptmHeader($pass)))->toContain($method)
        ->and(ptmListed(ptmHeader($pass, str_repeat('b', 48))))->not->toContain($method)   // a copied link
        ->and(ptmListed(ptmHeader($pass), 'watchizer'))->not->toContain($method);
    DB::table(TestPass::TABLE)->where('user_id', $id)->update(['expires_at' => now()->subSecond()]);
    expect(ptmListed(ptmHeader($pass)))->not->toContain($method);

    // never used within two minutes
    $late = TestPass::issue($id, 2);
    Carbon::setTestNow(now()->addSeconds(TestPass::LINK_SECONDS + 1));
    expect(ptmListed(ptmHeader($late)))->not->toContain($method);
    Carbon::setTestNow();

    // a new pass ends the one before it; sign-out ends them all
    $first = TestPass::issue($id, 2);
    $second = TestPass::issue($id, 2);
    expect(ptmListed(ptmHeader($first)))->not->toContain($method)->and(ptmListed(ptmHeader($second)))->toContain($method);
    actingAs($developer)->post('/manage/logout')->assertRedirect();
    expect(ptmListed(ptmHeader($second)))->not->toContain($method);

    // the right taken away ends it at once
    $third = TestPass::issue(T::int(Staff::developer()->getAuthIdentifier()), 2);
    expect(ptmListed(ptmHeader($third)))->toContain($method);
    app(DeveloperRole::class)->revoke($developer, notify: false);
    app(Roles::class)->forget();
    expect(ptmListed(ptmHeader($third)))->not->toContain($method);
});

it('changes nothing for customers: the shop\'s own methods stay as they are beside a test contract', function () {
    $mf = BF::method(BF::myFatoorah(), 'card', 'vm', 1);
    $list = getJson('/api/v2/brandfashion/payment-methods')->assertOk()->json('data');
    $test = BF::method(BF::contract(test: true), 'card', '7001', 0);   // sorted before the live one, same key
    expect(getJson('/api/v2/brandfashion/payment-methods')->assertOk()->json('data'))->toBe($list);

    $real = BF::idOf(BF::order(BF::product(), $mf)->assertCreated());
    expect(DB::table('orders')->where('id', $real)->value('payment_test_by'))->toBeNull();
    // the developer sees both, and paying with the live one is a real order
    expect(ptmListed($h = ptmTester()))->toContain($mf)->toContain($test);
    $own = BF::idOf(BF::order(BF::product(), $mf, $h)->assertCreated());
    expect(DB::table('orders')->where('id', $own)->value('payment_test_by'))->toBeNull();
});

it('leaves Watchizer exactly as it is: its contract is not in test mode and a pass changes nothing there', function () {
    PaymentFixture::paymob(1, 'watchizer-made-up-hmac');
    $list = getJson('/api/v2/watchizer/payment-methods')->assertOk();
    BF::contract(test: true);
    $with = getJson('/api/v2/watchizer/payment-methods', ptmTester(sf: 1))->assertOk();
    expect($with->json('data'))->toBe($list->json('data'))
        ->and(json_encode($with->json()))->not->toContain('"test"')
        ->and(StorefrontPaymentProvider::query()->where('storefront_id', 1)->where('is_test', true)->exists())->toBeFalse();
    actingAs(Staff::developer())->post('/manage/storefronts/1/payments/test-checkout')->assertSessionHasErrors('provider');
});

// ── the same checks, the same path ───────────────────────────────────────────────────────────────

it('checks signature, amount, shop and repeats the same way in test and live', function (bool $test) {
    $method = BF::method(BF::contract(test: $test));
    $product = BF::product();
    $before = BF::stock($product);
    $new = fn (): int => BF::idOf(BF::order($product, $method, $test ? ptmTester() : [])->assertCreated());
    $id = $new();
    expect(BF::stock($product))->toBe($before - 1);
    $mark = ['status' => 'pending', 'attempts' => 0, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 1];

    BF::notice($id, 920001, secret: 'wrong')->assertStatus(403);
    BF::notice($id, 920002, secret: BF::SECRET, code: 'watchizer')->assertStatus(DB::table('storefront_payment_providers')->where('storefront_id', 1)->where('provider', 'paymob')->value('credentials') === null ? 404 : 403);
    expect(BF::state($id))->toBe($mark);

    // a pound less: recorded for a person, never paid
    BF::notice($id, 920003, minor: BF::minor($id) - 100)->assertOk();
    expect(BF::state($id)['status'])->toBe('pending')->and(BF::state($id)['findings'])->toBe(1);

    $good = $new();
    BF::notice($good, 920004, success: false)->assertOk();
    expect(BF::state($good)['status'])->toBe('pending');
    BF::notice($good, 920005)->assertOk();
    BF::notice($good, 920005)->assertOk();
    BF::back($good, 920005)->assertRedirect();
    expect(BF::state($good))->toBe(['status' => 'processing', 'attempts' => 2, 'findings' => 0, 'alerts' => 0, 'stock_moves' => 1])
        ->and(T::str(DB::table('orders')->where('id', $good)->value('paid_via_provider')))->toBe('paymob');
})->with(['live' => false, 'test' => true]);

it('settles a test payment that arrives after the contract went live, and never the other way round starts one', function () {
    $contract = BF::contract(test: true);
    $id = ptmOrder(BF::method($contract));
    $contract->update(['is_test' => false]);
    BF::notice($id, 920011)->assertOk();
    expect(BF::state($id)['status'])->toBe('processing')
        ->and(DB::table('orders')->where('id', $id)->value('payment_test_by'))->not->toBeNull();
});

// ── marked and kept out ──────────────────────────────────────────────────────────────────────────

it('keeps a test order out of every figure, file and event, and e-mails only the developer', function () {
    $pair = ['services.meta_capi.token' => 'made-up', 'services.meta_capi.pixel_id' => '1', 'services.meta_capi.storefront' => 'brandfashion',
        'services.tiktok_events.token' => 'made-up', 'services.tiktok_events.pixel_id' => 'P'];
    config($pair);
    $method = BF::method(BF::contract(test: true));
    $admin = Staff::developer();
    $figures = function () use ($admin): string {
        $m = app(DashboardMetrics::class);

        return T::str(json_encode([$m->sales(null), $m->queue(null), $m->payments(null), $m->sold(null), app(NewOrders::class)->countFor($admin)]));
    };
    actingAs($admin);
    $csv = fn (string $url): string => get($url)->assertOk()->streamedContent();
    $before = [$figures(), $csv('/manage/orders?export=csv'), $csv('/manage/orders/export/settlement')];

    $id = ptmOrder($method);
    BF::notice($id, 920021)->assertOk();
    app(MetaConversions::class)->purchase($id);
    app(TikTokEvents::class)->paid($id);
    expect(BF::state($id)['status'])->toBe('processing');

    actingAs($admin);
    $after = [$figures(), $csv('/manage/orders?export=csv'), $csv('/manage/orders/export/settlement')];
    expect($after[0])->toBe($before[0])->and($after[1] === $before[1])->toBeTrue()->and($after[2] === $before[2])->toBeTrue();

    $rows = DB::table('integration_outbox')->where('aggregate_id', $id)->whereIn('aggregate_type', ['orders', 'order'])->get(['channel', 'payload']);
    $to = [];
    foreach ($rows as $raw) {
        $row = T::row($raw);
        expect(T::str($row->channel))->toBe('mail');
        $to[] = T::str(T::arr(json_decode(T::str($row->payload), true))['recipient'] ?? '');
    }
    expect(array_values(array_unique($to)))->toBe([T::str($admin->getAttribute('email'))])
        ->and(DB::table('core_order_signals')->where('order_id', $id)->exists())->toBeFalse();
    // and the control: the same order, real, does reach the shop and the customer
    StorefrontPaymentProvider::query()->where('storefront_id', 2)->where('provider', 'paymob')->update(['is_test' => 0]);
    $real = BF::idOf(BF::order(BF::product(), $method)->assertCreated());
    BF::notice($real, 920022)->assertOk();
    $mail = T::str(json_encode(DB::table('integration_outbox')->where('aggregate_id', $real)->where('channel', 'mail')->pluck('payload')->all()));
    expect($mail)->toContain('real.buyer@example.invalid')->and($mail)->toContain('ops@brandfashion.test');
    actingAs($admin);
    expect($figures())->not->toBe($before[0])->and(str_contains($csv('/manage/orders?export=csv'), PaymentFixture::orderNumber($real)))->toBeTrue();
});

it('shows TEST on the orders list and the order, offers only Cancel, and refuses to ship it', function () {
    $id = ptmOrder(BF::method(BF::contract(test: true)));
    BF::notice($id, 920031)->assertOk();
    actingAs(Staff::admin());
    $row = array_values(array_filter(Props::rows(Props::table(get('/manage/orders')->assertOk())), fn (array $r): bool => $r['id'] === $id));
    expect($row)->toHaveCount(1)->and($row[0]['is_test'])->toBeTrue();
    $props = Props::of(get("/manage/orders/{$id}")->assertOk());
    expect(T::arr($props['order'])['is_test'])->toBeTrue()->and(T::arr($props['options'])['advance'])->toBe([]);
    expect(fn () => app(OrderFulfilment::class)->advance($id, 'shipped', Actor::system()))->toThrow(RuntimeException::class);
    expect(BF::state($id)['status'])->toBe('processing');
});

it('cancels a test order by itself after two hours, gives the stock back once, and never touches a real order', function () {
    $product = BF::product();
    $before = BF::stock($product);
    $contract = BF::contract(test: true);
    $method = BF::method($contract);
    $paid = ptmOrder($method, $product);
    BF::notice($paid, 920041)->assertOk();
    $fresh = ptmOrder($method, $product);
    BF::notice($fresh, 920042)->assertOk();
    $contract->update(['is_test' => false]);
    $real = BF::idOf(BF::order($product, $method)->assertCreated());
    BF::notice($real, 920043)->assertOk();
    expect(BF::stock($product))->toBe($before - 3);

    DB::table('orders')->whereIn('id', [$paid, $real])->update(['created_at' => now()->subHours(3)]);
    foreach ([1, 2] as $run) {
        expect(Artisan::call('orders:cancel-tests'))->toBe(0);
        expect([BF::state($paid)['status'], BF::state($fresh)['status'], BF::state($real)['status']])->toBe(['cancelled', 'processing', 'processing'])
            ->and(BF::stock($product))->toBe($before - 2, "run {$run}");
    }
    Artisan::call('orders:cancel-tests', ['--all' => true]);
    expect([BF::state($fresh)['status'], BF::state($real)['status']])->toBe(['cancelled', 'processing'])->and(BF::stock($product))->toBe($before - 1);
    // the refund of a cancelled test payment still tells the developer, and only them
    BF::notice($paid, 920044, true, null, ['has_parent_transaction' => true, 'is_refund' => true])->assertOk();
    $alerts = T::str(json_encode(DB::table('integration_outbox')->where('aggregate_id', $paid)->where('payload', 'like', '%'.OrderMailer::KIND_PAYMENT_ALERT.'%')->pluck('payload')->all()));
    expect($alerts)->not->toContain('ops@brandfashion.test');
});

// ── the switch on the dashboard ──────────────────────────────────────────────────────────────────

it('lets only the developer turn the switch, and writes it in the activity log without a key', function () {
    $contract = BF::contract(test: true);
    $url = '/manage/storefronts/2/payments/providers/'.T::int($contract->getAttribute('id'));
    foreach ([Staff::admin(), Staff::dataEntry(), Staff::customer()] as $user) {
        actingAs($user);
        expect(put($url, ['is_enabled' => true, 'is_test' => false, 'credentials' => []])->status())->toBeIn([302, 403, 404]);
        post('/manage/storefronts/2/payments/test-checkout');
        expect((bool) $contract->refresh()->getAttribute('is_test'))->toBeTrue()->and(DB::table(TestPass::TABLE)->count())->toBe(0);
    }

    actingAs(Staff::developer());
    put($url, ['is_enabled' => true, 'is_test' => false, 'credentials' => []])->assertSessionHasErrors('is_test');   // still test keys
    put($url, ['is_enabled' => true, 'is_test' => false, 'credentials' => ['secret_key' => 'egy_sk_live_madeup9', 'public_key' => 'egy_pk_live_madeup9', 'hmac_secret' => 'live-made-up']])->assertSessionHasNoErrors();
    expect((bool) $contract->refresh()->getAttribute('is_test'))->toBeFalse();
    $log = T::row(DB::table('core_activity_log')->where('subject_type', 'storefront_payment_providers')->orderByDesc('id')->first());
    $text = T::str(json_encode($log));
    expect($text)->toContain('is_test');
    foreach (['madeup9', 'live-made-up', BF::KEY] as $key) {
        expect(str_contains($text, $key))->toBeFalse();
    }
});

it('refuses to put a contract that serves customers in test mode, and a new live contract with test keys', function () {
    $contract = BF::contract();
    BF::method($contract);
    actingAs(Staff::developer());
    $url = '/manage/storefronts/2/payments/providers/';
    put($url.T::int($contract->getAttribute('id')), ['is_enabled' => true, 'is_test' => true, 'credentials' => []])->assertSessionHasErrors('is_test');
    expect((bool) $contract->refresh()->getAttribute('is_test'))->toBeFalse();

    DB::table('storefront_payment_providers')->where('id', $contract->getAttribute('id'))->delete();
    $keys = ['secret_key' => BF::KEY, 'public_key' => BF::PUBLIC_KEY, 'hmac_secret' => BF::SECRET];
    post(rtrim($url, '/'), ['provider' => 'paymob', 'is_enabled' => false, 'credentials' => $keys])->assertSessionHasErrors('is_test');
    post(rtrim($url, '/'), ['provider' => 'paymob', 'is_enabled' => false, 'is_test' => true, 'credentials' => $keys])->assertSessionHasNoErrors();
    expect(StorefrontPaymentProvider::query()->where('storefront_id', 2)->where('provider', 'paymob')->value('is_test'))->toBeTruthy();
});

it('never lets an ordinary contract be switched on with test keys, as after an undo, and asks a live one nothing', function () {
    $contract = BF::contract(enabled: false);   // test keys, not in test mode, off: what an undo leaves
    actingAs(Staff::developer());
    $url = '/manage/storefronts/2/payments/providers/'.T::int($contract->getAttribute('id'));
    put($url, ['is_enabled' => true, 'credentials' => []])->assertSessionHasErrors('is_test');
    put($url, ['is_enabled' => false, 'credentials' => []])->assertSessionHasNoErrors();
    put($url, ['is_enabled' => true, 'is_test' => true, 'credentials' => []])->assertSessionHasNoErrors();

    $live = PaymentFixture::paymob(1, 'watchizer-made-up-hmac');
    $wz = '/manage/storefronts/1/payments/providers/'.T::int($live->getAttribute('id'));
    foreach ([true, false, true] as $on) {
        put($wz, ['is_enabled' => $on, 'credentials' => []])->assertSessionHasNoErrors();
    }
    put($wz, ['is_enabled' => true, 'credentials' => ['secret_key' => BF::KEY]])->assertSessionHasErrors('is_test');
});

it('opens the test checkout from the dashboard with a pass that works, kept out of the log', function () {
    $method = BF::method(BF::contract(test: true));
    actingAs(Staff::developer());
    $to = T::str(post('/manage/storefronts/2/payments/test-checkout')->headers->get('Location') ?? '');
    expect(preg_match('~brandfashionegy\.com/checkout#paytest=([a-f0-9]{48})$~', $to, $m))->toBe(1);
    $pass = $m[1] ?? '';
    expect(T::str(json_encode(DB::table('core_activity_log')->orderByDesc('id')->limit(3)->get())))->not->toContain($pass)
        ->and(ptmListed(ptmHeader($pass)))->toContain($method);
});
