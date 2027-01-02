<?php

declare(strict_types=1);

use App\Compat\CompatServices;
use App\Compat\CompatStorefront;
use App\Domain\Campaigns\CampaignWriter;
use App\Domain\Catalog\FieldRefusal;
use App\Domain\Catalog\GroupAddress;
use App\Domain\Catalog\GroupNames;
use App\Domain\Catalog\PlacementWriter;
use App\Domain\Catalog\ProductGroupWriter;
use App\Domain\Catalog\SearchExposure;
use App\Domain\Catalog\TitleRedirects;
use App\Domain\Inventory\InventoryService;
use App\Domain\Inventory\StockWriteGuard;
use App\Models\Storefront\StorefrontRedirect;
use App\Storefront\ProductGroups;
use App\Storefront\StorefrontCache;
use App\Support\LegacySlug;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\put;
use function Pest\Laravel\post;
use function Pest\Laravel\get;
use function Pest\Laravel\delete;
use function Pest\Laravel\getJson;
use function Pest\Laravel\withoutMiddleware;

/*
 * PRODUCT GROUPS (2 Jan 2027): every colour or size is a product; a group links them. What is under test: one group per
 * product, the address rules, the group's page and card on both shops, its place in every list, and that a product without
 * a group answers exactly what it did.
 */

beforeEach(function () {
    withoutMiddleware(ThrottleRequests::class);
    foreach (['storefront_product_groups', 'catalog_product_group_members', 'catalog_product_groups', 'storefront_campaign_products'] as $table) {
        DB::table($table)->delete();
    }
    pgFlush();
});

function pgFlush(): void
{
    foreach ([1, 2] as $sf) {
        app(StorefrontCache::class)->flush($sf);
    }
}

/**
 * $n products shown on BOTH shops, with a price of their own (1000, 1100, 1200 …), in stock, without old options.
 *
 * @return list<int>
 */
function pgProducts(int $n, int $skip = 0): array
{
    $ids = [];
    foreach (DB::table('storefront_product as sp')->join('storefront_product as s2', fn (JoinClause $j) => $j->on('s2.product_id', '=', 'sp.product_id')->where('s2.storefront_id', '=', 2)->where('s2.is_visible', '=', 1))
        ->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
        ->where('sp.storefront_id', 1)->where('sp.is_visible', 1)->whereNull('p.deleted_at')->where('p.is_active', 1)->whereNull('p.search_override')->where('p.family', 'watch')
        ->whereIn('p.brand_id', fn (Builder $q) => $q->select('id')->from('catalog_brands')->where('is_active', 1))
        ->whereNotExists(fn (Builder $q) => $q->select(DB::raw('1'))->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id'))
        ->orderBy('p.id')->skip($skip)->limit($n)->pluck('p.id') as $i => $id) {
        $ids[] = $id = T::int($id);
        $price = 1000 + 100 * T::int($i);
        DB::table('catalog_products')->where('id', $id)->update(['selling_price' => $price, 'sale_price' => null, 'search_override' => 1]);
        DB::table('storefront_product')->where('product_id', $id)->update(['price_override' => null, 'sale_price_override' => null, 'effective_price' => $price, 'effective_sale_price' => null]);
        pgStock($id, 3);
    }
    expect($ids)->toHaveCount($n);
    pgFlush();

    return $ids;
}

function pgStock(int $id, int $units): void
{
    app(StockWriteGuard::class)->allow(fn () => DB::table('catalog_products')->where('id', $id)->update(['stock_express' => $units, 'stock_market' => 0, 'in_stock' => $units > 0]));
    pgFlush();
}

/** @return list<int> */
function pgIds(string $table, int $n): array
{
    return array_values(array_map(T::int(...), DB::table($table)->orderBy('id')->limit($n)->pluck('id')->all()));
}

/**
 * @param  list<int>  $ids
 * @param  array<string, mixed>  $over
 */
function pgGroup(array $ids, array $over = [], ?int $id = null, bool $move = false): int
{
    $colors = pgIds('catalog_colors', count($ids));
    $sizes = pgIds('catalog_sizes', count($ids));
    $bySize = (bool) ($over['by_size'] ?? false);
    $byColor = (bool) ($over['by_color'] ?? true);
    $members = [];
    foreach ($ids as $i => $pid) {
        $members[] = ['product_id' => $pid, 'color_id' => $byColor ? $colors[$i] : null, 'size_id' => $bySize ? $sizes[$i] : null, 'other_ar' => null, 'other_en' => null];
    }
    $shop = ['is_visible' => true, 'slug' => null, 'meta_title_ar' => null, 'meta_title_en' => null, 'meta_description_ar' => null, 'meta_description_en' => null];

    /** @phpstan-ignore argument.type (the test's own overrides) */
    return app(ProductGroupWriter::class)->save($id, $over + [
        'by_color' => $byColor, 'by_size' => $bySize, 'by_other' => false, 'other_name_ar' => null, 'other_name_en' => null,
        'title_ar' => 'ساعة اختبار زمردية بجميع الألوان', 'title_en' => 'Zumurrud Test Watch - All colours',
        'description_ar' => 'وصف', 'description_en' => 'Text', 'image_path' => null, 'default_product_id' => $ids[0],
        'members' => $members, 'shops' => [1 => $shop, 2 => $shop],
    ], $move, null);
}

function pgSlug(int $productId, int $sf = 1): string
{
    return T::str(DB::table('storefront_product')->where('storefront_id', $sf)->where('product_id', $productId)->value('slug'));
}

function pgRefused(Closure $do): string
{
    try {
        $do();
    } catch (FieldRefusal $e) {
        return $e->field();
    }

    return 'not refused';
}

/** @return array<mixed> */
function pgGet(string $path, string $shop = 'watchizer'): array
{
    return T::arr(getJson("/api/v2/{$shop}/{$path}")->assertOk()->json());
}

/* ── saving ─────────────────────────────────────────────────────────────── */

it('saves a group without changing its products, and the log says who was in it', function () {
    $ids = pgProducts(3);
    $before = DB::table('catalog_products')->whereIn('id', $ids)->orderBy('id')->get()->toJson().DB::table('storefront_product')->whereIn('product_id', $ids)->orderBy('id')->get()->toJson();
    $moves = DB::table('inventory_movements')->count();
    $id = pgGroup($ids);

    expect(DB::table('catalog_products')->whereIn('id', $ids)->orderBy('id')->get()->toJson().DB::table('storefront_product')->whereIn('product_id', $ids)->orderBy('id')->get()->toJson())->toBe($before)
        ->and(DB::table('inventory_movements')->count())->toBe($moves)
        ->and(DB::table('catalog_product_group_members')->where('group_id', $id)->orderBy('position')->pluck('product_id')->all())->toBe($ids)
        ->and(DB::table('storefront_product_groups')->where('group_id', $id)->pluck('slug')->unique()->all())->toBe(['zumurrud-test-watch-all-colours'])
        ->and(DB::table('core_activity_log')->where('subject_type', 'catalog_product_groups')->where('subject_id', $id)->value('action'))->toBe('created');
});

it('refuses what would confuse a customer', function () {
    $ids = pgProducts(2);
    $member = fn (int $pid, ?int $color): array => ['product_id' => $pid, 'color_id' => $color, 'size_id' => null, 'other_ar' => null, 'other_en' => null];
    $color = pgIds('catalog_colors', 1)[0];

    expect(pgRefused(fn () => pgGroup([$ids[0]])))->toBe('members')
        ->and(pgRefused(fn () => pgGroup($ids, ['by_color' => false])))->toBe('varies')
        ->and(pgRefused(fn () => pgGroup($ids, ['by_other' => true])))->toBe('other_name')
        ->and(pgRefused(fn () => pgGroup($ids, ['members' => [$member($ids[0], $color), $member($ids[1], $color)]])))->toBe('members.1')      // the same values
        ->and(pgRefused(fn () => pgGroup($ids, ['members' => [$member($ids[0], $color), $member($ids[1], null)]])))->toBe('members.1')       // a value missing
        ->and(pgRefused(fn () => pgGroup($ids, ['default_product_id' => 1])))->toBe('default_product_id')
        ->and(DB::table('catalog_product_groups')->count())->toBe(0);
});

it('refuses a product that still has an old option', function () {
    $ids = pgProducts(2);
    DB::table('catalog_product_variants')->insert(['product_id' => $ids[1], 'label' => 'Red', 'sku' => 'PG-OLD', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

    expect(pgRefused(fn () => pgGroup($ids)))->toBe('members');
});

it('keeps a product in one group: another group takes it only when asked to', function () {
    [$a, $b, $c, $d] = pgProducts(4);
    $first = pgGroup([$a, $b, $c]);
    expect(pgRefused(fn () => pgGroup([$a, $d])))->toBe('move');

    $second = pgGroup([$a, $d], [], null, true);
    expect(DB::table('catalog_product_group_members')->where('product_id', $a)->pluck('group_id')->all())->toBe([$second])
        ->and(DB::table('catalog_product_groups')->where('id', $first)->value('default_product_id'))->toBe($b);

    // and the database says it too, whatever the code does
    expect(fn () => DB::table('catalog_product_group_members')->insert(['group_id' => $first, 'product_id' => $a]))->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});

/* ── the address ────────────────────────────────────────────────────────── */

it('never takes an address that a product, a product name, another group or an old link has', function () {
    $ids = pgProducts(6);
    $taken = DB::table('storefront_product')->where('storefront_id', 1)->where('product_id', $ids[5]);
    $title = fn (string $name): array => ['title_en' => $name];

    // a product's address: shown, hidden, deleted
    foreach ([[], ['is_visible' => 0]] as $state) {
        $taken->update(['slug' => 'zumurrud-one'] + $state);
        $id = pgGroup([$ids[0], $ids[1]], $title('Zumurrud One'));
        expect(DB::table('storefront_product_groups')->where('group_id', $id)->orderBy('storefront_id')->pluck('slug')->all())->toBe(['zumurrud-one-2', 'zumurrud-one']);
        DB::table('catalog_product_groups')->where('id', $id)->delete();
    }
    DB::table('catalog_products')->where('id', $ids[5])->update(['deleted_at' => now()]);
    $id = pgGroup([$ids[0], $ids[1]], $title('Zumurrud One'));
    expect(DB::table('storefront_product_groups')->where('group_id', $id)->where('storefront_id', 1)->value('slug'))->toBe('zumurrud-one-2');

    // another group's
    $other = pgGroup([$ids[2], $ids[3]], $title('Zumurrud One 2'));
    expect(DB::table('storefront_product_groups')->where('group_id', $other)->where('storefront_id', 1)->value('slug'))->toBe('zumurrud-one-2-2');

    // a product's English name, which old links are made from
    DB::table('catalog_product_translations')->where('product_id', $ids[4])->where('locale', 'en')->update(['title' => 'Zumurrud Two']);
    pgGroup([$ids[2], $ids[3]], ['shops' => [1 => ['is_visible' => true, 'slug' => 'Zumurrud Two', 'meta_title_ar' => null, 'meta_title_en' => null, 'meta_description_ar' => null, 'meta_description_en' => null]]], $other);
    expect(DB::table('storefront_product_groups')->where('group_id', $other)->where('storefront_id', 1)->value('slug'))->toBe('zumurrud-two-2');

    // an old address that leads somewhere
    StorefrontRedirect::query()->create(['storefront_id' => 1, 'from_hash' => StorefrontRedirect::hashPath('/product/zumurrud-three'), 'from_path' => '/product/zumurrud-three', 'to_path' => '/product/x', 'status' => 301, 'source' => 'woocommerce']);
    pgGroup([$ids[2], $ids[3]], ['shops' => [1 => ['is_visible' => true, 'slug' => 'zumurrud-three', 'meta_title_ar' => null, 'meta_title_en' => null, 'meta_description_ar' => null, 'meta_description_en' => null]]], $other);
    expect(DB::table('storefront_product_groups')->where('group_id', $other)->where('storefront_id', 1)->value('slug'))->toBe('zumurrud-three-2');
});

it('keeps a product away from a group\'s address, by hand and by name', function () {
    $ids = pgProducts(3);
    pgGroup([$ids[0], $ids[1]], ['title_en' => 'Zumurrud Mine']);

    expect(GroupAddress::heldByGroup(1, 'zumurrud-mine'))->toBeTrue()
        ->and(pgRefused(fn () => app(PlacementWriter::class)->save(1, $ids[2], ['slug' => 'zumurrud-mine'])))->toBe('slug')
        ->and(TitleRedirects::record(1, 'zumurrud-mine', pgSlug($ids[2])))->toBe('live');
});

it('leads every old address to the new one in one step, back again, and to the default product when deleted', function () {
    $ids = pgProducts(2);
    $id = pgGroup($ids, ['title_en' => 'Zumurrud A']);
    $rename = fn (string $to) => pgGroup($ids, ['title_en' => 'Zumurrud A', 'shops' => [1 => ['is_visible' => true, 'slug' => $to, 'meta_title_ar' => null, 'meta_title_en' => null, 'meta_description_ar' => null, 'meta_description_en' => null]]], $id);
    $leads = fn (): array => DB::table('storefront_redirects')->where('storefront_id', 1)->where('source', 'group')->orderBy('from_path')->pluck('to_path', 'from_path')->all();

    // a changed name alone changes no address
    pgGroup($ids, ['title_en' => 'Something else'], $id);
    expect(DB::table('storefront_product_groups')->where('group_id', $id)->where('storefront_id', 1)->value('slug'))->toBe('zumurrud-a');

    $rename('zumurrud-b');
    $rename('zumurrud-c');
    expect($leads())->toBe(['/product/zumurrud-a' => '/product/zumurrud-c', '/product/zumurrud-b' => '/product/zumurrud-c']);
    $rename('zumurrud-a');
    expect($leads())->toBe(['/product/zumurrud-b' => '/product/zumurrud-a', '/product/zumurrud-c' => '/product/zumurrud-a']);

    app(ProductGroupWriter::class)->delete($id);
    $default = '/product/'.pgSlug($ids[0]);
    expect($leads())->toBe(['/product/zumurrud-a' => $default, '/product/zumurrud-b' => $default, '/product/zumurrud-c' => $default])
        ->and(pgGet('redirect?path=/product/zumurrud-a'))->toBe(['data' => ['to' => $default, 'status' => 301]]);
    getJson('/api/v2/watchizer/products/zumurrud-a')->assertNotFound();

    // and a product whose address changes later takes the old links along
    actingAs(Staff::admin());
    app(PlacementWriter::class)->save(1, $ids[0], ['slug' => 'zumurrud-product']);
    expect(collect($leads())->unique()->values()->all())->toBe(['/product/zumurrud-product']);
});

/* ── the name ───────────────────────────────────────────────────────────── */

it('suggests a name from what the products\' names share', function (array $titles, array $by, string $locale, string $expected) {
    /** @var list<string> $titles */
    expect(GroupNames::suggest($titles, (bool) $by[0], (bool) $by[1], (bool) $by[2], $locale === 'ar' ? 'ar' : 'en'))->toBe($expected);
})->with([
    'colour, Arabic' => [['جزمة حريمي تومي حمراء', 'جزمة حريمي تومي سوداء'], [1, 0, 0], 'ar', 'جزمة حريمي تومي بجميع الألوان'],
    'colour, English' => [['Tommy Women Shoes Red', 'Tommy Women Shoes Black', 'Tommy Women Shoes Navy Blue'], [1, 0, 0], 'en', 'Tommy Women Shoes - All colours'],
    'size, and a model code that differs' => [['Tommy Shoes FW-120 - Size 38', 'Tommy Shoes FW-121 - Size 39'], [0, 1, 0], 'en', 'Tommy Shoes - All sizes'],
    'colour and size' => [['تيشيرت بولو رجالي أحمر مقاس L', 'تيشيرت بولو رجالي أسود مقاس M'], [1, 1, 0], 'ar', 'تيشيرت بولو رجالي بجميع الألوان والمقاسات'],
    'another difference' => [['Rado True Round, Steel', 'Rado True Round, Leather'], [0, 0, 1], 'en', 'Rado True Round - All options'],
    'nothing in common' => [['Red Bag', 'Blue Watch'], [1, 0, 0], 'en', ''],
    'too little in common' => [['Bag Red', 'Bag Blue'], [1, 0, 0], 'en', ''],
]);

/* ── the page ───────────────────────────────────────────────────────────── */

it('answers the group\'s page on both shops: the default product, its options and every product\'s own page data', function (string $shop) {
    $ids = pgProducts(3);
    $sf = $shop === 'watchizer' ? 1 : 2;
    pgGroup($ids);
    $page = pgGet('products/zumurrud-test-watch-all-colours', $shop);
    $group = T::arr($page['group']);

    expect(T::arr($page['product'])['id'])->toBe($ids[0])
        ->and($group['page'])->toBeTrue()->and($group['by'])->toBe(['color'])->and($group['opens_on'])->toBe($ids[0])
        ->and(array_column(T::arr($group['members']), 'id'))->toBe($ids)
        ->and(T::arr($group['from']))->toMatchArray(['amount' => '1000.00', 'single' => false])
        ->and(T::arr($group['title'])['ar'])->toBe('ساعة اختبار زمردية بجميع الألوان')
        ->and(array_keys(T::arr($group['details'])))->toBe($ids);
    // each product's data on the group's page is its own page's, to the letter
    foreach ($ids as $pid) {
        $own = pgGet('products/'.pgSlug($pid, $sf), $shop);
        expect(T::arr($group['details'])[$pid])->toBe($own['product'])
            ->and(T::arr($own['group'])['page'])->toBeFalse()
            ->and(T::arr($own['group']))->not->toHaveKey('details')
            ->and(T::arr($own['group'])['slug'])->toBe('zumurrud-test-watch-all-colours');
    }
    expect(collect(array_column(T::arr($page['related']), 'id'))->intersect($ids)->all())->toBe([]);
})->with(['watchizer', 'brandfashion']);

it('leaves a product without a group exactly as it was', function () {
    [$a, $b, $c] = pgProducts(3);
    $before = getJson('/api/v2/watchizer/products/'.pgSlug($c))->assertOk()->content();
    pgGroup([$a, $b]);
    pgFlush();

    expect(getJson('/api/v2/watchizer/products/'.pgSlug($c))->content())->toBe($before)->and($before)->not->toContain('"group"');
});

it('opens on the first product in stock when the default is sold out, and keeps the sold-out one as an option', function () {
    $ids = pgProducts(3);
    $id = pgGroup($ids);
    pgStock($ids[0], 0);
    $page = pgGet('products/zumurrud-test-watch-all-colours');
    expect(T::arr($page['product'])['id'])->toBe($ids[1])
        ->and(T::arr($page['group'])['from'])->toMatchArray(['amount' => '1100.00', 'in_stock' => true])
        ->and(array_column(T::arr(T::arr($page['group'])['members']), 'id'))->toBe($ids);

    pgStock($ids[1], 0);
    pgStock($ids[2], 0);
    $page = pgGet('products/zumurrud-test-watch-all-colours');
    expect(T::arr($page['product'])['id'])->toBe($ids[0])->and(T::arr(T::arr($page['group'])['from'])['in_stock'])->toBeFalse();
    expect($id)->toBeGreaterThan(0);
});

it('follows a sale through the stock service by itself', function () {
    $ids = pgProducts(2);
    pgGroup($ids);
    expect(T::arr(T::arr(pgGet('products/'.pgSlug($ids[1]))['group'])['from'])['single'])->toBeFalse();
    app(InventoryService::class)->adjust(App\Domain\Inventory\StockTarget::product($ids[0]), 'express', -3, 'manual');

    expect(T::arr(T::arr(pgGet('products/'.pgSlug($ids[1]))['group'])['from']))->toMatchArray(['amount' => '1100.00', 'single' => true]);
});

it('drops a hidden product, and under two it is no group: its address leads to what is left for the time being', function () {
    $ids = pgProducts(3);
    pgGroup($ids);
    DB::table('storefront_product')->where('storefront_id', 1)->where('product_id', $ids[0])->update(['is_visible' => 0]);
    pgFlush();
    expect(array_column(T::arr(T::arr(pgGet('products/zumurrud-test-watch-all-colours')['group'])['members']), 'id'))->toBe([$ids[1], $ids[2]]);

    DB::table('catalog_products')->where('id', $ids[1])->update(['deleted_at' => now()]);
    pgFlush();
    getJson('/api/v2/watchizer/products/zumurrud-test-watch-all-colours')->assertNotFound();
    expect(pgGet('redirect?path=/product/zumurrud-test-watch-all-colours'))->toBe(['data' => ['to' => '/product/'.pgSlug($ids[2]), 'status' => 302]])
        ->and(pgGet('products/'.pgSlug($ids[2])))->not->toHaveKey('group');
    // the other shop shows two of them still
    expect(array_column(T::arr(T::arr(pgGet('products/zumurrud-test-watch-all-colours', 'brandfashion')['group'])['members']), 'id'))->toBe([$ids[0], $ids[2]]);

    DB::table('catalog_products')->where('id', $ids[2])->update(['is_active' => 0]);
    pgFlush();
    getJson('/api/v2/watchizer/redirect?path=/product/zumurrud-test-watch-all-colours')->assertNotFound();

    // shown again: the group is back by itself
    DB::table('catalog_products')->whereIn('id', $ids)->update(['is_active' => 1, 'deleted_at' => null]);
    pgFlush();
    expect(T::arr(pgGet('products/zumurrud-test-watch-all-colours')['product'])['id'])->toBe($ids[1]);
});

it('gives each product the right canonical address', function () {
    $ids = pgProducts(3);
    $canonicals = fn (): array => array_column(T::arr(T::arr(pgGet('products/'.pgSlug($ids[0]))['group'])['members']), 'canonical');

    $id = pgGroup($ids);
    expect($canonicals())->toBe([null, null, null]);                                             // colours: each its own

    pgGroup($ids, ['by_color' => false, 'by_size' => true], $id);
    expect($canonicals())->toBe(array_fill(0, 3, 'zumurrud-test-watch-all-colours'));            // only sizes: the group's page

    $color = pgIds('catalog_colors', 2);
    $size = pgIds('catalog_sizes', 2);
    $m = fn (int $i, int $c, int $s): array => ['product_id' => $ids[$i], 'color_id' => $color[$c], 'size_id' => $size[$s], 'other_ar' => null, 'other_en' => null];
    pgGroup($ids, ['by_size' => true, 'members' => [$m(0, 0, 0), $m(1, 0, 1), $m(2, 1, 0)]], $id);
    expect($canonicals())->toBe([null, pgSlug($ids[0]), null]);                                  // the first size of the colour
});

/* ── lists and search ───────────────────────────────────────────────────── */

it('stands once in every list, just before the first of its products, and no product moves', function (string $query) {
    $ids = pgProducts(3);
    $brand = T::str(DB::table('catalog_brands')->where('id', DB::table('catalog_products')->where('id', $ids[0])->value('brand_id'))->value('slug'));
    DB::table('catalog_products')->whereIn('id', $ids)->update(['brand_id' => DB::table('catalog_products')->where('id', $ids[0])->value('brand_id')]);
    $group = pgGroup($ids);
    pgFlush();
    $query = str_replace('BRAND', $brand, $query);
    $plain = [];
    $mixed = [];
    for ($page = 1; $page <= 60; $page++) {
        $a = pgGet("products?{$query}&per_page=24&page={$page}");
        $b = pgGet("products?{$query}&per_page=24&page={$page}&groups=1");
        $plain = [...$plain, ...array_column(T::arr($a['data']), 'id')];
        $mixed = [...$mixed, ...array_column(T::arr($b['data']), 'id')];
        expect(T::arr($b['meta'])['groups'])->toBe(1)->and(T::arr($a['meta']))->not->toHaveKey('groups')
            ->and(T::arr($b['meta'])['total'])->toBe(T::arr($a['meta'])['total']);
        if ($page >= T::int(T::arr($a['meta'])['last_page'])) {
            break;
        }
    }
    $at = array_search('g'.$group, $mixed, true);
    $firstOfThem = collect($plain)->search(fn (mixed $id): bool => in_array($id, $ids, true));

    expect($at)->toBe($firstOfThem)
        ->and(array_values(array_filter($mixed, is_int(...))))->toBe($plain)
        ->and(count(array_keys($mixed, 'g'.$group, true)))->toBe(1);
})->with(['brand, newest' => 'brand=BRAND&sort=newest', 'brand, cheapest' => 'brand=BRAND&sort=price_asc', 'brand, dearest' => 'brand=BRAND&sort=price_desc', 'a price filter' => 'brand=BRAND&price_min=1050&price_max=1250']);

it('is a card of its own: the lowest price a customer pays, the options, never a crossed-out price', function () {
    $ids = pgProducts(3);
    DB::table('storefront_product')->where('product_id', $ids[2])->update(['effective_sale_price' => 700]);
    $group = pgGroup($ids);
    pgFlush();
    $cards = array_values(array_filter(T::arr(pgGet('products?q='.rawurlencode('Zumurrud Test').'&groups=1')['data']), fn (mixed $c): bool => T::arr($c)['id'] === 'g'.$group));

    expect($cards)->toHaveCount(1);
    $card = T::arr($cards[0]);
    expect(T::arr($card['price']))->toMatchArray(['amount' => '700.00', 'sale_amount' => null, 'has_sale' => false])
        ->and($card['slug'])->toBe('zumurrud-test-watch-all-colours')
        ->and(T::arr($card['group'])['members'])->toHaveCount(3)
        ->and(T::arr(T::arr($card['group'])['from'])['single'])->toBeFalse();
});

it('is found by its own title, in both languages, and only by it', function () {
    $ids = pgProducts(2);
    $group = pgGroup($ids);
    foreach (['Zumurrud colours' => 'en', 'زمرديه' => 'ar'] as $term => $locale) {
        $found = array_column(T::arr(getJson('/api/v2/watchizer/products?groups=1&locale='.$locale.'&q='.rawurlencode($term))->assertOk()->json('data')), 'id');
        foreach (['g'.$group, ...$ids] as $want) {
            expect(in_array($want, $found, true))->toBeTrue($term.' '.$want);
        }
    }
    expect(array_column(T::arr(pgGet('products?groups=1&q=zumurrudx')['data']), 'id'))->toBe([]);
});

it('reads the groups of a list together: eight cost no more reads than two, and each is what it is when read alone', function () {
    $ids = pgProducts(16);
    $groups = [];
    $reads = function () use (&$groups, $ids): array {
        pgFlush();
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        $places = ProductGroups::onShop(1, fn (ProductGroups $g): array => $g->places(DB::table('storefront_product as sp')->where('sp.storefront_id', 1)->whereIn('sp.product_id', $ids)->orderByDesc('sp.product_id')));
        $count = $n;
        expect(count($places))->toBe(count($groups));
        $together = ProductGroups::onShop(1, fn (ProductGroups $g): array => array_map(fn (int $id): ?array => $g->group($id), $groups));
        pgFlush();
        $alone = ProductGroups::onShop(1, fn (ProductGroups $g): array => array_map(fn (int $id): ?array => $g->group($id), $groups));
        expect($together)->toBe($alone)->and($together)->not->toContain(null);

        return [$count, $places];
    };
    foreach ([0, 1] as $i) {
        $groups[] = pgGroup([$ids[2 * $i], $ids[2 * $i + 1]], ['title_en' => "Zumurrud many {$i}"]);
    }
    [$two] = $reads();
    foreach (range(2, 7) as $i) {
        $groups[] = pgGroup([$ids[2 * $i], $ids[2 * $i + 1]], ['title_en' => "Zumurrud many {$i}"]);
    }
    [$eight, $places] = $reads();
    expect($eight)->toBeLessThanOrEqual($two)->and($places[$ids[15]])->toBe($groups[7]);
});

/* ── related, sitemap, search rule ──────────────────────────────────────── */

it('answers related products for the group\'s page without its own products', function () {
    $ids = pgProducts(3);
    pgGroup($ids);
    $answer = pgGet('products/zumurrud-test-watch-all-colours/related');
    $related = array_column([...T::arr($answer['addons']), ...T::arr($answer['similar'])], 'id');
    expect($related)->not->toBe([])->and(collect($related)->intersect($ids)->all())->toBe([]);
});

it('lists the group in both sitemaps and leaves a size-only product out', function (int $sf) {
    $ids = pgProducts(2);
    $sitemap = function (string $locale) use ($sf): string {
        $file = (new CompatServices(app(StorefrontCache::class), app(InventoryService::class), CompatStorefront::pinned($sf)))->localeSitemap;
        $file->warm();                                                                            // what the schedule does every 5 minutes

        return (string) $file->urlset($locale);
    };
    $address = $sf === 2 ? pgSlug($ids[1], 2) : LegacySlug::orId(T::str(DB::table('catalog_product_translations')->where('product_id', $ids[1])->where('locale', 'en')->value('title')), $ids[1]);
    expect($sitemap('en'))->toContain('/product/'.$address.'</loc>');

    pgGroup($ids, ['by_color' => false, 'by_size' => true]);
    pgFlush();
    $english = T::str($sitemap('en'));
    expect($english)->toContain('/product/zumurrud-test-watch-all-colours</loc>')->and($english)->toContain('/ar/product/zumurrud-test-watch-all-colours"/>')
        ->and($english)->not->toContain('/product/'.$address.'</loc>')
        ->and($sitemap('ar'))->toContain('/ar/product/zumurrud-test-watch-all-colours</loc>');

    // every product kept from search engines: so is the group
    DB::table('catalog_products')->whereIn('id', $ids)->update(['search_override' => 0]);
    pgFlush();
    expect($sitemap('en'))->not->toContain('zumurrud-test-watch')
        ->and(T::arr(pgGet('products/zumurrud-test-watch-all-colours', $sf === 1 ? 'watchizer' : 'brandfashion')['group'])['search'])->toBe(SearchExposure::HIDDEN);
})->with([1, 2]);

/* ── the dashboard ──────────────────────────────────────────────────────── */

it('opens the Variants page for the entry team, saves, renames and deletes', function () {
    $ids = pgProducts(2);
    $colors = pgIds('catalog_colors', 2);
    actingAs(Staff::dataEntry());
    $body = ['by_color' => true, 'by_size' => false, 'by_other' => false, 'title_ar' => 'زمردة', 'title_en' => 'Zumurrud Page', 'default_product_id' => $ids[0],
        'members' => [['product_id' => $ids[0], 'color_id' => $colors[0]], ['product_id' => $ids[1], 'color_id' => $colors[1]]],
        'shops' => [['storefront_id' => 1, 'is_visible' => true], ['storefront_id' => 2, 'is_visible' => false]]];

    post('/manage/variants', $body)->assertSessionHasNoErrors()->assertRedirect();
    $id = T::int(DB::table('catalog_product_groups')->value('id'));
    get('/manage/variants')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Manage/Variants/Index')->where('groups.0.id', $id)->where('groups.0.count', 2)->where('groups.0.shops.0.shown', 2));
    get("/manage/variants/{$id}/edit")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('Manage/Variants/Form')->where('values.shops.0.slug', 'zumurrud-page')->where('values.members.1.product_id', $ids[1]));
    get('/manage/variants/create')->assertOk();
    getJson('/manage/variants/products?ids='.implode(',', $ids))->assertOk()->assertJsonPath('data.0.group.id', $id)->assertJsonPath('data.0.stock', 3);
    getJson('/manage/variants/products?q=zzzqqq')->assertOk()->assertJsonPath('data', []);
    getJson('/manage/variants/name?color=1&ids='.implode(',', $ids))->assertOk()->assertJsonStructure(['data' => ['ar', 'en']]);

    put("/manage/variants/{$id}", ['members' => [['product_id' => $ids[0], 'color_id' => $colors[0]], ['product_id' => $ids[1], 'color_id' => $colors[0]]]] + $body)->assertSessionHasErrors('members.1');
    delete("/manage/variants/{$id}")->assertRedirect('/manage/variants');
    expect(DB::table('catalog_product_groups')->count())->toBe(0)->and(DB::table('catalog_product_group_members')->count())->toBe(0);
});

it('is closed to an account that does not edit products', function () {
    actingAs(Staff::customer());
    get('/manage/variants')->assertForbidden();
});

it('leads a group\'s address to its default product for an undo, and takes exactly that back', function () {
    $ids = pgProducts(2);
    pgGroup($ids, ['title_en' => 'Zumurrud Undo', 'default_product_id' => $ids[1]]);
    $before = DB::table('storefront_redirects')->count();
    Artisan::call('catalog:group-addresses');
    expect(DB::table('storefront_redirects')->count())->toBe($before);

    Artisan::call('catalog:group-addresses', ['--to-products' => true]);
    $row = DB::table('storefront_redirects')->where('storefront_id', 1)->where('from_path', '/product/zumurrud-undo')->first(['to_path', 'status', 'source']);
    expect([$row->to_path ?? null, $row->status ?? null, $row->source ?? null])->toBe(['/product/'.pgSlug($ids[1]), 302, 'group_undo'])
        ->and(DB::table('storefront_redirects')->count())->toBe($before + 2);

    Artisan::call('catalog:group-addresses', ['--back' => true]);
    expect(DB::table('storefront_redirects')->count())->toBe($before);
});

it('puts the group\'s card among the campaign page\'s first products, before the first of its own', function () {
    [$a, $b] = pgProducts(2);
    $other = pgProducts(1, 2)[0];
    DB::table('storefront_product')->where('storefront_id', 1)->whereIn('product_id', [$a, $b, $other])->update(['effective_price' => '1000.00']);
    foreach ([$other => '500.00', $b => '600.00', $a => '700.00'] as $id => $sale) {
        DB::table('storefront_product')->where('storefront_id', 1)->where('product_id', $id)->update(['effective_sale_price' => $sale]);
    }
    $group = pgGroup([$a, $b]);
    CampaignWriter::create(1, ['name' => 'Groups', 'presentation' => 'hot_deals', 'starts_at' => now()->subHour()->format('Y-m-d H:i:00'),
        'ends_at' => now()->addDay()->format('Y-m-d H:i:00'), 'is_active' => true, 'product_ids' => [$a, $b, $other]], null);
    pgFlush();

    $hot = T::arr(T::arr(getJson('/api/v2/watchizer/campaigns')->assertOk()->json('data'))['hot_deals']);
    expect($hot['page_ids'])->toBe([$other, 'g'.$group, $b, $a])->and($hot['count'])->toBe(3)->and($hot['page_count'])->toBe(4);
    $card = collect(T::arr($hot['page_cards']))->firstWhere('id', 'g'.$group);
    expect(T::arr(T::arr($card)['group'])['members'])->toHaveCount(2);

    // the page's own list: the same cards
    $list = T::arr(getJson('/api/v2/watchizer/products?campaign=hot_deals&per_page=96&groups=1')->assertOk()->json());
    expect(array_column(T::arr($list['data']), 'id'))->toContain('g'.$group)->and(count(T::arr($list['data'])))->toBe(4);
});
