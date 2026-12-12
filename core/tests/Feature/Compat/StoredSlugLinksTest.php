<?php

use App\Compat\CompatServices;
use App\Domain\Catalog\TitleRedirects;
use App\Models\Storefront\StorefrontRedirect;
use App\Storefront\StorefrontCache;
use App\Support\LegacySlug;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CatalogFixture;
use Tests\Support\T;

use function Pest\Laravel\withHeaders;

/*
 * A product's URL is its STORED slug (2026-12-06, the Tissot ads). On 5 Dec the team added the model code to two
 * titles; an ad was built from the new title; that address had never been a slug, and the visitors got 404. Every
 * link now carries `storefront_product.slug`; the title's slug only FINDS a product from an old link (the shop then
 * redirects), and a title edit records a 301 from the old and the new title's URL to the stored slug.
 */

beforeEach(fn () => app(StorefrontCache::class)->flush(1));

function storedSlugProduct(string $titleEn): int
{
    $id = CatalogFixture::product('watch', 900.0);
    CatalogFixture::onStorefront($id);
    DB::table('catalog_product_translations')->where('product_id', $id)->where('locale', 'en')->update(['title' => $titleEn]);
    app(StorefrontCache::class)->flush(1);

    return $id;
}

function storedSlugOf(int $id, int $storefront = 1): string
{
    return T::str(DB::table('storefront_product')->where('storefront_id', $storefront)->where('product_id', $id)->value('slug'));
}

function titleRedirectTo(string $fromPath, int $storefront = 1): ?string
{
    $to = DB::table('storefront_redirects')->where('storefront_id', $storefront)->where('from_hash', StorefrontRedirect::hashPath($fromPath))->value('to_path');

    return is_string($to) ? $to : null;
}

it('finds a product by its stored slug, by its title\'s slug (an old link), and the stored slug wins a collision', function () {
    $a = storedSlugProduct('Stored Slug Probe Alpha TIS032');
    $b = storedSlugProduct('Stored Slug Probe Beta');
    // B's title is A's stored slug, spelled as a title: A owns the address
    DB::table('catalog_product_translations')->where('product_id', $b)->where('locale', 'en')->update(['title' => str_replace('-', ' ', storedSlugOf($a))]);
    app(StorefrontCache::class)->flush(1);
    $listing = app(CompatServices::class)->listing;

    expect($listing->idForParam(storedSlugOf($a)))->toBe($a)
        ->and($listing->idForParam(LegacySlug::make('Stored Slug Probe Alpha TIS032')))->toBe($a)
        ->and($listing->idForParam(storedSlugOf($b)))->toBe($b)
        ->and(LegacySlug::make(str_replace('-', ' ', storedSlugOf($a))))->toBe(storedSlugOf($a));
});

it('gives the card row the stored slug, so the shop links by it', function () {
    config(['compat.api_key' => 'stored-slug-test-key']);
    $id = storedSlugProduct('Stored Slug Probe Card');

    $hit = T::arr(withHeaders(['Api-Code' => 'stored-slug-test-key'])
        ->getJson('/api/catalog/product?slug='.rawurlencode(LegacySlug::make('Stored Slug Probe Card')))->assertOk()->json());
    $row = T::arr(T::arr($hit['products'])[0] ?? null);

    expect($row['id'] ?? null)->toBe($id)
        ->and($row['storefront_slug'] ?? null)->toBe(storedSlugOf($id));
});

it('records a 301 from the old and the new title\'s URL to the stored slug on a title edit, once', function () {
    $id = storedSlugProduct('Tissot PRS 516 Probe');
    DB::table('catalog_product_translations')->where('product_id', $id)->where('locale', 'en')->update(['title' => 'Tissot PRS 516 Probe TIS032']);

    $first = TitleRedirects::afterTitleEdit($id, 'Tissot PRS 516 Probe');
    $again = TitleRedirects::afterTitleEdit($id, 'Tissot PRS 516 Probe');

    $to = '/product/'.storedSlugOf($id);
    expect($first)->toBe(2)
        ->and($again)->toBe(0)
        ->and(titleRedirectTo('/product/tissot-prs-516-probe'))->toBe($to)
        ->and(titleRedirectTo('/product/tissot-prs-516-probe-tis032'))->toBe($to)
        ->and(DB::table('storefront_redirects')->where('to_path', $to)->value('source'))->toBe(TitleRedirects::SOURCE);
});

it('never shadows a live product address, and never overwrites a redirect another source wrote', function () {
    $a = storedSlugProduct('Shadow Probe A');
    $b = storedSlugProduct('Shadow Probe B');
    $live = storedSlugOf($b);
    $other = '/product/'.LegacySlug::make('Shadow Probe Old Woo');
    DB::table('storefront_redirects')->insert([
        'storefront_id' => 1, 'from_hash' => StorefrontRedirect::hashPath($other), 'from_path' => $other, 'to_path' => '/listing',
        'status' => 301, 'source' => 'woocommerce', 'hits' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(TitleRedirects::record(1, $live, storedSlugOf($a)))->toBe('live')
        ->and(TitleRedirects::record(1, LegacySlug::make('Shadow Probe Old Woo'), storedSlugOf($a)))->toBe('other')
        ->and(titleRedirectTo($other))->toBe('/listing')
        ->and(TitleRedirects::record(1, storedSlugOf($a), storedSlugOf($a)))->toBe('same')
        ->and(TitleRedirects::record(1, '', storedSlugOf($a)))->toBe('empty');
});

it('backfills every title URL with seo:title-redirects: a dry run writes nothing, --write once, a second run nothing', function () {
    $id = storedSlugProduct('Backfill Probe Watch 7');
    $from = '/product/backfill-probe-watch-7';

    Artisan::call('seo:title-redirects');
    $dry = Artisan::output();
    expect(titleRedirectTo($from))->toBeNull()
        ->and($dry)->toContain('DRY RUN')
        ->and($dry)->not->toContain('backfill-probe');                 // counts only

    Artisan::call('seo:title-redirects', ['--write' => true]);
    expect(titleRedirectTo($from))->toBe('/product/'.storedSlugOf($id));
    $rows = DB::table('storefront_redirects')->count();

    Artisan::call('seo:title-redirects', ['--write' => true]);
    expect(DB::table('storefront_redirects')->count())->toBe($rows);
});

it('moves a title redirect along when the stored slug changes, in one step', function () {
    $id = storedSlugProduct('Retarget Probe Watch');
    $old = storedSlugOf($id);
    TitleRedirects::afterTitleEdit($id, null);
    expect(titleRedirectTo('/product/retarget-probe-watch'))->toBe('/product/'.$old);

    // what PlacementWriter::recordSlugRedirect does after a slug change
    $method = new ReflectionMethod(App\Domain\Catalog\PlacementWriter::class, 'recordSlugRedirect');
    DB::table('storefront_product')->where('storefront_id', 1)->where('product_id', $id)->update(['slug' => 'retarget-probe-new-'.$id]);
    $method->invoke(app(App\Domain\Catalog\PlacementWriter::class), 1, $old, 'retarget-probe-new-'.$id);

    expect(titleRedirectTo('/product/retarget-probe-watch'))->toBe('/product/retarget-probe-new-'.$id)
        ->and(titleRedirectTo('/product/'.$old))->toBe('/product/retarget-probe-new-'.$id);
});
