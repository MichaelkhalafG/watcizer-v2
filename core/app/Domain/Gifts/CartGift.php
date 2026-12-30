<?php

declare(strict_types=1);

namespace App\Domain\Gifts;

use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Support\Facades\DB;

/**
 * THE GIFT OFFER ON A CART AND ON AN ORDER (release 29 Dec 2026, part C). Core decides all of it, twice: when the cart
 * is read, and again when the order is placed. The browser only ever says WHICH perfume, never that it is owed one.
 *
 *  • ELIGIBLE: the cart buys a watch whose FINAL unit price - after its sale or campaign price and its own share of a
 *    promotion or a coupon - is ABOVE the threshold. Exactly the threshold is not above it.
 *  • ONE GIFT PER ORDER, one unit, at price 0: it moves no total, no shipping, no discount and no payment amount.
 *  • NEVER BESIDE A PROMOTION'S GIFT (Michael, 28 Dec): an order that already carries a free item (the wheel's) is
 *    offered no perfume, and the cart says so in one line.
 *  • The line is an ordinary reward line (`is_reward`, no promotion rule), so its stock leaves with the order and
 *    comes back with a cancel by the same code as every other line.
 */
final class CartGift
{
    /** Why a cart with an eligible watch is offered no perfume. */
    public const OTHER_GIFT = 'other_gift';

    /**
     * The watch that earns the gift: the one with the highest final unit price above the threshold, or null.
     *
     * @param  list<array{product_id: int, variant_id: int|null, quantity: int, unit: float, discount: float}>  $lines  `discount` = what promotions took off the whole line
     * @return array{product_id: int, variant_id: int|null, price: float}|null
     */
    public static function earnedBy(array $lines, string $threshold): ?array
    {
        $floor = (int) round((float) $threshold * 100);
        $over = [];
        foreach ($lines as $line) {
            if ($line['quantity'] < 1) {
                continue;
            }
            $piastres = (int) round(($line['unit'] - $line['discount'] / $line['quantity']) * 100);
            if ($piastres > $floor) {
                $over[] = ['product_id' => $line['product_id'], 'variant_id' => $line['variant_id'], 'price' => $piastres / 100];
            }
        }
        if ($over === []) {
            return null;
        }
        $watches = array_flip(array_map(Coerce::int(...), DB::table('catalog_products')->where('family', 'watch')
            ->whereIn('id', array_values(array_unique(array_column($over, 'product_id'))))->pluck('id')->all()));
        $best = null;
        foreach ($over as $line) {
            if (isset($watches[$line['product_id']]) && ($best === null || $line['price'] > $best['price'])) {
                $best = $line;
            }
        }

        return $best;
    }

    /**
     * What the cart page shows; null when there is nothing to say (no live offer, no eligible watch, nothing in stock).
     *
     * @param  list<array{product_id: int, variant_id: int|null, bucket: string, quantity: int, unit: float, discount: float}>  $lines
     * @return array{options: list<array{id: int, title: array{en: string|null, ar: string|null}, image: string|null}>, chosen: int|null, blocked: string|null, gone: bool, title: array{en: string, ar: string}, policy: array{en: string, ar: string}}|null
     */
    public static function forCart(int $storefrontId, int $cartId, array $lines, bool $otherGift, StorefrontCache $cache): ?array
    {
        $settings = GiftOffer::shown($storefrontId, $cache);
        if (! GiftOffer::live($settings) || self::earnedBy($lines, $settings['threshold']) === null) {
            return null;
        }
        $options = [];
        $chosen = null;
        $gone = false;
        if (! $otherGift) {
            foreach (GiftOffer::perfumes($storefrontId, $settings['product_ids'], $settings['stock_mode'], self::units($lines)) as $perfume) {
                $options[] = ['id' => $perfume['id'], 'title' => $perfume['title'], 'image' => $perfume['image']];
            }
            if ($options === []) {
                return null;
            }
            $choice = self::choice($cartId);
            $chosen = $choice !== null && in_array($choice, array_column($options, 'id'), true) ? $choice : null;
            $gone = $choice !== null && $chosen === null;
        }

        return [
            'options' => $options,
            'chosen' => $chosen,
            'blocked' => $otherGift ? self::OTHER_GIFT : null,
            // the perfume chosen before ran out: the cart says so once, and the shopper picks another or none
            'gone' => $gone,
            'title' => ['en' => $settings['texts']['title_en'], 'ar' => $settings['texts']['title_ar']],
            'policy' => ['en' => $settings['texts']['policy_en'], 'ar' => $settings['texts']['policy_ar']],
        ];
    }

    /** The perfume this cart chose, whatever it is worth now. */
    public static function choice(int $cartId): ?int
    {
        $id = DB::table('storefront_gift_choices')->where('cart_id', $cartId)->value('product_id');

        return is_numeric($id) ? (int) $id : null;
    }

    /** Choose a perfume of the shop's list, or null for none. False: not one this shop can give now (nothing written). */
    public static function choose(int $storefrontId, int $cartId, ?int $productId): bool
    {
        if ($productId === null) {
            self::forgetCart($cartId);

            return true;
        }
        $settings = GiftOffer::settings($storefrontId);
        if (! GiftOffer::live($settings) || ! in_array($productId, $settings['product_ids'], true)
            || GiftOffer::perfumes($storefrontId, [$productId], $settings['stock_mode']) === []) {
            return false;
        }
        DB::table('storefront_gift_choices')->updateOrInsert(['cart_id' => $cartId], ['product_id' => $productId, 'created_at' => now()]);

        return true;
    }

    /**
     * THE ORDER'S ANSWER, from the table and the order's own priced lines. `gift` null: the order carries none (none
     * chosen, or not owed one: dropped before anything is saved). `sold_out`: it is owed, and the perfume has run out.
     *
     * @param  list<array{product_id: int, variant_id: int|null, bucket: string, quantity: int, unit: float, discount: float}>  $lines
     * @return array{gift: GiftLine|null, sold_out: bool}
     */
    public static function forOrder(int $storefrontId, int $cartId, array $lines, bool $otherGift): array
    {
        $none = ['gift' => null, 'sold_out' => false];
        $choice = self::choice($cartId);
        if ($choice === null || $otherGift) {
            return $none;
        }
        $settings = GiftOffer::settings($storefrontId);
        if (! GiftOffer::live($settings) || ! in_array($choice, $settings['product_ids'], true)) {
            return $none;
        }
        $watch = self::earnedBy($lines, $settings['threshold']);
        if ($watch === null) {
            return $none;
        }
        $perfume = GiftOffer::perfumes($storefrontId, [$choice], $settings['stock_mode'], self::units($lines))[0] ?? null;
        if ($perfume === null) {
            return ['gift' => null, 'sold_out' => true];
        }

        return ['gift' => new GiftLine($perfume['id'], $perfume['bucket'], $watch['product_id'], $watch['variant_id'], $watch['price'], $settings['threshold']), 'sold_out' => false];
    }

    /** Remember which of the order's lines earned its gift (inside the order's transaction, after its lines). */
    public static function record(int $orderId, GiftLine $gift): void
    {
        $giftItem = DB::table('order_items')->where('order_id', $orderId)->where('is_reward', 1)->whereNull('promotion_rule_id')
            ->where('product_id', $gift->productId)->orderByDesc('id')->value('id');
        if (! is_numeric($giftItem)) {
            return;
        }
        $watch = DB::table('order_items')->where('order_id', $orderId)->where('is_reward', 0)->where('product_id', $gift->watchProductId);
        $watch = ($gift->watchVariantId === null ? $watch->whereNull('variant_id') : $watch->where('variant_id', $gift->watchVariantId))->orderBy('id')->value('id');
        DB::table('order_gifts')->insert([
            'order_id' => $orderId,
            'gift_item_id' => (int) $giftItem,
            'watch_item_id' => is_numeric($watch) ? (int) $watch : null,
            'watch_price' => number_format($gift->watchPrice, 2, '.', ''),
            'threshold' => $gift->threshold,
            'created_at' => now(),
        ]);
    }

    /**
     * The gift line of an order => the watch line it belongs to; empty for an order with no gift of this offer.
     *
     * @return array<int, int>
     */
    public static function linkOf(int $orderId): array
    {
        $raw = DB::table('order_gifts')->where('order_id', $orderId)->first(['gift_item_id', 'watch_item_id']);
        if ($raw === null) {
            return [];
        }
        $row = Row::cast($raw);
        $watch = Row::nint($row, 'watch_item_id');

        return $watch === null ? [] : [Row::int($row, 'gift_item_id') => $watch];
    }

    public static function forgetCart(int $cartId): void
    {
        DB::table('storefront_gift_choices')->where('cart_id', $cartId)->delete();
    }

    /**
     * @param  list<array{product_id: int, bucket: string, quantity: int, ...}>  $lines
     * @return array<int, array<string, int>>
     */
    private static function units(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $out[$line['product_id']][$line['bucket']] = ($out[$line['product_id']][$line['bucket']] ?? 0) + $line['quantity'];
        }

        return $out;
    }
}
