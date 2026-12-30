<?php

declare(strict_types=1);

namespace App\Domain\Gifts;

/** The one free perfume an order gets, decided by {@see CartGift} and written by the order writer at price 0. */
final readonly class GiftLine
{
    public function __construct(
        public int $productId,
        public string $typeStock,
        /** The watch that earned it, as the order's own line has it, and its final unit price. */
        public int $watchProductId,
        public ?int $watchVariantId,
        public float $watchPrice,
        public string $threshold,
    ) {}
}
