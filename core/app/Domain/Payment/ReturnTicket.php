<?php

declare(strict_types=1);

namespace App\Domain\Payment;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The short signed code at the end of a payment's RETURN address (2 Jan 2027): which order the shopper comes back for,
 * and in which language the order was placed.
 *
 * ── Why it exists ────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The provider sends the browser back with a payment id and nothing else. Until core has asked about that id (MyFatoorah)
 * or checked the signature (Paymob), it knows neither the order nor the shopper's language: an Arabic shopper landed on the
 * English page, and a provider that did not answer read as "Payment not completed" to somebody who may have paid.
 *
 * ── What it is NOT ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 * It never proves a payment and never changes an order: every check of a callback is as it was, and only the provider's
 * own answer settles one. It names the order for a MESSAGE, and lets that browser ask "is this order paid yet?" - yes or
 * no, nothing else ({@see \App\Http\Controllers\V2\PaymentCheckController}).
 *
 * Shape: `<order>-<storefront>-<a|e>-<expiry>-<signature>`, numbers in base 36, the signature an HMAC over the rest with
 * the application's key. Letters, digits and hyphens only, so a provider that appends `?paymentId=…` cannot break it.
 */
final class ReturnTicket
{
    /** A payment page does not stay open longer, and an unpaid order is cancelled long before. */
    public const HOURS = 24;

    public const PATTERN = '[a-z0-9]{1,12}-[a-z0-9]{1,6}-[ae]-[a-z0-9]{5,9}-[a-f0-9]{40}';

    private const ATTRIBUTE = 'payment_return_ticket';

    private function __construct(
        public readonly int $orderId,
        public readonly int $storefrontId,
        public readonly string $language,
        public readonly string $code,
    ) {}

    public static function issue(int $orderId, int $storefrontId, ?string $language): string
    {
        $body = implode('-', [
            base_convert((string) $orderId, 10, 36),
            base_convert((string) $storefrontId, 10, 36),
            $language === 'ar' ? 'a' : 'e',
            base_convert((string) now()->addHours(self::HOURS)->getTimestamp(), 10, 36),
        ]);

        return $body.'-'.self::sign($body);
    }

    /** The ticket a code is, or null: a changed, a foreign or an expired code is no ticket at all. */
    public static function read(string $code, int $storefrontId): ?self
    {
        if (preg_match('/^'.self::PATTERN.'$/D', $code) !== 1) {
            return null;
        }
        $at = (int) strrpos($code, '-');
        $body = substr($code, 0, $at);
        if (! hash_equals(self::sign($body), substr($code, $at + 1))) {
            return null;
        }
        [$order, $storefront, $language, $expiry] = explode('-', $body);
        if ((int) base_convert($storefront, 36, 10) !== $storefrontId || (int) base_convert($expiry, 36, 10) < now()->getTimestamp()) {
            return null;
        }

        return new self((int) base_convert($order, 36, 10), $storefrontId, $language === 'a' ? 'ar' : 'en', $code);
    }

    /** The order this ticket names, as its shop knows it; null when the row is gone or is another shop's. */
    public function orderNumber(): ?string
    {
        $number = DB::table('orders')->where('id', $this->orderId)->where('storefront_id', $this->storefrontId)->value('order_number');

        return is_scalar($number) && trim((string) $number) !== '' ? (string) $number : null;
    }

    /** Beside the request it came with, so every exit of the callback handler lands by it. */
    public function attachTo(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    public static function of(Request $request): ?self
    {
        $ticket = $request->attributes->get(self::ATTRIBUTE);

        return $ticket instanceof self ? $ticket : null;
    }

    private static function sign(string $body): string
    {
        return substr(hash_hmac('sha256', 'payment-return:'.$body, config()->string('app.key')), 0, 40);
    }
}
