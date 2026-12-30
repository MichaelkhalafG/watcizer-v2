<?php

namespace App\Http\Controllers\V2;

use App\Domain\Addons\CartAddons;
use App\Domain\Gifts\CartGift;
use App\Domain\Analytics\TikTokEvents;
use App\Http\Controllers\Controller;
use App\Storefront\StorefrontCart;
use App\Support\Coerce;
use App\Support\LegacyJwt;
use App\Support\Val;
use App\Transform\Row;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The v2 cart of the storefront in the path (B7 step S1, round 5, 2026-10-18) — {@see StorefrontCart}.
 *
 *   GET    /api/v2/{storefront}/cart                the cart, re-priced and re-checked now
 *   POST   /api/v2/{storefront}/cart/items          {product_id, variant_id?, bucket?, quantity} — sets that line
 *   PATCH  /api/v2/{storefront}/cart/items/{item}   {quantity}
 *   DELETE /api/v2/{storefront}/cart/items/{item}
 *
 * The shopper is found the way compat finds them (`CompatGuestCart`): a valid bearer token names a signed-in
 * customer; otherwise the `X-Guest-Token` header names a guest cart, and the first add mints one (a UUID, echoed
 * back on the response). An invalid or expired token falls through to the guest — as on compat, so an expired
 * session keeps its cart. Nothing here is cached, by anybody: `private, max-age=0` (one shopper's cart must never
 * be served to another — the reason compat's cart routes sit in their own group).
 *
 * Refusals are 422 with a stable code (`error`) the storefront can word in either language; a line id that is not
 * in THIS shopper's cart on THIS storefront is a 404.
 */
class CartController extends Controller
{
    public const HEADER = 'X-Guest-Token';

    public function __construct(private readonly TikTokEvents $tiktok) {}

    public function show(Request $request, StorefrontCart $carts): JsonResponse
    {
        [$userId, $token] = $this->identity($request);

        return $this->respond($carts->payload($carts->find($userId, $token), self::coupon($request), $userId, self::phone($request), self::pickup($request)), $userId === null ? $token : null);
    }

    public function store(Request $request, StorefrontCart $carts): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'product_id' => 'required|integer|min:1',
            'variant_id' => 'nullable|integer|min:1',
            'bucket' => 'nullable|in:'.implode(',', StorefrontCart::BUCKETS),
            'quantity' => 'required|integer|min:1|max:'.StorefrontCart::MAX_QUANTITY,
        ])->validate();
        $productId = Val::int($data, 'product_id');
        $variantId = Val::nint($data, 'variant_id');
        $bucket = Val::nstr($data, 'bucket');
        $quantity = Val::int($data, 'quantity');

        [$userId, $token] = $this->identity($request);
        $check = $carts->check($productId, $variantId, $bucket, $quantity);
        if ($check['refusal'] !== null) {
            return $this->refuse($check['refusal'], $userId === null ? $token : null);
        }
        $token ??= (string) Str::uuid();
        $cart = $carts->resolve($userId, $token);
        $cartId = Row::int($cart, 'id');
        // TikTok's AddToCart (2026-11-28): the delta the server confirms, so the line's quantity before the write
        $before = TikTokEvents::enabled() ? TikTokEvents::lineQuantity($cartId, $productId, $variantId, $check['bucket']) : 0;
        $refusal = $carts->set($cart, $productId, $variantId, $check['bucket'], $quantity);
        if ($refusal !== null) {
            return $this->refuse($refusal, $userId === null ? $token : null);
        }
        $this->tiktok->addedToCart($request, Row::int($cart, 'storefront_id'), $cartId, $productId, $variantId, $check['bucket'], $before);

        return $this->respond($carts->payload($cart, self::coupon($request), $userId, self::phone($request), self::pickup($request)), $userId === null ? $token : null);
    }

    public function update(Request $request, StorefrontCart $carts, int $item): JsonResponse
    {
        $data = Validator::make($request->all(), ['quantity' => 'required|integer|min:1|max:'.StorefrontCart::MAX_QUANTITY])->validate();
        [$userId, $token] = $this->identity($request);
        $cart = $carts->find($userId, $token);
        if ($cart === null) {
            return $this->refuse('not_found', $userId === null ? $token : null);
        }
        $line = TikTokEvents::enabled() ? DB::table('cart_items')->where('id', $item)->where('cart_id', Row::int($cart, 'id'))->first(['product_id', 'variant_id', 'type_stock', 'quantity']) : null;
        $refusal = $carts->update($cart, $item, Val::int($data, 'quantity'));
        if ($refusal !== null) {
            return $this->refuse($refusal, $userId === null ? $token : null);
        }
        if ($line !== null) {
            $this->tiktok->addedToCart($request, Row::int($cart, 'storefront_id'), Row::int($cart, 'id'), Row::int($line, 'product_id'),
                Row::nint($line, 'variant_id'), Row::nstr($line, 'type_stock') ?? 'Express', Row::int($line, 'quantity'));
        }

        return $this->respond($carts->payload($cart, self::coupon($request), $userId, self::phone($request), self::pickup($request)), $userId === null ? $token : null);
    }

    public function destroy(Request $request, StorefrontCart $carts, int $item): JsonResponse
    {
        [$userId, $token] = $this->identity($request);
        $cart = $carts->find($userId, $token);
        if ($cart === null || ! $carts->remove($cart, $item)) {
            return $this->refuse('not_found', $userId === null ? $token : null);
        }

        return $this->respond($carts->payload($cart, self::coupon($request), $userId, self::phone($request), self::pickup($request)), $userId === null ? $token : null);
    }

    /**
     * `PUT /api/v2/{storefront}/cart/addons/{addon}` (2026-11-29): tick or untick one cart add-on, body `{on: bool}`.
     * Only on a cart that has a line (`cart_empty` otherwise) and only an add-on that is active on this shop
     * (`addon_unavailable`). Answers the cart, as every cart write does.
     */
    public function addon(Request $request, StorefrontCart $carts, int $addon): JsonResponse
    {
        $data = Validator::make($request->all(), ['on' => 'required|boolean'])->validate();
        [$userId, $token] = $this->identity($request);
        $cart = $carts->find($userId, $token);
        if ($cart === null || $carts->lines($cart) === []) {
            return $this->refuse('cart_empty', $userId === null ? $token : null);
        }
        if (! CartAddons::choose(Row::int($cart, 'storefront_id'), Row::int($cart, 'id'), $addon, filter_var($data['on'] ?? false, FILTER_VALIDATE_BOOLEAN))) {
            return $this->refuse('addon_unavailable', $userId === null ? $token : null);
        }

        return $this->respond($carts->payload($cart, self::coupon($request), $userId, self::phone($request), self::pickup($request)), $userId === null ? $token : null);
    }

    /**
     * PUT cart/gift - the free perfumes this cart wants, one per watch unit: {"choices": [{"item_id": 5, "unit": 1,
     * "product_id": 123}]}, replacing what was chosen; an empty list is none. A page of the release before sends one for the
     * cart ({"product_id": 123}, or null). What the cart is owed is decided on every read and again by the order.
     */
    public function gift(Request $request, StorefrontCart $carts): JsonResponse
    {
        $each = $request->has('choices');
        $data = Validator::make($request->all(), $each ? [
            'choices' => 'present|array|max:200',
            'choices.*.item_id' => 'required|integer|min:1',
            'choices.*.unit' => 'required|integer|min:1|max:'.StorefrontCart::MAX_QUANTITY,
            'choices.*.product_id' => 'required|integer|min:1',
        ] : ['product_id' => 'present|nullable|integer|min:1'])->validate();
        $choices = [];
        foreach ($each ? Coerce::arr($data['choices'] ?? null) : [] as $choice) {
            $choice = Coerce::arr($choice);
            $choices[] = ['item_id' => Val::int($choice, 'item_id'), 'unit' => Val::int($choice, 'unit'), 'product_id' => Val::int($choice, 'product_id')];
        }
        [$userId, $token] = $this->identity($request);
        $cart = $carts->find($userId, $token);
        if ($cart === null || $carts->lines($cart) === []) {
            return $this->refuse('cart_empty', $userId === null ? $token : null);
        }
        $done = $each
            ? CartGift::chooseEach(Row::int($cart, 'storefront_id'), Row::int($cart, 'id'), $choices)
            : CartGift::choose(Row::int($cart, 'storefront_id'), Row::int($cart, 'id'), Val::nint($data, 'product_id'));
        if (! $done) {
            return $this->refuse('gift_unavailable', $userId === null ? $token : null);
        }

        return $this->respond($carts->payload($cart, self::coupon($request), $userId, self::phone($request), self::pickup($request)), $userId === null ? $token : null);
    }

    /** @return array{0: ?int, 1: ?string} the signed-in customer's id, or the guest token (either may be absent) */
    private function identity(Request $request): array
    {
        $userId = LegacyJwt::userId($request);
        if ($userId !== null) {
            return [$userId, null];
        }
        $token = $request->header(self::HEADER);
        // A guest token is a UUID the server minted; anything else is not one of ours and is not looked up.
        $token = is_string($token) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $token) === 1 ? $token : null;

        return [null, $token];
    }

    /** @param  array<string, mixed>  $payload */
    private function respond(array $payload, ?string $guestToken): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, max-age=0, no-store'];
        if ($guestToken !== null) {
            $headers[self::HEADER] = $guestToken;
        }

        return response()->json(['data' => $payload], 200, $headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function refuse(string $code, ?string $guestToken): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, max-age=0, no-store'];
        if ($guestToken !== null) {
            $headers[self::HEADER] = $guestToken;
        }

        return response()->json(['error' => $code], $code === 'not_found' ? 404 : 422, $headers);
    }

    /** The coupon code the page is showing (`?coupon=`), for the cart's promotion preview (M1u). */
    private static function coupon(Request $request): ?string
    {
        $code = $request->query('coupon');

        return is_string($code) && trim($code) !== '' && strlen(trim($code)) <= 40 ? trim($code) : null;
    }

    /**
     * The phone the checkout page has typed so far (`?phone=`), for the preview alone (2026-11-07): a wheel code is
     * bound to the phone it was won with, and the checkout re-reads the cart with the number as it is typed so the
     * page can say "not this number" BEFORE the order is placed. Never stored, never logged; the order path reads
     * the phone from the order itself.
     */
    private static function phone(Request $request): ?string
    {
        $phone = $request->query('phone');

        return is_string($phone) && trim($phone) !== '' && strlen(trim($phone)) <= 24 ? trim($phone) : null;
    }

    /**
     * The checkout page has chosen PICK UP IN STORE (`?fulfilment=pickup`, 2026-11-14), for the preview alone: a typed
     * free-shipping code is then refused with its own sentence before the order is placed. The order path reads the
     * fulfilment from the order's own body.
     */
    private static function pickup(Request $request): bool
    {
        return $request->query('fulfilment') === 'pickup';
    }
}
