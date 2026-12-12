<?php

use App\Storefront\StorefrontCache;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\PromotionFixture;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;

/*
 * THE MONEY SCREENS IN CAIRO TIME (Michael's decision (a), 6 Dec 2026): promotions, coupons (a promotion with a code)
 * and price campaigns are typed and shown in Africa/Cairo and stored on the app clock (UTC on production). A window
 * typed "00:00" starts at 00:00 in Cairo: 22:00 UTC the day before in winter, 21:00 UTC in July (Egypt's summer time).
 *
 * The app clock is pinned to UTC as production has it (this machine's .env says Cairo, which would make every
 * conversion a no-op), and "now" is fixed: 6 Dec 2026 10:00 UTC.
 */

beforeEach(function () {
    $GLOBALS['money_zone_before'] = config()->string('app.timezone');
    config(['app.timezone' => 'UTC']);
    date_default_timezone_set('UTC');
    Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00', 'UTC'));
    // the copy's own campaigns would overlap the test's (rolled back with the test); its offers stay - orders point at
    // them - and the test's offers are switched off, with their own codes
    DB::table('storefront_campaigns')->delete();
    app(StorefrontCache::class)->flush(1);
});
afterEach(function () {
    Carbon::setTestNow();
    $zone = $GLOBALS['money_zone_before'] ?? 'UTC';
    config(['app.timezone' => is_string($zone) && $zone !== '' ? $zone : 'UTC']);
    date_default_timezone_set(is_string($zone) && $zone !== '' ? $zone : 'UTC');
});

/** A product storefront 1 shows, in stock, without variants. */
function moneyProduct(): int
{
    $id = DB::table('catalog_products as p')
        ->join('storefront_product as sp', fn (JoinClause $j) => $j->on('sp.product_id', '=', 'p.id')->where('sp.storefront_id', 1)->where('sp.is_visible', 1))
        ->whereNull('p.deleted_at')->where('p.is_active', 1)->where('p.stock_express', '>=', 3)
        ->whereNotExists(fn (Builder $q) => $q->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id')->selectRaw('1'))
        ->orderBy('p.id')->value('p.id');

    return T::int($id);
}

/** @return array<mixed> the campaign as the campaigns screen gives it to the form */
function moneyCampaignOnScreen(int $id): array
{
    $props = Props::of(actingAs(Staff::admin())->get('/manage/storefronts/1/campaigns')->assertOk());
    foreach (T::arr($props['campaigns'] ?? []) as $row) {
        $row = T::arr($row);
        if (T::int($row['id'] ?? 0) === $id) {
            return $row;
        }
    }

    return [];
}

it('stores a price campaign typed 00:00 Cairo as 22:00 UTC the day before (winter) and 21:00 UTC (July), and shows it as typed', function () {
    $product = moneyProduct();
    foreach ([
        ['2026-12-10T00:00', '2026-12-12T00:00', '2026-12-09 22:00:00', '2026-12-11 22:00:00'],
        ['2027-07-10T00:00', '2027-07-12T00:00', '2027-07-09 21:00:00', '2027-07-11 21:00:00'],
    ] as [$from, $to, $storedFrom, $storedTo]) {
        actingAs(Staff::admin())->post('/manage/storefronts/1/campaigns', [
            'name' => 'Cairo window '.$from, 'presentation' => 'hot_deals', 'starts_at' => $from, 'ends_at' => $to,
            'is_active' => false, 'product_ids' => [$product],
        ])->assertSessionHasNoErrors();
        $row = Row::cast(DB::table('storefront_campaigns')->orderByDesc('id')->first(['id', 'starts_at', 'ends_at']) ?? new stdClass);

        expect(Row::str($row, 'starts_at'))->toBe($storedFrom)
            ->and(Row::str($row, 'ends_at'))->toBe($storedTo);
        $shown = moneyCampaignOnScreen(Row::int($row, 'id'));
        expect($shown['starts_at'] ?? null)->toBe($from)
            ->and($shown['ends_at'] ?? null)->toBe($to);
    }

    // the form's "now" and its zone note are Cairo's
    $props = Props::of(actingAs(Staff::admin())->get('/manage/storefronts/1/campaigns')->assertOk());
    expect($props['now'] ?? null)->toBe('2026-12-06T12:00')
        ->and($props['timezone'] ?? null)->toBe('Africa/Cairo');
});

it('keeps a price campaign\'s time when it is saved again unchanged', function () {
    $product = moneyProduct();
    actingAs(Staff::admin())->post('/manage/storefronts/1/campaigns', [
        'name' => 'Resave', 'presentation' => 'hot_deals', 'starts_at' => '2026-12-10T09:30', 'ends_at' => '2026-12-11T09:30',
        'is_active' => false, 'product_ids' => [$product],
    ])->assertSessionHasNoErrors();
    $id = T::int(DB::table('storefront_campaigns')->orderByDesc('id')->value('id'));
    $shown = moneyCampaignOnScreen($id);

    actingAs(Staff::admin())->put("/manage/storefronts/1/campaigns/{$id}", [
        'name' => 'Resave', 'presentation' => 'hot_deals', 'starts_at' => $shown['starts_at'] ?? '', 'ends_at' => $shown['ends_at'] ?? '',
        'is_active' => false, 'product_ids' => [$product],
    ])->assertSessionHasNoErrors();

    expect(DB::table('storefront_campaigns')->where('id', $id)->value('starts_at'))->toBe('2026-12-10 07:30:00');
});

it('stores a promotion / coupon typed 00:00 Cairo as 22:00 UTC the day before (winter) and 21:00 UTC (July); its form shows it as typed; a copy runs when the original runs', function () {
    $gift = PromotionFixture::giftableProduct();
    foreach ([
        ['2026-12-10T00:00', '2026-12-31T23:59', '2026-12-09 22:00:00', '2026-12-31 21:59:00'],
        ['2027-07-10T00:00', '2027-07-31T23:59', '2027-07-09 21:00:00', '2027-07-31 20:59:00'],
    ] as [$from, $to, $storedFrom, $storedTo]) {
        actingAs(Staff::admin())->post('/manage/promotions', [
            'name' => 'Coupon '.$from, 'priority' => 5, 'is_active' => false, 'code' => 'CAIRO'.substr($from, 2, 2).substr($from, 5, 2),
            'starts_at' => $from, 'ends_at' => $to, 'storefronts' => [1],
            'conditions' => [['type' => 'cart_subtotal_min', 'amount' => '500.00']],
            'rewards' => [['type' => 'free_product', 'product_id' => $gift, 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $id = T::int(DB::table('promotion_rules')->orderByDesc('id')->value('id'));
        $row = Row::cast(DB::table('promotion_rules')->where('id', $id)->first(['starts_at', 'ends_at']) ?? new stdClass);
        expect(Row::str($row, 'starts_at'))->toBe($storedFrom)
            ->and(Row::str($row, 'ends_at'))->toBe($storedTo);

        $rule = T::arr(Props::of(actingAs(Staff::admin())->get("/manage/promotions/{$id}")->assertOk())['rule'] ?? []);
        expect(substr(T::str($rule['starts_at'] ?? ''), 0, 16))->toBe(str_replace('T', ' ', $from))
            ->and(substr(T::str($rule['ends_at'] ?? ''), 0, 16))->toBe(str_replace('T', ' ', $to));

        actingAs(Staff::admin())->post("/manage/promotions/{$id}/duplicate")->assertSessionHasNoErrors();
        $copy = Row::cast(DB::table('promotion_rules')->orderByDesc('id')->first(['id', 'starts_at', 'ends_at']) ?? new stdClass);
        expect(Row::int($copy, 'id'))->not->toBe($id)
            ->and(Row::str($copy, 'starts_at'))->toBe($storedFrom)
            ->and(Row::str($copy, 'ends_at'))->toBe($storedTo);
    }
});
