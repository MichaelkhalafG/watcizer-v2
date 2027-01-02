<?php

declare(strict_types=1);

use App\Domain\AdCatalog\AdCatalog;
use App\Domain\AdCatalog\AdCatalogBuilder;
use App\Domain\AdCatalog\AdCatalogWriter;
use App\Domain\Campaigns\CampaignPrices;
use App\Domain\Catalog\FieldRefusal;
use App\Domain\Inventory\StockWriteGuard;
use App\Feeds\GoogleFeed;
use App\Feeds\MetaFeed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CatalogFixture;
use Tests\Support\Scratch;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;

/*
 * THE AD CATALOG (2 Jan 2027, App\Domain\AdCatalog): which products go to Meta and Google, why, with what texts, and when
 * the two files are built. The feed directory is a scratch directory; everything else is inside the test's transaction.
 */

const AC_TOKEN = 'TestToken0123456789'.'abcdefghijklmnopqrstu';

beforeEach(function () {
    config()->set('feeds.path', Scratch::dir('feeds-ad'));
    config()->set('feeds.meta.watchizer.token', AC_TOKEN);
    config()->set('feeds.google.watchizer.token', AC_TOKEN);
    config()->set('feeds.meta.brandfashion.token', '');
    config()->set('feeds.google.brandfashion.token', '');
    foreach (['items', 'rules', 'builds', 'settings'] as $t) {
        DB::table('storefront_ad_catalog_'.$t)->delete();
    }
    DB::table('storefront_campaigns')->delete();
    CampaignPrices::forget(1);
});

/** @param  array<string, mixed>  $set */
function acProduct(array $set = [], float $price = 1000.0, int $units = 1): int
{
    $id = CatalogFixture::product('watch', $price);
    CatalogFixture::onStorefront($id);
    CatalogFixture::place($id, CatalogFixture::watchesRoot());
    app(StockWriteGuard::class)->allow(fn () => DB::table('catalog_products')->where('id', $id)->update($set + ['stock_express' => $units, 'stock_market' => 0, 'in_stock' => $units > 0 ? 1 : 0]));
    DB::table('storefront_product')->where('product_id', $id)->update(['effective_price' => $price]);

    return $id;
}

function acReason(int $id, int $sf = 1): string
{
    return T::str(DB::query()->fromSub(AdCatalog::query($sf), 'c')->where('id', $id)->value('reason'));
}

/**
 * A file as rows keyed by the product's id.
 *
 * @return array<int, array<string, string>>
 */
function acFile(string $feed): array
{
    $r = app(AdCatalogBuilder::class)->build($feed === 'meta' ? 'meta' : 'google', 'watchizer', 'refresh');
    $rows = [];
    $head = [];
    $h = fopen(T::str($r['path'] ?? ''), 'rb');
    while ($h !== false && ($line = fgetcsv($h, null, $feed === 'meta' ? ',' : "\t", '"', '')) !== false) {
        if ($head === []) {
            $head = $line;

            continue;
        }
        $row = [];
        foreach ($head as $i => $column) {
            $row[T::str($column)] = T::str($line[$i] ?? '');
        }
        $rows[T::int($row['id'] ?? null)] = $row;
    }

    return $rows;
}

/** A live campaign that sells the product at $price. */
function acCampaign(int $product, float $price, int $startMinutes = -60, int $endMinutes = 60): int
{
    $id = (int) DB::table('storefront_campaigns')->insertGetId(['storefront_id' => 1, 'name' => 'T', 'presentation' => 'flash_sale', 'is_active' => 1,
        'starts_at' => now()->addMinutes($startMinutes), 'ends_at' => now()->addMinutes($endMinutes), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('storefront_campaign_products')->insert(['campaign_id' => $id, 'product_id' => $product, 'position' => 0, 'price_mode' => 'price', 'price_value' => $price]);
    CampaignPrices::forget(1);

    return $id;
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function acPost(string $path, array $body = [], string $method = 'POST'): TestResponse
{
    return actingAs(Staff::admin())->json($method, '/manage/storefronts/1/ad-catalog'.$path, $body);
}

it('gives every product one reason, in the order of the plan', function () {
    $in = acProduct();
    $hidden = acProduct();
    DB::table('storefront_product')->where('product_id', $hidden)->where('storefront_id', 1)->update(['is_visible' => 0]);
    $inactive = acProduct(['is_active' => 0]);
    $later = acProduct();
    DB::table('storefront_product')->where('product_id', $later)->where('storefront_id', 1)->update(['published_at' => now()->addDay()]);
    $elsewhere = CatalogFixture::product('watch', 900.0);
    $matched = acProduct(['search_class' => 'hidden', 'search_override' => null]);
    $config = acProduct();
    config()->set('feeds.meta.watchizer.exclude', [$config]);

    expect(acReason($in))->toBe('in')->and(acReason($hidden))->toBe('hidden')->and(acReason($inactive))->toBe('inactive')
        ->and(acReason($later))->toBe('not_yet')->and(acReason($elsewhere))->toBe('not_placed')->and(acReason($config))->toBe('config')
        ->and(acReason($matched))->toBe('search_rule');
    expect(array_sum(AdCatalog::counts(1)))->toBe(DB::table('catalog_products')->whereNull('deleted_at')->count());
});

it('leaves a product out by each rule, and a choice on the product beats the rule', function () {
    $sold = acProduct([], 1000.0, 0);
    $cheap = acProduct([], 51.0);
    $dear = acProduct([], 990000.0);
    $brand = T::int(DB::table('catalog_products')->where('id', $cheap)->value('brand_id'));
    $w = app(AdCatalogWriter::class);

    $rule = ['kind' => 'out_of_stock', 'target_id' => null, 'amount' => null];
    $before = count(AdCatalog::included(1));
    $removes = AdCatalog::ruleRemoves(1, $rule);
    $w->addRule(1, $rule, null);
    expect(acReason($sold))->toBe('rule_stock')->and($before - count(AdCatalog::included(1)))->toBe($removes)->and($removes)->toBeGreaterThan(0);
    $w->addRule(1, ['kind' => 'price_below', 'target_id' => null, 'amount' => 52.0], null);
    $w->addRule(1, ['kind' => 'price_above', 'target_id' => null, 'amount' => 980000.0], null);
    expect(acReason($cheap))->toBe('rule_price')->and(acReason($dear))->toBe('rule_price');
    $w->choose(1, [$cheap, $sold], 'in', null);
    expect(acReason($cheap))->toBe('in_chosen')->and(acReason($sold))->toBe('in_chosen');
    $w->choose(1, [$cheap], null, null);
    expect(acReason($cheap))->toBe('rule_price');
    DB::table('storefront_ad_catalog_rules')->delete();
    $w->addRule(1, ['kind' => 'brand', 'target_id' => $brand, 'amount' => null], null);
    expect(acReason($cheap))->toBe('rule_brand');
    DB::table('storefront_ad_catalog_rules')->delete();
    // a rule on the top category takes what is under it too
    $child = CatalogFixture::child(CatalogFixture::watchesRoot(), 'Ad test child')['id'];
    DB::table('storefront_category_product')->where('product_id', $cheap)->delete();
    CatalogFixture::place($cheap, T::int($child));
    $w->addRule(1, ['kind' => 'category', 'target_id' => CatalogFixture::watchesRoot(), 'amount' => null], null);
    expect(acReason($cheap))->toBe('rule_category')->and(acReason($cheap, 2))->toBe('not_placed');
    expect(fn () => $w->addRule(1, ['kind' => 'brand', 'target_id' => null, 'amount' => null], null))->toThrow(FieldRefusal::class);
});

it('a price rule reads the campaign price while the campaign is live', function () {
    $id = acProduct([], 1000.0);
    app(AdCatalogWriter::class)->addRule(1, ['kind' => 'price_below', 'target_id' => null, 'amount' => 45.0], null);
    expect(acReason($id))->toBe('in');
    acCampaign($id, 40.0);
    expect(acReason($id))->toBe('rule_price');
});

it('the search-rule switch lets nothing in by itself, and off takes out what was included', function () {
    $id = acProduct(['search_class' => 'hidden', 'search_override' => null]);
    $before = count(AdCatalog::included(1));

    // the shop's name, typed
    acPost('/allow', ['on' => true, 'name' => 'wrong'], 'PUT')->assertRedirect();
    expect(AdCatalog::allowsSearchRule(1))->toBeFalse();
    acPost('/allow', ['on' => true, 'name' => T::str(DB::table('storefronts')->where('id', 1)->value('name'))], 'PUT')->assertRedirect();
    expect(AdCatalog::allowsSearchRule(1))->toBeTrue()->and(acReason($id))->toBe('search_allowed')->and(count(AdCatalog::included(1)))->toBe($before);

    acPost('/bulk', ['action' => 'in', 'ids' => [$id]])->assertRedirect();
    expect(acReason($id))->toBe('in_chosen')->and(AdCatalog::allowsSearchRule(2))->toBeFalse();
    acPost('/allow', ['on' => false], 'PUT')->assertRedirect();
    expect(acReason($id))->toBe('search_rule')->and(count(AdCatalog::included(1)))->toBe($before);
    // not switched on: an include does nothing for it
    DB::table('storefront_ad_catalog_items')->delete();
    acPost('/bulk', ['action' => 'in', 'ids' => [$id]])->assertRedirect();
    expect(DB::table('storefront_ad_catalog_items')->where('product_id', $id)->exists())->toBeFalse();
});

it('sends the same products to Meta and to Google, with the texts, photo and labels set for the catalogue only', function () {
    $id = acProduct();
    $out = acProduct();
    DB::table('catalog_product_images')->insert(['product_id' => $id, 'path' => 'Product/ad-second.webp', 'sort' => 5, 'is_cover' => 0]);
    acPost('/items/'.$id, ['title' => 'Steel Watch for the catalog', 'description' => 'Catalog words', 'image_path' => 'Product/ad-second.webp', 'label_3' => 'winter', 'label_4' => 'top'], 'PUT')->assertRedirect();
    acPost('/bulk', ['action' => 'out', 'ids' => [$out]])->assertRedirect();

    $meta = acFile('meta');
    $google = acFile('google');
    expect(array_key_exists($out, $meta))->toBeFalse()->and(count($google))->toBe(count($meta))->and(count($meta))->toBe(count(AdCatalog::included(1)));
    $line = $meta[$id] ?? [];
    expect($line['title'] ?? '')->toBe('Steel Watch for the catalog')->and($line['description'] ?? '')->toBe('Catalog words')
        ->and($line['image_link'] ?? '')->toEndWith('/ad-second.webp')->and($line['custom_label_3'] ?? '')->toBe('winter')->and($line['custom_label_4'] ?? '')->toBe('top')
        ->and($google[$id]['title'] ?? '')->toBe('Steel Watch for the catalog')->and($google[$id]['custom_label_3'] ?? '')->toBe('winter');
    // the product itself is untouched, and the change is in the activity log
    expect(DB::table('catalog_product_translations')->where('product_id', $id)->where('title', 'Steel Watch for the catalog')->exists())->toBeFalse()
        ->and(DB::table('core_activity_log')->where('subject_type', 'storefront_ad_catalog_items')->where('subject_id', $id)->exists())->toBeTrue();
});

it('refuses a catalogue title that the search rule keeps out', function () {
    $id = acProduct();
    acPost('/items/'.$id, ['title' => 'Rolex replica watch'], 'PUT')->assertStatus(422);
    expect(DB::table('storefront_ad_catalog_items')->where('product_id', $id)->exists())->toBeFalse();
    acPost('/items/'.$id, ['image_path' => 'Product/not-mine.webp'], 'PUT')->assertStatus(422);
});

it('sends the campaign price with its dates, only while it is live', function () {
    $id = acProduct([], 1000.0);
    $plain = acFile('meta')[$id] ?? [];
    expect($plain['sale_price'] ?? '')->toBe('')->and($plain['sale_price_effective_date'] ?? '')->toBe('');
    acCampaign($id, 700.0);
    $live = acFile('meta')[$id] ?? [];
    expect($live['price'] ?? '')->toBe('1000.00 EGP')->and($live['sale_price'] ?? '')->toBe('700.00 EGP')
        ->and($live['sale_price_effective_date'] ?? '')->toMatch('#^\d{4}-\d\d-\d\dT\d\d:\d\d[+-]\d{4}/\d{4}-\d\d-\d\dT\d\d:\d\d[+-]\d{4}$#');
});

it('builds within a minute what was asked for, and when a campaign starts or ends, and not otherwise', function () {
    $builder = app(AdCatalogBuilder::class);
    expect($builder->due())->toBe([]);
    acPost('/refresh')->assertRedirect();
    expect($builder->due())->toHaveCount(2)->and($builder->due())->toBe([]);
    $row = DB::table('storefront_ad_catalog_builds')->orderByDesc('id')->first();
    expect(T::str($row->cause ?? ''))->toBe('refresh')->and($row->user_id ?? null)->not->toBeNull();

    $campaign = acCampaign(acProduct(), 700.0);
    expect($builder->due())->toHaveCount(2)->and($builder->due())->toBe([])
        ->and(DB::table('storefront_ad_catalog_builds')->where('cause', 'campaign')->count())->toBe(2);
    DB::table('storefront_campaigns')->where('id', $campaign)->update(['ends_at' => now()->subMinute()]);
    CampaignPrices::forget(1);
    expect($builder->due())->toHaveCount(2)->and($builder->due())->toBe([]);
});

it('never builds the same file twice at once, and asks again when it was busy', function () {
    $builder = app(AdCatalogBuilder::class);
    $lock = Cache::lock('ad-catalog:meta:watchizer', 60);
    $lock->get();
    app(AdCatalogWriter::class)->askRebuild(1, null);
    expect($builder->build('meta', 'watchizer', 'refresh'))->toBeNull();
    $builder->due();
    expect(DB::table('storefront_ad_catalog_settings')->where('storefront_id', 1)->value('rebuild_at'))->not->toBeNull();
    $lock->release();
    expect($builder->due())->toHaveCount(2)->and(DB::table('storefront_ad_catalog_settings')->where('storefront_id', 1)->value('rebuild_at'))->toBeNull();
});

it('a failed build keeps the last good file, writes the error and leaves no half file', function () {
    acProduct();
    acFile('meta');
    $path = MetaFeed::path('watchizer');
    $good = file_get_contents($path);
    // everything out: an empty file never replaces a full one
    app(AdCatalogWriter::class)->addRule(1, ['kind' => 'price_above', 'target_id' => null, 'amount' => 0.0], null);
    expect(fn () => app(AdCatalogBuilder::class)->build('meta', 'watchizer', 'refresh'))->toThrow(RuntimeException::class);
    expect(file_get_contents($path))->toBe($good)->and(glob(dirname($path).'/*.tmp*') ?: [])->toBe([])
        ->and(DB::table('storefront_ad_catalog_builds')->orderByDesc('id')->value('error'))->not->toBeNull();
    expect(app(AdCatalogBuilder::class)->due())->toHaveCount(2)->and(app(AdCatalogBuilder::class)->due())->toBe([]);
});

it('shows the page, its filters, the preview of a product and the rule count', function () {
    $id = acProduct([], 990000.0);
    $admin = Staff::admin();
    actingAs($admin)->get('/manage/storefronts/1/ad-catalog?q='.$id)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Manage/AdCatalog/Index')->has('rows')->has('counts')->has('feeds.list', 2));
    foreach (['state=in', 'state=out', 'reason=not_placed', 'stock=out', 'stock=in', 'page=9999', 'category='.CatalogFixture::watchesRoot(), 'brand=1'] as $filter) {
        actingAs($admin)->get('/manage/storefronts/1/ad-catalog?'.$filter)->assertOk();
    }
    $preview = actingAs($admin)->getJson('/manage/storefronts/1/ad-catalog/items/'.$id)->assertOk();
    expect($preview->json('data.meta.id'))->toBe((string) $id)->and($preview->json('data.google.id'))->toBe((string) $id)->and($preview->json('data.meta.google_group_id'))->toBeNull();
    expect(actingAs($admin)->getJson('/manage/storefronts/1/ad-catalog/rules/count?kind=price_above&amount=980000')->assertOk()->json('data'))->toBeGreaterThan(0);
    // a shop whose files are not switched on still shows its list and its preview
    actingAs($admin)->get('/manage/storefronts/2/ad-catalog')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('feeds.list.0.on', false)->where('feeds.list.0.url', null));
    CatalogFixture::onStorefront($id, true, 2);
    expect(actingAs($admin)->getJson('/manage/storefronts/2/ad-catalog/items/'.$id)->assertOk()->json('data.meta.price'))->toContain('EGP');
});

it('changes everything the filters show in one action', function () {
    acProduct([], 990000.0);
    acProduct([], 990001.0);
    $brand = T::int(DB::table('catalog_products')->orderByDesc('id')->value('brand_id'));
    $shown = DB::query()->fromSub(AdCatalog::query(1), 'c')->join('catalog_products as p', 'p.id', '=', 'c.id')->where('p.brand_id', $brand)->where('reason', '<>', 'not_placed')->count();
    acPost('/bulk?brand='.$brand, ['action' => 'labels', 'all' => true, 'label_3' => 'b'])->assertRedirect();
    expect(DB::table('storefront_ad_catalog_items')->where('label_3', 'b')->count())->toBe($shown)->and($shown)->toBeGreaterThan(1);
});

it('is for administrators and the developer only, each on the shops they have', function () {
    foreach ([Staff::dataEntry(), Staff::customer()] as $other) {
        actingAs($other)->getJson('/manage/storefronts/1/ad-catalog')->assertForbidden();
        actingAs($other)->postJson('/manage/storefronts/1/ad-catalog/refresh')->assertForbidden();
    }
    actingAs(Staff::adminFor(2))->getJson('/manage/storefronts/1/ad-catalog/status')->assertNotFound();
    actingAs(Staff::adminFor(2))->getJson('/manage/storefronts/2/ad-catalog/status')->assertOk();
    actingAs(Staff::developer())->getJson('/manage/storefronts/1/ad-catalog/status')->assertOk();
});

it('the two files carry the new columns and no helper column', function () {
    acFile('meta');
    $first = T::str(fgets(fopen(MetaFeed::path('watchizer'), 'rb') ?: throw new RuntimeException('no file')));
    expect(str_contains($first, 'sale_price_effective_date,item_group_id,color,size'))->toBeTrue()->and(str_contains($first, 'google_group_id'))->toBeFalse();
    acFile('google');
    $head = explode("\t", trim((string) fgets(fopen(GoogleFeed::path('watchizer'), 'rb') ?: throw new RuntimeException('no file'))));
    expect($head)->toContain('item_group_id')->toContain('custom_label_4');
});
