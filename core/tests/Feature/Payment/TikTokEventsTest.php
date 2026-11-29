<?php

use App\Domain\Analytics\TikTokEvents;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\T;

use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

/*
 * The TikTok Events API (2026-11-28): Watchizer only, server only. A request only QUEUES (integration_outbox, channel
 * tiktok); tiktok:drain sends. CompletePayment once per order: a cash order at placement, a card order when paid,
 * never before; AddToCart for a confirmed increase. No token: nothing. Nothing here reaches TikTok (Http::fake).
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.tiktok_events.token' => 'test-token-abc123', 'services.tiktok_events.pixel_id' => 'TESTPIXEL', 'services.tiktok_events.test_event_code' => '']);
});

const TT_CITY = 1;

function ttPlain(int $storefrontId): int
{
    return T::int(DB::table('catalog_products as p')
        ->join('storefront_product as sp', fn (JoinClause $j) => $j->on('sp.product_id', '=', 'p.id')->where('sp.storefront_id', '=', $storefrontId)->where('sp.is_visible', '=', 1))
        ->where('p.is_active', 1)->whereNull('p.deleted_at')->where('p.stock_express', '>=', 3)
        ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id')->where('v.is_active', 1))
        ->orderBy('p.id')->value('p.id'));
}

/**
 * @param  array<string, string>  $extra
 * @return array{token: string, total: float, line: int} a guest's cart on $code with one line
 */
function ttCart(string $code, int $product, array $extra = []): array
{
    $res = postJson("/api/v2/{$code}/cart/items", ['product_id' => $product, 'bucket' => 'Express', 'quantity' => 1] + $extra)->assertOk();
    $shipping = (float) T::str(DB::table('shipping_cities')->where('id', TT_CITY)->value('shipping_cost'));

    return ['token' => T::str($res->headers->get('X-Guest-Token')), 'total' => round(T::float($res->json('data.totals.subtotal')) + $shipping, 2), 'line' => T::int($res->json('data.items.0.id'))];
}

/**
 * @param  array{token: string, total: float, line: int}  $cart
 * @param  array<string, string>  $extra
 */
function ttOrder(string $code, array $cart, array $extra = []): int
{
    $res = postJson("/api/v2/{$code}/orders", $extra + ['total' => $cart['total'], 'payment_method' => 'cash', 'address_line' => '12 Test Street, Nasr City',
        'shipping_city_id' => TT_CITY, 'phone' => '01000000000', 'guest_name' => 'Test Buyer', 'guest_email' => 'Buyer@Example.invalid'], ['X-Guest-Token' => $cart['token']])->assertCreated();

    return T::int(DB::table('orders')->where('order_number', T::str($res->json('data.order_number')))->value('id'));
}

/** @return list<array{status: string, key: string, payload: array<array-key, mixed>}> the tiktok rows, oldest first, payload decoded */
function ttRows(): array
{
    $out = [];
    foreach (DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->orderBy('id')->get() as $r) {
        $out[] = ['status' => T::str($r->status ?? null), 'key' => T::str($r->dedupe_key ?? null), 'payload' => (array) json_decode(T::str($r->payload ?? null), true)];
    }

    return $out;
}

it('queues a cash order\'s CompletePayment at placement, hashed, once, and sends nothing in the request', function () {
    $cart = ttCart('watchizer', ttPlain(1));
    $orderId = ttOrder('watchizer', $cart, ['ttclid' => 'E.C.P.abc123-XYZ_9']);
    $rows = array_values(array_filter(ttRows(), fn (array $r): bool => $r['key'] === 'tiktok:purchase:'.$orderId));
    expect($rows)->toHaveCount(1)->and($rows[0]['status'])->toBe('pending');
    $p = $rows[0]['payload'];
    $number = T::str(DB::table('orders')->where('id', $orderId)->value('order_number'));
    expect(data_get($p, 'event'))->toBe('CompletePayment')->and(data_get($p, 'event_id'))->toBe('purchase-'.$number);
    $user = (array) data_get($p, 'user');
    // Meta's customer data and nothing more: hashed e-mail, phone in E.164; raw ip, user agent and the click id
    expect($user['email'])->toBe(hash('sha256', 'buyer@example.invalid'))
        ->and($user['phone'])->toBe(hash('sha256', '+201000000000'))
        ->and($user['ttclid'])->toBe('E.C.P.abc123-XYZ_9')
        ->and(array_keys($user))->each->toBeIn(['email', 'phone', 'external_id', 'ip', 'user_agent', 'ttclid']);
    $raw = (string) json_encode($p);
    expect(str_contains($raw, 'Buyer@'))->toBeFalse()->and(str_contains($raw, '01000000000'))->toBeFalse();
    Http::assertNothingSent();
});

it('holds a card order\'s CompletePayment until it is paid, then once; never for an unpaid one', function () {
    $cart = ttCart('watchizer', ttPlain(1));
    $orderId = ttOrder('watchizer', $cart);
    // as if it had gone the card way; the cart's own AddToCart is out of this test
    DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->where('status', 'pending')->delete();
    app(TikTokEvents::class)->orderPlaced($orderId, Request::create('/', 'POST', ['ttclid' => 'clickid-12345678']), 'paymob');
    $row = fn () => DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->first();
    expect(T::str($row()->status ?? null))->toBe(TikTokEvents::WAITING);
    // the drain never sends a waiting row
    Http::fake(['*' => Http::response(['code' => 0, 'message' => 'OK'])]);
    expect(app(TikTokEvents::class)->drain())->toBe(['sent' => 0, 'not_sent' => 0]);
    Http::assertNothingSent();
    app(TikTokEvents::class)->paid($orderId);
    expect(T::str($row()->status ?? null))->toBe('pending');
    app(TikTokEvents::class)->paid($orderId);   // a second callback: still one row
    expect(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->count())->toBe(1);
    expect((array) data_get((array) json_decode(T::str($row()->payload ?? null), true), 'user'))->toHaveKey('ttclid');
});

it('sends due rows from the drain with the token in the header and the pixel as the source, and marks them sent', function () {
    config(['services.tiktok_events.test_event_code' => 'TEST123']);
    $cart = ttCart('watchizer', ttPlain(1));
    $orderId = ttOrder('watchizer', $cart);
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK', 'request_id' => 'x'])]);
    $r = app(TikTokEvents::class)->drain();
    expect($r['sent'])->toBeGreaterThanOrEqual(1)->and($r['not_sent'])->toBe(0);
    Http::assertSent(function (HttpRequest $req): bool {
        $b = $req->data();

        return $req->hasHeader('Access-Token', 'test-token-abc123') && $req->url() === 'https://business-api.tiktok.com/open_api/v1.3/event/track/'
            && ($b['event_source'] ?? null) === 'web' && ($b['event_source_id'] ?? null) === 'TESTPIXEL' && ($b['test_event_code'] ?? null) === 'TEST123';
    });
    expect(T::str(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->value('status')))->toBe('sent');
});

it('fails a row at once when TikTok rejects the token, and retries a server error later', function () {
    $cart = ttCart('watchizer', ttPlain(1));
    $orderId = ttOrder('watchizer', $cart);
    $id = T::int(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->value('id'));
    Http::fake(['*' => Http::sequence()->push(['code' => 50000, 'message' => 'busy'], 500)->push(['code' => 40105, 'message' => 'Access token is incorrect or has been revoked.'], 200)]);
    expect(app(TikTokEvents::class)->deliver($id))->toBeFalse();
    $row = DB::table('integration_outbox')->where('id', $id)->first();
    expect(T::str($row->status ?? null))->toBe('pending')->and(T::str($row->last_error ?? null))->toContain('server error');
    DB::table('integration_outbox')->where('id', $id)->update(['available_at' => now()->subMinute()]);
    expect(app(TikTokEvents::class)->deliver($id))->toBeFalse();
    $row = DB::table('integration_outbox')->where('id', $id)->first();
    expect(T::str($row->status ?? null))->toBe('failed')->and(T::str($row->last_error ?? null))->toContain('THE TOKEN IS WRONG OR EXPIRED');
});

it('queues AddToCart for a confirmed increase only, with the delta, on Watchizer only', function () {
    $product = ttPlain(1);
    $cart = ttCart('watchizer', $product, ['ttclid' => 'clickid-12345678']);
    $atc = fn (): array => array_values(array_filter(ttRows(), fn (array $r): bool => str_starts_with($r['key'], 'tiktok:atc:')));
    expect($atc())->toHaveCount(1);
    $first = $atc()[0]['payload'];
    expect(data_get($first, 'event'))->toBe('AddToCart')->and(data_get($first, 'properties.contents.0.quantity'))->toBe(1)
        ->and(array_keys((array) data_get($first, 'user')))->each->toBeIn(['ip', 'user_agent', 'ttclid']);
    // the same quantity again: nothing added, nothing queued
    postJson('/api/v2/watchizer/cart/items', ['product_id' => $product, 'bucket' => 'Express', 'quantity' => 1], ['X-Guest-Token' => $cart['token']])->assertOk();
    expect($atc())->toHaveCount(1);
    // 1 -> 3: the delta 2
    patchJson('/api/v2/watchizer/cart/items/'.$cart['line'], ['quantity' => 3], ['X-Guest-Token' => $cart['token']])->assertOk();
    expect($atc())->toHaveCount(2)->and(data_get($atc()[1]['payload'], 'properties.contents.0.quantity'))->toBe(2);
    // a decrease: nothing
    patchJson('/api/v2/watchizer/cart/items/'.$cart['line'], ['quantity' => 1], ['X-Guest-Token' => $cart['token']])->assertOk();
    expect($atc())->toHaveCount(2);
    // Brand Fashion: never
    ttCart('brandfashion', ttPlain(2), ['ttclid' => 'clickid-12345678']);
    expect($atc())->toHaveCount(2);
    Http::assertNothingSent();
});

it('queues nothing for a Brand Fashion order', function () {
    $cart = ttCart('brandfashion', ttPlain(2));
    $orderId = ttOrder('brandfashion', $cart);
    app(TikTokEvents::class)->orderPlaced($orderId, Request::create('/', 'POST'), 'paymob');
    app(TikTokEvents::class)->paid($orderId);
    expect(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->exists())->toBeFalse();
});

it('queues and sends nothing, and errors nowhere, without a token', function () {
    config(['services.tiktok_events.token' => '']);
    $before = DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->count();
    $cart = ttCart('watchizer', ttPlain(1));
    $orderId = ttOrder('watchizer', $cart);
    app(TikTokEvents::class)->paid($orderId);
    expect(DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->count())->toBe($before);
    expect(Artisan::call('tiktok:drain'))->toBe(0);
    expect(Artisan::call('tiktok:check'))->toBe(1);
    expect(Artisan::output())->toContain('CONFIG  OFF');
    Http::assertNothingSent();
});

it('refuses a test send without a test event code, and never prints the token', function () {
    expect(Artisan::call('tiktok:check', ['--send-test' => true]))->toBe(1);
    $out = Artisan::output();
    expect($out)->toContain('EVENTS  REFUSED')->and(str_contains($out, 'test-token-abc123'))->toBeFalse();
    Http::assertNothingSent();
});

it('skips a card order\'s event that waited more than a week for its payment', function () {
    $cart = ttCart('watchizer', ttPlain(1));
    $orderId = ttOrder('watchizer', $cart);
    DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->update(['status' => TikTokEvents::WAITING, 'created_at' => now()->subDays(8)]);
    app(TikTokEvents::class)->drain();
    expect(T::str(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->value('status')))->toBe('skipped');
});

/*
 * PER SHOP (the Christmas release, 2026-11-29): each shop has its own pixel and token; a shop without both sends
 * nothing; Watchizer's two lines keep working unchanged; a row queued before the change is the primary's.
 */

it('sends each shop\'s order to its own pixel with its own token, and never the shop key', function () {
    config(['services.tiktok_events.storefronts.brandfashion' => ['token' => 'bf-token-xyz789', 'pixel_id' => 'BFPIXEL']]);
    $wz = ttOrder('watchizer', ttCart('watchizer', ttPlain(1)));
    $bf = ttOrder('brandfashion', ttCart('brandfashion', ttPlain(2)));
    $shopOf = fn (int $orderId): mixed => data_get(json_decode(T::str(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->value('payload')), true), TikTokEvents::SHOP_KEY);
    expect($shopOf($wz))->toBe('watchizer')->and($shopOf($bf))->toBe('brandfashion');
    DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->where('status', 'pending')
        ->whereNotIn('dedupe_key', ['tiktok:purchase:'.$wz, 'tiktok:purchase:'.$bf])->delete();
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK', 'request_id' => 'x'])]);
    expect(app(TikTokEvents::class)->drain())->toBe(['sent' => 2, 'not_sent' => 0]);
    $seen = [];
    Http::assertSent(function (HttpRequest $req) use (&$seen): bool {
        $body = (array) $req->data();
        $seen[T::str($body['event_source_id'] ?? null)] = T::str($req->header('Access-Token')[0] ?? null);

        return ! array_key_exists(TikTokEvents::SHOP_KEY, (array) data_get($body, 'data.0'));
    });
    expect($seen)->toEqualCanonicalizing(['TESTPIXEL' => 'test-token-abc123', 'BFPIXEL' => 'bf-token-xyz789']);
    Http::assertSentCount(2);
});

it('sends a row that names no shop (queued before the events were per shop) to the primary pixel', function () {
    $orderId = ttOrder('watchizer', ttCart('watchizer', ttPlain(1)));
    $row = DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->first();
    $payload = (array) json_decode(T::str($row->payload ?? null), true);
    unset($payload[TikTokEvents::SHOP_KEY]);
    DB::table('integration_outbox')->where('id', T::int($row->id ?? null))->update(['payload' => json_encode($payload)]);
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK'])]);
    expect(app(TikTokEvents::class)->deliver(T::int($row->id ?? null)))->toBeTrue();
    Http::assertSent(fn (HttpRequest $req): bool => data_get($req->data(), 'event_source_id') === 'TESTPIXEL');
});

it('keeps a shop with a token but no pixel off: nothing queued, the check says OFF', function () {
    config(['services.tiktok_events.storefronts.brandfashion' => ['token' => 'bf-token-xyz789', 'pixel_id' => '']]);
    $orderId = ttOrder('brandfashion', ttCart('brandfashion', ttPlain(2)));
    expect(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->exists())->toBeFalse();
    expect(Artisan::call('tiktok:check', ['--shop' => 'brandfashion']))->toBe(1);
    $out = Artisan::output();
    expect(str_contains($out, 'CONFIG  OFF'))->toBeTrue()->and(str_contains($out, 'TIKTOK_EVENTS_BRANDFASHION_PIXEL_ID'))->toBeTrue();
    expect(Artisan::call('tiktok:check', ['--shop' => 'nosuchshop']))->toBe(1);
    Http::assertNothingSent();
});

it('names code 40001 as the pixel id, not the token, and fails the row at once', function () {
    $orderId = ttOrder('watchizer', ttCart('watchizer', ttPlain(1)));
    $id = T::int(DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)->value('id'));
    Http::fake(['*' => Http::response(['code' => 40001, 'message' => 'No permission to operate event source id: TESTPIXEL'], 401)]);
    expect(app(TikTokEvents::class)->deliver($id))->toBeFalse();
    $row = DB::table('integration_outbox')->where('id', $id)->first();
    $error = T::str($row->last_error ?? null);
    expect(T::str($row->status ?? null))->toBe('failed')
        ->and(str_contains($error, 'THE PIXEL ID IS WRONG'))->toBeTrue()->and(str_contains($error, 'THE TOKEN IS WRONG OR EXPIRED'))->toBeFalse();
    // a refused parameter (HTTP 200, no event source named) is neither: it is retried
    $x = TikTokEvents::explain(['code' => 40001, 'message' => 'Invalid value for properties.value'], 200);
    expect($x['token_rejected'])->toBeFalse()->and(str_contains($x['error'], 'TikTok refused a parameter'))->toBeTrue()->and(str_contains($x['error'], 'PIXEL'))->toBeFalse();
    // a rejected token still says so
    expect(str_contains(TikTokEvents::explain(['code' => 40105, 'message' => 'Access token is incorrect'], 401)['error'], 'THE TOKEN IS WRONG OR EXPIRED'))->toBeTrue();
});

it('prints a plain FAILED line when the outbox holds refused events, and the other shop\'s state', function () {
    expect(Artisan::call('tiktok:check'))->toBe(0);
    $out = Artisan::output();
    expect(str_contains($out, 'CONFIG  token: 17 chars'))->toBeTrue()->and(str_contains($out, 'pixel TESTPIXEL'))->toBeTrue()
        ->and(str_contains($out, 'SHOP    brandfashion: off'))->toBeTrue();
    $hadFailed = DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->where('status', 'failed')->count();
    if ($hadFailed === 0) {
        expect(str_contains($out, 'FAILED  '))->toBeFalse();
    }
    $orderId = ttOrder('watchizer', ttCart('watchizer', ttPlain(1)));
    DB::table('integration_outbox')->where('dedupe_key', 'tiktok:purchase:'.$orderId)
        ->update(['status' => 'failed', 'processed_at' => now(), 'last_error' => 'THE PIXEL ID IS WRONG (test)']);
    expect(Artisan::call('tiktok:check'))->toBe(0);
    $out = Artisan::output();
    expect(str_contains($out, 'FAILED  '.($hadFailed + 1).' event(s) were refused by TikTok and are NOT sent again'))->toBeTrue()
        ->and(str_contains($out, 'LAST ERROR  THE PIXEL ID IS WRONG (test)'))->toBeTrue();
});

it('has the media buyer\'s pixel as Watchizer\'s built-in default, and no built-in pixel for another shop', function () {
    $src = T::str(file_get_contents(config_path('services.php')));
    expect(str_contains($src, "env('TIKTOK_EVENTS_PIXEL_ID') ?: 'DC5VV6RC77U0A5LSSF4G'"))->toBeTrue()
        ->and(str_contains($src, 'DBU68E3C77U7CBT66A50'))->toBeFalse()
        ->and(str_contains($src, "env('TIKTOK_EVENTS_BRANDFASHION_PIXEL_ID', '')"))->toBeTrue();
});
