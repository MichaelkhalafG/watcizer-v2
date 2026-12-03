<?php

use App\Domain\Activity\ActivityLog;
use App\Domain\Orders\UnpaidOrders;
use App\Domain\Payment\CallbackPolicy;
use Illuminate\Support\Facades\DB;
use Tests\Support\PaymentFixture;
use Tests\Support\T;

use function Pest\Laravel\postJson;

/*
 * A provider that charges MORE than the order's total (2026-12-03).
 *
 * Production, November: Paymob took 20, 55 and 85 EGP over three orders' totals and exactly 18% over
 * a fourth (an instalment plan) - its own fee, added on its own page, on intentions core had created
 * for the exact total. The callback refused each one as an amount mismatch: the shopper had paid and
 * the order stayed unpaid. The rule now: the total or more (up to the ceiling) settles the order,
 * less never does, and an order with a success the provider reported is never cancelled by the
 * expiry.
 */

it('settles on the exact total or on more up to the ceiling, never on less or above it', function () {
    config(['compat.payments.max_surcharge_percent' => 60]);

    expect(CallbackPolicy::amountSettles(299500, 299500))->toBeTrue()
        ->and(CallbackPolicy::amountSettles(353410, 299500))->toBeTrue()      // 000149: 18% over
        ->and(CallbackPolicy::amountSettles(151500, 149500))->toBeTrue()      // 000128: 20 EGP over
        ->and(CallbackPolicy::amountSettles(479200, 299500))->toBeTrue()      // exactly 60%
        ->and(CallbackPolicy::amountSettles(479201, 299500))->toBeFalse()     // a piastre above the ceiling
        ->and(CallbackPolicy::amountSettles(299499, 299500))->toBeFalse()     // a piastre short
        ->and(CallbackPolicy::amountSettles(null, 299500))->toBeFalse()
        ->and(CallbackPolicy::amountSettles(100, 0))->toBeFalse()
        ->and(CallbackPolicy::surchargeMinor(353410, 299500))->toBe(53910)
        ->and(CallbackPolicy::surchargeMinor(299499, 299500))->toBe(0)
        ->and(CallbackPolicy::surchargeMinor(null, 299500))->toBe(0);

    // 0 is the old rule: the exact total and nothing else
    config(['compat.payments.max_surcharge_percent' => 0]);
    expect(CallbackPolicy::amountSettles(299500, 299500))->toBeTrue()
        ->and(CallbackPolicy::amountSettles(299501, 299500))->toBeFalse();
});

it('pays an order the provider charged its own fee on, and writes the fee to the order history', function () {
    PaymentFixture::paymob(hmacSecret: 'real');
    $orderId = PaymentFixture::order(total: 2995.0);
    $number = PaymentFixture::orderNumber($orderId);

    $paid = PaymentFixture::processedCallback($number, 353410, secret: 'real', transactionId: 960001);
    postJson('/api/pay/watchizer/paymob/callback?hmac='.$paid['hmac'], $paid['body'])
        ->assertOk()->assertExactJson(['message' => 'ok']);

    $attempt = DB::table('payment_statuses')->where('order_id', $orderId)->first();
    expect(T::str(DB::table('orders')->where('id', $orderId)->value('status')))->toBe('processing')
        ->and(T::str($attempt?->success))->toBe('true')
        ->and(T::str(DB::table('payment_statuses')->where('order_id', $orderId)->value('amount_cents')))->toBe('353410')
        ->and(DB::table('payment_reconciliation_findings')->where('order_id', $orderId)->count())->toBe(0);

    $history = DB::table(ActivityLog::TABLE)->where('subject_type', 'orders')->where('subject_id', $orderId)
        ->pluck('changes')->map(fn (mixed $c): string => is_string($c) ? $c : '')->implode(' ');
    expect($history)->toContain('provider_surcharge')->toContain('539.10')->toContain('3534.10');

    // The Purchase the shop reports (Meta, TikTok) is worth the ORDER's total, never what the
    // provider charged: both read `orders.total_price_for_order`, and no queued event of this
    // order carries the charged amount.
    expect(T::str(DB::table('orders')->where('id', $orderId)->value('total_price_for_order')))->toBe('2995.00');
    $events = DB::table('integration_outbox')->where('dedupe_key', 'like', '%:purchase:'.$orderId)
        ->pluck('payload')->map(fn (mixed $p): string => is_string($p) ? $p : '')->implode(' ');
    expect(str_contains($events, '3534'))->toBeFalse();
    foreach (['app/Domain/Analytics/MetaConversions.php', 'app/Domain/Analytics/TikTokEvents.php'] as $file) {
        $source = (string) file_get_contents(base_path($file));
        expect($source)->toContain("'value' => round((float) Row::str(\$order, 'total_price_for_order'), 2),")
            ->and($source)->not->toContain('amount_cents');
    }
});

it('keeps a short amount and an amount above the ceiling as findings, and the expiry never cancels them', function () {
    PaymentFixture::paymob(hmacSecret: 'real');

    $short = PaymentFixture::order(total: 100.0);
    $less = PaymentFixture::processedCallback(PaymentFixture::orderNumber($short), 9000, secret: 'real', transactionId: 960002);
    postJson('/api/pay/watchizer/paymob/callback?hmac='.$less['hmac'], $less['body'])->assertOk();

    $far = PaymentFixture::order(total: 100.0);
    $more = PaymentFixture::processedCallback(PaymentFixture::orderNumber($far), 20000, secret: 'real', transactionId: 960003);
    postJson('/api/pay/watchizer/paymob/callback?hmac='.$more['hmac'], $more['body'])->assertOk();

    foreach ([$short, $far] as $orderId) {
        expect(T::str(DB::table('orders')->where('id', $orderId)->value('status')))->toBe('pending')
            ->and(T::str(DB::table('payment_statuses')->where('order_id', $orderId)->value('success')))->toBe('false')
            ->and(T::str(DB::table('payment_reconciliation_findings')->where('order_id', $orderId)->value('kind')))
            ->toBe(CallbackPolicy::KIND_AMOUNT);
    }

    // long past the window: the provider reported a success on both, so neither is the expiry's to cancel
    DB::table('orders')->whereIn('id', [$short, $far])->update(['created_at' => now()->subDays(2)]);
    $unpaid = app(UnpaidOrders::class);
    expect(array_intersect($unpaid->expiredIds(60), [$short, $far]))->toBe([])
        ->and($unpaid->cancel($short, UnpaidOrders::EXPIRED))->toBeFalse()
        ->and(T::str(DB::table('orders')->where('id', $short)->value('status')))->toBe('pending');
});
