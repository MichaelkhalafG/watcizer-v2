<?php

use App\Domain\Analytics\TikTokEvents;
use App\Domain\Campaigns\CampaignPrices;
use App\Http\Controllers\V2\EventController;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\T;

use function Pest\Laravel\call;

/*
 * TikTok's ViewContent and InitiateCheckout (2026-11-28, Michael's M2 (a)): Watchizer's pixels.js sends a beacon (text/plain
 * JSON) to POST /api/v2/{storefront}/events; core prices the products itself, queues one row per visitor, product(s) and
 * half hour, on the tiktok channel, and answers 204 whatever it did. Watchizer only; no token: nothing; never sent in
 * the request. Nothing here reaches TikTok (Http::preventStrayRequests).
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.tiktok_events.token' => 'test-token-abc123', 'services.tiktok_events.pixel_id' => 'TESTPIXEL', 'services.tiktok_events.test_event_code' => '']);
});

/** @return list<int> the first $n products on sale on $storefrontId */
function tbProducts(int $storefrontId, int $n = 2): array
{
    return array_values(array_map(fn (mixed $v): int => T::int($v), DB::table('catalog_products as p')
        ->join('storefront_product as sp', fn (JoinClause $j) => $j->on('sp.product_id', '=', 'p.id')->where('sp.storefront_id', '=', $storefrontId)->where('sp.is_visible', '=', 1))
        ->where('p.is_active', 1)->whereNull('p.deleted_at')->whereNull('sp.published_at')
        ->orderBy('p.id')->limit($n)->pluck('p.id')->all()));
}

/**
 * A beacon: the raw body, text/plain, as navigator.sendBeacon sends a string.
 *
 * @param  array<string, mixed>|string  $body
 * @return TestResponse<Response>
 */
function tbBeacon(string $code, array|string $body, string $ua = 'Mozilla/5.0 (Linux; Android 14) TestPhone', string $ip = '203.0.113.7'): TestResponse
{
    $raw = is_string($body) ? $body : (string) json_encode($body);

    return call('POST', "/api/v2/{$code}/events", [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_USER_AGENT' => $ua, 'REMOTE_ADDR' => $ip], $raw);
}

/** @return list<array{event: string, key: string, payload: array<array-key, mixed>}> */
function tbRows(): array
{
    $out = [];
    foreach (DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->whereIn('event', [TikTokEvents::EVENT_VIEW_CONTENT, TikTokEvents::EVENT_INITIATE_CHECKOUT])->orderBy('id')->get() as $r) {
        $out[] = ['event' => T::str($r->event ?? null), 'key' => T::str($r->dedupe_key ?? null), 'payload' => (array) json_decode(T::str($r->payload ?? null), true)];
    }

    return $out;
}

/** the price a shopper pays now for a product on a storefront, as the product page shows it */
function tbUnit(int $storefrontId, int $productId): float
{
    $sp = DB::table('storefront_product')->where('storefront_id', $storefrontId)->where('product_id', $productId)->first(['effective_price', 'effective_sale_price']);
    $price = T::str($sp->effective_price ?? null);
    $sale = CampaignPrices::saleFor($storefrontId, $productId, $price, isset($sp->effective_sale_price) ? T::str($sp->effective_sale_price) : null)['sale'];

    return round(CampaignPrices::current((float) $price, $sale === null ? null : (float) $sale), 2);
}

it('queues a ViewContent priced by core, with the ip, the user agent and the click id only, and sends nothing', function () {
    [$product] = tbProducts(1, 1);
    tbBeacon('watchizer', ['event' => 'ViewContent', 'product_id' => $product, 'value' => 1, 'ttclid' => 'E.C.P.abc123-XYZ_9', 'path' => '/product/some-watch'])->assertNoContent();
    $rows = tbRows();
    expect($rows)->toHaveCount(1)->and($rows[0]['event'])->toBe(TikTokEvents::EVENT_VIEW_CONTENT);
    $p = $rows[0]['payload'];
    expect(data_get($p, 'event'))->toBe('ViewContent')
        ->and(data_get($p, 'properties.value'))->toEqual(tbUnit(1, $product))   // the browser's value of 1 is ignored
        ->and(data_get($p, 'properties.contents.0.quantity'))->toBe(1)
        ->and(data_get($p, 'page.url'))->toBe('https://'.T::str(DB::table('storefronts')->where('id', 1)->value('domain')).'/product/some-watch');
    expect((array) data_get($p, 'user'))->toBe(['ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0 (Linux; Android 14) TestPhone', 'ttclid' => 'E.C.P.abc123-XYZ_9']);
    Http::assertNothingSent();
});

it('queues an InitiateCheckout of the lines, each priced by core, and counts one row per visitor and half hour', function () {
    [$a, $b] = tbProducts(1, 2);
    $body = ['event' => 'InitiateCheckout', 'lines' => [['product_id' => $a, 'quantity' => 2], ['product_id' => $b, 'quantity' => 1]]];
    tbBeacon('watchizer', $body)->assertNoContent();
    tbBeacon('watchizer', $body)->assertNoContent();              // a reload: the same row
    tbBeacon('watchizer', $body, ua: 'Another Browser/1.0')->assertNoContent(); // another visitor: a row of its own
    $rows = tbRows();
    expect($rows)->toHaveCount(2);
    $p = $rows[0]['payload'];
    expect(data_get($p, 'properties.value'))->toEqual(round(tbUnit(1, $a) * 2 + tbUnit(1, $b), 2))
        ->and(count((array) data_get($p, 'properties.contents')))->toBe(2)
        ->and(array_keys((array) data_get($p, 'user')))->toBe(['ip', 'user_agent']);
    Http::assertNothingSent();
});

it('refuses every body that is not exactly the two events, a product not on sale here, and any other storefront', function () {
    [$product] = tbProducts(1, 1);
    // a product with no visible placement on Watchizer
    $notHere = T::int(DB::table('catalog_products as p')->whereNotExists(fn (Builder $q) => $q->selectRaw('1')
        ->from('storefront_product as sp')->whereColumn('sp.product_id', 'p.id')->where('sp.storefront_id', 1)->where('sp.is_visible', 1))->orderBy('p.id')->value('p.id'));
    $bad = [
        'not json',
        ['event' => 'Purchase', 'product_id' => $product],
        ['event' => 'ViewContent'],
        ['event' => 'ViewContent', 'product_id' => (string) $product],
        ['event' => 'ViewContent', 'product_id' => 999999999],
        ['event' => 'ViewContent', 'product_id' => $notHere],
        ['event' => 'InitiateCheckout', 'lines' => []],
        ['event' => 'InitiateCheckout', 'lines' => [['product_id' => $product, 'quantity' => 11]]],
        ['event' => 'InitiateCheckout', 'lines' => [['product_id' => $product, 'quantity' => 0]]],
        ['event' => 'InitiateCheckout', 'lines' => [['product_id' => $product, 'quantity' => 1], ['product_id' => $notHere, 'quantity' => 1]]],
        ['event' => 'InitiateCheckout', 'lines' => array_fill(0, 21, ['product_id' => $product, 'quantity' => 1])],
        str_repeat(' ', EventController::MAX_BYTES).json_encode(['event' => 'ViewContent', 'product_id' => $product]),
    ];
    foreach ($bad as $body) {
        tbBeacon('watchizer', $body)->assertNoContent();
    }
    tbBeacon('watchizer', ['event' => 'ViewContent', 'product_id' => $product], ua: '')->assertNoContent();  // no user agent
    expect($notHere)->toBeGreaterThan(0)->and(tbRows())->toBe([]);
    // Brand Fashion sends nothing, whatever it is sent: one of its own products
    $bf = tbProducts(T::int(DB::table('storefronts')->where('code', 'brandfashion')->value('id')), 1);
    expect($bf)->not->toBe([]);
    tbBeacon('brandfashion', ['event' => 'ViewContent', 'product_id' => $bf[0]])->assertNoContent();
    expect(tbRows())->toBe([]);
    Http::assertNothingSent();
});

it('queues nothing without a token, and answers 204 all the same', function () {
    config(['services.tiktok_events.token' => '']);
    [$product] = tbProducts(1, 1);
    tbBeacon('watchizer', ['event' => 'ViewContent', 'product_id' => $product])->assertNoContent();
    expect(tbRows())->toBe([]);
});

it('drops browser events once the queue holds its cap, and limits one address', function () {
    [$product, $other] = tbProducts(1, 2);
    $now = now();
    DB::table('integration_outbox')->insert(array_map(fn (int $i): array => ['channel' => TikTokEvents::CHANNEL, 'event' => 'x', 'dedupe_key' => 'tiktok:test:'.$i,
        'aggregate_type' => 'test', 'aggregate_id' => 0, 'payload' => '{}', 'status' => 'pending', 'attempts' => 0, 'available_at' => $now, 'created_at' => $now], range(1, TikTokEvents::BROWSER_QUEUE_CAP)));
    tbBeacon('watchizer', ['event' => 'ViewContent', 'product_id' => $product])->assertNoContent();
    expect(tbRows())->toBe([]);
    DB::table('integration_outbox')->where('event', 'x')->delete();
    // one address: 30 a minute, then 429 (which no beacon reads), and nothing more is queued
    $codes = [];
    for ($i = 0; $i < 32; $i++) {
        $codes[] = tbBeacon('watchizer', ['event' => 'ViewContent', 'product_id' => $i % 2 ? $product : $other], ip: '198.51.100.9')->status();
    }
    expect(array_count_values($codes))->toBe([204 => 30, 429 => 2]);
    Http::assertNothingSent();
});

it('sends the browser events from the drain like every other TikTok row', function () {
    [$product] = tbProducts(1, 1);
    tbBeacon('watchizer', ['event' => 'ViewContent', 'product_id' => $product])->assertNoContent();
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK'])]);
    expect(app(TikTokEvents::class)->drain()['sent'])->toBeGreaterThanOrEqual(1);
    Http::assertSent(fn (HttpRequest $r): bool => data_get($r->data(), 'data.0.event') === 'ViewContent' && $r->hasHeader('Access-Token', 'test-token-abc123'));
});
