<?php

namespace App\Domain\Payment;

use App\Domain\Activity\ActivityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A payment that could not be STARTED: written down every time (2026-12-04).
 *
 * The shopper chose an online method, the order was written, and the provider did not hand back a payment page.
 * The order is cancelled and its stock returned by the caller, as before. What is new is that it is no longer
 * silent: one line in core's log and one in the payments log (the provider, the method, its HTTP status and its
 * error code or message, see {@see ProviderError}), and one row in `payment_statuses` with the outcome
 * `start_failed`, so the dashboard's "Last payment attempt" and the order's own page show it on the day it happens.
 *
 * Nothing here may stop the cancel that follows: every write is guarded, and a failure to record is itself logged.
 */
final class StartFailure
{
    public const OUTCOME = 'start_failed';

    /** The note on the order's history and on its stock movements. */
    public const NOTE = 'payment_start_failed';

    public static function record(int $orderId, int $storefrontId, ?InitiationResult $result, ?Throwable $thrown = null): string
    {
        $provider = $result?->provider;
        $method = $result?->method;
        $status = $result?->httpStatus;

        if ($thrown !== null) {
            $reason = 'Core failed while starting the payment: '.class_basename($thrown);
        } elseif ($result === null) {
            $reason = 'No live payment contract for this shop and method.';
        } else {
            $reason = $result->failureReason ?? 'The provider returned no payment page.';
        }
        $detail = $reason;
        if ($result?->providerError !== null && $result->providerError !== '') {
            $detail .= ' The provider said: '.$result->providerError;
        }
        $detail = mb_substr($detail, 0, 500);

        $context = [
            'order_id' => $orderId,
            'storefront_id' => $storefrontId,
            'provider' => $provider,
            'method' => $method,
            'http_status' => $status,
            'reason' => $reason,
            'provider_error' => $result?->providerError,
        ];
        try {
            Log::error('payment start failed: the order is cancelled and its stock returned.', $context);
            Log::channel('payments')->error('payment start failed.', $context);
        } catch (Throwable) {
            // a log that cannot be written must not keep the stock reserved
        }

        try {
            $now = now();
            DB::table('payment_statuses')->insert([
                'order_id' => $orderId,
                'provider' => $provider ?? 'unknown',
                'method' => $method,
                'storefront_payment_method_id' => $result?->methodId,
                'success' => 'false',
                'outcome' => self::OUTCOME,
                'detail' => $detail,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $e) {
            try {
                Log::error('payment start failed: the attempt row could not be written.', ['order_id' => $orderId, 'error' => class_basename($e)]);
            } catch (Throwable) {
            }
        }

        return $detail;
    }

    /**
     * The order's own history line for the cancel that follows: pending to cancelled, with {@see NOTE}.
     * Guarded like the rest: the cancel has already happened and must stand.
     */
    public static function logCancel(int $orderId, int $storefrontId, int $movements): void
    {
        try {
            $number = DB::table('orders')->where('id', $orderId)->value('order_number');
            ActivityLog::record(
                'orders',
                $orderId,
                ActivityLog::UPDATED,
                ['status' => 'pending', 'note' => null, 'stock_movements' => 0],
                ['status' => 'cancelled', 'note' => self::NOTE, 'stock_movements' => $movements],
                is_string($number) && trim($number) !== '' ? $number : '#'.$orderId,
                $storefrontId,
            );
        } catch (Throwable $e) {
            try {
                Log::error($e);
            } catch (Throwable) {
            }
        }
    }
}
