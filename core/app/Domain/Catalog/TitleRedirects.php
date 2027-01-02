<?php

namespace App\Domain\Catalog;

use App\Models\Storefront\StorefrontRedirect;
use App\Support\LegacySlug;
use App\Transform\Row;
use Illuminate\Support\Facades\DB;

/**
 * A product URL built from its TITLE keeps landing (2026-12-06, the Tissot ads).
 *
 * A product's address is its STORED slug (`storefront_product.slug`); a title edit never changes it. But links built
 * from a title exist outside our control: ads, old feed files, pasted links. On 5 Dec the team added the model code
 * to two Tissot titles, an ad was built from the new title, and that address had never existed.
 *
 * So, per storefront the product is placed on, the slug of its English title (LegacySlug = the shop's toSlug()) gets
 * a 301 to the stored slug: the OLD title's and the NEW title's after an edit, and every current one once through
 * `seo:title-redirects`. The shops ask this map before answering 404 on a product page.
 *
 * Never: a path that is a product's live address on that storefront (its stored slug wins); a redirect another
 * source wrote (a WordPress 301, a slug change, a manual one); a redirect to itself. Only rows with source
 * `title_change` are ever updated here.
 */
final class TitleRedirects
{
    public const SOURCE = 'title_change';

    /**
     * After a title write: the old and the new English title each lead to the stored slug.
     *
     * @return int rows written
     */
    public static function afterTitleEdit(int $productId, ?string $oldTitleEn): int
    {
        $newTitleEn = DB::table('catalog_product_translations')->where('product_id', $productId)->where('locale', 'en')->value('title');
        $titles = array_values(array_unique(array_filter([$oldTitleEn, is_string($newTitleEn) ? $newTitleEn : null], fn (?string $t): bool => $t !== null && trim($t) !== '')));
        if ($titles === []) {
            return 0;
        }

        $written = 0;
        foreach (DB::table('storefront_product')->where('product_id', $productId)->get(['storefront_id', 'slug']) as $row) {
            foreach ($titles as $title) {
                $written += self::record(Row::int($row, 'storefront_id'), LegacySlug::make($title), Row::str($row, 'slug')) === 'written' ? 1 : 0;
            }
        }

        return $written;
    }

    /**
     * One title slug → the stored slug on one storefront.
     *
     * @return 'written'|'same'|'empty'|'live'|'other'|'kept' what happened: written; the title slug IS the stored
     *                                                         slug; nothing to point at; the path is a product's live
     *                                                         address; a redirect of another source holds the path;
     *                                                         our own row already says exactly this
     */
    public static function record(int $storefrontId, string $titleSlug, string $storedSlug): string
    {
        $storedSlug = trim($storedSlug);
        if ($titleSlug === '' || $storedSlug === '') {
            return 'empty';
        }
        if ($titleSlug === $storedSlug) {
            return 'same';
        }
        if (DB::table('storefront_product')->where('storefront_id', $storefrontId)->where('slug', $titleSlug)->exists()
            || GroupAddress::heldByGroup($storefrontId, $titleSlug)) {             // a product group's page (2 Jan 2027)
            return 'live';
        }

        $from = '/product/'.$titleSlug;
        $to = '/product/'.$storedSlug;
        $hash = StorefrontRedirect::hashPath($from);
        $existing = DB::table('storefront_redirects')->where('storefront_id', $storefrontId)->where('from_hash', $hash)->first(['id', 'to_path', 'source']);
        if ($existing !== null) {
            $e = Row::cast($existing);
            if (Row::str($e, 'source') !== self::SOURCE) {
                return 'other';
            }
            if (Row::str($e, 'to_path') === $to) {
                return 'kept';
            }
            DB::table('storefront_redirects')->where('id', Row::int($e, 'id'))->update(['to_path' => $to, 'status' => 301, 'updated_at' => now()]);

            return 'written';
        }
        DB::table('storefront_redirects')->insert([
            'storefront_id' => $storefrontId, 'from_hash' => $hash, 'from_path' => $from, 'to_path' => $to,
            'status' => 301, 'source' => self::SOURCE, 'hits' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return 'written';
    }
}
