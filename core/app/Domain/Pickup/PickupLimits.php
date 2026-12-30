<?php

declare(strict_types=1);

namespace App\Domain\Pickup;

use App\Domain\Wheel\Wheel;
use App\Support\Coerce;
use App\Transform\Row;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * HOW MANY PAY-AT-THE-STORE PICKUPS ONE PERSON MAY HOLD (release 29 Dec 2026, part D), refused before anything is
 * written, with a sentence in both languages. Per shop, from the pickup settings:
 *
 *   phone_active      active pickups per phone number (1)
 *   device_day        pickups per device in the last 24 hours (2)
 *   phone_item        active pickups of one product per phone number (1)
 *
 * A pickup paid online is never counted and never refused. Many pickups from one address are only marked
 * ({@see PickupSuspicion}): a mobile network puts many customers behind one address.
 *
 * i18n-exempt-file: shopper-facing STOREFRONT text, both languages returned side by side for the page to pick.
 */
final class PickupLimits
{
    /**
     * Run a pickup checkout alone for its phone and its device: two orders sent at the same moment are placed one after
     * the other, so the second counts the first. The locks are the connection's own and are gone with it.
     *
     * @template T
     *
     * @param  Closure(): T  $place
     * @return T
     */
    public static function alone(int $storefrontId, ?string $phone, ?string $deviceHash, Closure $place): mixed
    {
        $names = [];
        $key = Wheel::normalizePhone($phone);
        if ($key !== null) {
            $names[] = 'pickup:p:'.$storefrontId.':'.Wheel::phoneKey($key);
        }
        if ($deviceHash !== null) {
            $names[] = 'pickup:d:'.$storefrontId.':'.substr($deviceHash, 0, 32);
        }
        sort($names);                                       // always in one order, so two checkouts never wait on each other
        $held = [];
        try {
            foreach ($names as $name) {
                // a lock not given in ten seconds: the checkout goes on, and the limits are still counted
                if (Coerce::int(Row::cast((object) (array) DB::selectOne('SELECT GET_LOCK(?, 10) AS got', [$name]))->got ?? 0) === 1) {
                    $held[] = $name;
                }
            }

            return $place();
        } finally {
            foreach ($held as $name) {
                DB::select('SELECT RELEASE_LOCK(?)', [$name]);
            }
        }
    }

    /**
     * The first limit this pickup would pass, as the sentence to show, or null.
     *
     * @param  array{phone_active: int, device_day: int, phone_item: int, ...}  $settings
     * @param  list<int>  $productIds
     * @return array{en: string, ar: string}|null
     */
    public static function refusal(int $storefrontId, array $settings, string $phone, ?string $deviceHash, array $productIds, ?string $storePhone): ?array
    {
        $call = $storePhone === null || $storePhone === '' ? ['', ''] : [" on {$storePhone}", " على {$storePhone}"];
        $open = array_map(Coerce::int(...), DB::table(PickupCheckout::TABLE)->where('storefront_id', $storefrontId)->where('phone_key', Wheel::phoneKey($phone))
            ->where('pay_at_store', true)->whereIn('status', PickupStores::OPEN)->pluck('order_id')->all());

        if ($open !== [] && $productIds !== []) {
            $same = DB::table('order_items')->whereIn('order_id', $open)->whereIn('product_id', $productIds)->where('is_reward', 0)
                ->distinct()->count('order_id');
            if ($same >= $settings['phone_item']) {
                return [
                    'en' => "This number already has a pickup waiting for the same product. Collect it first, choose delivery, or call the store{$call[0]}.",
                    'ar' => "لهذا الرقم حجز مفتوح لنفس المنتج. استلمه أولًا، أو اختر التوصيل، أو اتصل بالفرع{$call[1]}.",
                ];
            }
        }
        if (count($open) >= $settings['phone_active']) {
            return [
                'en' => "This number already has a pickup to pay at the store. Collect it first, choose delivery, or call the store{$call[0]}.",
                'ar' => "لهذا الرقم حجز مفتوح للدفع في الفرع. استلمه أولًا، أو اختر التوصيل، أو اتصل بالفرع{$call[1]}.",
            ];
        }
        if ($deviceHash !== null && DB::table(PickupChecks::TABLE)->where('storefront_id', $storefrontId)->where('device_hash', $deviceHash)
            ->where('created_at', '>', now()->subDay())->count() >= $settings['device_day']) {
            return [
                'en' => "You have reached today's limit for pickups to pay at the store. Choose delivery, or call the store{$call[0]}.",
                'ar' => "وصلت إلى الحد اليومي لحجوزات الدفع في الفرع. اختر التوصيل، أو اتصل بالفرع{$call[1]}.",
            ];
        }

        return null;
    }
}
