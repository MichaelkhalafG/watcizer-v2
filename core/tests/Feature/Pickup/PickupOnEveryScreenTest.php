<?php

declare(strict_types=1);

use App\Domain\Pickup\Pickup;
use App\Domain\Pickup\PickupChecks;
use App\Domain\Pickup\PickupFormStamp;
use App\Domain\Pickup\PickupLifecycle;
use App\Domain\Pickup\PickupStores;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;

/*
 * HOTFIX 20261230-h1. The orders list answered 500 on every page that held a pickup still RESERVED on an order in
 * PROCESSING ("Row has no column [order_id]"): the list hands PickupLifecycle::options() a row it builds itself, and the
 * 29 Dec release made options() read one more column of it. Every screen that shows a pickup is opened here with a real
 * pay-at-store pickup in the data, in every state it can be in.
 */

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2026-12-29 14:00', 'Africa/Cairo')->utc());
    DB::table('storefront_gift_offers')->delete();
    Pickup::setEnabled(2, true, 'Brand Fashion');
    DB::table('storefront_payment_methods')->where('id', peMethod())->update(['is_enabled' => true, 'settings' => null]);
    actingAs(Staff::developer());
});

afterEach(fn () => Carbon::setTestNow());

function peMethod(): int
{
    return T::int(DB::table('storefront_payment_methods as m')->join('storefront_payment_providers as p', 'p.id', '=', 'm.storefront_payment_provider_id')
        ->where('p.storefront_id', 2)->where('p.provider', 'store')->where('m.method', 'store')->value('m.id'));
}

/** A pay-at-store pickup placed through Brand Fashion's own checkout: its order is in processing, the pickup reserved. */
function peOrder(): int
{
    $product = T::int(DB::table('catalog_products as p')->join('storefront_product as sp', 'sp.product_id', '=', 'p.id')
        ->where('sp.storefront_id', 2)->where('sp.is_visible', 1)->where('p.is_active', 1)->whereNull('p.deleted_at')->where('p.stock_express', '>=', 3)
        ->whereNotIn('p.id', DB::table('catalog_product_variants')->select('product_id'))->orderBy('p.id')->value('p.id'));
    $cart = postJson('/api/v2/brandfashion/cart/items', ['product_id' => $product, 'bucket' => 'Express', 'quantity' => 1])->assertOk();
    $order = postJson('/api/v2/brandfashion/orders', [
        'total' => round(T::float($cart->json('data.totals.subtotal')), 2), 'payment_method' => 'cash', 'payment_method_id' => peMethod(), 'fulfilment' => 'pickup',
        'pickup_store_id' => PickupStores::forStorefront(2, activeOnly: true)[0]['id'], 'phone' => '01027394058', 'guest_name' => 'Example Buyer',
        'guest_email' => 'pickup.check@example.invalid', 'device' => 'device-one-0001', 'pickup_stamp' => PickupFormStamp::issue(2, now()->getTimestamp() - 60),
    ], ['X-Guest-Token' => T::str($cart->headers->get('X-Guest-Token'))])->assertCreated();

    return T::int(DB::table('orders')->where('order_number', T::str($order->json('data.order_number')))->value('id'));
}

/** Put the order at this place of the newest-first list (1 = first), by its date alone. */
function pePlace(int $order, int $place): void
{
    $others = DB::table('orders')->where('id', '!=', $order);
    $newest = Carbon::parse(T::str((clone $others)->max('created_at')));
    $above = (clone $others)->orderByDesc('created_at')->orderByDesc('id')->limit($place - 1)->pluck('id')->all();
    DB::table('orders')->whereIn('id', $above)->update(['created_at' => $newest->copy()->addHours(2)]);
    DB::table('orders')->where('id', $order)->update(['created_at' => $newest->copy()->addHour()]);
}

/**
 * The orders list at this address, and the row of `$order` on it (null when it is on another page).
 *
 * @return array<string, mixed>|null
 */
function peRow(string $query, int $order): ?array
{
    $response = get('/manage/orders?'.$query);
    if ($response->exception !== null) {
        throw $response->exception;     // the reason itself, not "expected 200 but received 500"
    }
    foreach (T::arr(T::arr(Props::of($response->assertOk())['table'])['data']) as $row) {
        if (T::arr($row)['id'] === $order) {
            $out = [];
            foreach (T::arr($row) as $key => $value) {
                $out[(string) $key] = $value;
            }

            return $out;
        }
    }

    return null;
}

it('opens the orders list with a pickup on page 1, on page 2 and at every page size', function (int $size) {
    $order = peOrder();
    expect(T::str(DB::table('orders')->where('id', $order)->value('status')))->toBe('processing')
        ->and(PickupChecks::awaiting($order))->toBeTrue();

    pePlace($order, 1);     // the clock is frozen, so the data may hold later orders
    $badge = T::arr(T::arr(peRow("per_page={$size}", $order) ?? [])['pickup'] ?? null);
    expect($badge['status'])->toBe(PickupLifecycle::RESERVED)->and($badge['overdue'])->toBeFalse()->and($badge['late'])->toBeFalse();

    pePlace($order, $size + 1);
    expect(peRow("per_page={$size}&page=1", $order))->toBeNull('it moved to page 2')
        ->and(T::arr(peRow("per_page={$size}&page=2", $order) ?? [])['pickup'] ?? null)->toBe($badge);
})->with([1, 25, 50, 100]);

it('opens it with every filter, a search and every sort, and exports it', function () {
    $order = peOrder();
    $row = T::arr(DB::table('orders')->where('id', $order)->get(['order_number', 'storefront_id'])->map(fn (object $r): array => (array) $r)->first());
    $number = T::str($row['order_number']);
    $store = T::int(DB::table('order_pickups')->where('order_id', $order)->value('store_id'));
    $found = ['filters[storefront_id]=2', 'filters[status]=processing', 'filters[fulfilment]=pickup', "filters[pickup_store]={$store}",
        'filters[pickup_state]=reserved', 'filters[method]=cash', 'filters[from]=2026-12-01&filters[to]=2026-12-31', "q={$number}", 'q=01027394058', 'q=Example+Buyer',
        'filters[storefront_id]=2&filters[status]=processing&filters[fulfilment]=pickup&q=pickup.check'];
    foreach ($found as $query) {
        expect(peRow("per_page=100&{$query}", $order))->not->toBeNull($query);
    }
    foreach (['late', 'ready', 'expiring_today', 'overdue', 'collected', 'expired'] as $state) {
        expect(peRow("per_page=100&filters[pickup_state]={$state}", $order))->toBeNull($state);
    }
    foreach (['o.created_at', 'o.total_price_for_order', 'o.status', 'o.order_number'] as $sort) {
        foreach (['asc', 'desc'] as $direction) {
            expect(peRow("per_page=100&filters[fulfilment]=pickup&sort={$sort}&direction={$direction}", $order))->not->toBeNull("{$sort} {$direction}");
        }
    }
    $csv = get('/manage/orders?export=csv&filters[fulfilment]=pickup')->assertOk()->streamedContent();
    expect(str_contains($csv, $number))->toBeTrue('the order is in the export');
});

it('shows a pickup in every state it can be in, on the list and on its own page', function (string $pickup, string $order, bool $late, bool $overdue) {
    $id = peOrder();
    DB::table('orders')->where('id', $id)->update(['status' => $order]);
    DB::table('order_pickups')->where('order_id', $id)->update(['status' => $pickup, 'expires_at' => $overdue ? now()->subHour() : null]
        + ($late ? ['reserved_at' => now()->subDays(60)] : []));
    foreach ([PickupChecks::AWAITING, 'confirmed', null] as $check) {
        $check === null ? DB::table(PickupChecks::TABLE)->where('order_id', $id)->delete()
            : DB::table(PickupChecks::TABLE)->where('order_id', $id)->update(['state' => $check]);
        $badge = T::arr(T::arr(peRow('per_page=25', $id) ?? [])['pickup'] ?? null);
        expect([$badge['status'], $badge['late'], $badge['overdue']])->toBe([$pickup, $late, $overdue]);
        get('/manage/orders/'.$id)->assertOk();
    }
})->with([
    'reserved' => ['reserved', 'processing', false, false],
    'reserved and late' => ['reserved', 'processing', true, false],
    'reserved, the order not paid yet' => ['reserved', 'pending', false, false],
    'ready' => ['ready', 'processing', false, false],
    'ready and overdue' => ['ready', 'processing', false, true],
    'collected' => ['collected', 'delivered', false, false],
    'expired' => ['expired', 'cancelled', false, false],
    'cancelled' => ['cancelled', 'cancelled', false, false],
]);

it('opens every other screen that can hold a pickup order', function () {
    $id = peOrder();
    // the customers screen reads on a second connection, which would not see an order this test has not committed
    DB::connection('legacy')->setPdo(DB::connection()->getPdo())->setReadPdo(DB::connection()->getPdo());
    // the guest who placed it, found on the customers list; then the same order on a registered customer's page
    $number = T::str(DB::table('orders')->where('id', $id)->value('order_number'));
    $rows = T::arr(T::arr(Props::of(get('/manage/customers?q=01027394058')->assertOk())['table'])['data']);
    expect(get((string) parse_url(T::str(T::arr($rows[0])['url']), PHP_URL_PATH))->assertOk()->getContent())->toContain($number);
    $user = T::int(DB::table('orders as o')->join('users as u', 'u.id', '=', 'o.user_id')->orderByDesc('o.id')->value('u.id'));
    DB::table('orders')->where('id', $id)->update(['user_id' => $user]);
    $registered = "/manage/customers/u:{$user}";
    expect(get($registered)->assertOk()->getContent())->toContain($number);
    $product = T::int(DB::table('order_items')->where('order_id', $id)->value('product_id'));
    foreach (['/manage', '/manage?days=7', "/manage/orders/{$id}", "/manage/orders/{$id}/pickup/slip", '/manage/orders/export/settlement', '/manage/customers', $registered,
        '/manage/storefronts/1/pickup-checks', '/manage/storefronts/2/pickup-checks', '/manage/storefronts/2/pickup', '/manage/activity?per_page=100', '/manage/inventory?per_page=100',
        "/manage/storefronts/2/products/{$product}/edit"] as $page) {
        $response = get($page);
        expect($response->getStatusCode())->toBe(200, $page.' '.(($response->exception ?? null)?->getMessage() ?? ''));
    }
});

/*
 * The same fault, looked for everywhere: a list whose row closure reads a column its select list does not give. Reading the
 * code cannot prove it (a column may come from a join or a raw expression), so every list of the dashboard is opened with the
 * data of the test copy, page after page, and with a pickup order in it.
 */
it('opens every list of the dashboard, page after page, with a pickup order in the data', function (string $list) {
    peOrder();
    $rows = 0;
    for ($page = 1, $last = 1; $page <= min($last, 6); $page++) {
        $response = get($list.(str_contains($list, '?') ? '&' : '?')."per_page=100&page={$page}");
        expect($response->getStatusCode())->toBe(200, "{$list} page {$page} ".(($response->exception ?? null)?->getMessage() ?? ''));
        foreach (Props::of($response) as $prop) {
            if (is_array($prop) && is_array($prop['data'] ?? null) && is_array($prop['meta'] ?? null)) {
                $rows += count($prop['data']);
                $last = max($last, T::int($prop['meta']['last_page'] ?? 1));
            }
        }
    }
    fwrite(STDERR, "\n   {$list}: {$rows} rows on ".($page - 1).' page(s)');
})->with(['/manage/orders', '/manage/activity', '/manage/customers', '/manage/inventory', '/manage/inventory/ledger', '/manage/inventory/reconciliation', '/manage/promotions', '/manage/shipping',
    '/manage/storefronts', '/manage/storefronts/1/banners', '/manage/storefronts/2/banners', '/manage/storefronts/1/not-found', '/manage/storefronts/2/not-found', '/manage/storefronts/1/placement',
    '/manage/storefronts/2/placement', '/manage/storefronts/1/products', '/manage/storefronts/2/products', '/manage/reviews',
    '/manage/storefronts/1/pickup-checks', '/manage/storefronts/2/pickup-checks']);
