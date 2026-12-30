<?php

declare(strict_types=1);

namespace App\Domain\Gifts;

use App\Storefront\ImageUrl;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * THE GIFT OFFER of a shop (release 29 Dec 2026, part C): "a watch above X EGP, choose one free perfume".
 *
 * Its settings are one row per shop, written on the team's Gift offer page ({@see GiftOfferWriter}). What a cart may
 * choose and what an order gets is {@see CartGift}'s. No row, switched off, outside its dates, or no perfume in stock:
 * nothing is offered anywhere.
 */
final class GiftOffer
{
    public const BOTH = 'both';

    public const EXPRESS = 'express';

    public const DEFAULT_THRESHOLD = '3000.00';

    public const MAX_PERFUMES = 12;

    /** The words a shop starts with; the team may change each of them. */
    public const TEXTS = [
        'badge_en' => 'Free perfume',
        'badge_ar' => 'عطر هدية',   // i18n-exempt: the SHOP's own default text, shown to customers beside its English; never a dashboard label
        'title_en' => 'Choose your free perfume',
        'title_ar' => 'اختر عطرك الهدية',   // i18n-exempt: the SHOP's own default text, shown to customers beside its English; never a dashboard label
        'policy_en' => 'If the watch is returned, the gift must be returned with it.',
        'policy_ar' => 'لو رجعت الساعة، الهدية ترجع معاها',   // i18n-exempt: the SHOP's own default text, shown to customers beside its English; never a dashboard label
    ];

    /**
     * The shop's settings, straight from the table (the checkout and the dashboard).
     *
     * @return array{is_active: bool, starts_at: string|null, ends_at: string|null, threshold: string, stock_mode: string, product_ids: list<int>, texts: array<string, string>}
     */
    public static function settings(int $storefrontId): array
    {
        $raw = DB::table('storefront_gift_offers')->where('storefront_id', $storefrontId)->first();
        $row = $raw === null ? null : Row::cast($raw);
        $texts = [];
        foreach (self::TEXTS as $key => $default) {
            $value = $row === null ? null : Row::nstr($row, $key);
            $texts[$key] = $value === null || trim($value) === '' ? $default : $value;
        }
        $ids = [];
        $decoded = $row === null ? null : json_decode(Row::nstr($row, 'product_ids') ?? '[]', true);
        foreach (is_array($decoded) ? $decoded : [] as $id) {
            $n = Coerce::nint($id);
            if ($n !== null && $n > 0) {
                $ids[] = $n;
            }
        }

        return [
            'is_active' => $row !== null && Row::bool($row, 'is_active'),
            'starts_at' => $row === null ? null : Row::nstr($row, 'starts_at'),
            'ends_at' => $row === null ? null : Row::nstr($row, 'ends_at'),
            'threshold' => $row === null ? self::DEFAULT_THRESHOLD : Row::money($row, 'threshold'),
            'stock_mode' => $row !== null && Row::str($row, 'stock_mode') === self::EXPRESS ? self::EXPRESS : self::BOTH,
            'product_ids' => array_values(array_unique($ids)),
            'texts' => $texts,
        ];
    }

    /**
     * The same settings kept for a minute, for what is only SHOWN (cards, the cart). A save flushes them.
     *
     * @return array{is_active: bool, starts_at: string|null, ends_at: string|null, threshold: string, stock_mode: string, product_ids: list<int>, texts: array<string, string>}
     */
    public static function shown(int $storefrontId, StorefrontCache $cache): array
    {
        /** @var array{is_active: bool, starts_at: string|null, ends_at: string|null, threshold: string, stock_mode: string, product_ids: list<int>, texts: array<string, string>} */
        return $cache->remember($storefrontId, 'campaign', 'gift-offer', 60, static fn (): array => self::settings($storefrontId));
    }

    /** @param  array{is_active: bool, starts_at: string|null, ends_at: string|null, product_ids: list<int>, ...}  $settings */
    public static function live(array $settings, ?Carbon $at = null): bool
    {
        $now = $at ?? now();

        return $settings['is_active'] && $settings['product_ids'] !== []
            && ($settings['starts_at'] === null || Carbon::parse($settings['starts_at'])->lessThanOrEqualTo($now))
            && ($settings['ends_at'] === null || Carbon::parse($settings['ends_at'])->greaterThan($now));
    }

    /**
     * What every page of the shop learns, inside the campaigns answer it already holds: null while nothing is offered.
     *
     * @return array{threshold: float, ends_at: string|null, badge: array{en: string, ar: string}}|null
     */
    public static function badge(int $storefrontId, StorefrontCache $cache, ?Carbon $at = null): ?array
    {
        $settings = self::shown($storefrontId, $cache);
        if (! self::live($settings, $at)) {
            return null;
        }
        // no perfume left: no badge either (kept for a minute like the settings; a sale of one flushes nothing here)
        $any = $cache->remember($storefrontId, 'campaign', 'gift-offer-stock', 60,
            static fn (): array => ['any' => self::perfumes($storefrontId, $settings['product_ids'], $settings['stock_mode']) !== []]);
        if ($any['any'] !== true) {
            return null;
        }

        return [
            'threshold' => (float) $settings['threshold'],
            'ends_at' => $settings['ends_at'] === null ? null : Carbon::parse($settings['ends_at'])->toIso8601String(),
            'badge' => ['en' => $settings['texts']['badge_en'], 'ar' => $settings['texts']['badge_ar']],
        ];
    }

    /**
     * Of these products, the perfumes this shop can give now, in the order asked: visible here, on sale, sold without
     * variants, and with a unit left after `$inCart` (what the same cart already buys) in a bucket the mode allows.
     *
     * @param  list<int>  $ids
     * @param  array<int, array<string, int>>  $inCart  product id => bucket => units
     * @return list<array{id: int, title: array{en: string|null, ar: string|null}, image: string|null, bucket: string}>
     */
    public static function perfumes(int $storefrontId, array $ids, string $mode, array $inCart = []): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach (
            DB::table('catalog_products as p')
                ->join('storefront_product as sp', function (JoinClause $join) use ($storefrontId): void {
                    $join->on('sp.product_id', '=', 'p.id')->where('sp.storefront_id', '=', $storefrontId);
                })
                ->leftJoin('catalog_product_translations as en', function (JoinClause $join): void {
                    $join->on('en.product_id', '=', 'p.id')->where('en.locale', '=', 'en');
                })
                ->leftJoin('catalog_product_translations as ar', function (JoinClause $join): void {
                    $join->on('ar.product_id', '=', 'p.id')->where('ar.locale', '=', 'ar');
                })
                ->whereIn('p.id', $ids)->where('p.family', 'perfume')->whereNull('p.deleted_at')->where('p.is_active', 1)->where('sp.is_visible', 1)
                ->whereNotExists(fn (Builder $q) => $q->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id')->selectRaw('1'))
                ->select(['p.id', 'p.stock_express', 'p.stock_market', 'en.title as title_en', 'ar.title as title_ar'])
                ->selectRaw('(SELECT ci.path FROM catalog_product_images ci WHERE ci.product_id = p.id ORDER BY ci.is_cover DESC, ci.sort, ci.id LIMIT 1) AS cover')
                ->get() as $raw
        ) {
            $row = Row::cast($raw);
            $id = Row::int($row, 'id');
            $bucket = null;
            if (Row::int($row, 'stock_express') - ($inCart[$id]['Express'] ?? 0) >= 1) {
                $bucket = 'Express';
            } elseif ($mode !== self::EXPRESS && Row::int($row, 'stock_market') - ($inCart[$id]['Market'] ?? 0) >= 1) {
                $bucket = 'Market';
            }
            if ($bucket === null) {
                continue;
            }
            $cover = Row::nstr($row, 'cover');
            $found[$id] = [
                'id' => $id,
                'title' => ['en' => Row::nstr($row, 'title_en'), 'ar' => Row::nstr($row, 'title_ar')],
                'image' => $cover === null || $cover === '' ? null : ImageUrl::srcFor($storefrontId, $cover),
                'bucket' => $bucket,
            ];
        }

        return array_values(array_filter(array_map(static fn (int $id): ?array => $found[$id] ?? null, $ids)));
    }
}
