<?php

declare(strict_types=1);

namespace App\Domain\Gifts;

use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Support\Facades\DB;

/**
 * THE GIFT OFFER ON A CART AND ON AN ORDER (release 29 Dec 2026, part C; one gift per watch since 30 Dec). Core decides
 * all of it, twice: when the cart is read, and again when the order is placed. The browser only ever says WHICH perfume
 * for which watch, never that it is owed one.
 *
 *  • ELIGIBLE: every unit of a watch whose unit price, after its sale or campaign price, is ABOVE the threshold. Exactly
 *    the threshold is not above it. Three such watches, or one three times, are three perfumes.
 *  • NEVER WITH A DISCOUNT CODE (Michael, 30 Dec): a code that applies takes every gift off the cart, whatever the code
 *    gives; an order that carries both keeps the code.
 *  • NEVER BESIDE A PROMOTION'S GIFT (Michael, 28 Dec): an order that already carries a free item is offered no perfume.
 *  • Each is one unit at price 0: it moves no total, no shipping, no discount and no payment amount.
 *  • The line is an ordinary reward line (`is_reward`, no promotion rule), so its stock leaves with the order and
 *    comes back with a cancel by the same code as every other line.
 *
 * @phpstan-type Line array{item_id: int, product_id: int, variant_id: int|null, bucket: string, quantity: int, unit: float}
 * @phpstan-type Unit array{line: int, item_id: int, unit: int, of: int, product_id: int, price: float}
 * @phpstan-type Pick array{product_id: int, bucket: string|null}
 */
final class CartGift
{
    /** Why a cart with an eligible watch is offered no perfume. */
    public const OTHER_GIFT = 'other_gift';

    /**
     * The watch units that earn a gift, in the cart's order.
     *
     * @param  list<Line>  $lines
     * @return list<Unit>
     */
    public static function earnedBy(array $lines, string $threshold): array
    {
        $floor = (int) round((float) $threshold * 100);
        $over = array_filter($lines, static fn (array $line): bool => $line['quantity'] > 0 && (int) round($line['unit'] * 100) > $floor);
        if ($over === []) {
            return [];
        }
        $watches = array_flip(array_map(Coerce::int(...), DB::table('catalog_products')->where('family', 'watch')
            ->whereIn('id', array_values(array_unique(array_column($over, 'product_id'))))->pluck('id')->all()));
        $units = [];
        foreach ($over as $i => $line) {
            for ($n = 1; isset($watches[$line['product_id']]) && $n <= $line['quantity']; $n++) {
                $units[] = ['line' => $i, 'item_id' => $line['item_id'], 'unit' => $n, 'of' => $line['quantity'], 'product_id' => $line['product_id'], 'price' => $line['unit']];
            }
        }

        return $units;
    }

    /**
     * What the cart page shows; null when there is nothing to say (no live offer, no eligible watch, nothing in stock).
     *
     * `options`, `chosen` and `gone` at the top are what a page of the release before reads: one gift per cart.
     *
     * @param  list<Line>  $lines
     * @param  bool  $withCode  a discount code applies to this cart
     * @return array<string, mixed>|null
     */
    public static function forCart(int $storefrontId, int $cartId, array $lines, bool $otherGift, bool $withCode, StorefrontCache $cache): ?array
    {
        $settings = GiftOffer::shown($storefrontId, $cache);
        $units = GiftOffer::live($settings) ? self::earnedBy($lines, $settings['threshold']) : [];
        if ($units === []) {
            return null;
        }
        $answer = [
            'options' => [], 'chosen' => null, 'gone' => false, 'units' => [], 'dropped' => 0,
            'with_code' => $withCode, 'blocked' => ! $withCode && $otherGift ? self::OTHER_GIFT : null,
            'title' => ['en' => $settings['texts']['title_en'], 'ar' => $settings['texts']['title_ar']],
            'policy' => ['en' => $settings['texts']['policy_en'], 'ar' => $settings['texts']['policy_ar']],
        ];
        if ($withCode) {
            // the code stays and the gifts leave: without the code the offer is back, and the customer chooses again
            return ['dropped' => self::forgetCart($cartId)] + $answer;
        }
        if ($otherGift) {
            return $answer;
        }
        $shelf = GiftOffer::perfumes($storefrontId, $settings['product_ids'], $settings['stock_mode'], self::bought($lines));
        $picks = self::allocate($units, self::choices($cartId, $units), $shelf);
        $gone = array_filter($picks, static fn (array $pick): bool => $pick['bucket'] === null) !== [];
        if ($shelf === [] && ! $gone) {
            return null;
        }
        foreach ($shelf as $perfume) {
            // `left`: how many of this cart's watches it could still be given to, never more than there are
            $answer['options'][] = ['id' => $perfume['id'], 'title' => $perfume['title'], 'image' => $perfume['image'], 'left' => min(count($units), array_sum($perfume['left']))];
        }
        $titles = self::titles(array_values(array_unique(array_column($units, 'product_id'))));
        $given = [];
        foreach ($units as $i => $unit) {
            $pick = $picks[$i] ?? null;
            $chosen = $pick !== null && $pick['bucket'] !== null ? $pick['product_id'] : null;
            if ($chosen !== null) {
                $given[] = $chosen;
            }
            $answer['units'][] = [
                'item_id' => $unit['item_id'], 'unit' => $unit['unit'], 'of' => $unit['of'], 'product_id' => $unit['product_id'],
                'title' => $titles[$unit['product_id']] ?? ['en' => null, 'ar' => null],
                'chosen' => $chosen,
                // the perfume chosen for this watch ran out: the cart says so once, and the shopper picks another or none
                'gone' => $pick !== null && $pick['bucket'] === null,
            ];
        }

        return ['chosen' => $given[0] ?? null, 'gone' => $gone && $given === []] + $answer;
    }

    /**
     * Choose the perfumes: the whole answer of the sheet, one entry per watch unit with a gift. Replaces what was chosen.
     * False: one of them is not something this shop can give to that watch now (nothing written).
     *
     * @param  list<array{item_id: int, unit: int, product_id: int}>  $choices
     */
    public static function chooseEach(int $storefrontId, int $cartId, array $choices): bool
    {
        if ($choices === []) {
            self::forgetCart($cartId);

            return true;
        }
        $settings = GiftOffer::settings($storefrontId);
        if (! GiftOffer::live($settings)) {
            return false;
        }
        $lines = [];
        $bought = [];
        foreach (DB::table('cart_items')->where('cart_id', $cartId)->whereNotNull('product_id')->get(['id', 'product_id', 'type_stock', 'quantity']) as $raw) {
            $row = Row::cast($raw);
            $lines[Row::int($row, 'id')] = Row::int($row, 'quantity');
            $bought[] = ['product_id' => Row::int($row, 'product_id'), 'bucket' => Row::nstr($row, 'type_stock') ?? 'Express', 'quantity' => Row::int($row, 'quantity')];
        }
        $left = [];
        $asked = array_values(array_intersect($settings['product_ids'], array_column($choices, 'product_id')));
        foreach (GiftOffer::perfumes($storefrontId, $asked, $settings['stock_mode'], self::bought($bought)) as $perfume) {
            $left[$perfume['id']] = array_sum($perfume['left']);
        }
        $rows = [];
        foreach ($choices as $choice) {
            $left[$choice['product_id']] = ($left[$choice['product_id']] ?? 0) - 1;
            if ($left[$choice['product_id']] < 0 || $choice['unit'] < 1 || $choice['unit'] > ($lines[$choice['item_id']] ?? 0)) {
                return false;
            }
            $rows[$choice['item_id'].'-'.$choice['unit']] = ['cart_id' => $cartId, 'cart_item_id' => $choice['item_id'], 'unit' => $choice['unit'], 'product_id' => $choice['product_id'], 'created_at' => now()];
        }
        DB::transaction(function () use ($cartId, $rows): void {
            self::forgetCart($cartId);
            DB::table('storefront_gift_unit_choices')->insert(array_values($rows));
        });

        return true;
    }

    /**
     * One perfume for the whole cart, or null for none: what a page of the release before asks. It goes to the dearest
     * eligible watch. False: not one this shop can give now (nothing written).
     */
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
        self::forgetCart($cartId);
        DB::table('storefront_gift_choices')->updateOrInsert(['cart_id' => $cartId], ['product_id' => $productId, 'created_at' => now()]);

        return true;
    }

    /**
     * THE ORDER'S ANSWER, from the table and the order's own priced lines. `gifts`: what it carries (what is not owed is
     * dropped before anything is saved). `sold_out`: the watch units whose perfume is owed and has run out, with its name.
     *
     * @param  list<Line>  $lines
     * @return array{gifts: list<GiftLine>, sold_out: list<array{item_id: int, unit: int, product_id: int}>}
     */
    public static function forOrder(int $storefrontId, int $cartId, array $lines, bool $otherGift, bool $withCode): array
    {
        $answer = ['gifts' => [], 'sold_out' => []];
        if ($otherGift || $withCode || ! self::hasChoice($cartId)) {
            return $answer;
        }
        $settings = GiftOffer::settings($storefrontId);
        $units = GiftOffer::live($settings) ? self::earnedBy($lines, $settings['threshold']) : [];
        // a perfume the team took off the offer is not owed any more
        $choices = array_filter(self::choices($cartId, $units), static fn (int $id): bool => in_array($id, $settings['product_ids'], true));
        if ($choices === []) {
            return $answer;
        }
        $shelf = GiftOffer::perfumes($storefrontId, array_values(array_unique($choices)), $settings['stock_mode'], self::bought($lines));
        foreach (self::allocate($units, $choices, $shelf) as $i => $pick) {
            $unit = $units[$i];
            if ($pick['bucket'] === null) {
                $answer['sold_out'][] = ['item_id' => $unit['item_id'], 'unit' => $unit['unit'], 'product_id' => $pick['product_id']];
            } else {
                $answer['gifts'][] = new GiftLine($pick['product_id'], $pick['bucket'], $unit['line'], $unit['unit'], $unit['price'], $settings['threshold']);
            }
        }
        // two orders that give the same perfumes take their stock in the same order, so neither can lock the other out
        usort($answer['gifts'], static fn (GiftLine $a, GiftLine $b): int => [$a->productId, $a->line, $a->unit] <=> [$b->productId, $b->line, $b->unit]);

        return $answer;
    }

    /**
     * Remember which watch unit earned each gift (inside the order's transaction, after its lines).
     *
     * @param  list<GiftLine>  $gifts  as the order writer got them
     */
    public static function record(int $orderId, array $gifts): void
    {
        if ($gifts === []) {
            return;
        }
        $ids = static fn (bool $reward): array => array_map(Coerce::int(...), DB::table('order_items')->where('order_id', $orderId)->where('is_reward', $reward)
            ->whereNull('promotion_rule_id')->orderBy('id')->pluck('id')->all());
        $lines = $ids(false);
        $rows = [];
        foreach ($ids(true) as $i => $giftItem) {
            if (! isset($gifts[$i])) {
                break;
            }
            $gift = $gifts[$i];
            $rows[] = [
                'order_id' => $orderId,
                'gift_item_id' => $giftItem,
                'watch_item_id' => $lines[$gift->line] ?? null,
                'watch_unit' => $gift->unit,
                'watch_price' => number_format($gift->watchPrice, 2, '.', ''),
                'threshold' => $gift->threshold,
                'created_at' => now(),
            ];
        }
        DB::table('order_gifts')->insert($rows);
    }

    /**
     * The gift lines of an order: the watch line and unit each belongs to, and when it came back. Empty for an order with
     * no gift of this offer.
     *
     * @return array<int, array{watch: int|null, unit: int, returned_at: string|null}>
     */
    public static function linkOf(int $orderId): array
    {
        $out = [];
        foreach (DB::table('order_gifts')->where('order_id', $orderId)->orderBy('watch_item_id')->orderBy('watch_unit')->get(['gift_item_id', 'watch_item_id', 'watch_unit', 'returned_at']) as $raw) {
            $row = Row::cast($raw);
            $out[Row::int($row, 'gift_item_id')] = ['watch' => Row::nint($row, 'watch_item_id'), 'unit' => Row::int($row, 'watch_unit'), 'returned_at' => Row::nstr($row, 'returned_at')];
        }

        return $out;
    }

    /**
     * A cart line has this many units now: the gifts of the units that left go with them. A gift is kept while another
     * unit of the same line has none.
     */
    public static function fit(int $cartItemId, int $quantity): void
    {
        $held = [];
        foreach (DB::table('storefront_gift_unit_choices')->where('cart_item_id', $cartItemId)->orderBy('unit')->get(['id', 'unit']) as $raw) {
            $row = Row::cast($raw);
            $held[Row::int($row, 'unit')] = Row::int($row, 'id');
        }
        $free = array_values(array_diff($quantity > 0 ? range(1, $quantity) : [], array_keys($held)));
        foreach ($held as $unit => $id) {
            if ($unit <= $quantity) {
                continue;
            }
            $slot = array_shift($free);
            $slot === null
                ? DB::table('storefront_gift_unit_choices')->where('id', $id)->delete()
                : DB::table('storefront_gift_unit_choices')->where('id', $id)->update(['unit' => $slot]);
        }
    }

    /** Forget every perfume a cart chose; how many there were. */
    public static function forgetCart(int $cartId): int
    {
        return DB::table('storefront_gift_choices')->where('cart_id', $cartId)->delete()
            + DB::table('storefront_gift_unit_choices')->where('cart_id', $cartId)->delete();
    }

    /**
     * Forget the perfumes of these watch units only; the cart's other gifts stay.
     *
     * @param  list<array{item_id: int, unit: int, ...}>  $units
     */
    public static function forgetUnits(int $cartId, array $units): void
    {
        DB::table('storefront_gift_choices')->where('cart_id', $cartId)->delete();
        foreach ($units as $unit) {
            DB::table('storefront_gift_unit_choices')->where('cart_id', $cartId)->where('cart_item_id', $unit['item_id'])->where('unit', $unit['unit'])->delete();
        }
    }

    /** Whether this cart has chosen a perfume, whatever it is worth now. */
    private static function hasChoice(int $cartId): bool
    {
        return DB::table('storefront_gift_unit_choices')->where('cart_id', $cartId)->exists()
            || DB::table('storefront_gift_choices')->where('cart_id', $cartId)->exists();
    }

    /**
     * The perfume chosen for each eligible unit, by the unit's index; a choice for anything else is left out.
     *
     * @param  list<Unit>  $units
     * @return array<int, int>
     */
    private static function choices(int $cartId, array $units): array
    {
        $chosen = [];
        foreach (DB::table('storefront_gift_unit_choices')->where('cart_id', $cartId)->get(['cart_item_id', 'unit', 'product_id']) as $raw) {
            $row = Row::cast($raw);
            $chosen[Row::int($row, 'cart_item_id').'-'.Row::int($row, 'unit')] = Row::int($row, 'product_id');
        }
        $out = [];
        foreach ($units as $i => $unit) {
            if (isset($chosen[$unit['item_id'].'-'.$unit['unit']])) {
                $out[$i] = $chosen[$unit['item_id'].'-'.$unit['unit']];
            }
        }
        if ($chosen === [] && $units !== []) {
            // chosen before this release, or by a page of it: one perfume for the cart, with its dearest watch
            $one = DB::table('storefront_gift_choices')->where('cart_id', $cartId)->value('product_id');
            if (is_numeric($one)) {
                $prices = array_column($units, 'price');
                $out[(int) array_search(max($prices), $prices, true)] = (int) $one;
            }
        }

        return $out;
    }

    /**
     * Hand the shelf out to the chosen units in turn, Express before Market. `bucket` null: nothing left for that one.
     *
     * @param  list<Unit>  $units
     * @param  array<int, int>  $choices  unit index => perfume
     * @param  list<array{id: int, left: array{Express: int, Market: int}, ...}>  $shelf
     * @return array<int, Pick>
     */
    private static function allocate(array $units, array $choices, array $shelf): array
    {
        $left = array_column($shelf, 'left', 'id');
        $out = [];
        foreach (array_keys($units) as $i) {
            if (! isset($choices[$i])) {
                continue;
            }
            $id = $choices[$i];
            $bucket = null;
            foreach (['Express', 'Market'] as $name) {
                if ($bucket === null && ($left[$id][$name] ?? 0) > 0) {
                    $bucket = $name;
                    $left[$id][$name]--;
                }
            }
            $out[$i] = ['product_id' => $id, 'bucket' => $bucket];
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{en: string|null, ar: string|null}>
     */
    public static function titles(array $ids): array
    {
        $out = [];
        foreach (DB::table('catalog_product_translations')->whereIn('product_id', $ids)->whereIn('locale', ['en', 'ar'])->get(['product_id', 'locale', 'title']) as $raw) {
            $row = Row::cast($raw);
            $out[Row::int($row, 'product_id')] ??= ['en' => null, 'ar' => null];
            $out[Row::int($row, 'product_id')][Row::str($row, 'locale') === 'ar' ? 'ar' : 'en'] = Row::nstr($row, 'title');
        }

        return $out;
    }

    /**
     * What the cart itself buys, which a gift may not take.
     *
     * @param  list<array{product_id: int, bucket: string, quantity: int, ...}>  $lines
     * @return array<int, array<string, int>>
     */
    private static function bought(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $out[$line['product_id']][$line['bucket']] = ($out[$line['product_id']][$line['bucket']] ?? 0) + $line['quantity'];
        }

        return $out;
    }
}
