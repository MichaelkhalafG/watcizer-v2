<?php

declare(strict_types=1);

namespace App\Domain\Addons;

use App\Storefront\ImageUrl;
use App\Transform\Row;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * CART ADD-ONS (the Christmas release, 2026-11-29; Michael): what a shop offers in the cart for a fixed price, ONCE
 * PER ORDER - gift wrapping first, and whatever the team adds after it (flowers and the like). All year, whatever the
 * season: only the cart row's look follows the season.
 *
 * ── The money, in one place ────────────────────────────────────────────────────────────────────
 *
 *     order total  =  max(0, goods + delivery − discount)  +  the chosen add-ons
 *
 *  • an add-on is on or off for the whole order: no quantity, one fee line each, under delivery;
 *  • it does NOT count toward the free-shipping threshold (that is decided on the goods alone);
 *  • a discount code or a promotion NEVER reduces it: the engine is shown the goods and the delivery only, and the
 *    discount can take those to zero, never the add-ons;
 *  • the SERVER computes all of it from the cart's own rows (StorefrontCheckout); the price a browser shows is
 *    display, and a total it sends that is not the server's is refused, as before;
 *  • every payment method is sent the order's total, add-ons included: no provider is sent line items (Paymob is sent
 *    one amount and an empty item list, MyFatoorah one invoice value), so the fee is never folded into an item's
 *    price; the SEPARATE line lives on the order.
 *
 * ── On the order ───────────────────────────────────────────────────────────────────────────────
 * `order_addons` holds each chosen add-on as it was when the order was placed (its two names, its price). The order
 * screens, both e-mails and the pickup slip read those rows through OrderTotals, never the add-on as it is today.
 *
 * ── In the cart ────────────────────────────────────────────────────────────────────────────────
 * `storefront_addon_choices` is the cart's memory (cart id, add-on id): it lives with the server cart, so it follows
 * the shopper across pages and sessions. A choice counts only while its add-on is ACTIVE on the cart's shop, so one
 * the team switches off drops out of every cart at once (and the writer deletes its choices); the choices go when the
 * cart is emptied or ordered.
 */
final class CartAddons
{
    /**
     * The shop's ACTIVE add-ons in the team's order, each with whether THIS cart has ticked it. One query.
     *
     * @return list<array{id: int, name: array{en: string, ar: string}, line: array{en: string|null, ar: string|null}, image: array{src: string}|null, price: float, chosen: bool}>
     */
    public static function forCart(int $storefrontId, ?int $cartId): array
    {
        $rows = DB::table('storefront_addons as a')
            ->leftJoin('storefront_addon_choices as c', function (JoinClause $join) use ($cartId): void {
                $join->on('c.addon_id', '=', 'a.id')->where('c.cart_id', '=', $cartId ?? 0);
            })
            ->where('a.storefront_id', $storefrontId)->where('a.is_active', 1)
            ->orderBy('a.sort_order')->orderBy('a.id')
            ->get(['a.id', 'a.name_en', 'a.name_ar', 'a.line_en', 'a.line_ar', 'a.image_path', 'a.price', 'c.id as choice_id']);
        $out = [];
        foreach ($rows as $raw) {
            $r = Row::cast($raw);
            $path = Row::nstr($r, 'image_path');
            $out[] = [
                'id' => Row::int($r, 'id'),
                'name' => ['en' => Row::str($r, 'name_en'), 'ar' => Row::str($r, 'name_ar')],
                'line' => ['en' => Row::nstr($r, 'line_en'), 'ar' => Row::nstr($r, 'line_ar')],
                'image' => $path === null || $path === '' ? null : ['src' => ImageUrl::srcFor($storefrontId, $path)],
                'price' => round((float) Row::money($r, 'price'), 2),
                'chosen' => $cartId !== null && Row::nint($r, 'choice_id') !== null,
            ];
        }

        return $out;
    }

    /**
     * What this cart will be charged for: its ticked add-ons that are active on the shop NOW, at today's prices.
     *
     * @return list<array{id: int, name: array{en: string, ar: string}, price: float}>
     */
    public static function chosen(int $storefrontId, int $cartId): array
    {
        $out = [];
        foreach (self::forCart($storefrontId, $cartId) as $addon) {
            if ($addon['chosen']) {
                $out[] = ['id' => $addon['id'], 'name' => $addon['name'], 'price' => $addon['price']];
            }
        }

        return $out;
    }

    /**
     * The sum of add-on lines (a cart's ticked ones, or an order's).
     *
     * @param  list<array{price: float}>  $chosen
     */
    public static function total(array $chosen): float
    {
        $sum = 0.0;
        foreach ($chosen as $addon) {
            $sum += $addon['price'];
        }

        return round($sum, 2);
    }

    /**
     * Tick or untick one add-on on a cart. False when the add-on is not an active one of this shop (nothing written).
     */
    public static function choose(int $storefrontId, int $cartId, int $addonId, bool $on): bool
    {
        $active = DB::table('storefront_addons')->where('id', $addonId)->where('storefront_id', $storefrontId)->where('is_active', 1)->exists();
        if (! $on) {
            DB::table('storefront_addon_choices')->where('cart_id', $cartId)->where('addon_id', $addonId)->delete();

            return $active;
        }
        if (! $active) {
            return false;
        }
        DB::table('storefront_addon_choices')->insertOrIgnore(['cart_id' => $cartId, 'addon_id' => $addonId, 'created_at' => now()]);

        return true;
    }

    /** Forget a cart's choices: it was emptied, ordered or deleted. */
    public static function forgetCart(int $cartId): void
    {
        DB::table('storefront_addon_choices')->where('cart_id', $cartId)->delete();
    }

    /** Forget a cart's choices when it holds no line any more (the shopper removed the last one). */
    public static function forgetIfEmpty(int $cartId): void
    {
        if (DB::table('cart_items')->where('cart_id', $cartId)->doesntExist()) {
            self::forgetCart($cartId);
        }
    }

    /**
     * Write an order's add-ons as they are NOW (inside the order's transaction): the snapshot the order keeps.
     *
     * @param  list<array{id: int, name: array{en: string, ar: string}, price: float}>  $chosen
     */
    public static function record(int $orderId, array $chosen): void
    {
        foreach ($chosen as $addon) {
            DB::table('order_addons')->insert([
                'order_id' => $orderId,
                'addon_id' => $addon['id'],
                'name_en' => $addon['name']['en'],
                'name_ar' => $addon['name']['ar'],
                'price' => number_format($addon['price'], 2, '.', ''),
                'created_at' => now(),
            ]);
        }
    }

    /**
     * An order's add-ons, as they were when it was placed.
     *
     * @return list<array{name: array{en: string, ar: string}, price: float}>
     */
    public static function forOrder(int $orderId): array
    {
        return self::forOrders([$orderId])[$orderId] ?? [];
    }

    /**
     * The add-ons of several orders in one query (the orders list's badge).
     *
     * @param  list<int>  $orderIds
     * @return array<int, list<array{name: array{en: string, ar: string}, price: float}>>
     */
    public static function forOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('order_addons')->whereIn('order_id', $orderIds)->orderBy('id')->get(['order_id', 'name_en', 'name_ar', 'price']) as $raw) {
            $r = Row::cast($raw);
            $out[Row::int($r, 'order_id')][] = [
                'name' => ['en' => Row::str($r, 'name_en'), 'ar' => Row::str($r, 'name_ar')],
                'price' => round((float) Row::money($r, 'price'), 2),
            ];
        }

        return $out;
    }
}
