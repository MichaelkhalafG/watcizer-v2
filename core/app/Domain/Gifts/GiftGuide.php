<?php

declare(strict_types=1);

namespace App\Domain\Gifts;

use App\Domain\Activity\ActivityLog;
use App\Storefront\ImageUrl;
use App\Storefront\ProductCards;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Support\Facades\DB;

/**
 * THE GIFT GUIDE (the Christmas release, 2026-11-29; Michael): per shop, the guide's TILES (a title in both languages,
 * a picture, a link, the order, on/off) and the GIFT PICKS (the products that carry the "Gift pick" tag on a card and
 * the "Christmas gift pick" badge on their page). The team's page is the dashboard's Gift guide; the shops read both
 * from `GET /api/v2/{shop}/season` and show them only while a season is on.
 *
 * A LINK is an address of the shop itself: it starts with one `/` and is at most 255 characters (`/listing?gender=Men`,
 * `/category/watches`). Never another site: a tile cannot send a shopper off the shop.
 *
 * Every write flushes the shop, so its pages follow at their next page-cache check.
 */
final class GiftGuide
{
    public const MAX_TILES = 12;

    public const MAX_PICKS = 200;

    /** a link inside the shop: one leading slash, no scheme, no host, no backslash */
    public const LINK_RULE = 'regex:#^/(?!/)[^\s\\\\]{0,254}$#';

    public function __construct(private readonly StorefrontCache $cache) {}

    /** @return array<string, list<string>> */
    public static function tileRules(): array
    {
        return [
            'title_en' => ['required', 'string', 'max:60'],
            'title_ar' => ['required', 'string', 'max:60'],
            'image_path' => ['present', 'nullable', 'string', 'max:255'],
            'link' => ['required', 'string', 'max:255', self::LINK_RULE],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:1', 'max:9999'],
        ];
    }

    /**
     * Every tile of a shop, on or off, in the team's order (the dashboard's list).
     *
     * @return list<array{id: int, title_en: string, title_ar: string, image_path: string|null, link: string, is_active: bool, sort_order: int, seeded_key: string|null}>
     */
    public static function tiles(int $storefrontId): array
    {
        $out = [];
        foreach (DB::table('storefront_gift_tiles')->where('storefront_id', $storefrontId)->orderBy('sort_order')->orderBy('id')->get() as $raw) {
            $out[] = self::tileShape(Row::cast($raw));
        }

        return $out;
    }

    /**
     * The tiles the shop shows: the active ones, in order.
     *
     * @return list<array{id: int, title: array{en: string, ar: string}, image: array{src: string}|null, link: string}>
     */
    public static function activeTiles(int $storefrontId): array
    {
        $out = [];
        foreach (self::tiles($storefrontId) as $tile) {
            if ($tile['is_active']) {
                $out[] = [
                    'id' => $tile['id'],
                    'title' => ['en' => $tile['title_en'], 'ar' => $tile['title_ar']],
                    'image' => $tile['image_path'] === null ? null : ['src' => ImageUrl::srcFor($storefrontId, $tile['image_path'])],
                    'link' => $tile['link'],
                ];
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $data  validated by tileRules() */
    public function createTile(int $storefrontId, array $data, ?int $userId, ?string $seededKey = null): int
    {
        $id = (int) DB::table('storefront_gift_tiles')->insertGetId(self::tileValues($data) + [
            'storefront_id' => $storefrontId, 'seeded_key' => $seededKey, 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->cache->flush($storefrontId);
        ActivityLog::record('storefront_gift_tiles', $id, ActivityLog::CREATED, [], self::tileLog($id), label: Coerce::str($data['title_en'] ?? ''), storefrontId: $storefrontId);

        return $id;
    }

    /** @param  array<string, mixed>  $data  validated by tileRules() */
    public function updateTile(int $storefrontId, int $id, array $data, ?int $userId): bool
    {
        if (DB::table('storefront_gift_tiles')->where('id', $id)->where('storefront_id', $storefrontId)->doesntExist()) {
            return false;
        }
        $before = self::tileLog($id);
        DB::table('storefront_gift_tiles')->where('id', $id)->where('storefront_id', $storefrontId)
            ->update(self::tileValues($data) + ['updated_by' => $userId, 'updated_at' => now()]);
        $this->cache->flush($storefrontId);
        ActivityLog::record('storefront_gift_tiles', $id, ActivityLog::UPDATED, $before, self::tileLog($id), label: Coerce::str($data['title_en'] ?? ''), storefrontId: $storefrontId);

        return true;
    }

    public function deleteTile(int $storefrontId, int $id): bool
    {
        if (DB::table('storefront_gift_tiles')->where('id', $id)->where('storefront_id', $storefrontId)->doesntExist()) {
            return false;
        }
        $before = self::tileLog($id);
        DB::table('storefront_gift_tiles')->where('id', $id)->where('storefront_id', $storefrontId)->delete();
        $this->cache->flush($storefrontId);
        ActivityLog::record('storefront_gift_tiles', $id, ActivityLog::DELETED, $before, [], label: $before['title_en'] ?? null, storefrontId: $storefrontId);

        return true;
    }

    /**
     * The shop's gift picks, in the team's order (product ids).
     *
     * @return list<int>
     */
    public static function picks(int $storefrontId): array
    {
        $out = [];
        foreach (DB::table('storefront_gift_picks')->where('storefront_id', $storefrontId)->orderBy('sort_order')->orderBy('id')->pluck('product_id') as $id) {
            $out[] = Coerce::int($id);
        }

        return $out;
    }

    /**
     * Replace the shop's gift picks with this ordered list. Only products PLACED on this shop are kept (an id of
     * another shop's product, or of nothing, is dropped); duplicates are one; at most MAX_PICKS. Returns what was kept.
     *
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public function setPicks(int $storefrontId, array $productIds): array
    {
        $wanted = array_slice(array_values(array_unique(array_filter($productIds, fn (int $id): bool => $id > 0))), 0, self::MAX_PICKS);
        $placed = [];
        foreach (DB::table('storefront_product')->where('storefront_id', $storefrontId)->whereIn('product_id', $wanted === [] ? [0] : $wanted)->pluck('product_id') as $id) {
            $placed[Coerce::int($id)] = true;
        }
        $kept = array_values(array_filter($wanted, fn (int $id): bool => isset($placed[$id])));
        $before = self::picks($storefrontId);

        DB::transaction(function () use ($storefrontId, $kept): void {
            DB::table('storefront_gift_picks')->where('storefront_id', $storefrontId)->delete();
            foreach ($kept as $n => $id) {
                DB::table('storefront_gift_picks')->insert(['storefront_id' => $storefrontId, 'product_id' => $id, 'sort_order' => $n + 1, 'created_at' => now()]);
            }
        });
        $this->cache->flush($storefrontId);
        ActivityLog::record('storefront_gift_picks', $storefrontId, ActivityLog::UPDATED, ['products' => implode(',', $before)], ['products' => implode(',', $kept)],
            label: 'gift picks', storefrontId: $storefrontId);

        return $kept;
    }

    /**
     * The picks the SHOP shows: only those on sale on it now (visible, published, active, not deleted), in the team's
     * order; and the cards of the first `$cards` of them (Brand Fashion's banner hangs their photos).
     *
     * @return array{ids: list<int>, cards: list<array<string, mixed>>}
     */
    public static function picksForShop(int $storefrontId, ProductCards $cards, int $withCards = 4): array
    {
        $order = self::picks($storefrontId);
        if ($order === []) {
            return ['ids' => [], 'cards' => []];
        }
        $live = [];
        foreach (ProductCards::listedOn(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id'), $storefrontId)
            ->whereIn('sp.product_id', $order)->pluck('sp.product_id') as $id) {
            $live[Coerce::int($id)] = true;
        }
        $ids = array_values(array_filter($order, fn (int $id): bool => isset($live[$id])));
        $first = array_slice($ids, 0, max(0, $withCards));
        $built = [];
        if ($first !== []) {
            foreach ($cards->build($cards->listed()->whereIn('sp.product_id', $first)->select(ProductCards::columns())->get()->all()) as $card) {
                $built[Coerce::int($card['id'] ?? 0)] = $card;
            }
        }
        $ordered = [];
        foreach ($first as $id) {
            if (isset($built[$id])) {
                $ordered[] = $built[$id];
            }
        }

        return ['ids' => $ids, 'cards' => $ordered];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function tileValues(array $data): array
    {
        $image = trim(Coerce::str($data['image_path'] ?? ''));

        return [
            'title_en' => trim(Coerce::str($data['title_en'] ?? '')),
            'title_ar' => trim(Coerce::str($data['title_ar'] ?? '')),
            'image_path' => $image === '' ? null : $image,
            'link' => trim(Coerce::str($data['link'] ?? '')),
            'is_active' => Coerce::bool($data['is_active'] ?? false),
            'sort_order' => Coerce::int($data['sort_order'] ?? 1),
        ];
    }

    /** @return array{id: int, title_en: string, title_ar: string, image_path: string|null, link: string, is_active: bool, sort_order: int, seeded_key: string|null} */
    private static function tileShape(\stdClass $r): array
    {
        return [
            'id' => Row::int($r, 'id'),
            'title_en' => Row::str($r, 'title_en'),
            'title_ar' => Row::str($r, 'title_ar'),
            'image_path' => Row::nstr($r, 'image_path'),
            'link' => Row::str($r, 'link'),
            'is_active' => Row::bool($r, 'is_active'),
            'sort_order' => Row::int($r, 'sort_order'),
            'seeded_key' => Row::nstr($r, 'seeded_key'),
        ];
    }

    /** @return array<string, string|null> */
    private static function tileLog(int $id): array
    {
        $raw = DB::table('storefront_gift_tiles')->where('id', $id)->first();
        if ($raw === null) {
            return [];
        }
        $t = self::tileShape(Row::cast($raw));

        return ['title_en' => $t['title_en'], 'title_ar' => $t['title_ar'], 'image_path' => $t['image_path'], 'link' => $t['link'],
            'is_active' => $t['is_active'] ? 'yes' : 'no', 'sort_order' => (string) $t['sort_order']];
    }
}
