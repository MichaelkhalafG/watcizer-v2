<?php

declare(strict_types=1);

namespace App\Domain\Gifts;

/** One free perfume of an order, decided by {@see CartGift} and written by the order writer at price 0. */
final readonly class GiftLine
{
    public function __construct(
        public int $productId,
        public string $typeStock,
        /** The watch unit that earned it: its line among the order's own (0 = the first), which unit of it, and its price. */
        public int $line,
        public int $unit,
        public float $watchPrice,
        public string $threshold,
    ) {}
}
