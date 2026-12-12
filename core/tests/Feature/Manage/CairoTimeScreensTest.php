<?php

use App\Domain\Analytics\DashboardMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\PaymentFixture;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;

/*
 * CAIRO TIME IN THE DASHBOARD (2026-12-06, B4, Michael's decision): stored UTC, read and filtered in Africa/Cairo.
 * The app clock is pinned to UTC here, as production has it (this machine's .env says Cairo, which would make every
 * conversion a no-op and every test below pass for the wrong reason).
 */

beforeEach(function () {
    $GLOBALS['b4_zone_before'] = config()->string('app.timezone');
    config(['app.timezone' => 'UTC']);
    date_default_timezone_set('UTC');
});
afterEach(function () {
    Carbon::setTestNow();
    $zone = $GLOBALS['b4_zone_before'] ?? 'UTC';
    config(['app.timezone' => is_string($zone) && $zone !== '' ? $zone : 'UTC']);
    date_default_timezone_set(is_string($zone) && $zone !== '' ? $zone : 'UTC');
});

function orderAt(string $utc): int
{
    $id = PaymentFixture::order(250.0);
    DB::table('orders')->where('id', $id)->update(['created_at' => $utc, 'updated_at' => $utc]);

    return $id;
}

/** @return array<int, array<mixed>> the order list's rows, by id */
function orderRows(string $query): array
{
    $props = Props::of(actingAs(Staff::admin())->get('/manage/orders?'.$query)->assertOk());
    $out = [];
    foreach (T::arr(T::arr($props['table'] ?? [])['data'] ?? []) as $row) {
        $row = T::arr($row);
        $out[T::int($row['id'] ?? 0)] = $row;
    }

    return $out;
}

it('shows an order placed at 22:30 UTC on the NEXT Cairo date, and a July one at +3', function () {
    $winter = orderAt('2026-12-04 22:30:00');
    $summer = orderAt('2026-07-15 21:30:00');

    $rows = orderRows('filters[storefront_id]=1&per_page=100&sort=-o.created_at');
    $detail = Props::of(actingAs(Staff::admin())->get("/manage/orders/{$winter}")->assertOk());

    expect(T::arr($rows[$winter] ?? [])['created_at'] ?? null)->toBe('2026-12-05 00:30:00')
        ->and(T::arr($detail['order'] ?? [])['created_at'] ?? null)->toBe('2026-12-05 00:30:00');

    // July: Egypt's summer time, +3 - never a fixed +2
    $july = orderRows('filters[from]=2026-07-16&filters[to]=2026-07-16');
    expect(T::arr($july[$summer] ?? [])['created_at'] ?? null)->toBe('2026-07-16 00:30:00');
});

it('filters "5 Dec" as the CAIRO day: 00:30 Cairo is in, 00:30 Cairo the next day is out', function () {
    $in = orderAt('2026-12-04 22:30:00');     // 5 Dec 00:30 Cairo
    $late = orderAt('2026-12-05 21:59:00');   // 5 Dec 23:59 Cairo
    $out = orderAt('2026-12-05 22:30:00');    // 6 Dec 00:30 Cairo

    $rows = orderRows('filters[from]=2026-12-05&filters[to]=2026-12-05&per_page=100');

    expect(array_key_exists($in, $rows))->toBeTrue()
        ->and(array_key_exists($late, $rows))->toBeTrue()
        ->and(array_key_exists($out, $rows))->toBeFalse();
});

it('counts an order at 23:30 Cairo on that Cairo day on the home page', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-05 23:00:00', 'UTC'));   // 6 Dec 01:00 in Cairo
    $metrics = app(DashboardMetrics::class);
    $before = $metrics->sales([1]);

    orderAt('2026-12-05 22:30:00');   // 6 Dec 00:30 Cairo: TODAY on the Cairo calendar
    orderAt('2026-12-05 21:30:00');   // 5 Dec 23:30 Cairo: yesterday
    $after = $metrics->sales([1]);

    $series = fn (array $s): array => array_column(T::arr($s['series']), 'orders', 'date');
    expect($after['today']['orders'] - $before['today']['orders'])->toBe(1)
        ->and(T::int($series($after)['2026-12-05'] ?? 0) - T::int($series($before)['2026-12-05'] ?? 0))->toBe(1)
        ->and(array_key_last($series($after)))->toBe('2026-12-06');
});
