<?php

use App\Compat\CompatCart;
use App\Domain\Access\Role;
use App\Domain\Access\UserWriteGuard;
use App\Domain\Activity\ActivityLog;
use App\Domain\Modes\Modes;
use App\Domain\Payment\CheckoutMethods;
use App\Domain\Payment\Landing;
use App\Mail\ModeNotice;
use App\Models\Storefront\StorefrontPaymentProvider;
use App\Models\User;
use App\Storefront\StorefrontCache;
use App\Transform\Row;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PaymentFixture;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\withHeaders;

/*
 * THE THREE MODES (2026-12-04, App\Domain\Modes\Modes): Testing, Emergency, Lock.
 *
 * What each one closes, what it must leave working (browsing, the providers' callbacks, cash on delivery), the
 * developer's exception, the way back in from the shell, that the payment settings are untouched, which scheduled
 * jobs pause, and that every switch is logged and e-mailed. The state file is a file of this test's own: the one
 * under storage/app is never written here.
 */

const MODES_API_KEY = 'modes-test-key';

function modesFile(): string
{
    return storage_path('framework/testing/modes-test-'.getmypid().'.json');
}

beforeEach(function () {
    @mkdir(dirname(modesFile()), 0775, true);
    @unlink(modesFile());
    config(['modes.file' => modesFile(), 'compat.api_key' => MODES_API_KEY, 'compat.payment_return_url' => 'https://watchizereg.test/']);
    Mail::fake();
    Http::preventStrayRequests();
});

afterEach(function () {
    @unlink(modesFile());
});

/** @return array{id: int, price: float} */
function modesProduct(): array
{
    $row = T::row(DB::table('catalog_products as cp')
        ->join('storefront_product as sp', function (JoinClause $j): void {
            $j->on('sp.product_id', '=', 'cp.id')->where('sp.storefront_id', '=', 1);
        })
        ->whereNull('cp.deleted_at')->where('cp.stock_express', '>=', 3)
        ->orderBy('cp.id')->first(['cp.id', 'sp.effective_price', 'sp.effective_sale_price']));

    return [
        'id' => Row::int($row, 'id'),
        'price' => CompatCart::catalogPrice(Row::money($row, 'effective_price'), Row::nmoney($row, 'effective_sale_price')),
    ];
}

/**
 * A guest order whose total is right, so only the mode and the payment method decide the answer.
 *
 * @param  array<string, mixed>  $extra
 * @return TestResponse<Response>
 */
function modesOrder(string $method, array $extra = []): TestResponse
{
    $product = modesProduct();
    $city = T::row(DB::table('shipping_cities')->orderBy('id')->first(['id', 'shipping_cost']));

    return withHeaders(['Api-Code' => MODES_API_KEY, 'X-Guest-Token' => (string) Str::uuid(), 'Accept-Language' => 'en'])
        ->postJson('https://api.watchizereg.com/api/add_order', array_merge([
            'address_line' => 'Test Street 1',
            'shipping_city_id' => Row::int($city, 'id'),
            'phone' => '01000000000',
            'guest_name' => 'Modes Test',
            'guest_phone' => '01000000000',
            'total_price_for_order' => round($product['price'] + (float) Row::money($city, 'shipping_cost'), 2),
            'payment_method' => $method,
            'items' => [['product_id' => $product['id'], 'quantity' => 1, 'piece_price' => $product['price'],
                'total_price' => $product['price'], 'type_stock' => 'Express']],
        ], $extra));
}

/** @return array<string, int> */
function modesWrites(): array
{
    return [
        'orders' => T::int(DB::table('orders')->count()),
        'order_items' => T::int(DB::table('order_items')->count()),
        'movements' => T::int(DB::table('inventory_movements')->count()),
    ];
}

/** Watchizer with a live card method and cash on delivery; returns the card row's id. */
function modesPayments(): int
{
    DB::table('storefront_payment_providers')->delete();
    $paymob = PaymentFixture::paymob(hmacSecret: 'modes-secret');
    $card = PaymentFixture::method($paymob, 'card', '4001');
    $cod = StorefrontPaymentProvider::query()->updateOrCreate(
        ['storefront_id' => 1, 'provider' => 'cod'],
        ['is_enabled' => true, 'credentials' => null, 'settings' => null],
    );
    PaymentFixture::method($cod, 'cod', null, sort: 5, labelAr: 'الدفع عند الاستلام', labelEn: 'Cash on delivery');

    return T::int($card->getKey());
}

/** Every payment setting of the shop, as one comparable value. */
function modesPaymentSettings(): string
{
    return md5((string) json_encode([
        DB::table('storefront_payment_providers')->orderBy('id')->get()->all(),
        DB::table('storefront_payment_methods')->orderBy('id')->get()->all(),
    ]));
}

// ── the switch itself ──────────────────────────────────────────────────────────────────────────────────────────────

it('needs a reason to switch on, writes who and when, logs and e-mails every developer, and is idempotent', function () {
    $dev = Staff::developer();
    $before = DB::table(ActivityLog::TABLE)->where('subject_type', 'modes')->count();

    expect(fn () => Modes::switch(Modes::TESTING, true, '  ', $dev))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Modes::switch('holiday', true, 'x', $dev))->toThrow(InvalidArgumentException::class)
        ->and(Modes::on(Modes::TESTING))->toBeFalse();
    Mail::assertNothingSent();

    $result = Modes::switch(Modes::TESTING, true, 'deploy of 4 Dec', $dev);
    $row = Modes::state()[Modes::TESTING];

    expect($result['changed'])->toBeTrue()
        ->and($result['mailed'])->toContain(T::str($dev->getAttribute('email')))
        ->and($row['on'])->toBeTrue()
        ->and($row['reason'])->toBe('deploy of 4 Dec')
        ->and($row['by'])->toBe(T::str($dev->getAttribute('email')))
        ->and($row['at'])->not->toBe('')
        ->and(Modes::active())->toHaveCount(1)
        ->and(DB::table(ActivityLog::TABLE)->where('subject_type', 'modes')->count())->toBe($before + 1);
    Mail::assertSent(ModeNotice::class, fn (ModeNotice $mail): bool => $mail->hasTo(T::str($dev->getAttribute('email'))));

    // again: nothing written, nobody mailed
    $again = Modes::switch(Modes::TESTING, true, 'another reason', $dev);
    expect($again['changed'])->toBeFalse()
        ->and(Modes::state()[Modes::TESTING]['reason'])->toBe('deploy of 4 Dec')
        ->and(DB::table(ActivityLog::TABLE)->where('subject_type', 'modes')->count())->toBe($before + 1);

    expect(Modes::switch(Modes::TESTING, false, null, $dev)['changed'])->toBeTrue()
        ->and(Modes::on(Modes::TESTING))->toBeFalse()
        ->and(Modes::active())->toBe([])
        ->and(DB::table(ActivityLog::TABLE)->where('subject_type', 'modes')->count())->toBe($before + 2);
});

it('switches from the shell: mode:on needs --reason, mode:off always works, mode:status reads the file', function () {
    Staff::developer();

    expect(Artisan::call('mode:on', ['name' => 'lock']))->toBe(2)
        ->and(Modes::on(Modes::LOCK))->toBeFalse()
        ->and(Artisan::call('mode:on', ['name' => 'nonsense', '--reason' => 'x']))->toBe(2)
        ->and(Artisan::call('mode:on', ['name' => 'lock', '--reason' => 'an incident']))->toBe(0)
        ->and(Modes::on(Modes::LOCK))->toBeTrue()
        ->and(Modes::state()[Modes::LOCK]['by'])->toContain('artisan');

    Artisan::call('mode:status');
    expect(Artisan::output())->toContain('lock')->toContain('ON')->toContain('an incident');

    expect(Artisan::call('mode:off', ['name' => 'lock']))->toBe(0)
        ->and(Modes::on(Modes::LOCK))->toBeFalse();
    Mail::assertSent(ModeNotice::class, 2);
});

it('reads a broken state file as NO mode on, and the next switch repairs it', function () {
    file_put_contents(modesFile(), '{ not json');

    expect(Modes::on(Modes::LOCK))->toBeFalse()->and(Modes::active())->toBe([]);

    Modes::switch(Modes::EMERGENCY, true, 'repair');
    expect(Modes::on(Modes::EMERGENCY))->toBeTrue()
        ->and(json_decode((string) file_get_contents(modesFile()), true))->toBeArray();
});

// ── the Modes page ────────────────────────────────────────────────────────────────────────────────────────────────

it('opens the Modes page to the developer only, and an administrator cannot switch anything', function () {
    $admin = Staff::admin();
    actingAs($admin)->get('/manage/modes')->assertForbidden();
    actingAs($admin)->put('/manage/modes/lock', ['on' => true, 'reason' => 'no'])->assertForbidden();
    expect(Modes::on(Modes::LOCK))->toBeFalse()
        ->and(Role::Admin->abilities())->not->toContain(Role::MANAGE_MODES)
        ->and(Role::DEVELOPER_ONLY)->toContain(Role::MANAGE_MODES);

    $dev = Staff::developer();
    $modes = T::arr(Props::of(actingAs($dev)->get('/manage/modes')->assertOk())['modes'] ?? []);
    expect(array_column($modes, 'name'))->toBe(Modes::NAMES);

    // no reason: refused with the field's own message
    actingAs($dev)->from('/manage/modes')->put('/manage/modes/testing', ['on' => true, 'reason' => ''])->assertSessionHasErrors('reason');
    expect(Modes::on(Modes::TESTING))->toBeFalse();

    actingAs($dev)->from('/manage/modes')->put('/manage/modes/testing', ['on' => true, 'reason' => 'a deploy'])->assertRedirect('/manage/modes');
    expect(Modes::on(Modes::TESTING))->toBeTrue();

    // the banner rides on every dashboard page while a mode is on
    $shared = T::arr(Props::of(actingAs($dev)->get('/manage')->assertOk())['modes'] ?? []);
    expect(array_column($shared, 'name'))->toBe([Modes::TESTING])
        ->and(T::arr($shared[0] ?? [])['reason'] ?? null)->toBe('a deploy');

    actingAs($dev)->from('/manage/modes')->put('/manage/modes/testing', ['on' => false])->assertRedirect('/manage/modes');
    expect(Modes::on(Modes::TESTING))->toBeFalse();
    actingAs($dev)->put('/manage/modes/holiday', ['on' => true, 'reason' => 'x'])->assertNotFound();
});

// ── TESTING ───────────────────────────────────────────────────────────────────────────────────────────────────────

it('TESTING: the shops read as always and every write is closed with both languages, uncached, nothing written', function () {
    modesPayments();
    Modes::switch(Modes::TESTING, true, 'a deploy');
    $before = modesWrites();
    $carts = DB::table('carts')->count();

    // reading
    get('/api/v2/watchizer/payment-methods')->assertOk();
    get('/api/v2/watchizer/cache-stamp')->assertOk();

    // writing: the cart, an order, a review, the wheel, sign-in, sign-up, and the one read that starts a sign-in
    $closed = [
        withHeaders(['X-Guest-Token' => (string) Str::uuid()])->postJson('/api/v2/watchizer/cart/items', ['product_id' => modesProduct()['id'], 'bucket' => 'Express', 'quantity' => 1]),
        modesOrder('cash'),
        withHeaders([])->postJson('/api/v2/watchizer/reviews/guest', ['product_id' => 1, 'rating' => 5]),
        withHeaders([])->postJson('/api/v2/watchizer/wheel/spin', []),
        withHeaders(['Api-Code' => MODES_API_KEY])->postJson('/api/login', ['email' => 'a@example.invalid', 'password' => 'x']),
        withHeaders(['Api-Code' => MODES_API_KEY])->postJson('/api/register', ['email' => 'a@example.invalid']),
        withHeaders(['Api-Code' => MODES_API_KEY])->getJson('/api/auth/google/redirect?nonce=x'),
    ];
    foreach ($closed as $response) {
        $response->assertStatus(503)->assertJsonPath('code', Modes::TESTING_CODE);
        expect(T::str($response->json('messages.ar')))->not->toBe('')
            ->and(T::str($response->json('messages.en')))->toContain('updating the shop')
            ->and(T::str($response->headers->get('Cache-Control')))->toContain('no-store');
    }
    expect(modesWrites())->toBe($before)->and(DB::table('carts')->count())->toBe($carts);

    // off: the same cash order is placed
    Modes::switch(Modes::TESTING, false, null);
    modesOrder('cash')->assertOk()->assertJsonPath('success', true);
});

it('TESTING and EMERGENCY: a provider callback is accepted and the order is marked paid', function (string $mode) {
    modesPayments();
    $orderId = PaymentFixture::order(total: 250.0);
    Modes::switch($mode, true, 'callbacks must pass');

    $payload = PaymentFixture::callback(PaymentFixture::orderNumber($orderId), 25000, secret: 'modes-secret', integrationId: '4001');
    get('/api/pay/watchizer/paymob/callback?'.http_build_query($payload))
        ->assertRedirect('https://watchizereg.test/order-confirmation?order='.PaymentFixture::orderNumber($orderId).'&status='.Landing::PAID);

    expect(T::row(DB::table('orders')->where('id', $orderId)->first(['status']))->status)->toBe('processing')
        ->and(DB::table('payment_statuses')->where('order_id', $orderId)->where('success', 'true')->count())->toBe(1);
})->with([Modes::TESTING, Modes::EMERGENCY, Modes::LOCK]);

it('TESTING: the dashboard is read-only for everybody but the developer', function () {
    Modes::switch(Modes::TESTING, true, 'a deploy');
    $staff = Staff::dataEntry();

    actingAs($staff)->get('/manage/profile')->assertOk();
    $name = T::str($staff->getAttribute('first_name'));
    actingAs($staff)->from('/manage/profile')->put('/manage/profile', ['first_name' => 'Changed', 'last_name' => 'Name', 'locale' => 'en'])
        ->assertRedirect('/manage/profile')->assertSessionHas('error');
    expect(T::str(DB::table('users')->where('id', $staff->getAuthIdentifier())->value('first_name')))->toBe($name);

    // the developer is not held back: the page that switches the mode off must work
    $dev = Staff::developer();
    actingAs($dev)->from('/manage/modes')->put('/manage/modes/testing', ['on' => false])->assertRedirect('/manage/modes')->assertSessionMissing('error');
    expect(Modes::on(Modes::TESTING))->toBeFalse();
});

it('pauses exactly the scheduled jobs each mode names, and none with every mode off', function () {
    Artisan::call('schedule:list');                                    // loads routes/console.php
    $events = app(Schedule::class)->events();
    $passes = function (string $needle) use ($events): bool {
        foreach ($events as $event) {
            if (str_contains((string) $event->command, $needle)) {
                return $event->filtersPass(app());
            }
        }
        throw new RuntimeException('no scheduled job named '.$needle);
    };
    $all = ['inventory:reconcile-cancellations', 'orders:expire-unpaid', 'orders:expire-pickups', 'orders:cancel-tests', 'mail:drain', 'bulk-mail:drain',
        'cart-reminders', 'reengagement send', 'meta:drain', 'tiktok:drain', 'reviews:request', 'catalog:warm', 'feeds:meta',
        'feeds:google', 'indexnow:flush', 'core:backup', 'cache:prune-expired'];

    foreach ($all as $job) {
        expect($passes($job))->toBeTrue("with no mode on, {$job} runs");
    }

    Modes::switch(Modes::TESTING, true, 'a deploy');
    foreach (['inventory:reconcile-cancellations', 'orders:expire-unpaid', 'orders:expire-pickups', 'orders:cancel-tests', 'mail:drain', 'bulk-mail:drain',
        'cart-reminders', 'reengagement send', 'meta:drain', 'tiktok:drain', 'reviews:request'] as $job) {
        expect($passes($job))->toBeFalse("Testing Mode pauses {$job}");
    }
    foreach (['catalog:warm', 'feeds:meta', 'feeds:google', 'indexnow:flush', 'core:backup', 'cache:prune-expired'] as $job) {
        expect($passes($job))->toBeTrue("Testing Mode leaves {$job} running");
    }
    Modes::switch(Modes::TESTING, false, null);

    Modes::switch(Modes::EMERGENCY, true, 'an incident');
    foreach (['orders:expire-unpaid', 'bulk-mail:drain', 'cart-reminders', 'reengagement send', 'reviews:request'] as $job) {
        expect($passes($job))->toBeFalse("Emergency Mode pauses {$job}");
    }
    // order mail, stock, the pixels' queues and everything else keep running: cash orders are still being placed
    foreach (['mail:drain', 'inventory:reconcile-cancellations', 'orders:expire-pickups', 'meta:drain', 'catalog:warm'] as $job) {
        expect($passes($job))->toBeTrue("Emergency Mode leaves {$job} running");
    }
    Modes::switch(Modes::EMERGENCY, false, null);

    Modes::switch(Modes::LOCK, true, 'an incident');
    foreach ($all as $job) {
        expect($passes($job))->toBeTrue("Lock Mode pauses no job ({$job})");
    }

    // the artisan line as the scheduler writes it, quoted paths included
    expect(Modes::pausesScheduled('"C:\\php\\php.exe" "artisan" orders:expire-unpaid'))->toBeFalse();
    Modes::switch(Modes::EMERGENCY, true, 'again');
    expect(Modes::pausesScheduled('"C:\\php\\php.exe" "artisan" orders:expire-unpaid'))->toBeTrue()
        ->and(Modes::pausesScheduled("'/usr/bin/php' 'artisan' orders:expire-unpaid > /dev/null"))->toBeTrue()
        ->and(Modes::pausesScheduled("'/usr/bin/php' 'artisan' orders:expire-pickups"))->toBeFalse();
});

// ── EMERGENCY ─────────────────────────────────────────────────────────────────────────────────────────────────────

it('EMERGENCY: no online payment can be started, cash works, and the settings come back exactly', function () {
    $card = modesPayments();
    $methods = app(CheckoutMethods::class);
    $offered = $methods->offered(1);
    $settings = modesPaymentSettings();
    $stamp = app(StorefrontCache::class)->stamp(1);
    expect(array_column($offered, 'method'))->toContain('card')->toContain('cod');

    Modes::switch(Modes::EMERGENCY, true, 'the provider is down');
    $stampOn = app(StorefrontCache::class)->stamp(1);
    Modes::switch(Modes::EMERGENCY, false, null);
    // off again before anything else moved: the stamp is exactly what it was
    expect(app(StorefrontCache::class)->stamp(1))->toBe($stamp)->and($stampOn)->not->toBe($stamp);
    Modes::switch(Modes::EMERGENCY, true, 'the provider is down');

    $during = app(CheckoutMethods::class);
    expect(array_column($during->offered(1), 'method'))->toBe(['cod'])
        ->and($during->onlineLive(1))->toBeFalse()
        ->and(app(StorefrontCache::class)->stamp(1))->not->toBe($stamp, 'the shops drop the pages that name the methods');

    // a card order, by its row and the legacy way: refused before anything is written, nothing sent to a provider
    $before = modesWrites();
    modesOrder('card', ['payment_method_id' => (string) $card])->assertStatus(422)->assertJsonPath('code', CheckoutMethods::UNAVAILABLE);
    modesOrder('card')->assertStatus(422)->assertJsonPath('code', CheckoutMethods::UNAVAILABLE);
    expect(modesWrites())->toBe($before);
    Http::assertNothingSent();

    // cash on delivery is placed
    modesOrder('cash')->assertOk()->assertJsonPath('success', true);

    // not one payment setting was touched, and off is the list as it was
    expect(modesPaymentSettings())->toBe($settings);
    Modes::switch(Modes::EMERGENCY, false, null);
    expect(app(CheckoutMethods::class)->offered(1))->toBe($offered)
        ->and(modesPaymentSettings())->toBe($settings);
});

it('EMERGENCY: every dashboard session but the developer\'s is signed out once; signing in again works', function () {
    $staff = Staff::dataEntry();
    actingAs($staff)->get('/manage/profile')->assertOk();

    Modes::switch(Modes::EMERGENCY, true, 'an incident');

    // a session from before the switch (it carries no sign-in time, or an older one)
    actingAs($staff)->get('/manage/profile')->assertRedirect(route('manage.login'))->assertSessionHas('status');
    actingAs($staff)->withSession([Modes::SESSION_LOGIN_AT => time() - 3600])->get('/manage/profile')->assertRedirect(route('manage.login'));
    // a session that signed in after it
    actingAs($staff)->withSession([Modes::SESSION_LOGIN_AT => time() + 1])->get('/manage/profile')->assertOk();
    // the developer's old session is untouched
    actingAs(Staff::developer())->get('/manage/modes')->assertOk();
});

// ── LOCK ──────────────────────────────────────────────────────────────────────────────────────────────────────────

it('LOCK: the dashboard is closed to everybody but the developer, sign-in included; the shops are not affected', function () {
    modesPayments();
    $staff = Staff::dataEntry();
    UserWriteGuard::fixture(fn () => DB::table('users')->where('id', $staff->getAuthIdentifier())->update(['password' => Hash::make('lock-test-password')]));
    $email = T::str($staff->getAttribute('email'));

    Modes::switch(Modes::LOCK, true, 'an incident');

    // a session that signed in a second ago is still closed
    actingAs($staff)->withSession([Modes::SESSION_LOGIN_AT => time() + 1])->get('/manage/profile')->assertRedirect(route('manage.login'));
    // right credentials: refused, with the reason
    auth()->logout();
    post('/manage/login', ['email' => $email, 'password' => 'lock-test-password'])->assertSessionHasErrors('email');
    expect(auth()->check())->toBeFalse();

    // the shops: reading and a cash order
    get('/api/v2/watchizer/payment-methods')->assertOk();
    modesOrder('cash')->assertOk()->assertJsonPath('success', true);

    // the developer works, and the shell always reopens
    actingAs(Staff::developer())->get('/manage/modes')->assertOk();
    auth()->logout();
    expect(Artisan::call('mode:off', ['name' => 'lock']))->toBe(0);
    post('/manage/login', ['email' => $email, 'password' => 'lock-test-password'])->assertRedirect();
    expect(auth()->check())->toBeTrue()
        ->and(auth()->user())->toBeInstanceOf(User::class);
});
