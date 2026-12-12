<?php

use App\Compat\CatalogWarmer;
use App\Domain\Catalog\ProductIndexer;
use App\Domain\Content\BlogWriter;
use App\Domain\Inventory\StockWriteGuard;
use App\Feeds\GoogleFeed;
use App\Feeds\MetaFeed;
use App\Storefront\BrandsOff;
use App\Storefront\StorefrontCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\Support\CatalogFixture;
use Tests\Support\Props;
use Tests\Support\Scratch;
use Tests\Support\Shops;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withoutMiddleware;

/*
 * BRAND VISIBILITY PER SHOP (Michael, 12 Dec 2026). "Shown on Watchizer" off: Watchizer shows nothing of the brand - no
 * product in a list, search, related block, Hot Deals, the home; its product page and brand page answer 404 (never 410:
 * it may come back); its logo and its banners are gone; it leaves Watchizer's sitemap and feeds. Brand Fashion is not
 * touched in any way. Switching it on again brings everything back. No IndexNow either way. A cart that holds one of
 * its products, and the checkout of that cart, are exactly what they were.
 */

const BV_SHIP = 85.0;
const BV_GOOGLE_TOKEN = 'BrandVisToken0123456'.'abcdefghijklmnopqrst';

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    Mail::fake();
    config(['notifications.send.inline' => false]);
    config()->set('compat.thin_listing_min', 1);
    config(['compat.api_key' => 'brand-visibility-test-key']);
    config()->set('feeds.path', Scratch::dir('feeds'));
    config()->set('feeds.google.watchizer.token', BV_GOOGLE_TOKEN);
    DB::table('storefront_campaigns')->delete();
    DB::table('promotion_rules')->where('is_active', 1)->where(fn (Builder $q) => $q->whereNull('issuer')->orWhere('issuer', '<>', 'wheel'))->update(['is_active' => 0]);
    DB::table('shipping_cities')->where('id', bvCity())->update(['shipping_cost' => number_format(BV_SHIP, 2, '.', '')]);
    BrandsOff::forget();
    app(StorefrontCache::class)->flush(1);
    app(StorefrontCache::class)->flush(Shops::id('brandfashion'));
});

function bvCity(): int
{
    return T::int(DB::table('shipping_cities')->orderBy('id')->value('id'));
}

/** @return array{id: int, slug: string} a fresh brand with its names */
function bvBrand(): array
{
    $slug = 'bv-test-'.strtolower(Str::random(8));
    $id = (int) DB::table('catalog_brands')->insertGetId(['slug' => $slug, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('catalog_brand_translations')->insert([
        ['brand_id' => $id, 'locale' => 'en', 'name' => 'Bvtest '.$slug],
        ['brand_id' => $id, 'locale' => 'ar', 'name' => 'بي في '.$slug],
    ]);

    return ['id' => $id, 'slug' => $slug];
}

/** a product of the brand, in stock, live on BOTH shops in a category of each, findable by its own word */
function bvProduct(int $brandId, string $word): int
{
    $id = CatalogFixture::product('watch', 900.0);
    StockWriteGuard::allow(fn () => DB::table('catalog_products')->where('id', $id)->update(['brand_id' => $brandId, 'stock_express' => 3, 'in_stock' => 1]));
    DB::table('catalog_product_translations')->where('product_id', $id)->where('locale', 'en')->update(['title' => 'Bvtest '.$word.' q7 z3 watch']);
    $bf = Shops::id('brandfashion');
    foreach ([1, $bf] as $sf) {
        CatalogFixture::onStorefront($id, true, $sf);
        DB::table('storefront_product')->where('storefront_id', $sf)->where('product_id', $id)->update(['effective_price' => '900.00']);
    }
    CatalogFixture::place($id, T::int(DB::table('storefront_categories')->where('storefront_id', 1)
        ->where('legacy_source', 'sub_type')->where('legacy_id', 1)->value('id')), true, 1);
    CatalogFixture::place($id, CatalogFixture::anyNodeOf($bf), true, $bf);
    app(ProductIndexer::class)->reindex($id);

    return $id;
}

/**
 * everything a shop SHOWS of the brand, as booleans (true = still there)
 *
 * @param  array{id: int, slug: string}  $brand
 * @return array<string, bool>
 */
function bvSeen(string $code, array $brand, int $productId, string $word): array
{
    $api = Shops::api($code);
    // a Route keeps its controller instance, and a compat controller holds the CompatServices of the host it was first
    // built for: within one test the shop read first would answer for both (a test-only effect, one request per process
    // on the server). Each shop's reads start with fresh controllers.
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }
    // a brand the shop does not show is not a filter there at all: the listing answers 404 for it
    $byBrand = getJson($api."/api/v2/{$code}/products?brand={$brand['slug']}&per_page=48");
    expect($byBrand->status())->toBeIn([200, 404]);
    $listing = $byBrand->status() === 200 ? (string) $byBrand->getContent() : '';
    // two short tokens: the title LIKE of applySearch (a FULLTEXT index does not see this test's uncommitted rows)
    $searched = getJson($api."/api/v2/{$code}/products?q=".urlencode('q7 z3').'&per_page=48');
    Assert::assertSame(200, $searched->status(), substr((string) $searched->getContent(), 0, 600));
    $search = (string) $searched->getContent();
    $sitemap = (string) get($api.'/sitemaps/en.xml')->assertOk()->getContent();

    return [
        'listing' => str_contains($listing, '4b-test-'.$productId.'"'),
        'search' => str_contains($search, '4b-test-'.$productId.'"'),
        'product page' => getJson($api."/api/v2/{$code}/products/4b-test-{$productId}")->status() === 200,
        'related' => getJson($api."/api/v2/{$code}/products/4b-test-{$productId}/related")->status() === 200,
        'meta brands' => str_contains((string) getJson($api."/api/v2/{$code}/meta")->assertOk()->getContent(), '"'.$brand['slug'].'"'),
        'compat tables' => str_contains((string) getJson($api.'/api/catalog/meta', ['Api-Code' => 'brand-visibility-test-key'])->assertOk()->getContent(), 'Bvtest '.$brand['slug']),
        'home' => str_contains((string) getJson($api."/api/v2/{$code}/home")->assertOk()->getContent(), '"'.$brand['slug'].'"'),
        'sitemap product' => str_contains($sitemap, '/product/4b-test-'.$productId.'<'),
        'sitemap brand page' => str_contains($sitemap, '/brand/'),
    ];
}

function bvSwitch(int $brandId, int $storefrontId, bool $shown): void
{
    actingAs(Staff::admin())->put("/manage/lookups/brands/{$brandId}/shops/{$storefrontId}", ['shown' => $shown])->assertRedirect();
    BrandsOff::forget();
    // what the schedule's catalog:warm does every 5 minutes: a request serves the last good sitemap, the warm-up builds the new one
    app(CatalogWarmer::class)->warmSitemaps([1, Shops::id('brandfashion')]);
}

/** @return list<int> the product ids of Watchizer's Google feed and Meta lines */
function bvFeedIds(): array
{
    $cfg = GoogleFeed::config('watchizer') ?? throw new RuntimeException('no Watchizer Google feed config');
    $meta = [];
    foreach (app(MetaFeed::class)->lines($cfg) as $pid => $line) {
        $meta[] = (int) $pid;
    }
    app(GoogleFeed::class)->generate('watchizer');
    $google = [];
    foreach (array_slice(explode("\n", rtrim((string) file_get_contents(GoogleFeed::path('watchizer')), "\n")), 1) as $line) {
        $google[] = (int) explode("\t", $line)[0];
    }
    sort($meta);
    sort($google);
    Assert::assertSame($meta, $google, 'the Google feed and the Meta lines disagree');

    return $meta;
}

it('hides the brand everywhere on Watchizer only, without IndexNow, and unhiding brings everything back', function () {
    CatalogFixture::assumeSwitched();
    $brand = bvBrand();
    $word = strtolower(Str::random(10));
    $id = bvProduct($brand['id'], $word);
    $tied = (int) DB::table('storefront_banners')->insertGetId(['storefront_id' => 1, 'placement' => 'home', 'device' => 'both', 'image_path' => 'Banner/bv-tied.webp',
        'link_url' => null, 'product_id' => $id, 'sort_order' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $linked = (int) DB::table('storefront_banners')->insertGetId(['storefront_id' => 1, 'placement' => 'home', 'device' => 'both', 'image_path' => 'Banner/bv-link.webp',
        'link_url' => '/ar/brand/'.$brand['slug'], 'product_id' => null, 'sort_order' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $untied = (int) DB::table('storefront_banners')->insertGetId(['storefront_id' => 1, 'placement' => 'home', 'device' => 'both', 'image_path' => 'Banner/bv-untied.webp',
        'link_url' => '/listing?sort=newest', 'product_id' => null, 'sort_order' => 2, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $bannersOf = fn (): array => array_map(fn ($b) => T::int(T::arr($b)['id'] ?? 0), T::rows(getJson(Shops::api('watchizer').'/api/v2/watchizer/meta')->assertOk()->json('banners')));
    app(CatalogWarmer::class)->warmSitemaps([1, Shops::id('brandfashion')]);
    $all = array_fill_keys(['listing', 'search', 'product page', 'related', 'meta brands', 'compat tables', 'home', 'sitemap product', 'sitemap brand page'], true);
    $wzBefore = bvSeen('watchizer', $brand, $id, $word);
    $bfBefore = bvSeen('brandfashion', $brand, $id, $word);
    $feedBefore = bvFeedIds();
    expect($wzBefore)->toBe($all)->and($bfBefore)->toBe($all)
        ->and($feedBefore)->toContain($id)
        ->and($bannersOf())->toContain($tied, $linked, $untied);
    DB::table('indexnow_queue')->delete();

    bvSwitch($brand['id'], 1, false);

    // Watchizer: nothing of it (the brand page leaves the sitemap; the brand slug is in no payload)
    $wzOff = bvSeen('watchizer', $brand, $id, $word);
    expect(array_filter($wzOff))->toBe(['sitemap brand page' => true] + array_intersect_key(array_filter($wzOff), ['sitemap brand page' => 1]));
    expect(array_diff_key($wzOff, ['sitemap brand page' => 1]))->toBe(array_fill_keys(array_keys(array_diff_key($all, ['sitemap brand page' => 1])), false));
    expect((string) get(Shops::api('watchizer').'/sitemaps/en.xml')->getContent())->not->toContain('/brand/'.$brand['slug'])
        ->and(bvFeedIds())->not->toContain($id)
        ->and($bannersOf())->not->toContain($tied)->and($bannersOf())->not->toContain($linked)
        ->and($bannersOf())->toContain($untied);
    // its product address is a plain 404 (the map has nothing: never "gone", never a redirect)
    expect(getJson(Shops::api('watchizer').'/api/v2/watchizer/redirect?path='.rawurlencode('/product/4b-test-'.$id))->status())->toBe(404);
    // the banner nothing ties to a brand is listed for the team to check
    $props = Props::of(actingAs(Staff::admin())->get('/manage/lookups/brands'));
    $listed = array_map(fn ($b) => T::int(T::arr($b)['id']), T::rows(T::arr(T::arr($props['brand_shops'])['untied'])['1'] ?? []));
    expect($listed)->toContain($untied)->and($listed)->not->toContain($tied);

    // Brand Fashion: exactly as before
    expect(bvSeen('brandfashion', $brand, $id, $word))->toBe($bfBefore);

    bvSwitch($brand['id'], 1, true);

    expect(bvSeen('watchizer', $brand, $id, $word))->toBe($wzBefore)
        ->and(bvSeen('brandfashion', $brand, $id, $word))->toBe($bfBefore)
        ->and(bvFeedIds())->toContain($id)
        ->and($bannersOf())->toContain($tied, $linked, $untied);
    // no IndexNow, either way
    expect(DB::table('indexnow_queue')->count())->toBe(0);
});

it('logs every switch - who, when, the old and the new value - and lets no one switch a shop outside their scope', function () {
    $brand = bvBrand();
    $bf = Shops::id('brandfashion');

    bvSwitch($brand['id'], 1, false);
    bvSwitch($brand['id'], 1, false);                           // the same value again: nothing written, nothing logged
    bvSwitch($brand['id'], 1, true);

    $rows = T::rows(DB::table('core_activity_log')->where('subject_type', 'catalog_brands')->where('subject_id', $brand['id'])->orderBy('id')
        ->get(['changes', 'user_id', 'created_at', 'storefront_id'])->map(fn ($r) => (array) $r)->all());
    expect($rows)->toHaveCount(2);
    expect(json_decode(T::str($rows[0]['changes'] ?? null), true))->toBe(['shown_on_watchizer' => ['from' => true, 'to' => false]])
        ->and(json_decode(T::str($rows[1]['changes'] ?? null), true))->toBe(['shown_on_watchizer' => ['from' => false, 'to' => true]])
        ->and($rows[0]['user_id'] ?? null)->not->toBeNull()->and($rows[0]['created_at'] ?? null)->not->toBeNull()
        ->and(T::int($rows[0]['storefront_id'] ?? null))->toBe(1);

    // an administrator of Brand Fashion only: Watchizer's switch is not theirs (404), Brand Fashion's is
    $bfOnly = Staff::adminFor($bf);
    actingAs($bfOnly)->put("/manage/lookups/brands/{$brand['id']}/shops/1", ['shown' => false])->assertNotFound();
    expect(DB::table('storefront_brands_off')->where('brand_id', $brand['id'])->exists())->toBeFalse();
    actingAs($bfOnly)->put("/manage/lookups/brands/{$brand['id']}/shops/{$bf}", ['shown' => false])->assertRedirect();
    expect(DB::table('storefront_brands_off')->where('brand_id', $brand['id'])->pluck('storefront_id')->all())->toEqual([$bf]);
});

it('leaves a cart that holds a product of the hidden brand, and its checkout, exactly as they were', function () {
    CatalogFixture::assumeSwitched();
    $brand = bvBrand();
    $id = bvProduct($brand['id'], strtolower(Str::random(10)));
    $token = (string) Str::uuid();
    postJson(Shops::api('watchizer').'/api/v2/watchizer/cart/items', ['product_id' => $id, 'bucket' => 'Express', 'quantity' => 1], ['X-Guest-Token' => $token])->assertOk();
    $cart = fn (): array => T::arr(getJson(Shops::api('watchizer').'/api/v2/watchizer/cart', ['X-Guest-Token' => $token])->assertOk()->json('data'));
    $before = $cart();

    bvSwitch($brand['id'], 1, false);

    expect($cart())->toBe($before);
    $placed = postJson(Shops::api('watchizer').'/api/v2/watchizer/orders', [
        'address_line' => '12 Brand Street, Cairo', 'shipping_city_id' => bvCity(), 'phone' => '010'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        'guest_name' => 'Brand Buyer', 'guest_email' => 'brand-'.Str::random(6).'@example.test', 'payment_method' => 'cash',
        'total' => number_format(900.0 + BV_SHIP, 2, '.', ''),
    ], ['X-Guest-Token' => $token]);
    Assert::assertSame(201, $placed->status(), (string) $placed->getContent());
    $order = T::int(DB::table('orders')->where('order_number', T::str($placed->json('data.order_number')))->value('id'));
    expect(DB::table('order_items')->where('order_id', $order)->pluck('product_id')->all())->toEqual([$id])
        ->and(T::float(DB::table('order_items')->where('order_id', $order)->value('piece_price')))->toBe(900.0)
        ->and(T::float(DB::table('orders')->where('id', $order)->value('total_price_for_order')))->toBe(900.0 + BV_SHIP);
});

it('drops a hidden brand from the articles of that shop only (the article stays, without the brand)', function () {
    $brand = bvBrand();
    $bf = Shops::id('brandfashion');
    $read = function (string $code, string $slug): mixed {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }

        return T::arr(getJson(Shops::api($code).'/api/catalog/blog?slug='.$slug, ['Api-Code' => 'brand-visibility-test-key'])->assertOk()->json('blog'))['brand'] ?? null;
    };
    $slugs = [];
    foreach ([1 => 'watchizer', $bf => 'brandfashion'] as $sf => $code) {
        $slug = 'bv-article-'.$code.'-'.strtolower(Str::random(6));
        $id = app(BlogWriter::class)->save(null, [
            'storefront_id' => $sf, 'slug' => $slug, 'is_published' => true,
            'title' => ['ar' => 'عنوان '.$slug, 'en' => 'Title '.$slug],
            'body' => ['ar' => 'نص المقال', 'en' => "## Heading\nA paragraph."],
            'meta_title' => ['ar' => '', 'en' => 'Meta '.$slug], 'meta_description' => ['ar' => '', 'en' => ''],
        ]);
        DB::table('core_blogs')->where('id', $id)->update(['brand_id' => $brand['id']]);
        app(StorefrontCache::class)->flush($sf);
        $slugs[$code] = $slug;
    }
    expect(T::arr($read('watchizer', T::str($slugs['watchizer'] ?? null)))['slug'] ?? null)->toBe($brand['slug'])
        ->and(T::arr($read('brandfashion', T::str($slugs['brandfashion'] ?? null)))['slug'] ?? null)->toBe($brand['slug']);

    bvSwitch($brand['id'], 1, false);

    expect($read('watchizer', T::str($slugs['watchizer'] ?? null)))->toBeNull()
        ->and(T::arr($read('brandfashion', T::str($slugs['brandfashion'] ?? null)))['slug'] ?? null)->toBe($brand['slug']);
});
