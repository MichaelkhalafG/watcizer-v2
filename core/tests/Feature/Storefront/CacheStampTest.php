<?php

use App\Domain\Catalog\ProductWriter;
use App\Storefront\StorefrontCache;
use Illuminate\Support\Facades\DB;
use Tests\Support\T;

use function Pest\Laravel\getJson;

/*
 * The shops' page cache stamp (2026-11-28, Michael's M3): what each storefront app asks every few seconds, and whose
 * change makes it drop every page it holds. It must change on every kind of write a page can show - a flush (the
 * dashboard, an order, a stock change), a product forgotten on its own - and only for the storefront written to.
 */

function csStamp(string $code): string
{
    $res = getJson("/api/v2/{$code}/cache-stamp")->assertOk();
    expect(T::str($res->headers->get('Cache-Control')))->toContain('no-store');

    return T::str($res->json('data.stamp'));
}

it('answers a short hash that stays the same while nothing changes', function () {
    $a = csStamp('watchizer');
    expect($a)->toMatch('/^[0-9a-f]{20}$/')->and(csStamp('watchizer'))->toBe($a);
});

it('changes on a flush, a product forgotten on its own, and a forgotten card - each for its own storefront only', function () {
    $cache = app(StorefrontCache::class);
    $wz = csStamp('watchizer');
    $bf = csStamp('brandfashion');
    $bfId = T::int(DB::table('storefronts')->where('code', 'brandfashion')->value('id'));

    $cache->flush(1);
    $wz2 = csStamp('watchizer');
    expect($wz2)->not->toBe($wz)->and(csStamp('brandfashion'))->toBe($bf);

    $cache->forgetProduct(1, 12345);
    $wz3 = csStamp('watchizer');
    expect($wz3)->not->toBe($wz2);

    $cache->forgetCard($bfId, 12345);
    expect(csStamp('brandfashion'))->not->toBe($bf)->and(csStamp('watchizer'))->toBe($wz3);
});

it('changes when the dashboard writes a product of the shop (ProductWriter::flush, the writer\'s own invalidation)', function () {
    $pid = T::int(DB::table('storefront_product')->where('storefront_id', 1)->where('is_visible', 1)->orderBy('product_id')->value('product_id'));
    $before = csStamp('watchizer');
    app(ProductWriter::class)->flush($pid);
    expect(csStamp('watchizer'))->not->toBe($before);
});
