<?php

use App\Compat\CompatBlogs;
use App\Http\Middleware\ShopRead;
use App\Listeners\FlushStorefrontCachesOnStockChange;
use App\Storefront\StorefrontCache;
use App\Support\Database\ConnectRetry;
use App\Support\Database\ConnectSlots;
use App\Support\Database\ShopReads;
use App\Support\Database\ShopReadUnavailable;
use App\Transform\Row;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\T;

use function Pest\Laravel\getJson;

/*
 * W2 (29 Dec 2026): the limits of a shop's public reads, the one builder with its last good copy, and the flushes that
 * leave the pages of unchanged products alone. The cart, the checkout, orders and payments are never in this mode.
 */

beforeEach(function () {
    Cache::flush();
    @unlink(ConnectSlots::path());
    config(['storefront.reads.slots_per_second' => 0]);
});
afterEach(function () {
    ShopReads::end();
    StorefrontCache::forgetServedStale();
    @unlink(ConnectSlots::path());
});

/** @return array<string, int> a read the database refuses */
function w2_dead(): array
{
    if (ConnectSlots::path() !== '') {
        throw w2_refused();
    }

    return [];
}

function w2_refused(): PDOException
{
    return new PDOException('SQLSTATE[HY000] [2002] Operation not permitted');
}

/** @return array{id: int, slug: string} a product the shop lists */
function w2_listed(int $sf = 1): array
{
    $row = T::one(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
        ->where('sp.storefront_id', $sf)->where('sp.is_visible', 1)->where('p.is_active', 1)->whereNull('p.deleted_at')
        ->orderByDesc('sp.product_id')->select(['sp.product_id', 'sp.slug']));

    return ['id' => Row::int($row, 'product_id'), 'slug' => Row::str($row, 'slug')];
}

it('is on for the shops\' public reads only: never for the cart, the checkout, payments, orders or a write', function (string $method, string $path, bool $on) {
    $seen = null;
    (new ShopRead)->handle(Request::create('/'.$path, $method), function () use (&$seen) {
        $seen = ShopReads::active();

        return response('ok');
    });
    expect($seen)->toBe($on)->and(ShopReads::active())->toBeFalse();
})->with([
    ['GET', 'api/v2/watchizer/products', true], ['GET', 'api/v2/watchizer/products/a-watch', true], ['GET', 'api/v2/watchizer/products/a-watch/related', true],
    ['GET', 'api/v2/brandfashion/home', true], ['GET', 'api/catalog/blogs', true], ['GET', 'api/v2/watchizer/redirect', true],
    ['GET', 'api/v2/watchizer/cart', false], ['GET', 'api/v2/watchizer/cart/abc', false], ['GET', 'api/v2/watchizer/checkout', false], ['GET', 'api/v2/watchizer/payment-methods', false],
    ['GET', 'api/v2/watchizer/payment-badges', false], ['GET', 'api/v2/watchizer/pickup', false], ['GET', 'api/v2/watchizer/orders/1', false], ['GET', 'api/v2/watchizer/me', false],
    ['GET', 'api/v2/watchizer/offers', false], ['POST', 'api/v2/watchizer/products', false], ['POST', 'api/v2/watchizer/checkout', false], ['POST', 'api/v2/watchizer/not-found', false],
]);

it('tries a refused connect once more, a timed-out one never, and does not knock again in the same request', function () {
    ShopReads::begin();
    $tries = 0;
    $waits = [];
    $sleep = function (int $ms) use (&$waits): void {
        $waits[] = $ms;
    };
    $refused = function () use (&$tries): PDO {
        $tries++;
        throw w2_refused();
    };
    expect(fn () => ConnectRetry::run($refused, $sleep))->toThrow(PDOException::class);
    expect($tries)->toBe(2)->and($waits)->toHaveCount(1)->and($waits[0])->toBeGreaterThanOrEqual(300)->toBeLessThanOrEqual(900);
    expect(fn () => ConnectRetry::run($refused, $sleep))->toThrow(PDOException::class);
    expect($tries)->toBe(2);                                                  // gave up: not asked again

    ShopReads::begin();
    $tries = 0;
    $timedOut = function () use (&$tries): PDO {
        $tries++;
        throw new PDOException('SQLSTATE[HY000] [2002] Connection timed out');
    };
    expect(fn () => ConnectRetry::run($timedOut, $sleep))->toThrow(PDOException::class);
    expect($tries)->toBe(1);
});

it('gives so many connection turns a second, and refuses one that is too far away without waiting', function () {
    config(['storefront.reads.slots_per_second' => 10, 'storefront.reads.slots_burst' => 5]);
    $at = microtime(true);
    $got = 0;
    for ($i = 0; $i < 20; $i++) {
        $got += ConnectSlots::take(0) ? 1 : 0;
    }
    $spent = microtime(true) - $at;
    expect($got)->toBeGreaterThanOrEqual(5)->toBeLessThanOrEqual(6 + (int) ceil($spent * 10));
    ConnectSlots::pause(3);
    expect(ConnectSlots::take(300))->toBeFalse();
});

it('serves the last good copy while another builds, and when the database does not answer; elsewhere it behaves as before', function () {
    $cache = app(StorefrontCache::class);
    ShopReads::begin();
    expect($cache->remember(1, 'home', '', 60, fn () => ['n' => 1]))->toBe(['n' => 1]);
    $cache->flushExceptProducts(1);
    expect($cache->remember(1, 'home', '', 60, w2_dead(...)))->toBe(['n' => 1])
        ->and(StorefrontCache::servedStale())->toBeTrue();
    $stamp = $cache->stamp(1);
    expect($cache->remember(1, 'home', '', 60, fn () => ['n' => 2]))->toBe(['n' => 2])
        ->and($cache->stamp(1))->not->toBe($stamp);                          // pages made from the copy are dropped
    expect(fn () => $cache->remember(1, 'menu', '', 60, w2_dead(...)))->toThrow(PDOException::class);
    expect(fn () => $cache->remember(1, 'home', 'x', 60, fn () => throw new LogicException('a mistake')))->toThrow(LogicException::class);
    ShopReads::end();
    $cache->flushExceptProducts(1);
    expect(fn () => $cache->remember(1, 'home', '', 60, w2_dead(...)))->toThrow(PDOException::class);
});

it('keeps a whole answer under one name, builds it again after a flush and gives the copy meanwhile', function () {
    $cache = app(StorefrontCache::class);
    $n = 0;
    $build = function () use (&$n): array {
        return ['n' => ++$n, 'price' => 1200.0];
    };
    expect($cache->answer(1, 'listing_answer', 'a', 60, $build))->toBe(['n' => 1, 'price' => 1200.0]);     // outside a public read: only built
    ShopReads::begin();
    expect(T::arr($cache->answer(1, 'listing_answer', 'a', 60, $build))['n'])->toBe(2)
        ->and($cache->answer(1, 'listing_answer', 'a', 60, $build))->toBe(['n' => 2, 'price' => 1200.0]);
    $cache->flushExceptProducts(1);
    expect(T::arr($cache->answer(1, 'listing_answer', 'a', 60, fn () => throw new ShopReadUnavailable('no')))['n'])->toBe(2)
        ->and(T::arr($cache->answer(1, 'listing_answer', 'a', 60, $build))['n'])->toBe(3);
});

it('a sale forgets the product that was sold and leaves the pages of the others', function () {
    $cache = app(StorefrontCache::class);
    $p = w2_listed();
    $sold = $p['id'];
    foreach ([$sold, 999999991] as $id) {
        Cache::put($cache->key(1, 'product', (string) $id), ['id' => $id], 600);
    }
    Cache::put($cache->key(1, 'home'), ['home'], 600);
    app(FlushStorefrontCachesOnStockChange::class)->handle(new App\Events\StockChanged($sold, 'express', -1, 1, 'sale', null));
    expect(Cache::get($cache->key(1, 'product', (string) $sold)))->toBeNull()
        ->and(Cache::get($cache->key(1, 'product', '999999991')))->toBe(['id' => 999999991])
        ->and(Cache::get($cache->key(1, 'home')))->toBeNull();
    $cache->flush(1);
    expect(Cache::get($cache->key(1, 'product', '999999991')))->toBeNull();   // a full flush still empties them
});

it('a warm product page asks the database nothing, and a new address or a hidden product is seen at once', function () {
    $p = w2_listed();
    $cache = app(StorefrontCache::class);
    $url = "/api/v2/watchizer/products/{$p['slug']}";
    $first = getJson($url)->assertOk()->json();
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(getJson($url)->assertOk()->json())->toBe($first)
        ->and(array_column(DB::getQueryLog(), 'query'))->toBe([]);
    DB::disableQueryLog();

    DB::beginTransaction();
    try {
        DB::table('storefront_product')->where('storefront_id', 1)->where('product_id', $p['id'])->update(['slug' => 'w2-new-address']);
        $cache->forgetProduct(1, $p['id']);
        getJson('/api/v2/watchizer/products/w2-new-address')->assertOk();
        expect(getJson($url)->status())->not->toBe(200);
        DB::table('storefront_product')->where('storefront_id', 1)->where('product_id', $p['id'])->update(['is_visible' => 0]);
        $cache->forgetProduct(1, $p['id']);
        getJson('/api/v2/watchizer/products/w2-new-address')->assertNotFound();
    } finally {
        DB::rollBack();
        $cache->forgetProduct(1, $p['id']);
    }
});

it('answers 503 with Retry-After when the database does not answer and there is no copy', function () {
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (config('w2.dead') === true) {
            throw w2_refused();
        }
    });
    config(['w2.dead' => true]);
    try {
        getJson('/api/v2/watchizer/products/some-product-nobody-asked-for')->assertStatus(503)->assertHeader('Retry-After', '5');
    } finally {
        config(['w2.dead' => false]);
    }
});

it('reads the article list in a handful of queries, and each article says the same as when it is read alone', function () {
    $blogs = new CompatBlogs(1);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $list = $blogs->list();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($queries)->toBeLessThanOrEqual(12);
    foreach (array_slice($list, 0, 12) as $item) {
        $one = T::arr($blogs->one($item['slug']));
        $said = T::arr($item);
        foreach (array_intersect(array_keys($said), array_keys($one)) as $k) {
            if (! in_array($k, ['excerpt', 'cover', 'hero', 'reading_minutes'], true)) {
                expect($one[$k])->toEqual($said[$k], $item['slug'].': '.$k);
            }
        }
    }
});

it('publishing or saving an article renews the article answers and nothing else', function () {
    $cache = app(StorefrontCache::class);
    $home = $cache->key(1, 'home');
    $list = $cache->key(1, 'blog_answer', 'list');
    $cache->articlesChanged(1);
    expect($cache->key(1, 'home'))->toBe($home)->and($cache->key(1, 'blog_answer', 'list'))->not->toBe($list);
});

it('gives an article the size of each photo in its text that the catalogue knows, and names no other', function () {
    $image = T::one(DB::table('catalog_product_images')->where('width', '>', 0)->where('height', '>', 0)->orderBy('id')->select(['path', 'width', 'height']));
    $path = '/Uploads_Images/'.Row::str($image, 'path');
    $slug = (new CompatBlogs(1))->list()[0]['slug'] ?? '';
    $blog = T::int(DB::table('core_blogs')->where('slug', $slug)->value('id'));
    $id = T::int(DB::table('core_blog_translations')->where('blog_id', $blog)->where('locale', 'en')->value('id'));
    DB::beginTransaction();
    try {
        DB::table('core_blog_translations')->where('id', $id)->update(['body' => "Words ![a]({$path}) ![b](/Uploads_Images/product/nobody-has-this.webp)"]);
        $sizes = (array) (T::arr((new CompatBlogs(1))->one($slug))['image_sizes'] ?? []);
        expect($sizes[$path] ?? null)->toBe([Row::int($image, 'width'), Row::int($image, 'height')])
            ->and($sizes)->not->toHaveKey('/Uploads_Images/product/nobody-has-this.webp');
    } finally {
        DB::rollBack();
    }
});

it('answers the shops while the settings cached before this release are still in place (the seconds between the copy and config:cache)', function () {
    $storefront = config()->array('storefront');
    unset($storefront['reads']);
    $channels = config()->array('logging.channels');
    unset($channels['throttle']);
    config(['storefront' => $storefront, 'logging.channels' => $channels]);
    @unlink(ConnectSlots::path());
    $product = w2_listed();
    foreach (['/api/v2/watchizer/products', '/api/v2/brandfashion/products', '/api/v2/watchizer/home', '/api/v2/watchizer/products/'.$product['slug'], '/api/catalog/blogs'] as $path) {
        expect(getJson($path, ['Api-Code' => config()->string('compat.api_key')])->status())->toBe(200, $path);
    }
});
