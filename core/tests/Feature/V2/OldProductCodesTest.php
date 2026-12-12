<?php

use App\Domain\Seo\OldProductCodes;
use Illuminate\Support\Facades\DB;
use Tests\Support\CatalogFixture;
use Tests\Support\Shops;
use Tests\Support\T;

use function Pest\Laravel\getJson;

/*
 * ITEM 14 (b) (Michael, 11 Dec 2026): an old product address nobody mapped. The ONE live product of the shop whose model
 * code the address ends in -> 301 to its stored slug; two live products -> no answer (404, never a guess); nothing in
 * the catalogue knows the address -> "gone" (the shop answers 410). A hidden product's slug, or a code a product that is
 * switched off (or live on the other shop) carries, keeps its 404: it may come back.
 */

/** A product with this sku on Brand Fashion (storefront 2), visible or not; its stored slug is 4b-test-<id>. */
function codeProduct(string $sku, bool $visible = true, bool $active = true, int $storefront = 2): int
{
    $id = CatalogFixture::product('watch', 900.0, $active);
    DB::table('catalog_products')->where('id', $id)->update(['sku' => $sku]);
    CatalogFixture::onStorefront($id, $visible, $storefront);

    return $id;
}

/** @return array<mixed>|null core's answer for a Brand Fashion address: the JSON body's data, null on its 404 */
function codeLookup(string $path): ?array
{
    $r = getJson(Shops::api('brandfashion').'/api/v2/brandfashion/redirect?path='.rawurlencode($path));
    if ($r->status() === 404) {
        return null;
    }
    $r->assertOk();
    $data = $r->json('data');

    return is_array($data) ? $data : [];
}

function freshCode(): string
{
    return 'QZ'.random_int(1000000, 9999999);
}

it('reads the codes an old slug names: any piece, two pieces joined, the digits of a glued piece; never a size or a year', function () {
    expect(OldProductCodes::candidates('tommy-hilfiger-watch-for-women-1782068'))->toContain('1782068')
        ->and(OldProductCodes::candidates('emporio-armanimens-aviator-chronograph-watch-ar11142-2'))->toContain('AR11142')
        ->and(OldProductCodes::candidates('michael-kors-watch-mk-5578'))->toContain('MK5578')
        ->and(OldProductCodes::candidates('michael-kors-watch-for-women-mk5578-gift-perfume-tester-30-ml'))->toContain('MK5578')
        ->and(OldProductCodes::candidates('michael-kors-watch-for-women-mk5578-gift-perfume-tester-30-ml'))->not->toContain('30ML')
        ->and(OldProductCodes::candidates('EmporioArmaniWatchForMenAR2462'))->toContain('AR2462')
        ->and(OldProductCodes::candidates('emporio-armani-watch-46-mm'))->toBe([])
        ->and(OldProductCodes::candidates('top-wallet-trends-in-2024'))->not->toContain('2024')
        ->and(OldProductCodes::candidates('backpack-with-zipper-closure'))->toBe([]);
});

it('sends an old address to the ONE live product of the shop that carries its code, at its stored slug', function () {
    $code = freshCode();
    $id = codeProduct($code);
    $slug = T::str(DB::table('storefront_product')->where('storefront_id', 2)->where('product_id', $id)->value('slug'));

    expect(codeLookup('/product/tommy-hilfiger-watch-for-men-'.strtolower($code)))->toBe(['to' => '/product/'.$slug, 'status' => 301])
        // the code written with a dash, and an old WordPress duplicate counter after it
        ->and(codeLookup('/product/some-old-name-'.strtolower(substr($code, 0, 2)).'-'.substr($code, 2).'-2'))->toBe(['to' => '/product/'.$slug, 'status' => 301]);
});

it('answers nothing (a 404) when two live products carry the code - never a guess between them', function () {
    $code = freshCode();
    codeProduct($code);
    codeProduct($code);

    expect(codeLookup('/product/a-watch-'.strtolower($code)))->toBeNull();
});

it('says GONE only when nothing in the catalogue knows the address', function () {
    expect(codeLookup('/product/an-old-watch-'.strtolower(freshCode())))->toBe(['to' => null, 'status' => 410])
        ->and(codeLookup('/product/backpack-with-zipper-closure-qx'))->toBe(['to' => null, 'status' => 410])
        ->and(codeLookup('/product/null'))->toBe(['to' => null, 'status' => 410]);
});

it('finds a code in the middle of an old address and in a glued one', function () {
    $code = freshCode();
    $id = codeProduct($code);
    $slug = T::str(DB::table('storefront_product')->where('storefront_id', 2)->where('product_id', $id)->value('slug'));

    expect(codeLookup('/product/michael-kors-watch-for-women-'.strtolower($code).'-gift-perfume-tester-30-ml'))->toBe(['to' => '/product/'.$slug, 'status' => 301])
        ->and(codeLookup('/product/MichaelKorsWatchForWomen'.$code))->toBe(['to' => '/product/'.$slug, 'status' => 301]);
});

it('reads the slug as it was meant: junk glued after it, a WordPress counter, a bare product id', function () {
    $id = codeProduct(freshCode());
    $slug = T::str(DB::table('storefront_product')->where('storefront_id', 2)->where('product_id', $id)->value('slug'));
    $want = ['to' => '/product/'.$slug, 'status' => 301];

    expect(codeLookup('/product/'.$slug.'&gsessionid=AbC-123'))->toBe($want)
        ->and(codeLookup('/product/'.$slug.'-16'))->toBe($want)
        ->and(codeLookup('/product/'.$id))->toBe($want);
    // the id of a product that is not live here is not gone, and not followed
    $hidden = codeProduct(freshCode(), false);
    expect(codeLookup('/product/'.$hidden))->toBeNull();
});

it('never calls a title-built address gone while a product has that title, nor an address in Arabic letters', function () {
    $id = codeProduct(freshCode(), false);
    $title = 'Watch Title Guard '.random_int(100, 999).' Silver Dial';
    DB::table('catalog_product_translations')->where('product_id', $id)->update(['title' => $title]);

    expect(codeLookup('/product/'.rawurlencode($title)))->toBeNull()
        ->and(codeLookup('/product/'.Illuminate\Support\Str::slug($title)))->toBeNull()
        ->and(codeLookup('/product/'.rawurlencode('ساعة-قديمة')))->toBeNull();
});

it('keeps the 404 for what may come back: a switched-off product\'s code, a hidden product\'s slug, a code live on the other shop only', function () {
    $off = freshCode();
    codeProduct($off, true, false);
    $hidden = codeProduct(freshCode(), false);
    $hiddenSlug = T::str(DB::table('storefront_product')->where('storefront_id', 2)->where('product_id', $hidden)->value('slug'));
    $other = freshCode();
    codeProduct($other, true, true, 1);

    expect(codeLookup('/product/old-name-'.strtolower($off)))->toBeNull()
        ->and(codeLookup('/product/'.$hiddenSlug))->toBeNull()
        ->and(codeLookup('/product/old-name-'.strtolower($other)))->toBeNull();
});

it('touches nothing but a one-segment product address, and a mapped row still wins', function () {
    $code = freshCode();
    codeProduct($code);

    expect(codeLookup('/product/x-'.strtolower($code).'/feed'))->toBeNull()
        ->and(codeLookup('/old-page-'.strtolower($code)))->toBeNull();

    DB::table('storefront_redirects')->insert([
        'storefront_id' => 2, 'from_hash' => App\Models\Storefront\StorefrontRedirect::hashPath('/product/mapped-'.strtolower($code)),
        'from_path' => '/product/mapped-'.strtolower($code), 'to_path' => '/listing', 'status' => 301, 'source' => 'bf_legacy',
        'hits' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(codeLookup('/product/mapped-'.strtolower($code)))->toBe(['to' => '/listing', 'status' => 301]);
});
