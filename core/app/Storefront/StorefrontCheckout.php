<?php

namespace App\Storefront;

use App\Compat\CompatCart;
use App\Domain\Addons\CartAddons;
use App\Domain\Gifts\CartGift;
use App\Domain\Gifts\GiftLine;
use App\Compat\CompatCheckout;
use App\Domain\Analytics\MetaConversions;
use App\Domain\Analytics\TikTokEvents;
use App\Domain\Inventory\Actor;
use App\Domain\Inventory\InsufficientOfferStock;
use App\Domain\Inventory\InsufficientStock;
use App\Domain\Inventory\InventoryService;
use App\Domain\Notifications\OrderMailer;
use App\Domain\Orders\OrderCustomer;
use App\Domain\Orders\OrderNumberClash;
use App\Domain\Orders\TestOrders;
use App\Domain\Orders\UnpaidOrders;
use App\Domain\Payment\CheckoutMethods;
use App\Domain\Payment\OfflineProvider;
use App\Domain\Payment\PaymentInitiator;
use App\Domain\Payment\StartFailure;
use App\Domain\Payment\TestPass;
use App\Domain\Pickup\PickupCheckout;
use App\Domain\Pickup\PickupChecks;
use App\Domain\Pickup\PickupFormStamp;
use App\Domain\Pickup\PickupLifecycle;
use App\Domain\Pickup\PickupLimits;
use App\Domain\Wheel\Wheel;
use App\Domain\Promotions\CartLine;
use App\Domain\Promotions\CartSnapshot;
use App\Domain\Promotions\CouponStatus;
use App\Domain\Promotions\PromotionDiscounts;
use App\Domain\Promotions\PromotionEngine;
use App\Domain\Promotions\PromotionOutcome;
use App\Domain\Promotions\PromotionSkips;
use App\Domain\Shipping\FreeShipping;
use App\Support\Val;
use App\Transform\Row;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * The v2 CHECKOUT of one storefront (B7 step S2, round 6, 2026-10-18): `POST /api/v2/{storefront}/orders`.
 *
 * Built BESIDE compat's `add_order` and never through its controller: the compat layer takes Watchizer's real
 * orders, so nothing in `App\Compat` or in the order / payment / inventory / promotion / mail domains is edited.
 * What is REUSED is called, unchanged, with the path's storefront — the same way compat calls it with its own:
 *   • `CompatCheckout::placeOrder()` — THE order writer: the order row, its lines, the granted reward lines, and
 *     `commitOrder()` in one transaction; the ONE order-number sequence under its `lockForUpdate` (shared by both
 *     shops — backlog ORDER-NUMBER-SHARED); constructed here with `$this->ctx->id()`, so the row's
 *     `storefront_id` is ALWAYS the path's storefront (Michael, round 6: "the v2 path always writes storefront_id,
 *     every time"); a storefront id below 1 is refused before anything is written;
 *   • `CheckoutMethods::refusal()` — before any write: cash is always offered, a card without a live contract for
 *     THIS storefront is refused;
 *   • `UnpaidOrders::supersedeFor()`, the promotion engine and its skip counter, `PromotionDiscounts`,
 *     `MetaConversions::recordSignals()`, `OrderMailer::placedNow()` and `PaymentInitiator::initiate()` — each with
 *     this storefront's id.
 *
 * What differs from compat, and why: the LINES come from the shopper's v2 cart on THIS storefront (variant-aware,
 * S1), never from the request body; each is re-checked at the door (`StorefrontCart::check()`) and re-priced on
 * the server (the valid-sale rule plus the variant's `price_delta`); the client's total is still the guard — a
 * mismatch is refused with the server's number, as on compat. Errors are stable codes, not legacy sentences.
 *
 * PAYMENT, exactly how far it goes: cash on delivery and WhatsApp place the order; a CARD reaches
 * `PaymentInitiator`, which starts a payment through the storefront's OWN contract — so on a storefront with a
 * live, complete contract (a `storefront_payment_providers` row with credentials, and an enabled card method on
 * it) a card order works with no further code. Brand Fashion has no such row: `CheckoutMethods` refuses the card
 * before anything is written. The contract is the only thing missing (for Paymob; MyFatoorah, Brand Fashion's
 * contracted provider per C-1, also needs its provider code).
 */
final class StorefrontCheckout
{
    public function __construct(
        private readonly StorefrontContext $ctx,
        private readonly StorefrontCart $carts,
        private readonly InventoryService $inventory,
        private readonly CheckoutMethods $methods,
        private readonly UnpaidOrders $unpaid,
        private readonly PromotionEngine $promotions,
        private readonly PromotionSkips $skips,
        private readonly OrderMailer $mailer,
        private readonly PaymentInitiator $initiator,
        private readonly PickupCheckout $pickups,
    ) {}

    /**
     * Place the order. `$data` is the validated body; `$addressId` an address already proved to be the buyer's (or
     * null, when the body carries a new one).
     *
     * @param  array<string, mixed>  $data
     * @return array{status: int, body: array<string, mixed>}
     */
    public function place(Request $request, ?int $userId, ?string $guestToken, ?int $addressId, array $data): array
    {
        if (($data['fulfilment'] ?? null) !== 'pickup') {
            return $this->placeOne($request, $userId, $guestToken, $addressId, $data);
        }
        // two pickups sent at the same moment from one phone or device are placed one after the other (29 Dec 2026)
        $phone = self::str($data['phone'] ?? null) ?? self::str($data['guest_phone'] ?? null);

        return PickupLimits::alone($this->ctx->id(), $phone, Wheel::hashOf(self::str($data['pickup_device'] ?? null)),
            fn (): array => $this->placeOne($request, $userId, $guestToken, $addressId, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: int, body: array<string, mixed>}
     */
    private function placeOne(Request $request, ?int $userId, ?string $guestToken, ?int $addressId, array $data, bool $again = false): array
    {
        $postedAddressId = $addressId;   // as posted: the attempt below may create one, and a rollback takes it away
        $storefrontId = $this->ctx->id();
        if ($storefrontId < 1) {
            // The path resolved no storefront: an order without one is never written (Michael, round 6).
            throw new LogicException('A v2 order cannot be written without its storefront.');
        }
        $legacyMethod = is_string($data['payment_method'] ?? null) ? $data['payment_method'] : 'cash';
        $postedMethodId = is_scalar($data['payment_method_id'] ?? null) ? (string) $data['payment_method_id'] : null;
        $clientTotal = round(is_numeric($data['total'] ?? null) ? (float) $data['total'] : -1.0, 2);

        // Before anything is written: may this order be paid the way it asks, on THIS storefront?
        // (a contract in TEST mode exists only for a request carrying its tester's pass: TestPass, 30 Dec 2026)
        $tester = TestPass::tester($request, $storefrontId);
        $refusal = $this->methods->refusal($storefrontId, $postedMethodId, $legacyMethod, $clientTotal, $tester);
        if ($refusal !== null) {
            return ['status' => 422, 'body' => ['error' => $refusal['code'], 'messages' => $refusal['messages']]];
        }
        $testBy = $this->methods->isTest($storefrontId, $postedMethodId, $tester) ? $tester : null;
        $paymentMethod = $legacyMethod === 'card' ? 'paymob' : $legacyMethod;

        /*
         * PICK UP IN STORE (2026-11-14): the switch, the store, the contact phone, a payment that suits a pickup and the
         * open pay-at-store limit are all checked HERE, before anything is written. A delivery may never name the
         * pay-at-store row.
         */
        $pickup = ($data['fulfilment'] ?? null) === 'pickup';
        $pickupPlan = null;
        if ($pickup) {
            $device = Wheel::hashOf(self::str($data['pickup_device'] ?? null));
            $pickupCart = $this->carts->find($userId, $guestToken);
            $prepared = $this->pickups->prepare($storefrontId, $data, $legacyMethod, $postedMethodId,
                $pickupCart === null ? [] : array_column($this->carts->lines($pickupCart), 'product_id'), $device);
            if (isset($prepared['refusal'])) {
                return $prepared['refusal'];
            }
            // the hidden field no person sees: filled, the order is refused with the page's general message
            if ($prepared['pay_at_store'] && ($data['pickup_website'] ?? null) !== null) {
                return ['status' => 422, 'body' => ['error' => 'order_failed']];
            }
            $pickupPlan = $prepared;
            $addressId = null;
        } elseif ($this->methods->methodOf($storefrontId, $postedMethodId) === OfflineProvider::STORE) {
            $u = CheckoutMethods::unavailable();

            return ['status' => 422, 'body' => ['error' => $u['code'], 'messages' => $u['messages']]];
        }

        $cart = $this->carts->find($userId, $guestToken);
        /*
         * An OFFER in the cart stops the checkout rather than being dropped from it (2026-10-21).
         *
         * `lines()` returns product rows only, because v2 has no offer in its cart. Without this check a
         * MIXED cart would have been checked out with its product lines and WITHOUT the offer, uncharged —
         * a line lost in silence at the moment money is taken, which is the one place silence is
         * unaffordable. Nothing can reach it today (production holds no offers at all), and selling offers
         * on v2 is slice 6's work; until then the honest answer is a refusal the shopper can act on.
         *
         * It is tested BEFORE the empty check on purpose: a cart holding nothing but an offer has no v2
         * lines, so `cart_empty` would otherwise answer a shopper who can plainly see something in it.
         */
        $blocked = $cart === null ? 0 : $this->carts->offerLines($cart);
        if ($blocked > 0) {
            return ['status' => 422, 'body' => ['error' => 'offer_in_cart', 'lines' => $blocked]];
        }
        $cartLines = $cart === null ? [] : $this->carts->lines($cart);
        if ($cart === null || $cartLines === []) {
            return ['status' => 422, 'body' => ['error' => 'cart_empty']];
        }

        // Every line re-checked and re-priced on the server, from the cart — never from the body.
        $priced = [];
        $subtotal = 0.0;
        foreach ($cartLines as $line) {
            $check = $this->carts->check($line['product_id'], $line['variant_id'], $line['bucket'], $line['quantity']);
            if ($check['refusal'] !== null) {
                return ['status' => 422, 'body' => ['error' => 'line_unavailable', 'line' => $line['id'], 'reason' => $check['refusal']]];
            }
            $lineTotal = round($check['price'] * $line['quantity'], 2);
            $priced[] = [
                'product_id' => $line['product_id'],
                'variant_id' => $line['variant_id'],
                'offer_id' => null,
                'quantity' => $line['quantity'],
                'type_stock' => $check['bucket'],
                'color_band' => null,
                'color_dial' => null,
                'cart_item_id' => $line['id'],
                'piece_price' => number_format($check['price'], 2, '.', ''),
                'total_price' => number_format($lineTotal, 2, '.', ''),
            ];
            $subtotal += $lineTotal;
        }
        $subtotal = round($subtotal, 2);
        /*
         * CART ADD-ONS (2026-11-29, CartAddons): the ones this cart ticked that are active on this shop NOW, at
         * today's prices, read from the cart's own rows - never from the body. Each is a fee line of its own: not in
         * `$subtotal` (free shipping and every promotion are decided on the goods), and added to the total AFTER the
         * discount, so a code can take the goods and the delivery to zero and never the add-ons.
         */
        $addons = CartAddons::chosen($storefrontId, Row::int($cart, 'id'));
        $addonTotal = CartAddons::total($addons);

        $gifts = [];
        $outer = DB::transactionLevel();
        DB::beginTransaction();
        try {
            // The shopper's own unpaid card orders on this storefront give their units back first (as on compat).
            $this->unpaid->supersedeFor($userId, $userId === null ? $guestToken : null, $storefrontId);

            if ($pickupPlan === null && $addressId === null) {
                $addressId = $this->createAddress($userId, $guestToken, $data);
            }
            // free shipping over the storefront's threshold (FreeShipping): waived BEFORE the guard, on the goods at
            // the prices charged — the storefront shows and sends the same number. A PICKUP order has no delivery at all.
            $freeOver = FreeShipping::threshold($storefrontId);
            $waived = $pickupPlan === null && FreeShipping::applies($freeOver, $subtotal);
            $shipping = $pickupPlan !== null || $waived || $addressId === null ? 0.0 : $this->shippingCost($addressId);
            $goodsTotal = round($subtotal + $shipping, 2);
            $serverTotal = round($goodsTotal + $addonTotal, 2);
            if (abs($clientTotal - $serverTotal) > 0.01) {
                self::unwindTo($outer);

                return ['status' => 422, 'body' => ['error' => 'total_mismatch', 'server_total' => $serverTotal]];
            }

            $coupon = self::str($data['coupon'] ?? null);
            $promotion = $this->evaluatePromotions($storefrontId, $priced, $subtotal, $shipping, $paymentMethod, $coupon,
                PromotionDiscounts::customerKeys($userId, self::str($data['guest_email'] ?? null),
                    self::str($data['guest_phone'] ?? null) ?? self::str($data['phone'] ?? null)), $pickupPlan !== null);
            if ($coupon !== null && ($promotion->coupon['status'] ?? null) !== CouponStatus::APPLIED) {
                /*
                 * A typed code that does not apply STOPS the order (M1u): the shopper was shown a discount in the
                 * cart, so placing the order without it would charge more than they agreed to. Nothing is written;
                 * the page shows the sentence and takes the code off.
                 */
                self::unwindTo($outer);

                return ['status' => 422, 'body' => ['error' => 'coupon', 'status' => $promotion->coupon['status'] ?? CouponStatus::INVALID,
                    'messages' => $promotion->coupon['messages'] ?? CouponStatus::messages(CouponStatus::INVALID)]];
            }
            if ($promotion->discount > 0.0) {
                // the discount comes off the goods and the delivery only; the add-ons are added back whole
                $serverTotal = round(max(0.0, $goodsTotal - $promotion->discount) + $addonTotal, 2);
            }

            // THE GIFT OFFER (one per eligible watch, 30 Dec 2026): decided here from the order's own lines, never from the body.
            // A discount code on the order: the code stays, no gift. Not owed: no gift line. Owed but sold out: said once for
            // that watch, its choice forgotten, and the next press goes through with the others.
            $gift = CartGift::forOrder($storefrontId, Row::int($cart, 'id'), self::giftLines($priced), $promotion->rewards !== [], $coupon !== null);
            if ($gift['sold_out'] !== []) {
                self::unwindTo($outer);

                return self::giftSoldOut(Row::int($cart, 'id'), $gift['sold_out'], $gift['gifts'] !== []);
            }
            $gifts = $gift['gifts'];

            // THE order writer, unchanged, with the path's storefront.
            $writer = new CompatCheckout(new CompatCart($storefrontId), $this->inventory, $storefrontId);
            $orderId = $writer->placeOrder(
                $userId,
                $guestToken,
                $addressId,
                $serverTotal,
                $paymentMethod,
                self::str($data['note'] ?? null),
                self::str($data['guest_name'] ?? null),
                self::str($data['guest_email'] ?? null),
                $pickupPlan !== null ? $pickupPlan['phone'] : (self::str($data['guest_phone'] ?? null) ?? self::str($data['phone'] ?? null)),
                $priced,
                $promotion,
                $pickupPlan !== null ? 'pickup' : 'delivery',
                $gifts,
            );
            if ($testBy !== null) {
                TestOrders::mark($orderId, $testBy);
            }
            CartGift::record($orderId, $gifts);
            if ($pickupPlan !== null) {
                $this->pickups->record($orderId, $storefrontId, $pickupPlan['store'], $pickupPlan['settings'], $priced,
                    $pickupPlan['phone'], $pickupPlan['pay_at_store']);
                if ($pickupPlan['pay_at_store']) {
                    // it waits for the team's call (29 Dec 2026, PickupChecks); a pickup paid online does not
                    PickupChecks::open($orderId, $storefrontId, $pickupPlan['settings'], Wheel::phoneKey($pickupPlan['phone']),
                        self::str($data['guest_name'] ?? null) ?? self::nameOf($userId), $pickupPlan['phone'], [
                            'ip_hash' => Wheel::hashOf($request->ip()), 'device_hash' => $device,
                            'fill_seconds' => PickupFormStamp::age($storefrontId, self::str($data['pickup_stamp'] ?? null)),
                        ]);
                }
            }
            PromotionDiscounts::record($orderId, $promotion);
            // the order's own copy of each add-on (name and price as they are now): what every screen and e-mail reads
            CartAddons::record($orderId, $addons);
            if ($waived) {
                // the order says WHY its delivery was free, so OrderTotals shows "free", not an unexplained gap
                DB::table('orders')->where('id', $orderId)->update(['free_shipping_over' => $freeOver]);
            }
            if ($testBy === null) {
                MetaConversions::recordSignals($orderId, $request);
                // TikTok's CompletePayment (2026-11-28): a cash order's now, a card order's waiting for its payment
                app(TikTokEvents::class)->orderPlaced($orderId, $request, $paymentMethod);
            }
            $this->carts->clear($cart);

            DB::commit();
        } catch (InsufficientStock|InsufficientOfferStock $e) {
            self::unwindTo($outer);
            if ($e instanceof InsufficientStock && in_array($e->productId, array_column($gifts, 'productId'), true)) {
                // another order took the last one between the check and the reservation: the shelf is read once more, and
                // only the watches it no longer reaches lose their perfume
                $short = CartGift::forOrder($storefrontId, Row::int($cart, 'id'), self::giftLines($priced), false, false)['sold_out'];
                if ($short === []) {
                    // back on the shelf in the meantime, or taken by an order that is not finished: the last of them goes,
                    // so the next press never meets the same answer
                    $last = array_values(array_filter($gifts, static fn (GiftLine $g): bool => $g->productId === $e->productId));
                    $last = $last[count($last) - 1];
                    $short = [['item_id' => Val::int($priced[$last->line], 'cart_item_id'), 'unit' => $last->unit, 'product_id' => $last->productId]];
                }

                return self::giftSoldOut(Row::int($cart, 'id'), $short, count($gifts) > count($short));
            }

            return ['status' => 422, 'body' => ['error' => 'insufficient_stock', 'product_id' => $e instanceof InsufficientStock ? $e->productId : null]];
        } catch (Throwable $e) {
            self::unwindTo($outer);
            /*
             * TWO ORDERS AT THE SAME INSTANT (29 Dec 2026, OrderNumberClash): the other one took the number. This attempt
             * is rolled back whole by the line above, and no payment, e-mail or event has left yet (all of them come after
             * the commit), so the order is placed ONCE more from the top: cart, prices, stock and gift read again, and a new
             * number by the normal path. That exact clash only, and never a second time.
             */
            if (! $again && OrderNumberClash::is($e)) {
                Log::notice('order number clash: placing the order once more', ['storefront_id' => $storefrontId]);

                return $this->placeOne($request, $userId, $guestToken, $postedAddressId, $data, again: true);
            }
            Log::error($e);

            return ['status' => 500, 'body' => ['error' => 'server_error', 'ref' => (string) Str::uuid()]];
        }

        // After the commit, as on compat: the attempt's skipped promotions, the e-mail, the payment.
        $this->skips->record($promotion->skipped, $storefrontId);
        if (in_array($paymentMethod, ['cash', 'whatsapp'], true)) {
            $this->mailer->placedNow($orderId, notifyCustomer: $paymentMethod === 'cash');
        }
        $order = $writer->order($orderId);
        $body = [
            'order_number' => $writer->orderNumber($orderId),
            'status' => $order === null ? null : Row::str($order, 'status'),
            'total' => $order === null ? $serverTotal : (float) Row::money($order, 'total_price_for_order'),
            'payment_method' => $paymentMethod,
            'fulfilment' => $pickupPlan !== null ? 'pickup' : 'delivery',
            // each add-on the order was charged for, for the confirmation page (already inside `total`)
            'addons' => array_map(fn (array $a): array => ['name' => $a['name'], 'price' => $a['price']], $addons),
            // the free perfumes the order carries, for the confirmation page (already order lines, at price 0); `gift` alone
            // is what a page of the release before reads
            'gift' => $gifts === [] ? null : ['product_id' => $gifts[0]->productId],
            'gifts' => self::giftsNamed($gifts),
        ];
        if ($pickupPlan !== null) {
            // what the confirmation shows: the store, the code, the ready window, how it is paid
            $body['pickup'] = PickupCheckout::facts($orderId);
        }
        if ($paymentMethod === 'paymob') {
            return $this->startPayment($request, $storefrontId, $orderId, $addressId, $postedMethodId ?? $legacyMethod, $body, self::str($data['language'] ?? null));
        }

        return ['status' => 201, 'body' => ['data' => $body]];
    }

    /**
     * A card order: start the payment through THIS storefront's own contract. No live contract (it went dark
     * between `refusal()` and here) or a provider refusal → the order is cancelled and its stock released, as on
     * compat — never another storefront's account.
     *
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function startPayment(Request $request, int $storefrontId, int $orderId, ?int $addressId, string $postedMethod, array $body, ?string $language): array
    {
        try {
            $started = $this->initiator->initiate(
                $request,
                $storefrontId,
                app()->getLocale(),
                $postedMethod,
                $orderId,
                is_string($body['order_number']) ? $body['order_number'] : '',
                is_numeric($body['total']) ? (float) $body['total'] : 0.0,
                $this->billing($orderId, $addressId),
                $language,
            );
            if ($started !== null && $started->ok && $started->checkoutUrl !== null) {
                return ['status' => 201, 'body' => ['data' => $body + ['redirect_url' => $started->checkoutUrl]]];
            }
            // written down first (2026-12-04): the log, the payments log and an attempt row with the provider's answer
            StartFailure::record($orderId, $storefrontId, $started);
            $this->cancelAndRelease($orderId, $storefrontId);

            return ['status' => 422, 'body' => ['error' => 'payment_not_started', 'order_number' => $body['order_number'], 'provider' => $started?->failureReason]];
        } catch (Throwable $e) {
            Log::error($e);
            StartFailure::record($orderId, $storefrontId, null, $e);
            $this->cancelAndRelease($orderId, $storefrontId);

            return ['status' => 422, 'body' => ['error' => 'payment_not_started', 'order_number' => $body['order_number']]];
        }
    }

    private function cancelAndRelease(int $orderId, int $storefrontId): void
    {
        // the note says WHY on the stock movements and the order's history (it was empty until 2026-12-04)
        $movements = $this->inventory->releaseOrder($orderId, 'payment_failed', Actor::system(), $storefrontId, StartFailure::NOTE);
        DB::table('orders')->where('id', $orderId)->update(['status' => 'cancelled', 'updated_at' => now()]);
        StartFailure::logCancel($orderId, $storefrontId, count($movements));
        // a pickup whose card payment never started closes its reservation too (2026-11-14)
        PickupLifecycle::closeForCancelledOrder($orderId);
    }

    /**
     * The order's lines as the gift offer reads them, at the price charged for one unit.
     *
     * @param  list<array<string, mixed>>  $priced
     * @return list<array{item_id: int, product_id: int, variant_id: int|null, bucket: string, quantity: int, unit: float}>
     */
    private static function giftLines(array $priced): array
    {
        $out = [];
        foreach ($priced as $line) {
            $out[] = ['item_id' => Val::int($line, 'cart_item_id'), 'product_id' => Val::int($line, 'product_id'), 'variant_id' => Val::nint($line, 'variant_id'), 'bucket' => Val::str($line, 'type_stock'),
                'quantity' => Val::int($line, 'quantity'), 'unit' => (float) Val::str($line, 'piece_price')];
        }

        return $out;
    }

    /**
     * @param  list<GiftLine>  $gifts
     * @return list<array{product_id: int, title: array{en: string|null, ar: string|null}}>
     */
    private static function giftsNamed(array $gifts): array
    {
        $titles = $gifts === [] ? [] : CartGift::titles(array_values(array_unique(array_column($gifts, 'productId'))));

        return array_map(static fn (GiftLine $gift): array => ['product_id' => $gift->productId, 'title' => $titles[$gift->productId] ?? ['en' => null, 'ar' => null]], $gifts);
    }

    private static function nameOf(?int $userId): ?string
    {
        $raw = $userId === null ? null : DB::table('users')->where('id', $userId)->first(['first_name', 'last_name']);
        if (! is_object($raw)) {
            return null;
        }
        $user = Row::cast($raw);

        return trim((Row::nstr($user, 'first_name') ?? '').' '.(Row::nstr($user, 'last_name') ?? ''));
    }

    /**
     * @param  list<array{item_id: int, unit: int, product_id: int}>  $units  the watches whose perfume ran out
     * @param  bool  $others  the order has other gifts, and they stay
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function giftSoldOut(int $cartId, array $units, bool $others): array
    {
        CartGift::forgetUnits($cartId, $units);
        if ($others) {
            $titles = CartGift::titles(array_values(array_unique(array_column($units, 'product_id'))));
            $names = static fn (string $first, string $second): string => implode($first === 'ar' ? '، ' : ', ', array_filter(array_map(static fn (array $t): ?string => $t[$first] ?? $t[$second], $titles)));

            return ['status' => 422, 'body' => ['error' => 'gift_sold_out', 'messages' => [
                // i18n-exempt: customer text, both languages carried together
                'en' => 'One of your free perfumes has just run out ('.$names('en', 'ar').'). Choose another one in your cart, or place the order again: your other gifts stay.',
                'ar' => 'نفد للتو أحد عطورك الهدية ('.$names('ar', 'en').'). اختر عطرًا آخر من السلة، أو أكّد الطلب مرة أخرى: باقي هداياك كما هي.', // i18n-exempt: customer text
            ]]];
        }

        return ['status' => 422, 'body' => ['error' => 'gift_sold_out', 'messages' => [
            // i18n-exempt: customer text, both languages carried together
            'en' => 'The free perfume you chose has just run out. Choose another one in your cart, or place the order again without a gift.',
            'ar' => 'العطر الهدية اللي اخترته خلص للتو. اختر عطرًا آخر من السلة، أو أكّد الطلب مرة أخرى بدون هدية.', // i18n-exempt: customer text
        ]]];
    }

    /**
     * @param  list<array<string, mixed>>  $priced
     * @param  list<string>  $customerKeys  who is buying, for a promotion's per-customer limit (M1u)
     */
    private function evaluatePromotions(int $storefrontId, array $priced, float $subtotal, float $shipping, string $paymentMethod,
        ?string $coupon = null, array $customerKeys = [], bool $pickup = false): PromotionOutcome
    {
        $lines = [];
        foreach ($priced as $line) {
            $lines[] = new CartLine(
                productId: is_int($line['product_id']) ? $line['product_id'] : null,
                variantId: is_int($line['variant_id']) ? $line['variant_id'] : null,
                offerId: null,
                quantity: is_int($line['quantity']) ? $line['quantity'] : 0,
                unitPrice: is_string($line['piece_price']) ? (float) $line['piece_price'] : 0.0,
                typeStock: is_string($line['type_stock']) ? $line['type_stock'] : null,
            );
        }

        return $this->promotions->evaluate(new CartSnapshot(
            storefrontId: $storefrontId,
            lines: $lines,
            subtotal: $subtotal,
            shippingCost: $shipping,
            paymentMethod: $paymentMethod,
            code: $coupon,
            customerKeys: $customerKeys,
            pickup: $pickup,
        ));
    }

    /** The governorate's shipping cost for an address (the same statement compat uses). */
    private function shippingCost(int $addressId): float
    {
        $cost = DB::table('addresses')
            ->join('shipping_cities', 'shipping_cities.id', '=', 'addresses.shipping_city_id')
            ->where('addresses.id', $addressId)
            ->value('shipping_cities.shipping_cost');

        return round((float) (is_scalar($cost) ? $cost : 0), 2);
    }

    /**
     * A new address for this buyer (the same columns compat's account writes).
     *
     * @param  array<string, mixed>  $data
     */
    private function createAddress(?int $userId, ?string $guestToken, array $data): int
    {
        $phone = self::str($data['phone'] ?? null) ?? self::str($data['guest_phone'] ?? null) ?? '';

        return (int) DB::table('addresses')->insertGetId([
            'user_id' => $userId,
            'guest_token' => $userId !== null ? null : $guestToken,
            'shipping_city_id' => is_numeric($data['shipping_city_id'] ?? null) ? (int) $data['shipping_city_id'] : 0,
            'address_line' => trim(self::str($data['address_line'] ?? null) ?? ''),
            'phone_number_one' => trim($phone),
            'phone_number_two' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Who is paying, for the provider's page — from the ORDER that now exists (`OrderCustomer`, the one definition
     * the dashboard and the e-mails use), with the placeholders the provider requires for a blank field.
     *
     * @return array<string, string>
     */
    private function billing(int $orderId, ?int $addressId): array
    {
        $customer = OrderCustomer::of($orderId);
        $parts = explode(' ', $customer->name ?? 'Guest User', 2);
        $address = $addressId === null ? null : DB::table('addresses')->where('id', $addressId)->first();
        // a PICKUP order (2026-11-14) has no address: the provider's record names the store it is collected from
        $pickup = $addressId === null ? PickupCheckout::facts($orderId) : null;
        /*
         * The governorate's English name, exactly as compat's `billingData()` sends it (2026-10-21, the
         * per-method parity check before Watchizer's checkout moved). This sent 'Cairo' for every order — the
         * ONE argument of the intention that differed between the two paths. Informational to Paymob (not in
         * the HMAC, not in the routing), but a merchant's transaction record should not say Cairo for Alexandria.
         */
        $city = 'Cairo';
        if ($address !== null) {
            $name = DB::connection('legacy')->table('shipping_city_translations')
                ->where('shipping_city_id', Row::int(Row::cast($address), 'shipping_city_id'))
                ->where('locale', 'en')->value('city_name');
            if (is_string($name) && $name !== '') {
                $city = $name;
            }
        }

        return [
            'first_name' => $parts[0] !== '' ? $parts[0] : 'Guest',
            'last_name' => $parts[1] ?? 'User',
            'street' => $address === null ? ($pickup !== null ? 'Pickup: '.$pickup['store']['name']['en'] : 'N/A') : (Row::nstr(Row::cast($address), 'address_line') ?? 'N/A'),
            'phone_number' => $customer->phone ?? '01000000000',
            'city' => $city,
            'country' => 'Egypt',
            'email' => $customer->email ?? 'guest@example.com',
        ];
    }

    /** Roll back to the level found, and no further (compat's `unwindTo`, 2026-10-05). */
    private static function unwindTo(int $outer): void
    {
        while (DB::transactionLevel() > $outer) {
            DB::rollBack();
        }
    }

    private static function str(mixed $v): ?string
    {
        return is_scalar($v) && (string) $v !== '' ? (string) $v : null;
    }
}
