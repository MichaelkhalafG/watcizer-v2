<?php

use App\Domain\Content\SitePaths;
use App\Storefront\StorefrontCache;
use Illuminate\Support\Facades\DB;
use Tests\Support\CatalogFixture;
use Tests\Support\T;

/*
 * THE GATE'S LINK CHECK ASKS WHETHER THE SHOP SERVES THE ADDRESS (CHECKUP L3, Michael 6 Dec 2026). /category/<s> is a
 * depth-1 node of the shop's tables, /subtypes/<s> a depth-2 node (active, in the menu, holding a visible product; the
 * slug is the English name slugged); /listing?<filters> must name filters the shop reads, resolve them, and hold at
 * least one product. Built on a small tree of the test's own, inside its transaction.
 */

/** @return array{root: int, child: int, product: int, gender: string} a root > child tree with one live product in the child */
function spTree(): array
{
    $root = CatalogFixture::root('Sitepaths Root Qx', 'جذر اختبار المسارات');
    $child = CatalogFixture::child($root['id'], 'Sitepaths Child Qx', 'فرع اختبار المسارات');
    $product = CatalogFixture::product();
    CatalogFixture::place($product, $child['id']);
    CatalogFixture::onStorefront($product);
    $gender = T::str(DB::table('catalog_gender_translations')->where('locale', 'en')
        ->where('gender_id', T::int(DB::table('catalog_product_gender')->where('product_id', $product)->value('gender_id')))->value('name'));
    spFresh();

    return ['root' => $root['id'], 'child' => $child['id'], 'product' => $product, 'gender' => $gender];
}

/** Forget what SitePaths and the shop's listing index have read (the test changed the catalogue). */
function spFresh(): void
{
    SitePaths::forget();
    app(StorefrontCache::class)->flush(1);
}

function spServes(string $href): bool
{
    return SitePaths::exists(1, $href);
}

it('takes a depth-1 node as /category and not as /subtypes, a depth-2 node the other way round, by its English name', function () {
    spTree();

    expect(spServes('/category/sitepaths-root-qx'))->toBeTrue()
        ->and(spServes('/ar/category/sitepaths-root-qx'))->toBeTrue()
        ->and(spServes('/subtypes/sitepaths-root-qx'))->toBeFalse()
        ->and(spServes('/subtypes/sitepaths-child-qx'))->toBeTrue()
        ->and(spServes('/ar/subtypes/sitepaths-child-qx/'))->toBeTrue()
        ->and(spServes('/category/sitepaths-child-qx'))->toBeFalse()
        // a slug the shop would only match partially (and redirect): not the clean address
        ->and(spServes('/category/sitepaths-root'))->toBeFalse()
        ->and(spServes('/category/sitepaths-root-qx/sitepaths-child-qx'))->toBeFalse();
});

it('refuses a node that is switched off or hidden from the menu, and one without a live product', function () {
    $t = spTree();

    // the shop's own lists check each node's own flags, not its parent's: a switched-off root leaves its sub-type served
    DB::table('storefront_categories')->where('id', $t['root'])->update(['is_active' => 0]);
    spFresh();
    expect(spServes('/category/sitepaths-root-qx'))->toBeFalse()
        ->and(spServes('/subtypes/sitepaths-child-qx'))->toBeTrue();

    // hidden from the menu (Watchizer's women-collection): neither address
    DB::table('storefront_categories')->where('id', $t['child'])->update(['show_in_menu' => 0]);
    spFresh();
    expect(spServes('/subtypes/sitepaths-child-qx'))->toBeFalse()
        ->and(spServes('/category/sitepaths-child-qx'))->toBeFalse();

    // active and in the menu, but no live product under it
    CatalogFixture::root('Sitepaths Empty Qx', 'فارغ');
    DB::table('storefront_categories')->where('id', $t['root'])->update(['is_active' => 1]);
    DB::table('storefront_categories')->where('id', $t['child'])->update(['show_in_menu' => 1]);
    spFresh();
    expect(spServes('/category/sitepaths-empty-qx'))->toBeFalse()
        ->and(spServes('/category/sitepaths-root-qx'))->toBeTrue();

    // its only product switched off: the node goes with it
    DB::table('catalog_products')->where('id', $t['product'])->update(['is_active' => 0]);
    spFresh();
    expect(spServes('/category/sitepaths-root-qx'))->toBeFalse()
        ->and(spServes('/subtypes/sitepaths-child-qx'))->toBeFalse();
});

it('reads the /listing query instead of dropping it: known filters with products pass, an unknown value or filter does not', function () {
    $t = spTree();
    $other = T::str(DB::table('catalog_gender_translations')->where('locale', 'en')->where('name', '<>', $t['gender'])->orderBy('gender_id')->value('name'));

    expect(spServes('/listing'))->toBeTrue()
        ->and(spServes('/listing?gender='.rawurlencode($t['gender'])))->toBeTrue()
        ->and(spServes('/ar/listing?subType=sitepaths-child-qx'))->toBeTrue()
        ->and(spServes('/listing?category=sitepaths-root-qx&page=1#top'))->toBeTrue()
        ->and(spServes('/listing?gender=Nobody'))->toBeFalse()
        ->and(spServes('/listing?subType=no-such-sub-type'))->toBeFalse()
        ->and(spServes('/listing?brand=no-such-brand'))->toBeFalse()
        ->and(spServes('/listing?dialColor=black'))->toBeFalse()             // a filter the gate cannot judge
        ->and(spServes('/listing?gender='))->toBeFalse()
        // every value resolves, but together they give an empty listing (the child holds only a product of another gender)
        ->and(spServes('/listing?subType=sitepaths-child-qx&gender='.rawurlencode($other)))->toBeFalse();
});

it('keeps every other page as it was: home, trust and campaign pages, brands, articles, products, unknown paths', function () {
    $t = spTree();
    $brand = T::str(DB::table('catalog_brands')->where('id', T::int(DB::table('catalog_products')->where('id', $t['product'])->value('brand_id')))->value('slug'));
    $slug = '4b-test-'.$t['product'];
    $blog = DB::table('core_blogs')->where('storefront_id', 1)->whereNotNull('published_at')->value('slug');

    expect(spServes('/'))->toBeTrue()
        ->and(spServes('/ar'))->toBeTrue()
        ->and(spServes('/blogs'))->toBeTrue()
        ->and(spServes('/about-us'))->toBeTrue()
        ->and(spServes('/contact-us?x=1'))->toBeTrue()
        ->and(spServes('/hot-deals'))->toBeTrue()
        ->and(spServes('/brand/'.$brand))->toBeTrue()
        ->and(spServes('/product/'.$slug))->toBeTrue()
        ->and(spServes('/product/no-such-product-qx'))->toBeFalse()
        ->and(spServes('/somewhere-else'))->toBeFalse();
    if (is_string($blog)) {
        expect(spServes('/blog/'.$blog))->toBeTrue();
    }
    expect(spServes('/blog/no-such-article-qx'))->toBeFalse();
});
