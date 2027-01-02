<?php

namespace App\Http\Controllers\V2;

use App\Domain\Payment\ReturnTicket;
use App\Http\Controllers\Controller;
use App\Storefront\StorefrontContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * `GET /api/v2/{storefront}/orders/{ticket}/payment` - "is this order paid yet?", asked by the "being confirmed" page after
 * a payment (2 Jan 2027). The answer is yes or no: no name, no amount, no status, no order number.
 *
 * It reads ONE order by its id and never writes; it never asks the provider. The order is the one the ticket was signed
 * for, on the storefront in the path: nothing else can be asked about. "Paid" is what the payment callback wrote
 * (`paid_via_provider`), on an order that is still alive.
 *
 * Its load is held down three times: the page's own times (29 questions at most), the limiter `payment-check` (answered
 * BEFORE a database connection is opened, with "not yet"), and the shop-read limits ({@see \App\Http\Middleware\ShopRead}).
 */
class PaymentCheckController extends Controller
{
    public function show(StorefrontContext $context, string $ticket): JsonResponse
    {
        $read = ReturnTicket::read($ticket, $context->id());
        if ($read === null) {
            return self::answer(false, 404);
        }

        return self::answer(DB::table('orders')
            ->where('id', $read->orderId)->where('storefront_id', $read->storefrontId)
            ->whereNotNull('paid_via_provider')
            ->whereIn('status', ['processing', 'shipped', 'delivered', 'completed'])
            ->exists());
    }

    public static function answer(bool $paid, int $status = 200): JsonResponse
    {
        return response()->json(['data' => ['paid' => $paid]], $status, ['Cache-Control' => 'private, max-age=0, no-store']);
    }
}
