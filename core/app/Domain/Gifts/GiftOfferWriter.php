<?php

declare(strict_types=1);

namespace App\Domain\Gifts;

use App\Domain\Activity\ActivityLog;
use App\Storefront\StorefrontCache;
use App\Support\CairoTime;
use App\Support\Coerce;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE WRITER OF A SHOP'S GIFT OFFER (release 29 Dec 2026, part C; the dashboard's Gift offer page). The times are
 * typed on the Cairo clock and stored on the storage clock. Every change is logged with what it was before.
 */
final class GiftOfferWriter
{
    public function __construct(private readonly StorefrontCache $cache) {}

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'is_active' => ['required', 'boolean'],
            'starts_at' => ['present', 'nullable', 'date'],
            'ends_at' => ['present', 'nullable', 'date', 'after:starts_at'],
            'threshold' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'stock_mode' => ['required', 'in:'.GiftOffer::BOTH.','.GiftOffer::EXPRESS],
            'products' => ['present', 'array', 'max:'.GiftOffer::MAX_PERFUMES],
            'products.*' => ['integer', 'min:1'],
            'badge_en' => ['required', 'string', 'max:24'],
            'badge_ar' => ['required', 'string', 'max:24'],
            'title_en' => ['required', 'string', 'max:120'],
            'title_ar' => ['required', 'string', 'max:120'],
            'policy_en' => ['required', 'string', 'max:255'],
            'policy_ar' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Of these ids, the ones that may be offered at all: this shop's own perfumes, sold without sizes, not deleted.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function perfumesOf(int $storefrontId, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $found = array_flip(array_map(Coerce::int(...), DB::table('catalog_products as p')
            ->join('storefront_product as sp', 'sp.product_id', '=', 'p.id')->where('sp.storefront_id', $storefrontId)
            ->whereIn('p.id', $ids)->where('p.family', 'perfume')->whereNull('p.deleted_at')
            ->whereNotExists(fn (Builder $q) => $q->from('catalog_product_variants as v')->whereColumn('v.product_id', 'p.id')->whereNull('v.retired_at')->selectRaw('1'))
            ->pluck('p.id')->all()));

        return array_values(array_filter($ids, static fn (int $id): bool => isset($found[$id])));
    }

    /**
     * @param  array<string, mixed>  $data  validated by rules()
     * @param  list<int>  $products  already through perfumesOf()
     */
    public function save(int $storefrontId, array $data, array $products, ?int $userId): void
    {
        $before = self::logFields($storefrontId);
        $values = [
            'is_active' => Coerce::bool($data['is_active'] ?? false),
            'starts_at' => CairoTime::fromInput(Coerce::str($data['starts_at'] ?? '')),
            'ends_at' => CairoTime::fromInput(Coerce::str($data['ends_at'] ?? '')),
            'threshold' => number_format((float) Coerce::str($data['threshold'] ?? '0'), 2, '.', ''),
            'stock_mode' => Coerce::str($data['stock_mode'] ?? GiftOffer::BOTH),
            'product_ids' => json_encode($products, JSON_THROW_ON_ERROR),
            'updated_by' => $userId,
            'updated_at' => now(),
        ];
        foreach (array_keys(GiftOffer::TEXTS) as $key) {
            $values[$key] = trim(Coerce::str($data[$key] ?? ''));
        }
        if (DB::table('storefront_gift_offers')->where('storefront_id', $storefrontId)->exists()) {
            DB::table('storefront_gift_offers')->where('storefront_id', $storefrontId)->update($values);
        } else {
            DB::table('storefront_gift_offers')->insert($values + ['storefront_id' => $storefrontId, 'created_at' => now()]);
        }
        $this->cache->flush($storefrontId);
        ActivityLog::record('storefront_gift_offers', $storefrontId, ActivityLog::UPDATED, $before, self::logFields($storefrontId), label: 'Gift offer', storefrontId: $storefrontId);
    }

    /** @return array<string, string|null> */
    private static function logFields(int $storefrontId): array
    {
        $s = GiftOffer::settings($storefrontId);

        return [
            'is_active' => $s['is_active'] ? '1' : '0',
            'starts_at' => CairoTime::show($s['starts_at']),
            'ends_at' => CairoTime::show($s['ends_at']),
            'threshold' => $s['threshold'],
            'stock_mode' => $s['stock_mode'],
            'product_ids' => implode(', ', $s['product_ids']),
        ] + $s['texts'];
    }
}
