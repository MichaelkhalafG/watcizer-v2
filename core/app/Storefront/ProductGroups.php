<?php

declare(strict_types=1);

namespace App\Storefront;

use App\Domain\Catalog\SearchExposure;
use App\Support\ArabicSearch;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * PRODUCT GROUPS, READ (2 Jan 2027). Every colour or size is a normal product; a group links them, with a page and a card of
 * its own. This class answers what a shop shows of a group NOW: only the products that shop shows (ProductCards::listed),
 * so a hidden, deleted or switched-off one leaves by itself and comes back by itself.
 *
 *  - LIVE = shown on this shop and two or more of its products are. Anything less is not a group for a shopper: no card, no
 *    options; its address leads to what is left ({@see standIn()}).
 *  - a group has no price and no stock: "from" is the lowest price a customer pays now among its products in stock.
 *  - the page opens on the default product, or the first in stock when that one is hidden or sold out.
 *
 * Read from two cached entries: the shop's small index (product → group, address → group) and one entry per group. A list
 * names the groups it is about to read ({@see ahead()}): those that are not cached are then read from the database together.
 */
final class ProductGroups
{
    /** The most groups read from the database in one go. */
    private const TOGETHER = 100;

    /** @var array<int, true> the groups the list being built reads next */
    private array $ahead = [];

    /** @var array<int, array<string, mixed>|null> read together with another one, not asked for yet */
    private array $ready = [];

    public function __construct(
        private readonly StorefrontContext $ctx,
        private readonly StorefrontCache $cache,
        private readonly ProductCards $cards,
        private readonly Lookups $lookups,
    ) {}

    /**
     * @return array{products: array<int, int>, slugs: array<string, int>, words: array<int, array{ar: list<string>, en: list<string>}>}
     */
    public function index(): array
    {
        /** @var array{products: array<int, int>, slugs: array<string, int>, words: array<int, array{ar: list<string>, en: list<string>}>} */
        return $this->cache->remember($this->ctx->id(), 'groups', 'index', config()->integer('storefront.ttl.count'), function (): array {
            $out = ['products' => [], 'slugs' => [], 'words' => []];
            $split = fn (string $title): array => array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(ArabicSearch::normalise($title))) ?: [], fn (string $w): bool => $w !== ''));
            foreach (DB::table('storefront_product_groups as s')->join('catalog_product_groups as g', 'g.id', '=', 's.group_id')
                ->leftJoin('catalog_product_group_members as m', fn (JoinClause $j) => $j->on('m.group_id', '=', 's.group_id')->where('s.is_visible', '=', 1))
                ->where('s.storefront_id', $this->ctx->id())->orderBy('s.group_id')->orderBy('m.position')
                ->get(['s.group_id', 's.slug', 's.is_visible', 'g.title_ar', 'g.title_en', 'm.product_id']) as $r) {
                $id = Row::int($r, 'group_id');
                $out['slugs'][Row::str($r, 'slug')] = $id;
                if (Row::bool($r, 'is_visible')) {
                    $out['words'][$id] ??= ['ar' => $split(Row::str($r, 'title_ar')), 'en' => $split(Row::str($r, 'title_en'))];
                    $pid = Row::nint($r, 'product_id');
                    if ($pid !== null) {
                        $out['products'][$pid] = $id;
                    }
                }
            }

            return $out;
        });
    }

    /** @return array<string, mixed>|null the live group of a product on this shop */
    public function ofProduct(int $productId): ?array
    {
        $id = $this->index()['products'][$productId] ?? null;
        $group = $id === null ? null : $this->group($id);

        return $group !== null && $group['live'] === true && isset(self::membersOf($group)[$productId]) ? $group : null;
    }

    /**
     * The groups of a list of products, for {@see ahead()}.
     *
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public function among(array $productIds): array
    {
        return array_values(array_unique(array_intersect_key($this->index()['products'], array_flip($productIds))));
    }

    /** @return array<string, mixed>|null a group by its address on this shop, live or not */
    public function bySlug(string $slug): ?array
    {
        $id = $this->index()['slugs'][$slug] ?? null;

        return $id === null ? null : $this->group($id);
    }

    /**
     * Where the address of a group that is not shown leads, for as long as it is not: its first product still on this shop.
     * Null = nothing left, or the address is no group's, or the group is shown.
     */
    public function standIn(string $slug): ?string
    {
        $group = $this->bySlug($slug);
        if ($group === null || $group['live'] === true) {
            return null;
        }
        $member = Coerce::arr(self::membersOf($group)[Coerce::int($group['opens_on'])] ?? null);

        return Coerce::nstr($member['slug'] ?? null);
    }

    /**
     * A group's shown products, by product id, in the team's order.
     *
     * @param  array<string, mixed>  $group
     * @return array<int, array<string, mixed>>
     */
    public static function membersOf(array $group): array
    {
        $out = [];
        foreach (is_array($group['members'] ?? null) ? $group['members'] : [] as $pid => $member) {
            $out[(int) $pid] = Coerce::arr($member);
        }

        return $out;
    }

    /**
     * One group as this shop shows it. `members` is keyed by product id, in the team's order, and holds only what the shop
     * shows.
     *
     * @return array<string, mixed>|null
     */
    public function group(int $id): ?array
    {
        $group = $this->cache->remember($this->ctx->id(), 'groups', 'g'.$id, config()->integer('storefront.ttl.count'), fn (): array => ['group' => $this->read($id)]);
        $group = is_array($group['group'] ?? null) ? $group['group'] : null;
        if ($group === null) {
            return null;
        }
        foreach (array_keys(self::membersOf($group)) as $pid) {
            $this->ctx->tags->product($this->ctx->id(), (int) $pid);
        }

        return $group;
    }

    /**
     * @template T
     *
     * @param  list<int>  $ids  the groups $list reads, in any order
     * @param  callable(): T  $list
     * @return T
     */
    public function ahead(array $ids, callable $list): mixed
    {
        $this->ahead = array_fill_keys($ids, true);
        $this->ready = [];
        try {
            return $list();
        } finally {
            $this->ahead = [];
            $this->ready = [];
        }
    }

    /** @return array<string, mixed>|null */
    private function read(int $id): ?array
    {
        if (! array_key_exists($id, $this->ready)) {
            unset($this->ahead[$id]);
            $ids = [$id, ...array_slice(array_keys($this->ahead), 0, self::TOGETHER - 1)];
            $this->ahead = array_diff_key($this->ahead, array_flip($ids));
            $this->ready = $this->build($ids) + $this->ready;
        }
        $group = $this->ready[$id];
        unset($this->ready[$id]);

        return $group;
    }

    /**
     * @param  non-empty-list<int>  $ids
     * @return array<int, array<string, mixed>|null>
     */
    private function build(array $ids): array
    {
        $rows = [];
        foreach (DB::table('catalog_product_groups as g')->join('storefront_product_groups as s', 's.group_id', '=', 'g.id')
            ->whereIn('g.id', $ids)->where('s.storefront_id', $this->ctx->id())
            ->get(['g.*', 's.slug', 's.is_visible', 's.meta_title_ar', 's.meta_title_en', 's.meta_description_ar', 's.meta_description_en']) as $raw) {
            $rows[Row::int($raw, 'id')] = Row::cast($raw);
        }
        /** @var array<int, array<int, stdClass>> $values */
        $values = [];
        $products = [];
        if ($rows !== []) {
            foreach (DB::table('catalog_product_group_members')->whereIn('group_id', array_keys($rows))->orderBy('position')->orderBy('id')->get() as $m) {
                $products[] = $pid = Row::int($m, 'product_id');
                $values[Row::int($m, 'group_id')][$pid] = Row::cast($m);
            }
        }
        /** @var array<int, array<string, mixed>> $cards */
        $cards = [];
        if ($products !== []) {
            foreach ($this->cards->build($this->cards->listed()->whereIn('sp.product_id', $products)->select(ProductCards::columns())->get()->all()) as $card) {
                $cards[Coerce::int($card['id'])] = $card;
            }
        }
        $paths = array_values(array_filter(array_map(fn (stdClass $g): ?string => Row::nstr($g, 'image_path'), $rows)));
        /** @var array<string, array<int, stdClass>> $photos path => product => the photo */
        $photos = [];
        if ($paths !== [] && $cards !== []) {
            foreach (DB::table('catalog_product_images')->whereIn('path', $paths)->whereIn('product_id', array_keys($cards))->orderByDesc('id')
                ->get(['product_id', 'path', 'width', 'height', 'alt_en', 'alt_ar', 'renditions']) as $photo) {
                $photos[Row::str($photo, 'path')][Row::int($photo, 'product_id')] = Row::cast($photo);
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = isset($rows[$id]) ? $this->one($id, $rows[$id], $values[$id] ?? [], $cards, $photos[Row::nstr($rows[$id], 'image_path') ?? ''] ?? []) : null;
        }

        return $out;
    }

    /**
     * @param  array<int, stdClass>  $values  product id => its row in the group, in the team's order
     * @param  array<int, array<string, mixed>>  $cards  the products this shop shows
     * @param  array<int, stdClass>  $photos  product id => the group's own photo, where that product has it
     * @return array<string, mixed>
     */
    private function one(int $id, stdClass $g, array $values, array $cards, array $photos): array
    {
        $by = ['color' => Row::bool($g, 'by_color'), 'size' => Row::bool($g, 'by_size'), 'other' => Row::bool($g, 'by_other')];
        $members = [];
        foreach ($values as $pid => $m) {
            if (isset($cards[$pid])) {
                $members[$pid] = self::member($cards[$pid]) + ['options' => $this->options($m, $by)];
            }
        }
        $default = Row::nint($g, 'default_product_id');
        $opensOn = self::opensOn($members, $default);
        $indexable = array_filter($members, fn (array $m): bool => $m['search'] !== SearchExposure::HIDDEN) !== [];
        $slug = Row::str($g, 'slug');
        $live = Row::bool($g, 'is_visible') && count($members) >= 2;
        foreach (self::canonicals($members, $by, $live && $indexable ? $slug : null) as $pid => $canonical) {
            $members[$pid]['canonical'] = $canonical;
        }
        $own = array_intersect_key($photos, $members);
        $image = $own === [] ? null : $own[array_key_first($own)];

        return [
            'id' => $id,
            'slug' => $slug,
            'live' => $live,
            'title' => self::pair($g, 'title'),
            'description' => self::pair($g, 'description'),
            'meta' => ['title' => self::pair($g, 'meta_title'), 'description' => self::pair($g, 'meta_description')],
            'by' => array_keys(array_filter($by)),
            'other_name' => $by['other'] ? self::pair($g, 'other_name') : null,
            'image' => $image === null ? ($opensOn === null ? null : $members[$opensOn]['image']) : ProductCards::image($image),
            'photo' => $image === null ? null : Row::nstr($g, 'image_path'),
            'default_id' => $default,
            'opens_on' => $opensOn,
            'from' => self::from($members),
            'search' => $indexable ? null : SearchExposure::HIDDEN,
            'updated_at' => ProductCards::ts(Row::nstr($g, 'updated_at')),
            'members' => $members,
        ];
    }

    /**
     * What a group needs of a product: the same card values every list shows.
     *
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private static function member(array $card): array
    {
        return array_intersect_key($card, array_flip(['id', 'slug', 'family', 'title', 'brand', 'primary_category', 'image', 'price', 'stock', 'rating', 'content_id', 'search', 'colors', 'created_at']));
    }

    /**
     * @param  array{color: bool, size: bool, other: bool}  $by
     * @return array<string, mixed>
     */
    private function options(stdClass $m, array $by): array
    {
        return [
            'color' => $by['color'] ? $this->lookups->ref('colors', Row::nint($m, 'color_id')) : null,
            'size' => $by['size'] ? $this->lookups->ref('sizes', Row::nint($m, 'size_id')) : null,
            'other' => $by['other'] ? self::pair($m, 'other') : null,
        ];
    }

    /** @param array<int, array<string, mixed>> $members */
    private static function opensOn(array $members, ?int $default): ?int
    {
        $sellable = fn (array $m): bool => Coerce::bool(Coerce::arr($m['stock'] ?? null)['in_stock'] ?? false);
        if ($default !== null && isset($members[$default]) && $sellable($members[$default])) {
            return $default;
        }
        foreach ($members as $pid => $m) {
            if ($sellable($m)) {
                return $pid;
            }
        }

        return $default !== null && isset($members[$default]) ? $default : array_key_first($members);
    }

    /**
     * The lowest price a customer pays now among the products in stock (all of them when none is), campaigns included, and
     * whether the others cost the same. Never a crossed-out price: it may belong to another colour.
     *
     * @param  array<int, array<string, mixed>>  $members
     * @return array{amount: string, single: bool, currency: string, in_stock: bool}|null
     */
    public static function from(array $members): ?array
    {
        $inStock = array_filter($members, fn (array $m): bool => Coerce::bool(Coerce::arr($m['stock'] ?? null)['in_stock'] ?? false));
        $paid = [];
        $currency = 'EGP';
        foreach ($inStock === [] ? $members : $inStock as $m) {
            $price = Coerce::arr($m['price'] ?? null);
            $amount = Coerce::bool($price['has_sale'] ?? false) ? ($price['sale_amount'] ?? null) : ($price['amount'] ?? null);
            if (is_numeric($amount)) {
                $paid[] = (float) $amount;
            }
            $currency = Coerce::nstr($price['currency'] ?? null) ?? $currency;
        }

        return $paid === [] ? null : ['amount' => number_format(min($paid), 2, '.', ''), 'single' => min($paid) === max($paid), 'currency' => $currency, 'in_stock' => $inStock !== []];
    }

    /**
     * The address Google is given for each product, when it is not its own: products that differ ONLY by size are near
     * copies, so they point to the group's page; with a colour (or another value) as well, each size points to the first
     * size of the same colour. A product kept from search engines keeps its own.
     *
     * @param  array<int, array<string, mixed>>  $members
     * @param  array{color: bool, size: bool, other: bool}  $by
     * @return array<int, string|null> product id => slug, or null for its own
     */
    private static function canonicals(array $members, array $by, ?string $groupSlug): array
    {
        $out = [];
        $first = [];
        foreach ($members as $pid => $m) {
            $out[$pid] = null;
            if (! $by['size'] || $groupSlug === null || $m['search'] === SearchExposure::HIDDEN) {
                continue;
            }
            if (! $by['color'] && ! $by['other']) {
                $out[$pid] = $groupSlug;

                continue;
            }
            $options = Coerce::arr($m['options'] ?? null);
            $key = Coerce::int(Coerce::arr($options['color'] ?? null)['id'] ?? 0).'|'.mb_strtolower(Coerce::str(Coerce::arr($options['other'] ?? null)['en'] ?? ''));
            $slug = Coerce::str($m['slug']);
            $first[$key] ??= $slug;
            $out[$pid] = $first[$key] === $slug ? null : $first[$key];
        }

        return $out;
    }

    /**
     * The products of the groups whose own title, in one of the two languages, has every word of a search (the words as the
     * catalogue search folds them).
     *
     * @param  list<string>  $terms
     * @return list<int>
     */
    public function matching(array $terms): array
    {
        $index = $terms === [] ? null : $this->index();
        if ($index === null || $index['words'] === []) {
            return [];
        }
        $hit = [];
        foreach ($index['words'] as $id => $words) {
            foreach ($words as $title) {
                $all = true;
                foreach ($terms as $term) {
                    $all = $all && array_filter($title, fn (string $w): bool => str_starts_with($w, $term)) !== [];
                }
                if ($all) {
                    $hit[$id] = true;
                }
            }
        }

        return array_keys(array_filter($index['products'], fn (int $group): bool => isset($hit[$group])));
    }

    /**
     * Where the groups stand in a list: each once, just before the first of its products in that list.
     *
     * @param  Builder  $list  the list's own filtered query, in its own order, of any length
     * @return array<int, int> product id => the group that stands before it
     */
    public function places(Builder $list): array
    {
        $products = $this->index()['products'];
        if ($products === []) {
            return [];
        }
        $before = [];
        foreach ($list->whereIn('sp.product_id', array_keys($products))->pluck('sp.product_id') as $pid) {
            $before[$products[Coerce::int($pid)]] ??= Coerce::int($pid);
        }

        return $this->ahead(array_keys($before), fn (): array => array_flip(array_filter($before, fn (int $id): bool => ($this->group($id)['live'] ?? false) === true, ARRAY_FILTER_USE_KEY)));
    }

    /**
     * A group's card: a card like a product's, so every list can hold it, with `group` beside it — what says it is one.
     *
     * @return array<string, mixed>|null
     */
    public function card(int $id): ?array
    {
        $g = $this->group($id);
        if ($g === null || $g['live'] !== true) {
            return null;
        }
        $members = self::membersOf($g);
        $lead = Coerce::arr($members[Coerce::int($g['opens_on'])] ?? null);
        $from = Coerce::arr($g['from']);

        return [
            'id' => 'g'.$id,
            'slug' => $g['slug'],
            'family' => $lead['family'] ?? null,
            'title' => $g['title'],
            'short_description' => $g['description'],
            'brand' => $lead['brand'] ?? null,
            'grade' => null,
            'primary_category' => $lead['primary_category'] ?? null,
            'image' => $g['image'],
            'hover_image' => null,
            'colors' => [],
            'price' => ['amount' => $from['amount'] ?? null, 'sale_amount' => null, 'currency' => $from['currency'] ?? 'EGP', 'discount_pct' => null, 'has_sale' => false],
            'stock' => ['express' => 0, 'market' => 0, 'in_stock' => $from['in_stock'] ?? false],
            'rating' => ['avg' => null, 'count' => 0],
            'is_featured' => false,
            'sort_order' => 0,
            'search' => $g['search'],
            'created_at' => $lead['created_at'] ?? null,
            'updated_at' => $g['updated_at'],
            'content_id' => $lead['content_id'] ?? null,
            'group' => $this->public($g),
        ];
    }

    /**
     * A group as the shops receive it: on its card, on its page and on its products' pages.
     *
     * @param  array<string, mixed>  $g
     * @return array<string, mixed>
     */
    public function public(array $g): array
    {
        return array_diff_key($g, array_flip(['live', 'photo', 'updated_at', 'members'])) + ['members' => array_values(array_map(
            fn (mixed $m): array => array_diff_key(Coerce::arr($m), array_flip(['brand', 'family', 'primary_category', 'created_at', 'colors'])), self::membersOf($g)))];
    }

    /** @return array{ar?: string, en?: string} */
    private static function pair(stdClass $row, string $field): array
    {
        return array_filter(['ar' => Row::nstr($row, $field.'_ar'), 'en' => Row::nstr($row, $field.'_en')], fn (?string $v): bool => $v !== null && $v !== '');
    }

    /**
     * For a shop's sitemap: the groups it lists, and the products that point to another address (left out of it). One
     * answer per shop, whatever the request's own shop is.
     *
     * @return array{groups: list<array{slug: string, image: string|null, title: array{ar?: string, en?: string}, updated_at: string|null}>, elsewhere: array<int, string>}
     */
    public function forSitemap(): array
    {
        $ids = array_values(array_unique($this->index()['slugs']));

        return $this->ahead($ids, fn (): array => $this->sitemapOf($ids));
    }

    /**
     * @param  list<int>  $ids
     * @return array{groups: list<array{slug: string, image: string|null, title: array{ar?: string, en?: string}, updated_at: string|null}>, elsewhere: array<int, string>}
     */
    private function sitemapOf(array $ids): array
    {
        $out = ['groups' => [], 'elsewhere' => []];
        foreach ($ids as $id) {
            $g = $this->group($id);
            if ($g === null || $g['live'] !== true) {
                continue;
            }
            foreach (self::membersOf($g) as $pid => $m) {
                $canonical = Coerce::nstr(Coerce::arr($m)['canonical'] ?? null);
                if ($canonical !== null) {
                    $out['elsewhere'][(int) $pid] = $canonical;
                }
            }
            if ($g['search'] === null) {
                $title = Coerce::arr($g['title']);
                $out['groups'][] = ['slug' => Coerce::str($g['slug']), 'image' => Coerce::nstr($g['photo']),
                    'title' => ['ar' => Coerce::str($title['ar'] ?? ''), 'en' => Coerce::str($title['en'] ?? '')], 'updated_at' => Coerce::nstr($g['updated_at'])];
            }
        }

        return $out;
    }

    /**
     * The same reader for a shop named by its id, outside a request of that shop (the sitemap, the feeds, the dashboard):
     * bound to that shop first, so its entries carry its own addresses and photos.
     *
     * @template T
     *
     * @param  callable(self): T  $read
     * @return T
     */
    public static function onShop(int $storefrontId, callable $read): mixed
    {
        return app(BoundStorefront::class)->run($storefrontId, fn () => $read(app(self::class)));
    }
}
