<?php

declare(strict_types=1);

use App\Domain\Activity\ActivityLog;
use App\Domain\Inventory\Actor;
use App\Domain\Inventory\StockWriteGuard;
use App\Domain\Pickup\Pickup;
use App\Domain\Pickup\PickupCheckout;
use App\Domain\Pickup\PickupChecks;
use App\Domain\Pickup\PickupFormStamp;
use App\Domain\Pickup\PickupLimits;
use App\Domain\Pickup\PickupStores;
use App\Domain\Pickup\PickupSuspicion;
use App\Transform\Row;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;
use function Pest\Laravel\withServerVariables;

/*
 * FAKE PICKUPS (release 29 Dec 2026, part D; App\Domain\Pickup\Pickup{Checks,Limits,Suspicion,FormStamp}), through v2's
 * checkout and the dashboard end to end: a new pay-at-store pickup waits for the team's call, is cancelled once when
 * nobody confirms it, is limited per phone, product and device, and says why it looks suspicious. A pickup paid online,
 * one made before the release, and every delivery are left exactly as they were.
 */

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2026-12-29 14:00', 'Africa/Cairo')->utc());
    DB::table('storefront_gift_offers')->delete();
    DB::table(PickupStores::TABLE)->where('storefront_id', 2)->update(['hours_en' => 'Daily 11:00–23:00', 'hours_ar' => 'يوميًا', 'phone' => '0212345678']);
    Pickup::setEnabled(2, true, 'Brand Fashion');
    DB::table('storefront_payment_methods')->where('id', pcMethod())->update(['is_enabled' => true, 'settings' => null]);
});

afterEach(fn () => Carbon::setTestNow());

function pcMethod(): int
{
    return T::int(DB::table('storefront_payment_methods as m')->join('storefront_payment_providers as p', 'p.id', '=', 'm.storefront_payment_provider_id')
        ->where('p.storefront_id', 2)->where('p.provider', 'store')->where('m.method', 'store')->value('m.id'));
}

/** The $nth plain product of Brand Fashion, with five units. */
function pcProduct(int $nth = 0): int
{
    $id = T::int(DB::table('catalog_products as p')->join('storefront_product as sp', 'sp.product_id', '=', 'p.id')
        ->where('sp.storefront_id', 2)->where('sp.is_visible', 1)->where('p.is_active', 1)->whereNull('p.deleted_at')->where('p.stock_express', '>=', 3)
        ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id'))
        ->orderBy('p.id')->skip($nth)->value('p.id'));
    StockWriteGuard::allow(fn () => DB::table('catalog_products')->where('id', $id)->update(['stock_express' => 5]));

    return $id;
}

function pcStock(int $product): int
{
    return T::int(DB::table('catalog_products')->where('id', $product)->value('stock_express'));
}

/**
 * One pay-at-store pickup of a product, filled in a minute by somebody ordinary, unless `$extra` says otherwise.
 *
 * @param  array<string, mixed>  $extra
 * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
 */
function pcPlace(int $product, array $extra = [], string $ip = '41.32.10.1'): TestResponse
{
    $cart = postJson('/api/v2/brandfashion/cart/items', ['product_id' => $product, 'bucket' => 'Express', 'quantity' => 1])->assertOk();
    $body = $extra + [
        'total' => round(T::float($cart->json('data.totals.subtotal')), 2), 'payment_method' => 'cash', 'payment_method_id' => pcMethod(), 'fulfilment' => 'pickup',
        'pickup_store_id' => PickupStores::forStorefront(2, activeOnly: true)[0]['id'], 'phone' => '01027394058', 'guest_name' => 'Example Buyer',
        'guest_email' => 'pickup.check@example.invalid', 'device' => 'device-one-0001', 'pickup_stamp' => PickupFormStamp::issue(2, now()->getTimestamp() - 60),
    ];

    return withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/v2/brandfashion/orders', $body, ['X-Guest-Token' => T::str($cart->headers->get('X-Guest-Token'))]);
}

/**
 * @param  array<string, mixed>  $extra
 */
function pcOrder(int $product, array $extra = [], string $ip = '41.32.10.1'): int
{
    return T::int(DB::table('orders')->where('order_number', T::str(pcPlace($product, $extra, $ip)->assertCreated()->json('data.order_number')))->value('id'));
}

function pcState(int $order): string
{
    return T::str(DB::table(PickupChecks::TABLE)->where('order_id', $order)->value('state'));
}

/** @return list<string> */
function pcReasons(int $order): array
{
    return array_values(array_map(T::str(...), T::arr(json_decode(T::str(DB::table(PickupChecks::TABLE)->where('order_id', $order)->value('reasons')), true))));
}

function pcReleases(int $order): int
{
    return DB::table('inventory_movements')->where('reference_type', 'orders')->where('reference_id', $order)->where('reason', 'order_cancel')->count();
}

it('waits for the team: ready is refused until it is confirmed, the customer and the team are told', function () {
    $id = pcOrder(pcProduct());
    expect(pcState($id))->toBe('awaiting')->and(pcReasons($id))->toBe([])
        ->and(T::str(DB::table(PickupChecks::TABLE)->where('order_id', $id)->value('confirm_by')))->toBe(now()->addHours(24)->toDateTimeString());
    $facts = PickupCheckout::facts($id);
    expect($facts['confirm']['en'] ?? '')->toContain('within 24 hours');
    actingAs(Staff::dataEntry());
    post("/manage/orders/{$id}/pickup/ready")->assertSessionHasErrors('pickup');
    post("/manage/storefronts/2/pickup-checks/{$id}/confirm")->assertSessionHasNoErrors();
    expect(pcState($id))->toBe('confirmed')->and(PickupCheckout::facts($id)['confirm'] ?? null)->toBeNull()
        ->and(DB::table(ActivityLog::TABLE)->where('subject_type', 'orders')->where('subject_id', $id)->where('changes', 'like', '%pickup_confirmation%')->count())->toBe(1);
    post("/manage/storefronts/2/pickup-checks/{$id}/confirm")->assertSessionHasErrors('pickup');
    post("/manage/orders/{$id}/pickup/ready")->assertSessionHasNoErrors();
});

it('cancels one nobody confirmed after 24 hours and gives its stock back exactly once; a confirmed one stays', function () {
    [$a, $b] = [pcProduct(), pcProduct(1)];
    $late = pcOrder($a);
    $kept = pcOrder($b, ['phone' => '01127394059', 'device' => 'device-two-0002'], '41.32.10.2');
    app(PickupChecks::class)->confirm($kept, Actor::system());
    expect(pcStock($a))->toBe(4);
    Carbon::setTestNow(now()->addHours(24)->subMinute());
    Artisan::call('orders:expire-pickups');
    expect(pcState($late))->toBe('awaiting');
    Carbon::setTestNow(now()->addMinutes(2));
    Artisan::call('orders:expire-pickups', ['--dry-run' => true]);
    expect(pcState($late))->toBe('awaiting');
    Artisan::call('orders:expire-pickups');
    Artisan::call('orders:expire-pickups');
    expect(pcState($late))->toBe('expired')->and(pcStock($a))->toBe(5)->and(pcReleases($late))->toBe(1)
        ->and(T::str(DB::table('orders')->where('id', $late)->value('status')))->toBe('cancelled')
        ->and(T::str(DB::table('order_pickups')->where('order_id', $late)->value('status')))->toBe('cancelled')
        ->and(DB::table(ActivityLog::TABLE)->where('subject_type', 'orders')->where('subject_id', $late)->where('changes', 'like', '%pickup_confirmation%')->count())->toBe(1)
        ->and(DB::table('integration_outbox')->where('channel', 'mail')->where('aggregate_id', $late)->where('payload', 'like', '%cancelled%')->count())->toBe(1);
    expect(pcState($kept))->toBe('confirmed')->and(T::str(DB::table('orders')->where('id', $kept)->value('status')))->toBe('processing')->and(pcStock($b))->toBe(4);
});

it('never touches a reservation made before the release, and lists it behind its filter', function () {
    $id = pcOrder(pcProduct());
    DB::table(PickupChecks::TABLE)->where('order_id', $id)->delete();       // as every reservation of before the release
    Carbon::setTestNow(now()->addDays(9));
    Artisan::call('orders:expire-pickups');
    expect(T::str(DB::table('orders')->where('id', $id)->value('status')))->toBe('processing');
    actingAs(Staff::dataEntry());
    $ids = fn (string $q): array => array_column(T::arr(Props::of(get('/manage/storefronts/2/pickup-checks'.$q)->assertOk())['rows'] ?? null), 'id');
    expect($ids(''))->not->toContain($id)->and($ids('?view=old'))->toContain($id);
    post("/manage/storefronts/2/pickup-checks/{$id}/cancel")->assertNotFound();
    post("/manage/orders/{$id}/pickup/ready")->assertSessionHasNoErrors();
});

it('lets the entry team cancel only a pickup still awaiting, once, with its stock back', function () {
    $product = pcProduct();
    $id = pcOrder($product);
    actingAs(Staff::dataEntry());
    post("/manage/storefronts/1/pickup-checks/{$id}/cancel")->assertNotFound();      // another shop's address
    post("/manage/orders/{$id}/cancel")->assertForbidden();
    post("/manage/storefronts/2/pickup-checks/{$id}/cancel")->assertSessionHasNoErrors();
    post("/manage/storefronts/2/pickup-checks/{$id}/cancel")->assertSessionHasErrors('pickup');
    expect(pcState($id))->toBe('cancelled')->and(pcStock($product))->toBe(5)->and(pcReleases($id))->toBe(1);
    $other = pcOrder($product);
    post("/manage/storefronts/2/pickup-checks/{$other}/confirm")->assertSessionHasNoErrors();
    post("/manage/storefronts/2/pickup-checks/{$other}/cancel")->assertSessionHasErrors('pickup');
    expect(T::str(DB::table('orders')->where('id', $other)->value('status')))->toBe('processing');
    actingAs(Staff::customer());
    get('/manage/storefronts/2/pickup-checks')->assertForbidden();
});

it('has one winner when Confirm is pressed while the job runs', function () {
    $id = pcOrder(pcProduct());
    Carbon::setTestNow(now()->addHours(25));
    // the job has read its list; the team confirms before the job reaches this row
    $pressed = false;
    DB::listen(function (QueryExecuted $query) use (&$pressed, $id): void {
        if (! $pressed && str_contains($query->sql, 'pickup_checks` as `c`') && str_starts_with($query->sql, 'select')) {
            $pressed = true;
            app(PickupChecks::class)->confirm($id, Actor::system());
        }
    });
    Artisan::call('orders:expire-pickups');
    expect($pressed)->toBeTrue()->and(pcState($id))->toBe('confirmed')->and(pcReleases($id))->toBe(0)
        ->and(T::str(DB::table('orders')->where('id', $id)->value('status')))->toBe('processing');
    // and the other way round: the job was first, so Confirm says so
    $second = pcOrder(pcProduct(1), ['phone' => '01127394059', 'device' => 'device-two-0002'], '41.32.10.2');
    Carbon::setTestNow(now()->addHours(25));
    Artisan::call('orders:expire-pickups');
    expect(fn () => app(PickupChecks::class)->confirm($second, Actor::system()))->toThrow(RuntimeException::class);
    expect(pcReleases($second))->toBe(1);
});

it('refuses a second active pickup of one phone however it is typed, says why in both languages, and writes nothing', function () {
    pcOrder(pcProduct());
    $before = DB::table('orders')->count();
    foreach (['01027394058', '+20 102 739 4058', '٠١٠٢٧٣٩٤٠٥٨'] as $phone) {
        $res = pcPlace(pcProduct(1), ['phone' => $phone, 'device' => 'device-two-0002'], '41.32.10.2')->assertStatus(422);
        expect($res->json('error'))->toBe(PickupCheckout::LIMIT)->and(T::str($res->json('messages.en')))->toContain('choose delivery')->toContain('0212345678')
            ->and(T::str($res->json('messages.ar')))->toContain('اختر التوصيل');
    }
    expect(DB::table('orders')->count())->toBe($before);
});

it('refuses a phone\'s second pickup of the same product with its own sentence, even where two pickups are allowed', function () {
    pcTerms(['phone_active' => 5]);
    pcOrder(pcProduct());
    expect(T::str(pcPlace(pcProduct(), ['device' => 'device-two-0002'])->assertStatus(422)->json('messages.en')))->toContain('the same product');
    pcPlace(pcProduct(1), ['device' => 'device-two-0002'])->assertCreated();
});

it('refuses a device\'s third pickup in 24 hours and allows it again after them', function () {
    pcOrder(pcProduct(), ['phone' => '01027394058'], '41.32.10.1');
    pcOrder(pcProduct(1), ['phone' => '01127394059'], '41.32.10.2');
    $third = ['phone' => '01227394051'];
    expect(T::str(pcPlace(pcProduct(2), $third, '41.32.10.3')->assertStatus(422)->json('messages.en')))->toContain("today's limit");
    Carbon::setTestNow(now()->addHours(24)->addMinute());
    pcPlace(pcProduct(2), $third, '41.32.10.3')->assertCreated();
});

it('marks the third pickup from one address, and never refuses it', function () {
    foreach ([['01027394058', 'device-one-0001'], ['01127394059', 'device-two-0002'], ['01227394051', 'device-three-03']] as $i => [$phone, $device]) {
        $id = pcOrder(pcProduct($i), ['phone' => $phone, 'device' => $device]);
        expect(in_array(PickupSuspicion::MANY_FROM_IP, pcReasons($id), true))->toBe($i === 2);
    }
});

it('refuses quietly when the hidden field is filled, and does not look at it on a delivery', function () {
    $before = DB::table('orders')->count();
    $res = pcPlace(pcProduct(), ['website' => 'https://spam.example'])->assertStatus(422);
    expect($res->json())->toBe(['error' => 'order_failed'])->and(DB::table('orders')->count())->toBe($before)
        ->and(DB::table(PickupChecks::TABLE)->count())->toBe(0);
});

it('marks a form filled too fast, and a missing or forged opening time, and saves the order', function () {
    expect(pcReasons(pcOrder(pcProduct(), ['pickup_stamp' => PickupFormStamp::issue(2, now()->getTimestamp() - 3)])))->toBe([PickupSuspicion::FAST]);
    $forged = (now()->getTimestamp() - 60).'.'.str_repeat('a', 32);
    expect(pcReasons(pcOrder(pcProduct(1), ['phone' => '01127394059', 'device' => 'device-two-0002', 'pickup_stamp' => $forged], '41.32.10.2')))->toBe([PickupSuspicion::NO_STAMP]);
    // another shop's stamp is no stamp, and the shop's own answer carries a good one
    expect(PickupFormStamp::age(2, PickupFormStamp::issue(1)))->toBeNull()
        ->and(PickupFormStamp::age(2, T::str(getJson('/api/v2/brandfashion/pickup')->assertOk()->json('data.stamp'))))->toBe(0);
});

it('marks each suspicious sign', function () {
    $none = PickupSuspicion::of('Example Buyer', '01027394058', 60);
    expect($none)->toBe([])
        ->and(PickupSuspicion::weakName('Example'))->toBeTrue()->and(PickupSuspicion::weakName('Al B'))->toBeTrue()->and(PickupSuspicion::weakName('مثال عميل'))->toBeFalse()
        ->and(PickupSuspicion::patternPhone('01000003958'))->toBeTrue()->and(PickupSuspicion::patternPhone('01051234905'))->toBeTrue()
        ->and(PickupSuspicion::patternPhone('01059876205'))->toBeTrue()->and(PickupSuspicion::patternPhone('01027394058'))->toBeFalse();
    foreach (['00:59' => false, '01:00' => true, '05:59' => true, '06:00' => false] as $time => $night) {
        expect(in_array(PickupSuspicion::NIGHT, PickupSuspicion::of('Example Buyer', '01027394058', 60, Carbon::parse("2026-12-29 {$time}", 'Africa/Cairo')->utc()), true))->toBe($night);
    }
    pcOrder(pcProduct());
    $second = pcOrder(pcProduct(1), ['phone' => '01127394059', 'guest_name' => 'Example']);
    expect(pcReasons($second))->toBe([PickupSuspicion::NAME, PickupSuspicion::SAME_IP, PickupSuspicion::SAME_DEVICE]);
    actingAs(Staff::dataEntry());
    $rows = T::arr(Props::of(get('/manage/storefronts/2/pickup-checks')->assertOk())['rows'] ?? null);
    $row = T::arr(collect($rows)->firstWhere('id', $second));
    expect(count(T::arr($row['reasons'] ?? null)))->toBe(3)->and($row['minutes_left'])->toBe(1440)->and($row['phone'])->toBe('01127394059');
});

it('counts two pickups sent at the same moment one after the other', function () {
    // the lock of the phone is held by another connection, as by a checkout still running
    config(['database.connections.second' => config('database.connections.'.config()->string('database.default'))]);
    $name = 'pickup:p:2:1027394058';
    DB::connection('second')->selectOne('SELECT GET_LOCK(?, 0) AS got', [$name]);
    $free = fn (): int => T::int(T::row(DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$name]))->free);
    expect($free())->toBe(0);
    DB::connection('second')->select('SELECT RELEASE_LOCK(?)', [$name]);
    // while one places its order the phone's lock is taken, and it is given back afterwards - also after a failure
    PickupLimits::alone(2, '01027394058', null, function () use ($name): void {
        expect(T::row(DB::connection('second')->selectOne('SELECT GET_LOCK(?, 0) AS got', [$name]))->got)->toBe(0);
    });
    expect($free())->toBe(1);
    expect(fn () => PickupLimits::alone(2, '01027394058', null, fn () => throw new RuntimeException('x')))->toThrow(RuntimeException::class);
    expect($free())->toBe(1);
    DB::connection('second')->disconnect();
});

it('leaves a pickup paid online and a delivery alone: no check, no limit, no hidden-field refusal', function () {
    pcOrder(pcProduct());
    $plan = app(PickupCheckout::class)->prepare(2, ['pickup_store_id' => PickupStores::forStorefront(2, activeOnly: true)[0]['id'], 'phone' => '01027394058'], 'card', null, [pcProduct()], 'x');
    expect(isset($plan['refusal']))->toBeFalse()->and($plan['pay_at_store'] ?? null)->toBeFalse();
    $city = T::int(DB::table('shipping_cities')->orderBy('id')->value('id'));
    DB::table('shipping_cities')->where('id', $city)->update(['shipping_cost' => '85.00']);
    $settings = T::arr(json_decode(T::str(DB::table('storefronts')->where('id', 2)->value('settings')), true));
    DB::table('storefronts')->where('id', 2)->update(['settings' => json_encode(['shipping' => ['free_over' => 0]] + $settings)]);
    $cod = T::int(DB::table('storefront_payment_methods as m')->join('storefront_payment_providers as p', 'p.id', '=', 'm.storefront_payment_provider_id')
        ->where('p.storefront_id', 2)->where('m.method', 'cod')->value('m.id'));
    $product = pcProduct(1);
    $price = T::float(postJson('/api/v2/brandfashion/cart/items', ['product_id' => $product, 'bucket' => 'Express', 'quantity' => 1])->json('data.totals.subtotal'));
    $id = pcOrder($product, ['fulfilment' => 'delivery', 'pickup_store_id' => null, 'payment_method_id' => $cod === 0 ? null : $cod, 'address_line' => '1 Example Street', 'shipping_city_id' => $city,
        'total' => round($price + 85, 2), 'website' => 'filled by a browser']);
    expect(DB::table(PickupChecks::TABLE)->where('order_id', $id)->exists())->toBeFalse()
        ->and(round(T::float(DB::table('orders')->where('id', $id)->value('total_price_for_order')), 2))->toBe(round($price + 85, 2));
});

it('keeps Meta\'s two browser ids with the order, a long click id included, and nothing that is not one', function () {
    $fbp = 'fb.1.1766923200000.1098115397';
    $fbc = 'fb.1.1766923200000.'.str_repeat('Ab3_-', 46);
    $ids = fn (int $order): array => (array) DB::table('core_order_signals')->where('order_id', $order)->first(['fbp', 'fbc']);
    expect($ids(pcOrder(pcProduct(), ['fbp' => $fbp, 'fbc' => $fbc])))->toBe(['fbp' => $fbp, 'fbc' => $fbc]);
    expect($ids(pcOrder(pcProduct(1), ['phone' => '01127394059', 'device' => 'device-two-0002', 'fbp' => '<script>', 'fbc' => null], '41.32.10.2')))->toBe(['fbp' => null, 'fbc' => null]);
});

it('forgets the address and the device after thirty days', function () {
    $id = pcOrder(pcProduct());
    Carbon::setTestNow(now()->addDays(31));
    Artisan::call('orders:expire-pickups');
    $row = Row::cast(DB::table(PickupChecks::TABLE)->where('order_id', $id)->first() ?? (object) []);
    expect($row->ip_hash)->toBeNull()->and($row->device_hash)->toBeNull();
});

/** @param  array<string, int>  $patch */
function pcTerms(array $patch): void
{
    Pickup::setTerms(2, $patch + ['hold_hours' => 48, 'extend_hours' => 24, 'express_min' => 1, 'express_max' => 2, 'market_min' => 4, 'market_max' => 7,
        'phone_active' => 1, 'device_day' => 2, 'phone_item' => 1, 'ip_day' => 2, 'confirm_hours' => 24]);
}
