<?php

declare(strict_types=1);

namespace App\Domain\Payment;

/**
 * What a provider SAYS about a callback — data, never a decision (study §3.9.3).
 *
 * The controller compares `amountMinor` against the order, checks the storefront, applies the
 * idempotency key and decides whether to release stock. Keeping those out of here is what stops
 * two providers from implementing the same guard two different ways.
 */
final class CallbackVerdict
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public readonly bool $signatureValid,
        public readonly ?string $providerTransactionId,
        public readonly ?int $amountMinor,
        public readonly bool $isSuccess,
        public readonly ?string $integrationId,
        /** The provider's OWN order reference, from a field inside the signature. */
        public readonly ?string $orderReference,
        /**
         * The provider's own order id, taken from a SIGNED field.
         *
         * `orderReference` above is whichever reference the provider offers for finding our order,
         * and for Paymob that is `merchant_order_id` — which is NOT inside the HMAC. This one is
         * (`order`), so a resolver that can use it is not trusting an unsigned value (🟡-5).
         */
        public readonly ?string $signedOrderReference = null,
        public readonly array $raw = [],
        /**
         * What the payment IS, when the provider says it in its own terms (MyFatoorah, 2026-11-12): one of
         * {@see CallbackPolicy}'s OUTCOME_* values. Null = read it from `raw` the Paymob way, as before.
         */
        public readonly ?string $outcome = null,
        /**
         * False: the order's payment succeeded, but not by THIS transaction (30 Dec 2026) - a declined try on a MyFatoorah
         * invoice that another try paid, or a capture of money already authorised. It is no second charge.
         */
        public readonly bool $charged = true,
        /** False when the provider was asked and did not answer (2 Jan 2027): nothing is known, so nothing may be said to have failed. */
        public readonly bool $answered = true,
    ) {}

    /** The provider did not answer. Refused like an unproven callback; only the words (log, landing) differ. */
    public static function noAnswer(): self
    {
        return new self(false, null, null, false, null, null, answered: false);
    }

    public static function invalidSignature(): self
    {
        return new self(false, null, null, false, null, null);
    }
}
