<?php

use App\Console\Commands\GiftsDefaultTilesCommand;
use App\Domain\Addons\AddonWriter;
use App\Domain\Gifts\GiftGuide;
use App\Domain\Seasons\Seasons;
use App\Support\FullReplace;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

/*
 * THE GIFT GUIDE (the Christmas release, 2026-11-29): the team's page per shop (the content permission: data-entry
 * uses it), its tiles and gift picks, the data step that creates the four default tiles in four passes, and what the
 * shops read of it all (`GET /api/v2/{shop}/season`).
 */

beforeEach(function () {
    foreach (['storefront_gift_tiles', 'storefront_gift_picks', 'storefront_seasons', 'storefront_addon_choices', 'storefront_addons'] as $table) {
        DB::table($table)->delete();
    }
    Cache::forget(Seasons::cacheKey(1));
    Cache::forget(Seasons::cacheKey(2));
});

/**
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function ggTile(array $over = []): array
{
    return $over + ['title_en' => 'Gifts for him', 'title_ar' => 'هدايا له', 'image_path' => null, 'link' => '/listing?gender=Men', 'is_active' => true,
        'sort_order' => 1, FullReplace::MARKER => 1];
}

/** @return list<int> $n products on sale on a shop */
function ggProducts(int $storefrontId, int $n): array
{
    $ids = [];
    foreach (DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
        ->where('sp.storefront_id', $storefrontId)->where('sp.is_visible', 1)->where('p.is_active', 1)->whereNull('p.deleted_at')
        ->orderBy('sp.product_id')->limit($n)->pluck('sp.product_id') as $id) {
        $ids[] = T::int($id);
    }

    return $ids;
}

/** @return list<array<mixed>> the tiles as stored, without their dates */
function ggRows(): array
{
    $out = [];
    foreach (DB::table('storefront_gift_tiles')->orderBy('id')->get() as $r) {
        $row = (array) $r;
        unset($row['created_at'], $row['updated_at']);
        $out[] = $row;
    }

    return $out;
}

it('lets data-entry and an administrator edit a shop\'s tiles, inside their own shops, and refuses anybody else', function () {
    $entry = Staff::dataEntry();
    actingAs($entry)->get('/manage/storefronts/1/gift-guide')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Manage/GiftGuide/Index')->has('tiles', 0)->where('picks', [])->where('limits.tiles', GiftGuide::MAX_TILES));
    actingAs($entry)->post('/manage/storefronts/1/gift-guide/tiles', ggTile())->assertRedirect()->assertSessionHasNoErrors();
    $id = T::int(DB::table('storefront_gift_tiles')->where('storefront_id', 1)->value('id'));
    actingAs($entry)->put("/manage/storefronts/1/gift-guide/tiles/{$id}", ggTile(['title_en' => 'For him', 'image_path' => 'Category_type/him.webp', 'sort_order' => 2]))
        ->assertSessionHasNoErrors();
    actingAs(Staff::admin())->get('/manage/storefronts/1/gift-guide')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('tiles', 1)->where('tiles.0.title_en', 'For him')->where('tiles.0.sort_order', 2)
        ->where('tiles.0.image_url', fn (mixed $url): bool => is_string($url) && str_ends_with($url, 'Category_type/him.webp')));

    // the other shop's address cannot touch it; a grant for one shop does not reach the other
    actingAs($entry)->put("/manage/storefronts/2/gift-guide/tiles/{$id}", ggTile(['title_en' => 'x']))->assertNotFound();
    actingAs($entry)->delete("/manage/storefronts/2/gift-guide/tiles/{$id}")->assertNotFound();
    $scoped = Staff::dataEntryFor(2);
    actingAs($scoped)->get('/manage/storefronts/2/gift-guide')->assertOk();
    actingAs($scoped)->get('/manage/storefronts/1/gift-guide')->assertNotFound();
    actingAs($scoped)->post('/manage/storefronts/1/gift-guide/tiles', ggTile())->assertNotFound();
    actingAs(Staff::customer())->get('/manage/storefronts/1/gift-guide')->assertForbidden();
    expect(DB::table('storefront_gift_tiles')->count())->toBe(1)->and(T::str(DB::table('storefront_gift_tiles')->where('id', $id)->value('title_en')))->toBe('For him');

    actingAs(Staff::dataEntry())->delete("/manage/storefronts/1/gift-guide/tiles/{$id}")->assertRedirect();
    expect(DB::table('storefront_gift_tiles')->count())->toBe(0);
    expect(DB::table('core_activity_log')->where('subject_type', 'storefront_gift_tiles')->where('subject_id', $id)->orderBy('id')->pluck('action')->all())
        ->toBe(['created', 'updated', 'deleted']);
});

it('takes only a link inside the shop, and a whole form', function () {
    $entry = Staff::dataEntry();
    foreach (['https://example.invalid/x', '//example.invalid/x', 'category/watches', '/a b', '/x\\y', ''] as $bad) {
        actingAs($entry)->post('/manage/storefronts/1/gift-guide/tiles', ggTile(['link' => $bad]))->assertSessionHasErrors('link');
    }
    actingAs($entry)->post('/manage/storefronts/1/gift-guide/tiles', ggTile(['title_ar' => '']))->assertSessionHasErrors('title_ar');
    expect(DB::table('storefront_gift_tiles')->count())->toBe(0);
    foreach (['/category/watches', '/subtypes/perfumes', '/listing?gender=Women&brand=3', '/'] as $n => $good) {
        actingAs($entry)->post('/manage/storefronts/1/gift-guide/tiles', ggTile(['link' => $good, 'sort_order' => $n + 1]))->assertSessionHasNoErrors();
    }
    expect(DB::table('storefront_gift_tiles')->count())->toBe(4);
    $id = T::int(DB::table('storefront_gift_tiles')->orderBy('id')->value('id'));
    $partial = ggTile(['title_en' => 'Changed']);
    unset($partial[FullReplace::MARKER]);
    actingAs($entry)->put("/manage/storefronts/1/gift-guide/tiles/{$id}", $partial)->assertSessionHasErrors();
    expect(T::str(DB::table('storefront_gift_tiles')->where('id', $id)->value('title_en')))->toBe('Gifts for him');
});

it('saves the gift picks in the team\'s order, keeps only products placed on that shop, and each shop its own', function () {
    $mine = ggProducts(1, 3);
    $entry = Staff::dataEntry();
    actingAs($entry)->put('/manage/storefronts/1/gift-guide/picks', ['products' => [$mine[2], $mine[0], $mine[2], 999999991]])->assertRedirect()->assertSessionHasNoErrors();
    expect(GiftGuide::picks(1))->toBe([$mine[2], $mine[0]])->and(GiftGuide::picks(2))->toBe([]);
    actingAs($entry)->get('/manage/storefronts/1/gift-guide')->assertInertia(fn (AssertableInertia $page) => $page->where('picks', [$mine[2], $mine[0]]));
    // the picker's search is this page's own route, behind the same permission
    actingAs($entry)->getJson('/manage/storefronts/1/gift-guide/products?ids='.$mine[0])->assertOk()->assertJsonPath('data.0.id', $mine[0]);
    actingAs(Staff::customer())->getJson('/manage/storefronts/1/gift-guide/products?ids='.$mine[0])->assertForbidden();
    // replaced whole; an empty list clears them
    actingAs($entry)->put('/manage/storefronts/1/gift-guide/picks', ['products' => [$mine[1]]])->assertSessionHasNoErrors();
    expect(GiftGuide::picks(1))->toBe([$mine[1]]);
    actingAs($entry)->put('/manage/storefronts/1/gift-guide/picks', ['products' => []])->assertSessionHasNoErrors();
    expect(GiftGuide::picks(1))->toBe([]);
    actingAs($entry)->put('/manage/storefronts/1/gift-guide/picks', ['products' => ['abc']])->assertSessionHasErrors();
});

it('creates the four default tiles per shop in four passes: a dry run, the apply, a second run with nothing to do, an exact undo', function () {
    $before = ggRows();
    expect($before)->toBe([]);

    expect(Artisan::call('gifts:default-tiles'))->toBe(0);
    $dry = Artisan::output();
    expect(str_contains($dry, 'DRY RUN: 8 tile(s) would be created'))->toBeTrue()->and(ggRows())->toBe([]);

    expect(Artisan::call('gifts:default-tiles', ['--apply' => true]))->toBe(0);
    expect(str_contains(Artisan::output(), 'APPLIED: 8 tile(s) created.'))->toBeTrue();
    $after = ggRows();
    expect($after)->toHaveCount(8);
    foreach ([1, 2] as $sf) {
        $tiles = GiftGuide::tiles($sf);
        expect(array_column($tiles, 'seeded_key'))->toBe(['default:him', 'default:her', 'default:perfumes', 'default:watches'])
            ->and(array_column($tiles, 'link'))->toBe(['/listing?gender=Men', '/listing?gender=Women', '/subtypes/perfumes', '/category/watches'])
            ->and(array_column($tiles, 'title_ar'))->toBe(['هدايا له', 'هدايا لها', 'عطور', 'ساعات']);
        foreach ($tiles as $tile) {
            // a real catalogue photo, named by its path - and the perfume tile's is a PERFUME's
            expect(DB::table('catalog_product_images')->where('path', $tile['image_path'])->exists())->toBeTrue($tile['seeded_key'].' photo');
        }
        $perfume = T::int(DB::table('catalog_product_images')->where('path', $tiles[2]['image_path'])->value('product_id'));
        $node = T::int(DB::table('storefront_categories')->where('storefront_id', $sf)->where('slug', 'perfumes')->value('id'));
        expect(DB::table('storefront_category_product')->where('storefront_id', $sf)->where('storefront_category_id', $node)->where('product_id', $perfume)->exists())->toBeTrue();
    }

    expect(Artisan::call('gifts:default-tiles', ['--apply' => true]))->toBe(0);
    expect(str_contains(Artisan::output(), 'NOTHING TO DO'))->toBeTrue()->and(ggRows())->toBe($after);

    expect(Artisan::call('gifts:default-tiles', ['--undo' => true]))->toBe(0);
    expect(str_contains(Artisan::output(), 'UNDONE: 8 default tile(s) deleted.'))->toBeTrue()->and(ggRows())->toBe($before);
    expect(Artisan::call('gifts:default-tiles', ['--undo' => true]))->toBe(0);
    expect(str_contains(Artisan::output(), 'NOTHING TO UNDO'))->toBeTrue();
});

it('leaves a default tile the team changed, and a tile the team added, when the step is undone', function () {
    Artisan::call('gifts:default-tiles', ['--apply' => true]);
    $changed = T::int(DB::table('storefront_gift_tiles')->where('storefront_id', 1)->where('seeded_key', 'default:him')->value('id'));
    $entry = Staff::dataEntry();
    actingAs($entry)->put("/manage/storefronts/1/gift-guide/tiles/{$changed}", ggTile(['title_en' => 'For the man in your life']))->assertSessionHasNoErrors();
    actingAs($entry)->post('/manage/storefronts/1/gift-guide/tiles', ggTile(['title_en' => 'Bags', 'title_ar' => 'شنط', 'link' => '/category/fashion', 'sort_order' => 9]))->assertSessionHasNoErrors();

    expect(Artisan::call('gifts:default-tiles', ['--undo' => true]))->toBe(0);
    $out = Artisan::output();
    expect(str_contains($out, 'UNDONE: 7 default tile(s) deleted; 1 left as the team set them since: watchizer him'))->toBeTrue();
    expect(array_column(GiftGuide::tiles(1), 'title_en'))->toBe(['For the man in your life', 'Bags'])->and(GiftGuide::tiles(2))->toBe([]);
    // a page that does not exist on a shop gets no tile
    DB::table('storefront_gift_tiles')->delete();
    DB::table('storefront_categories')->where('storefront_id', 2)->where('slug', 'perfumes')->update(['is_active' => 0]);
    Artisan::call('gifts:default-tiles', ['--apply' => true]);
    expect(str_contains(Artisan::output(), 'brandfashion perfumes: SKIP'))->toBeTrue()
        ->and(array_column(GiftGuide::tiles(2), 'seeded_key'))->toBe(['default:him', 'default:her', 'default:watches'])
        ->and(GiftsDefaultTilesCommand::photoFor(2, 'category:perfumes'))->toBeNull()
        ->and(GiftsDefaultTilesCommand::photoFor(2, 'gender:Nobody'))->toBeNull();
});

it('tells a shop what its season layer draws: the season and its end, the first cart add-on, the active tiles, the picks on sale', function () {
    $none = getJson('/api/v2/watchizer/season')->assertOk();
    expect(T::str($none->headers->get('Cache-Control')))->toContain('no-store');
    expect($none->json('data'))->toBe(['season' => 'none', 'ends_at' => null, 'addon' => null, 'gift_guide' => [], 'gift_picks' => ['ids' => [], 'cards' => []]]);

    Seasons::save(1, 'xmas', null, '2027-01-08T00:00');
    $guide = app(GiftGuide::class);
    $guide->createTile(1, ggTile(['image_path' => 'Category_type/him.webp', 'sort_order' => 2]), null);
    $guide->createTile(1, ggTile(['title_en' => 'Watches', 'title_ar' => 'ساعات', 'link' => '/category/watches', 'sort_order' => 1]), null);
    $guide->createTile(1, ggTile(['title_en' => 'Hidden', 'is_active' => false, 'sort_order' => 3]), null);
    $guide->createTile(2, ggTile(['title_en' => 'The other shop']), null);
    $products = ggProducts(1, 6);
    $guide->setPicks(1, $products);
    // one pick is taken off sale on the shop: it is not told to the shop
    DB::table('storefront_product')->where('storefront_id', 1)->where('product_id', $products[1])->update(['is_visible' => 0]);
    $writer = app(AddonWriter::class);
    $form = ['name_en' => 'Gift wrapping', 'name_ar' => 'تغليف الهدايا', 'line_en' => null, 'line_ar' => null, 'image_path' => null, 'price' => 60, 'is_active' => true, 'sort_order' => 2];
    $writer->create(1, $form, null);
    $writer->create(1, ['name_en' => 'Off', 'sort_order' => 1, 'is_active' => false] + $form, null);

    $data = T::arr(getJson('/api/v2/watchizer/season')->assertOk()->json('data'));
    expect($data['season'])->toBe('xmas')->and($data['ends_at'])->toBe('2027-01-08T00:00')
        ->and(data_get($data, 'addon.name'))->toBe(['en' => 'Gift wrapping', 'ar' => 'تغليف الهدايا'])->and(T::float(data_get($data, 'addon.price')))->toBe(60.0)
        ->and(array_column(T::arr($data['gift_guide']), 'link'))->toBe(['/category/watches', '/listing?gender=Men'])
        ->and(data_get($data, 'gift_guide.1.title'))->toBe(['en' => 'Gifts for him', 'ar' => 'هدايا له'])
        ->and(data_get($data, 'gift_guide.0.image'))->toBeNull()
        ->and(str_ends_with(T::str(data_get($data, 'gift_guide.1.image.src')), '/Uploads_Images/Category_type/him.webp'))->toBeTrue();
    $live = array_values(array_diff($products, [$products[1]]));
    expect(data_get($data, 'gift_picks.ids'))->toBe($live)
        ->and(array_column(T::arr(data_get($data, 'gift_picks.cards')), 'id'))->toBe(array_slice($live, 0, 4));
    // the other shop is told its own
    $bf = T::arr(getJson('/api/v2/brandfashion/season')->json('data'));
    expect($bf['season'])->toBe('none')->and(array_column(T::arr($bf['gift_guide']), 'title'))->toBe([['en' => 'The other shop', 'ar' => 'هدايا له']])
        ->and(data_get($bf, 'gift_picks.ids'))->toBe([])->and($bf['addon'])->toBeNull();
});
