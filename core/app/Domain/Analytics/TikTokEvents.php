<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use App\Domain\Campaigns\CampaignPrices;
use App\Domain\Orders\OrderCustomer;
use App\Domain\Orders\TestOrders;
use App\Storefront\ContentIds;
use App\Storefront\ProductCards;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * TikTok Events API — each shop's server-side events (2026-11-28; RUN_2026-11-17.md, 28 Nov, item 2; per shop since the
 * Christmas release, 2026-11-29: one pixel and one token per shop, pair() below).
 *
 * ── Why server only ───────────────────────────────────────────────────────────────────────────
 * The TikTok browser pixel raised Watchizer's phone TBT from 440 to 830 ms (checkpoints/2026-11-28_tiktok), so no
 * TikTok script runs in the browser. The server can report only the moments a shopper's own request reaches core:
 *   CompletePayment  a CASH order at placement (where the browser fires its cash Purchase); a CARD order when the payment
 *                    callback records it paid (MetaConversions::purchase's two places). Never a failed or pending
 *                    payment. A card order's event is written at placement as `waiting` — the shopper's ip, user agent
 *                    and ttclid exist only in that request — and becomes `pending` when paid().
 *   AddToCart        the v2 cart's POST/PATCH, after the server confirms an INCREASE, with the delta (the browser
 *                    event's own rule, Frontend-next cartStore).
 *   ViewContent      the product page's own call (28 Nov, Michael's M2 (a)): Watchizer's pixels.js sends the product
 *   InitiateCheckout id, or the checkout's lines, to POST /api/v2/{storefront}/events with navigator.sendBeacon - never
 *                    awaited, nothing else added to the page. browserEvent() below: core prices the products itself (a
 *                    browser cannot set a value), refuses anything that is not a product on sale on Watchizer, and
 *                    queues ONE row per visitor, product(s) and half hour (the dedupe key), under a cap on the rows
 *                    waiting; the route has its own limiter per address and in all (`tiktok-events`).
 *
 * ── The discipline: MetaConversions', on its own channel ──────────────────────────────────────
 *  - QUEUED only, in the request (integration_outbox, channel `tiktok`), and never allowed to fail it: every queue is
 *    wrapped, a failure is logged. Nothing is SENT in a request: `tiktok:drain` sends what is due every minute, so
 *    TikTok being slow or down never delays a page, a cart or a payment callback.
 *  - ONE CompletePayment per order: `dedupe_key = tiktok:purchase:{order id}` whichever path got there; the event id
 *    is `purchase-{order number}`, Meta's, so a browser event added one day could deduplicate against it.
 *  - The customer data is Meta's and nothing more, in TikTok's fields: email, phone (E.164) and external_id hashed
 *    (trimmed, lower-cased, SHA-256) at QUEUE time, so the outbox never holds a raw e-mail or phone; ip, user agent and
 *    ttclid as they came. AddToCart, ViewContent and InitiateCheckout carry no customer data: the ip, the user agent
 *    and the ttclid only (Meta's browser events have no customer data either).
 *  - PER SHOP: a shop's events go only to its own pixel with its own token; a shop with no complete pair queues
 *    nothing - never another shop's pixel. Each queued event names its shop (SHOP_KEY, taken out before the send).
 *  - The test event code is applied at SEND time; a token TikTok rejects fails the row at once, naming the token.
 */
final class TikTokEvents
{
    public const CHANNEL = 'tiktok';

    public const EVENT_PURCHASE = 'order.complete_payment';

    public const EVENT_ADD_TO_CART = 'cart.add_to_cart';

    public const EVENT_VIEW_CONTENT = 'page.view_content';

    public const EVENT_INITIATE_CHECKOUT = 'checkout.initiate_checkout';

    /**
     * the browser's two events: the dedupe key's prefix and the outbox event of each
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const BROWSER_EVENTS = ['ViewContent' => ['vc', self::EVENT_VIEW_CONTENT], 'InitiateCheckout' => ['ic', self::EVENT_INITIATE_CHECKOUT]];

    /** a browser event repeated by the same visitor for the same product(s) within this many seconds is one row */
    public const BROWSER_WINDOW = 1800;

    /** at most this many lines, and this many of one product, in an InitiateCheckout */
    public const MAX_LINES = 20;

    public const MAX_QUANTITY = 10;

    /** past this many TikTok rows waiting to be sent (the drain stopped, or a flood), a browser event is dropped */
    public const BROWSER_QUEUE_CAP = 5000;

    /** the primary shop: its pair is the top-level token / pixel, and an order with no storefront stamped is its */
    public const PRIMARY = 'watchizer';

    /** the key a queued event carries its shop's code under; never sent to TikTok (a row without it is the primary's) */
    public const SHOP_KEY = '_shop';

    /** a card order's CompletePayment before its payment is confirmed: never sent from this state */
    public const WAITING = 'waiting';

    /** a waiting row older than this is never sent (an unpaid order has expired long before) */
    public const WAITING_DAYS = 7;

    /** Whether ANY shop has a complete pair (the drain's switch). */
    public static function enabled(): bool
    {
        foreach (self::codes() as $code) {
            if (self::pair($code) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The shops that can have a pair: the primary and every code under `services.tiktok_events.storefronts`.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        $codes = [self::PRIMARY];
        foreach (array_keys(config()->array('services.tiktok_events.storefronts', [])) as $code) {
            if (is_string($code) && $code !== '' && $code !== self::PRIMARY) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * ONE pixel and ONE token PER SHOP (Michael, 2026-11-29; MetaConversions::pair's rule): Watchizer's is the top-level
     * TIKTOK_EVENTS_TOKEN / TIKTOK_EVENTS_PIXEL_ID, another shop's is `services.tiktok_events.storefronts.<code>`
     * (TIKTOK_EVENTS_<CODE>_TOKEN / _PIXEL_ID in the core server's .env, never in the repository). A shop without a
     * complete pair sends nothing - never another shop's.
     *
     * @return array{token: string, pixel_id: string}|null
     */
    public static function pair(string $code): ?array
    {
        $cfg = $code === self::PRIMARY
            ? config()->array('services.tiktok_events')
            : Coerce::arr(config()->array('services.tiktok_events.storefronts', [])[$code] ?? null);
        $token = trim(Coerce::str($cfg['token'] ?? ''));
        $pixel = trim(Coerce::str($cfg['pixel_id'] ?? ''));

        return $token !== '' && $pixel !== '' ? ['token' => $token, 'pixel_id' => $pixel] : null;
    }

    /** the code of the shop with a complete pair behind this storefront id, or null: nothing is queued for it */
    public static function shopFor(int $storefrontId): ?string
    {
        if ($storefrontId < 1) {
            return null;
        }
        $code = Coerce::str(DB::table('storefronts')->where('id', $storefrontId)->value('code'));

        return $code !== '' && self::pair($code) !== null ? $code : null;
    }

    /** whether this storefront's events are reported (its own pair is complete) */
    public static function reportsFor(int $storefrontId): bool
    {
        return self::shopFor($storefrontId) !== null;
    }

    /** TikTok's click id from the request (the storefront sends what the landing URL carried); anything else: null */
    public static function ttclid(Request $request): ?string
    {
        $v = $request->input('ttclid');
        $v = is_string($v) ? trim($v) : '';

        return preg_match('/^[A-Za-z0-9._\-]{8,500}$/', $v) === 1 ? $v : null;
    }

    /**
     * An order was just written: a cash order's CompletePayment is queued now, a card order's waits for paid(). Call it
     * INSIDE the order transaction (it rolls back with the order). Never throws.
     */
    public function orderPlaced(int $orderId, Request $request, string $paymentMethod): void
    {
        try {
            if (! self::enabled() || ! in_array($paymentMethod, ['cash', 'paymob'], true)) {
                return;
            }
            $event = $this->completePaymentEvent($orderId, [
                'ip' => $request->ip(),
                'user_agent' => self::ua($request),
                'ttclid' => self::ttclid($request),
            ]);
            if ($event === null) {
                return;
            }
            $this->queue($event, 'tiktok:purchase:'.$orderId, self::EVENT_PURCHASE, 'order', $orderId, $paymentMethod === 'cash' ? 'pending' : self::WAITING);
        } catch (Throwable $e) {
            Log::warning('tiktok events: could not queue a placed order', ['order' => $orderId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A card payment was confirmed: the order's waiting CompletePayment becomes due, timed now. Without a waiting row
     * (an order placed before this code, or while the token was empty) the event is queued from the order's recorded
     * signals (ip, user agent; no ttclid). Call it INSIDE the payment transaction. Never throws.
     */
    public function paid(int $orderId): void
    {
        try {
            if (! self::enabled() || TestOrders::is($orderId)) {
                return;   // a TEST order is nobody's sale (30 Dec 2026)
            }
            $key = 'tiktok:purchase:'.$orderId;
            $row = DB::table('integration_outbox')->where('dedupe_key', $key)->first(['id', 'status', 'payload']);
            if ($row !== null) {
                $r = Row::cast($row);
                if (Row::str($r, 'status') !== self::WAITING) {
                    return;   // already due or sent: one CompletePayment per order
                }
                $event = Coerce::arr(json_decode(Row::str($r, 'payload'), true));
                $event['event_time'] = now()->getTimestamp();
                DB::table('integration_outbox')->where('id', Row::int($r, 'id'))->where('status', self::WAITING)->update([
                    'status' => 'pending', 'available_at' => now(),
                    'payload' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ]);

                return;
            }
            $signals = DB::table('core_order_signals')->where('order_id', $orderId)->first(['ip', 'user_agent']);
            $event = $this->completePaymentEvent($orderId, [
                'ip' => $signals === null ? null : Row::nstr($signals, 'ip'),
                'user_agent' => $signals === null ? null : Row::nstr($signals, 'user_agent'),
                'ttclid' => null,
            ]);
            if ($event !== null) {
                $this->queue($event, $key, self::EVENT_PURCHASE, 'order', $orderId, 'pending');
            }
        } catch (Throwable $e) {
            Log::warning('tiktok events: could not queue a paid order', ['order' => $orderId, 'error' => $e->getMessage()]);
        }
    }

    /** the quantity of one cart line before a write, for addedToCart() (null: no such line yet) */
    public static function lineQuantity(int $cartId, int $productId, ?int $variantId, string $bucket): int
    {
        $q = DB::table('cart_items')->where('cart_id', $cartId)->where('product_id', $productId)->where('type_stock', $bucket)->whereNull('offer_id');
        $variantId === null ? $q->whereNull('variant_id') : $q->where('variant_id', $variantId);

        return Coerce::int($q->value('quantity'));
    }

    /**
     * A cart write the server confirmed: an INCREASE is TikTok's AddToCart, with the delta (a decrease is nothing).
     * Never throws.
     */
    public function addedToCart(Request $request, int $storefrontId, int $cartId, int $productId, ?int $variantId, string $bucket, int $before): void
    {
        try {
            $shop = self::shopFor($storefrontId);
            if ($shop === null) {
                return;
            }
            $q = DB::table('cart_items')->where('cart_id', $cartId)->where('product_id', $productId)->where('type_stock', $bucket)->whereNull('offer_id');
            $variantId === null ? $q->whereNull('variant_id') : $q->where('variant_id', $variantId);
            $line = $q->first(['id', 'quantity', 'piece_price']);
            if ($line === null) {
                return;
            }
            $line = Row::cast($line);
            $added = Row::int($line, 'quantity') - $before;
            if ($added < 1) {
                return;
            }
            $price = (float) Row::str($line, 'piece_price');
            $id = Str::uuid()->toString();
            $user = array_filter(['ip' => $request->ip(), 'user_agent' => self::ua($request), 'ttclid' => self::ttclid($request)], fn (?string $v): bool => $v !== null && $v !== '');
            $event = [
                self::SHOP_KEY => $shop,
                'event' => 'AddToCart',
                'event_time' => now()->getTimestamp(),
                'event_id' => 'atc-'.$id,
                'user' => $user,
                'properties' => [
                    'currency' => self::currency($storefrontId),
                    'value' => round($price * $added, 2),
                    'content_type' => 'product',
                    'contents' => [['content_id' => ContentIds::of($storefrontId, $productId), 'quantity' => $added, 'price' => $price]],
                ],
                'page' => ['url' => self::pageUrl($request, $storefrontId)],
            ];
            $this->queue($event, 'tiktok:atc:'.$id, self::EVENT_ADD_TO_CART, 'cart', $cartId, 'pending');
        } catch (Throwable $e) {
            Log::warning('tiktok events: could not queue an add to cart', ['cart' => $cartId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A browser event (POST /api/v2/{storefront}/events): ViewContent of one product, or InitiateCheckout of up to
     * MAX_LINES lines. The body as the page sent it; anything that is not exactly that shape, a product that is not on
     * sale on this storefront, another storefront, no user agent, no token, or a full queue: nothing is queued. Core
     * prices every line itself (the campaign price when one applies, else the valid sale, else the price). Returns
     * whether a NEW row was written. Never throws.
     *
     * @param  array<array-key, mixed>  $body
     */
    public function browserEvent(Request $request, int $storefrontId, array $body): bool
    {
        try {
            $name = $body['event'] ?? null;
            $shop = is_string($name) && isset(self::BROWSER_EVENTS[$name]) ? self::shopFor($storefrontId) : null;
            if (! is_string($name) || $shop === null) {
                return false;
            }
            $lines = $name === 'ViewContent' ? [['product_id' => $body['product_id'] ?? null, 'quantity' => 1]] : $body['lines'] ?? null;
            if (! is_array($lines) || $lines === [] || count($lines) > self::MAX_LINES) {
                return false;
            }
            $wanted = [];
            foreach ($lines as $line) {
                $pid = is_array($line) ? $line['product_id'] ?? null : null;
                $qty = is_array($line) ? $line['quantity'] ?? null : null;
                if (! is_int($pid) || $pid < 1 || ! is_int($qty) || $qty < 1 || $qty > self::MAX_QUANTITY) {
                    return false;
                }
                $wanted[$pid] = min(self::MAX_QUANTITY, ($wanted[$pid] ?? 0) + $qty);
            }
            $ua = self::ua($request);
            if ($ua === null) {
                return false;
            }
            $rows = ProductCards::visibleOn(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id'), $storefrontId)
                ->whereIn('sp.product_id', array_keys($wanted))->orderBy('sp.product_id')
                ->get(['sp.product_id', 'sp.effective_price', 'sp.effective_sale_price']);
            if ($rows->count() !== count($wanted)) {
                return false;                                   // a product that is not on sale here
            }
            if (DB::table('integration_outbox')->where('channel', self::CHANNEL)->where('status', 'pending')->count() >= self::BROWSER_QUEUE_CAP) {
                Log::warning('tiktok events: the queue is full - a browser event was dropped', ['event' => $name]);

                return false;
            }
            ksort($wanted);
            $ids = ContentIds::map($storefrontId, array_keys($wanted));
            $contents = [];
            $value = 0.0;
            foreach ($rows as $row) {
                $r = Row::cast($row);
                $pid = Row::int($r, 'product_id');
                $price = Row::str($r, 'effective_price');
                $sale = CampaignPrices::saleFor($storefrontId, $pid, $price, Row::nstr($r, 'effective_sale_price'))['sale'];
                $unit = round(CampaignPrices::current((float) $price, $sale === null ? null : (float) $sale), 2);
                $contents[] = ['content_id' => $ids[$pid] ?? (string) $pid, 'quantity' => $wanted[$pid], 'price' => $unit];
                $value += $unit * $wanted[$pid];
            }
            [$prefix, $outboxEvent] = self::BROWSER_EVENTS[$name];
            $visitor = hash('sha256', ($request->ip() ?? '').'|'.$ua);
            $window = intdiv(now()->getTimestamp(), self::BROWSER_WINDOW);
            $key = 'tiktok:'.$prefix.':'.substr(hash('sha256', $visitor.'|'.json_encode($wanted, JSON_THROW_ON_ERROR).'|'.$window), 0, 48);
            $ttclid = $body['ttclid'] ?? null;
            $user = array_filter([
                'ip' => $request->ip(),
                'user_agent' => $ua,
                'ttclid' => is_string($ttclid) && preg_match('/^[A-Za-z0-9._\-]{8,500}$/', $ttclid) === 1 ? $ttclid : null,
            ], fn (?string $v): bool => $v !== null && $v !== '');
            $event = [
                self::SHOP_KEY => $shop,
                'event' => $name,
                'event_time' => now()->getTimestamp(),
                'event_id' => $prefix.'-'.Str::uuid()->toString(),
                'user' => $user,
                'properties' => [
                    'currency' => self::currency($storefrontId),
                    'value' => round($value, 2),
                    'content_type' => 'product',
                    'contents' => $contents,
                ],
                'page' => ['url' => self::browserPageUrl($body['path'] ?? null, $storefrontId)],
            ];
            if (DB::table('integration_outbox')->where('dedupe_key', $key)->exists()) {
                return false;                                   // this visitor's same event of this half hour: one row
            }
            $this->queue($event, $key, $outboxEvent, 'storefront', $storefrontId, 'pending');

            return true;
        } catch (Throwable $e) {
            Log::warning('tiktok events: could not queue a browser event', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Send every due pending row (the cron's job). Rows left `sending` longer than 10 minutes — a process killed
     * mid-send — go back to `pending` first; a `waiting` row older than WAITING_DAYS is skipped (never paid).
     *
     * @return array{sent: int, not_sent: int}
     */
    public function drain(int $limit = 100): array
    {
        DB::table('integration_outbox')->where('channel', self::CHANNEL)->where('status', 'sending')
            ->where('available_at', '<', now()->subMinutes(10))->update(['status' => 'pending']);
        DB::table('integration_outbox')->where('channel', self::CHANNEL)->where('status', self::WAITING)
            ->where('created_at', '<', now()->subDays(self::WAITING_DAYS))
            ->update(['status' => 'skipped', 'processed_at' => now(), 'last_error' => 'the card payment was never confirmed']);
        $sent = 0;
        $notSent = 0;
        foreach (DB::table('integration_outbox')->where('channel', self::CHANNEL)->where('status', 'pending')
            ->where('available_at', '<=', now())->orderBy('id')->limit($limit)->pluck('id') as $id) {
            $this->deliver(Coerce::int($id)) ? $sent++ : $notSent++;
        }

        return ['sent' => $sent, 'not_sent' => $notSent];
    }

    /** Claim one pending, due row and send it. Never throws. */
    public function deliver(int $id): bool
    {
        $claimed = DB::table('integration_outbox')->where('id', $id)->where('channel', self::CHANNEL)->where('status', 'pending')
            ->where('available_at', '<=', now())
            ->update(['status' => 'sending', 'attempts' => DB::raw('attempts + 1'), 'available_at' => now()]);
        if ($claimed === 0) {
            return false;
        }
        $row = DB::table('integration_outbox')->where('id', $id)->first(['payload', 'attempts']);
        $event = $row === null ? [] : Coerce::arr(json_decode(Row::str(Row::cast($row), 'payload'), true));
        $attempts = $row === null ? 1 : Row::int(Row::cast($row), 'attempts');
        // the row's own shop (a row queued before the events were per shop names none: the primary's)
        $shop = Coerce::str($event[self::SHOP_KEY] ?? '') ?: self::PRIMARY;
        $result = $this->send($event, $shop);
        if ($result['ok']) {
            DB::table('integration_outbox')->where('id', $id)->update(['status' => 'sent', 'processed_at' => now(), 'last_error' => null]);

            return true;
        }
        $ladder = array_values(array_map(fn (mixed $v): int => Coerce::int($v), config()->array('services.tiktok_events.backoff_minutes')));
        $final = $result['token_rejected'] || $attempts >= count($ladder) + 1;
        DB::table('integration_outbox')->where('id', $id)->update([
            'status' => $final ? 'failed' : 'pending',
            'available_at' => $final ? now() : now()->addMinutes($ladder[max(0, min($attempts - 1, count($ladder) - 1))] ?? 60),
            'processed_at' => $final ? now() : null,
            'last_error' => mb_substr($result['error'] ?? 'unknown', 0, 2000),
        ]);
        Log::warning('tiktok events: send not accepted', ['outbox_id' => $id, 'attempts' => $attempts, 'final' => $final, 'error' => $result['error']]);

        return false;
    }

    /**
     * POST one event to TikTok and say plainly what happened.
     *
     * @param  array<array-key, mixed>  $event
     * @return array{ok: bool, status: int, token_rejected: bool, error: ?string, body: array<array-key, mixed>}
     */
    public function send(array $event, string $shop = self::PRIMARY): array
    {
        $cfg = config()->array('services.tiktok_events');
        $pair = self::pair($shop);
        if ($pair === null) {
            return ['ok' => false, 'status' => 0, 'token_rejected' => true, 'error' => "no TikTok Events API token / pixel for {$shop} — not sent", 'body' => []];
        }
        unset($event[self::SHOP_KEY]);
        $body = ['event_source' => 'web', 'event_source_id' => $pair['pixel_id'], 'data' => [$event]];
        $test = trim(Coerce::str($cfg['test_event_code'] ?? ''));
        if ($test !== '') {
            $body['test_event_code'] = $test;
        }
        try {
            $response = Http::asJson()->withHeaders(['Access-Token' => $pair['token']])
                ->timeout(Coerce::int($cfg['timeout'] ?? 10))->post(Coerce::str($cfg['endpoint'] ?? ''), $body);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => 0, 'token_rejected' => false, 'error' => 'could not reach TikTok: '.$e->getMessage(), 'body' => []];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'token_rejected' => false, 'error' => $e::class.': '.$e->getMessage(), 'body' => []];
        }
        $json = Coerce::arr($response->json());
        if ($response->successful() && array_key_exists('code', $json) && Coerce::int($json['code']) === 0) {
            return ['ok' => true, 'status' => $response->status(), 'token_rejected' => false, 'error' => null, 'body' => $json];
        }

        return ['ok' => false, 'status' => $response->status()] + self::explain($json, $response->status());
    }

    /**
     * TikTok's answer as one sentence a person can act on — and whether it is the token or the pixel (`token_rejected`:
     * the row fails at once, no retry can help). Code 40001 with HTTP 401, or naming the event source, is the PIXEL id:
     * "No permission to operate event source id" is what TikTok answers a token that is not that pixel's (29 Nov).
     *
     * @param  array<array-key, mixed>  $json
     * @return array{token_rejected: bool, error: string, body: array<array-key, mixed>}
     */
    public static function explain(array $json, int $status): array
    {
        $code = Coerce::int($json['code'] ?? 0);
        $message = Coerce::str($json['message'] ?? '');
        $pixelRejected = $code === 40001 && ($status === 401 || stripos($message, 'event source') !== false || stripos($message, 'event_source') !== false);
        $tokenRejected = ! $pixelRejected && (in_array($code, [40100, 40104, 40105], true) || $status === 401 || stripos($message, 'access token') !== false || stripos($message, 'access_token') !== false);
        $what = match (true) {
            $pixelRejected => 'THE PIXEL ID IS WRONG, OR THE TOKEN IS NOT THIS PIXEL\'S — TikTok refused the event source (the shop\'s TIKTOK_EVENTS pixel id line)',
            $tokenRejected => 'THE TOKEN IS WRONG OR EXPIRED — TikTok rejected the shop\'s TIKTOK_EVENTS token',
            $code === 40001 || $code === 40002 => 'TikTok refused a parameter',
            $status >= 500 => 'TikTok had a server error — retried automatically',
            default => 'TikTok did not accept the event',
        };

        return [
            'token_rejected' => $tokenRejected || $pixelRejected,
            'error' => sprintf('%s (HTTP %d, code %d)%s', $what, $status, $code, $message !== '' ? ': '.mb_substr($message, 0, 300) : ''),
            'body' => $json,
        ];
    }

    /**
     * An order's CompletePayment, hashed — null when the order does not exist or its shop has no complete pair.
     *
     * @param  array{ip: ?string, user_agent: ?string, ttclid: ?string}  $browser
     * @return array<string, mixed>|null
     */
    public function completePaymentEvent(int $orderId, array $browser): ?array
    {
        $order = DB::table('orders as o')->leftJoin('storefronts as s', 's.id', '=', 'o.storefront_id')->where('o.id', $orderId)
            ->first(['o.order_number', 'o.total_price_for_order', 'o.storefront_id', 's.code', 's.domain', 's.currency']);
        if ($order === null) {
            return null;
        }
        $order = Row::cast($order);
        // an order with no storefront stamped is the primary's (MetaConversions::pairForOrder)
        $shop = Row::nstr($order, 'code') ?? self::PRIMARY;
        if (self::pair($shop) === null) {
            return null;
        }
        $sf = Row::nint($order, 'storefront_id') ?? 0;
        $customer = OrderCustomer::of($orderId);
        $lines = [];
        foreach (DB::table('order_items')->where('order_id', $orderId)->whereNotNull('product_id')->orderBy('id')->get(['product_id', 'quantity', 'piece_price']) as $line) {
            $lines[] = Row::cast($line);
        }
        $ids = ContentIds::map($sf, array_values(array_unique(array_map(fn (object $l): int => Row::int($l, 'product_id'), $lines))));
        $contents = [];
        foreach ($lines as $line) {
            $pid = Row::int($line, 'product_id');
            $contents[] = ['content_id' => $ids[$pid] ?? (string) $pid, 'quantity' => Row::int($line, 'quantity'), 'price' => (float) Row::str($line, 'piece_price')];
        }
        $phone = MetaConversions::normPhone($customer?->phone);
        $email = mb_strtolower(trim((string) $customer?->email));
        $user = array_filter([
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? hash('sha256', $email) : null,
            'phone' => $phone === null ? null : hash('sha256', '+'.$phone),
            'external_id' => $customer?->userId !== null ? hash('sha256', 'user-'.$customer->userId) : null,
            'ip' => $browser['ip'],
            'user_agent' => $browser['user_agent'],
            'ttclid' => $browser['ttclid'],
        ], fn (?string $v): bool => $v !== null && $v !== '');
        $number = Row::str($order, 'order_number');

        return [
            self::SHOP_KEY => $shop,
            'event' => 'CompletePayment',
            'event_time' => now()->getTimestamp(),
            'event_id' => 'purchase-'.$number,
            'user' => $user,
            'properties' => [
                'currency' => Row::nstr($order, 'currency') ?? 'EGP',
                'value' => round((float) Row::str($order, 'total_price_for_order'), 2),
                'order_id' => $number,
                'content_type' => 'product',
                'contents' => $contents,
            ],
            'page' => ['url' => 'https://'.(Row::nstr($order, 'domain') ?? 'watchizereg.com').'/'],
        ];
    }

    /** @param  array<string, mixed>  $event */
    private function queue(array $event, string $key, string $name, string $aggregate, int $aggregateId, string $status): void
    {
        DB::table('integration_outbox')->insertOrIgnore([
            'channel' => self::CHANNEL,
            'event' => $name,
            'dedupe_key' => $key,
            'aggregate_type' => $aggregate,
            'aggregate_id' => $aggregateId,
            'payload' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'status' => $status,
            'attempts' => 0,
            'available_at' => now(),
            'created_at' => now(),
        ]);
    }

    private static function ua(Request $request): ?string
    {
        $ua = trim((string) $request->userAgent());

        return $ua === '' ? null : mb_substr($ua, 0, 512);
    }

    private static function currency(int $storefrontId): string
    {
        return Coerce::str(DB::table('storefronts')->where('id', $storefrontId)->value('currency')) ?: 'EGP';
    }

    /** the page a browser event came from: its path on the shop's own domain (nothing else is taken), else the home */
    private static function browserPageUrl(mixed $path, int $storefrontId): string
    {
        $domain = Coerce::str(DB::table('storefronts')->where('id', $storefrontId)->value('domain')) ?: 'watchizereg.com';
        $ok = is_string($path) && strlen($path) <= 500 && preg_match('#^/[A-Za-z0-9\-._~%/]*$#', $path) === 1 && ! str_starts_with($path, '//');

        return 'https://'.$domain.($ok ? $path : '/');
    }

    /** the page the shopper was on (the Referer, only when it is the shop's own site), else the shop's home */
    private static function pageUrl(Request $request, int $storefrontId): string
    {
        $domain = Coerce::str(DB::table('storefronts')->where('id', $storefrontId)->value('domain')) ?: 'watchizereg.com';
        $ref = Coerce::str($request->headers->get('referer'));
        $host = strtolower((string) parse_url($ref, PHP_URL_HOST));
        $bare = (string) preg_replace('/^www\./', '', strtolower($domain));

        return $ref !== '' && ($host === $bare || $host === 'www.'.$bare) && str_starts_with($ref, 'https://') ? mb_substr((string) strtok($ref, '#'), 0, 500) : 'https://'.$domain.'/';
    }
}
