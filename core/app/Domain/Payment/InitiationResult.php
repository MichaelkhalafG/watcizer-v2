<?php

declare(strict_types=1);

namespace App\Domain\Payment;

/**
 * What a provider gives back when a payment is started: somewhere to send the customer, and the
 * provider's own reference so the attempt can be recorded before they leave the site.
 */
final class InitiationResult
{
    /**
     * @param  array<string, mixed>  $raw  the provider's response, for the attempt record
     * @param  int|null  $httpStatus  what the provider answered a refused start with (null: it was never reached)
     * @param  string|null  $providerError  its error code or message, made safe by {@see ProviderError}
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $checkoutUrl,
        public readonly ?string $providerReference,
        public readonly ?string $failureReason = null,
        public readonly array $raw = [],
        public readonly ?int $httpStatus = null,
        public readonly ?string $providerError = null,
        public readonly ?string $provider = null,
        public readonly ?string $method = null,
        public readonly ?int $methodId = null,
    ) {}

    /** @param array<string, mixed> $raw */
    public static function redirect(string $url, ?string $reference, array $raw = []): self
    {
        return new self(true, $url, $reference, null, $raw);
    }

    /** @param array<string, mixed> $raw */
    public static function failed(string $reason, array $raw = [], ?int $httpStatus = null, ?string $providerError = null): self
    {
        return new self(false, null, null, $reason, $raw, $httpStatus, $providerError);
    }

    /** The same result, naming the contract and method it was started on (the start-failure record needs them). */
    public function on(?string $provider, ?string $method, ?int $methodId): self
    {
        return new self(
            $this->ok, $this->checkoutUrl, $this->providerReference, $this->failureReason, $this->raw,
            $this->httpStatus, $this->providerError, $provider, $method, $methodId,
        );
    }
}
