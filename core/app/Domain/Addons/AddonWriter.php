<?php

declare(strict_types=1);

namespace App\Domain\Addons;

use App\Domain\Activity\ActivityLog;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE WRITER OF A SHOP'S CART ADD-ONS (the Christmas release, 2026-11-29; the dashboard's Cart add-ons page).
 *
 * Create, change and remove: each is logged and flushes the shop (its pages show whether gift wrapping exists and its
 * price). An add-on that is switched off or removed leaves every cart at once: its ticks are deleted here, and a cart
 * never charges one that is not active anyway (CartAddons::forCart). Orders are untouched by any of it: an order keeps
 * its own copy of the name and the price it was charged (`order_addons`).
 */
final class AddonWriter
{
    public function __construct(private readonly StorefrontCache $cache) {}

    /**
     * The validation rules of the form (the controller's and the tests').
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'name_en' => ['required', 'string', 'max:80'],
            'name_ar' => ['required', 'string', 'max:80'],
            'line_en' => ['present', 'nullable', 'string', 'max:160'],
            'line_ar' => ['present', 'nullable', 'string', 'max:160'],
            'image_path' => ['present', 'nullable', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0', 'max:100000'],
            'is_active' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:1', 'max:9999'],
        ];
    }

    /**
     * Every add-on of a shop, active or not, in the team's order (the dashboard's list).
     *
     * @return list<array{id: int, name_en: string, name_ar: string, line_en: string|null, line_ar: string|null, image_path: string|null, price: string, is_active: bool, sort_order: int}>
     */
    public static function all(int $storefrontId): array
    {
        $out = [];
        foreach (DB::table('storefront_addons')->where('storefront_id', $storefrontId)->orderBy('sort_order')->orderBy('id')->get() as $raw) {
            $out[] = self::shape(Row::cast($raw));
        }

        return $out;
    }

    /** @param  array<string, mixed>  $data  validated by rules() */
    public function create(int $storefrontId, array $data, ?int $userId): int
    {
        $id = (int) DB::table('storefront_addons')->insertGetId(self::values($data) + [
            'storefront_id' => $storefrontId, 'created_by' => $userId, 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->cache->flush($storefrontId);
        ActivityLog::record('storefront_addons', $id, ActivityLog::CREATED, [], self::logFields($id), label: Coerce::str($data['name_en'] ?? ''), storefrontId: $storefrontId);

        return $id;
    }

    /**
     * Change one add-on of this shop. False when it is not this shop's.
     *
     * @param  array<string, mixed>  $data  validated by rules()
     */
    public function update(int $storefrontId, int $id, array $data, ?int $userId): bool
    {
        if (DB::table('storefront_addons')->where('id', $id)->where('storefront_id', $storefrontId)->doesntExist()) {
            return false;
        }
        $before = self::logFields($id);
        DB::table('storefront_addons')->where('id', $id)->where('storefront_id', $storefrontId)
            ->update(self::values($data) + ['updated_by' => $userId, 'updated_at' => now()]);
        if (! Coerce::bool($data['is_active'] ?? false)) {
            // switched off: it leaves every cart that had ticked it
            DB::table('storefront_addon_choices')->where('addon_id', $id)->delete();
        }
        $this->cache->flush($storefrontId);
        ActivityLog::record('storefront_addons', $id, ActivityLog::UPDATED, $before, self::logFields($id), label: Coerce::str($data['name_en'] ?? ''), storefrontId: $storefrontId);

        return true;
    }

    /** Remove one add-on of this shop, and its ticks. False when it is not this shop's. Orders keep their own copy. */
    public function delete(int $storefrontId, int $id): bool
    {
        if (DB::table('storefront_addons')->where('id', $id)->where('storefront_id', $storefrontId)->doesntExist()) {
            return false;
        }
        $before = self::logFields($id);
        DB::table('storefront_addon_choices')->where('addon_id', $id)->delete();
        DB::table('storefront_addons')->where('id', $id)->where('storefront_id', $storefrontId)->delete();
        $this->cache->flush($storefrontId);
        ActivityLog::record('storefront_addons', $id, ActivityLog::DELETED, $before, [], label: $before['name_en'] ?? null, storefrontId: $storefrontId);

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function values(array $data): array
    {
        $text = fn (string $key): ?string => ($v = trim(Coerce::str($data[$key] ?? ''))) === '' ? null : $v;

        return [
            'name_en' => trim(Coerce::str($data['name_en'] ?? '')),
            'name_ar' => trim(Coerce::str($data['name_ar'] ?? '')),
            'line_en' => $text('line_en'),
            'line_ar' => $text('line_ar'),
            'image_path' => $text('image_path'),
            'price' => number_format(round((float) Coerce::str($data['price'] ?? '0'), 2), 2, '.', ''),
            'is_active' => Coerce::bool($data['is_active'] ?? false),
            'sort_order' => Coerce::int($data['sort_order'] ?? 1),
        ];
    }

    /** @return array{id: int, name_en: string, name_ar: string, line_en: string|null, line_ar: string|null, image_path: string|null, price: string, is_active: bool, sort_order: int} */
    private static function shape(\stdClass $r): array
    {
        return [
            'id' => Row::int($r, 'id'),
            'name_en' => Row::str($r, 'name_en'),
            'name_ar' => Row::str($r, 'name_ar'),
            'line_en' => Row::nstr($r, 'line_en'),
            'line_ar' => Row::nstr($r, 'line_ar'),
            'image_path' => Row::nstr($r, 'image_path'),
            'price' => Row::money($r, 'price'),
            'is_active' => Row::bool($r, 'is_active'),
            'sort_order' => Row::int($r, 'sort_order'),
        ];
    }

    /** @return array<string, string|null> */
    private static function logFields(int $id): array
    {
        $raw = DB::table('storefront_addons')->where('id', $id)->first();
        if ($raw === null) {
            return [];
        }
        $row = self::shape(Row::cast($raw));

        return [
            'name_en' => $row['name_en'], 'name_ar' => $row['name_ar'], 'line_en' => $row['line_en'], 'line_ar' => $row['line_ar'],
            'image_path' => $row['image_path'], 'price' => $row['price'], 'is_active' => $row['is_active'] ? 'yes' : 'no', 'sort_order' => (string) $row['sort_order'],
        ];
    }
}
