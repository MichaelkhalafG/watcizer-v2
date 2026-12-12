<?php

declare(strict_types=1);

namespace App\Domain\Seo;

use App\Storefront\ProductCards;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * AN OLD PRODUCT ADDRESS NOBODY MAPPED (item 14 (b), Michael 11 Dec 2026): `/product/<slug>` that no product of the shop
 * answers and the redirect map has no row for. Most are the old WordPress shop's product URLs (Brand Fashion: 2,252
 * addresses on the 4 Dec copy) and most CARRY THE MODEL CODE ("tommy-hilfiger-watch-for-women-1782068",
 * "michael-kors-watch-for-women-mk5578-gift-perfume-tester-30-ml", "EmporioArmaniWatchForMenAR2462").
 *
 *   - exactly ONE product LIVE on this shop carries a code the slug names (sku or model_number, spaces and dashes
 *     aside) -> 301 to that product's stored slug. The code names the product; nothing is guessed from words.
 *   - two or more live products carry codes it names -> nothing: the address stays a 404 (never a guess between them).
 *   - nothing LIVE carries one, and NOTHING in the catalogue knows the address -> GONE (the shop answers 410). "Nothing
 *     knows it": no storefront_product row of any shop has this slug (a hidden or not-yet-published product keeps its
 *     404 and comes back); no product that is not deleted carries one of its codes (a product switched off, or live on
 *     the other shop only, may come back too); no product that is not deleted has a title that IS this slug (letters
 *     and digits compared); and the slug is plain ASCII (an address in Arabic letters cannot be checked: 404).
 *
 * Read at lookup time from the catalogue: no rows are written, nothing to undo. Only `/product/<one segment>`.
 */
final class OldProductCodes
{
    /** a piece that is a size, a volume or a year, never a model code */
    private const NOT_A_CODE = '/^(\d+(ml|mm|cm|m|g|kg|gb|l|pcs)|(19|20)\d\d)$/';

    /**
     * The codes a slug may name: every word piece with a digit, every two neighbouring pieces joined (a code is
     * sometimes written with a dash, "mk-5578"), the last three joined; in a long glued piece
     * ("emporioarmaniwatchformenar2462") its digits with up to four letters before them. A code has 4 to 24 characters
     * and a digit and is not a size or a year.
     *
     * @return list<string>
     */
    public static function candidates(string $slug): array
    {
        $tokens = preg_split('/[^a-z0-9]+/', strtolower(rawurldecode($slug)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // a trailing WordPress duplicate counter ("...-ar11142-2") is read with and without
        $counter = count($tokens) > 1 && preg_match('/^\d{1,2}$/', (string) end($tokens)) === 1;
        $pieces = [];
        foreach ($tokens as $i => $t) {
            $pieces[] = $t;
            // two pieces joined, unless one is a whole word ("watch" + "46" is no code; "mk" + "5578" is)
            if (isset($tokens[$i + 1]) && preg_match('/^[a-z]{5,}$/', $t) !== 1 && preg_match('/^[a-z]{5,}$/', $tokens[$i + 1]) !== 1) {
                $pieces[] = $t.$tokens[$i + 1];
            }
            // a long digit run inside a piece ("2011012mens"): the run itself
            if (preg_match_all('/\d{5,}/', $t, $runs) > 0) {
                array_push($pieces, ...$runs[0]);
            }
            if (strlen($t) > 12 && preg_match('/^(.*?)(\d[a-z0-9]*)$/', $t, $m) === 1) {
                for ($k = 0; $k <= 4 && $k <= strlen($m[1]); $k++) {
                    $pieces[] = substr($m[1], strlen($m[1]) - $k).$m[2];
                }
            }
        }
        // the last three joined ("ar-111-42"), and before a duplicate counter - never across a whole word
        $word = fn (array $list): bool => preg_grep('/^[a-z]{5,}$/', $list) !== [];
        if (count($tokens) >= 3 && ! $word(array_slice($tokens, -3))) {
            $pieces[] = implode('', array_slice($tokens, -3));
        }
        if ($counter && count($tokens) >= 4 && ! $word(array_slice($tokens, -4, 3))) {
            $pieces[] = implode('', array_slice($tokens, -4, 3));
        }
        $out = [];
        foreach ($pieces as $piece) {
            if (strlen($piece) >= 4 && strlen($piece) <= 24 && preg_match('/\d/', $piece) === 1 && preg_match(self::NOT_A_CODE, $piece) !== 1) {
                $out[] = strtoupper($piece);
            }
        }

        // a list of STRINGS (an all-digit code as an array key would turn into an int)
        return array_values(array_unique($out));
    }

    /**
     * @return array{to: string, status: int}|array{gone: true}|null the 301 to the one live product, "gone", or null
     *                                                               (a 404, as before)
     */
    public static function resolve(int $storefrontId, string $path): ?array
    {
        if (preg_match('#^/product/([^/]+)$#', $path, $m) !== 1) {
            return null;
        }
        $slug = $m[1];
        // the slug as it may have been meant: junk glued after it ("...-for-men&gsessionid=..."), and an old WordPress
        // duplicate counter ("...-inspired-by-tommy-16"). Each is looked up; none is called gone while one is known.
        $plainSlug = (string) preg_replace('/[&;].*$/', '', $slug);
        $forms = array_values(array_unique(array_filter([$slug, $plainSlug, (string) preg_replace('/-\d{1,2}$/', '', $plainSlug)], fn ($f) => $f !== '')));

        // one of its forms IS the stored slug of a product live on this shop (only one: else no guess)
        $bySlug = ProductCards::listedOn(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id'), $storefrontId)
            ->whereIn('sp.slug', $forms)->distinct()->limit(2)->pluck('sp.slug');
        if (count($bySlug) === 1) {
            $to = is_scalar($bySlug[0]) ? (string) $bySlug[0] : '';

            return $to !== $slug ? ['to' => '/product/'.$to, 'status' => 301] : null;
        }
        if (count($bySlug) > 1) {
            return null;
        }
        // a bare number is a product id (a link built without a slug): its product, live here, or nothing said
        if (ctype_digit($slug)) {
            $byId = ProductCards::listedOn(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id'), $storefrontId)
                ->where('p.id', (int) $slug)->value('sp.slug');
            if (is_string($byId) && $byId !== '') {
                return ['to' => '/product/'.$byId, 'status' => 301];
            }
            if (DB::table('catalog_products')->where('id', (int) $slug)->whereNull('deleted_at')->exists()) {
                return null;
            }
        }

        // a slug held ONLY by products in the TRASH (12 Dec 2026, the product delete) is gone - its page answers 410
        // while it is deleted (Michael: "Its page answers 410"), even when one live product carries the same model code
        // (the code rule below would send it there); a restore brings the page back
        $holders = DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id')
            ->whereIn('sp.slug', $forms)->pluck('p.deleted_at');
        if (count($holders) > 0 && $holders->every(fn (mixed $deleted): bool => $deleted !== null)) {
            return ['gone' => true];
        }

        $codes = self::candidates($plainSlug);
        $norm = "REPLACE(REPLACE(UPPER(COALESCE(%s, '')), '-', ''), ' ', '')";
        if ($codes !== []) {
            $marks = implode(',', array_fill(0, count($codes), '?'));
            $live = ProductCards::listedOn(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id'), $storefrontId)
                ->where(fn (Builder $w) => $w->whereRaw(sprintf($norm, 'p.sku')." IN ({$marks})", $codes)->orWhereRaw(sprintf($norm, 'p.model_number')." IN ({$marks})", $codes))
                ->distinct()->limit(2)->get(['p.id', 'sp.slug']);
            $first = $live->first();
            if (count($live) === 1 && $first instanceof \stdClass) {
                $to = Row::str($first, 'slug');

                return $to !== '' ? ['to' => '/product/'.$to, 'status' => 301] : null;
            }
            if (count($live) > 1) {
                return null;
            }
        }
        // a slug some product still holds that is NOT in the trash (another shop's placement, a product switched off or
        // hidden; the trash was answered above) keeps the plain 404 it always had
        if (count($holders) > 0) {
            return null;
        }
        if ($codes !== []) {
            $marks = implode(',', array_fill(0, count($codes), '?'));
            $known = DB::table('catalog_products as p')->whereNull('p.deleted_at')
                ->where(fn (Builder $w) => $w->whereRaw(sprintf($norm, 'p.sku')." IN ({$marks})", $codes)->orWhereRaw(sprintf($norm, 'p.model_number')." IN ({$marks})", $codes))
                ->exists();
            if ($known) {
                return null;
            }
        }
        // an address in other letters (Arabic) cannot be compared with the titles: never called gone
        if (preg_match('/^[ -~]*$/', rawurldecode($slug)) !== 1) {
            return null;
        }
        // a URL built from a title (the Meta feed linked titles until 6 Dec): a product with that title may come back
        $plains = array_values(array_unique(array_filter(array_map(fn ($f) => strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', rawurldecode($f))), $forms))));
        if ($plains !== [] && DB::table('catalog_product_translations as t')->join('catalog_products as p', 'p.id', '=', 't.product_id')
            ->whereNull('p.deleted_at')->whereIn(DB::raw("REGEXP_REPLACE(LOWER(t.title), '[^a-z0-9]+', '')"), $plains)->exists()) {
            return null;
        }

        return ['gone' => true];
    }
}
