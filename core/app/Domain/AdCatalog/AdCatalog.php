<?php

declare(strict_types=1);

namespace App\Domain\AdCatalog;

use App\Domain\Campaigns\CampaignPrices;
use App\Domain\Catalog\SearchExposure;
use App\Storefront\BrandsOff;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * WHICH PRODUCTS GO TO META'S AND GOOGLE'S CATALOGUES (2 Jan 2027). One in/out list per shop for both. Every product has
 * ONE reason, decided here in SQL, so the page, its filters, its counts and the files can never disagree:
 *
 *   1. a product the shop does not show is out: its link would not work;
 *   2. a product kept out by the search rule (SearchExposure) is out. With the shop's switch on it is ALLOWED, and still
 *      out until an administrator includes it by name;
 *   3. a choice made on the product itself beats the rules;
 *   4. then the rules;
 *   5. everything else is in.
 *
 * With nothing set, the list is exactly what the feeds carried before.
 */
final class AdCatalog
{
    /** In, in the order of the page's filter. */
    public const IN = ['in', 'in_chosen'];

    /** Out, with the reason. */
    public const OUT = [
        'chosen_out', 'rule_stock', 'rule_brand', 'rule_category', 'rule_price', 'search_rule', 'search_allowed', 'search_title',
        'hidden', 'inactive', 'not_yet', 'brand_off', 'not_placed', 'config',
    ];

    /** The shop does not show it, so it cannot be included. */
    public const NOT_SHOWN = ['hidden', 'inactive', 'not_yet', 'brand_off', 'not_placed', 'config'];

    public const RULES = ['out_of_stock', 'brand', 'category', 'price_below', 'price_above'];

    public static function allowsSearchRule(int $storefrontId): bool
    {
        return Coerce::bool(DB::table('storefront_ad_catalog_settings')->where('storefront_id', $storefrontId)->value('allow_search_rule') ?? false);
    }

    /** @return list<array{id: int, kind: string, target_id: int|null, amount: float|null}> */
    public static function rules(int $storefrontId): array
    {
        $out = [];
        foreach (DB::table('storefront_ad_catalog_rules')->where('storefront_id', $storefrontId)->orderBy('id')->get(['id', 'kind', 'target_id', 'amount']) as $r) {
            $out[] = ['id' => Row::int($r, 'id'), 'kind' => Row::str($r, 'kind'), 'target_id' => Row::nint($r, 'target_id'), 'amount' => Row::nfloat($r, 'amount')];
        }

        return $out;
    }

    /**
     * Every product of the catalogue that is not deleted, with its `reason` and `paid` (what a customer pays now) on this
     * shop. `p` = the product, `sp` = its row on the shop (may be missing), `ci` = what was set for it here.
     *
     * @param  list<array{kind: string, target_id: int|null, amount: float|null}>|null  $rules  null = the saved ones
     */
    public static function query(int $storefrontId, ?array $rules = null, ?bool $allow = null): Builder
    {
        $rules ??= self::rules($storefrontId);
        $allow ??= self::allowsSearchRule($storefrontId);
        $inner = DB::table('catalog_products as p')
            ->leftJoin('storefront_product as sp', fn (JoinClause $j) => $j->on('sp.product_id', '=', 'p.id')->where('sp.storefront_id', '=', $storefrontId))
            ->leftJoin('storefront_ad_catalog_items as ci', fn (JoinClause $j) => $j->on('ci.product_id', '=', 'p.id')->where('ci.storefront_id', '=', $storefrontId))
            ->whereNull('p.deleted_at');
        $campaign = CampaignPrices::sqlSale($inner, $storefrontId);
        $current = '(CASE WHEN sp.effective_sale_price > 0 AND sp.effective_sale_price < sp.effective_price THEN sp.effective_sale_price ELSE sp.effective_price END)';
        $paid = $campaign === null ? $current : "COALESCE({$campaign}, {$current})";

        $when = [
            ['sp.product_id IS NULL', [], 'not_placed'],
            ['p.is_active = 0', [], 'inactive'],
            ['sp.is_visible = 0', [], 'hidden'],
            ['sp.published_at > ?', [now()->format('Y-m-d H:i:s')], 'not_yet'],
        ];
        $off = BrandsOff::ids($storefrontId);
        if ($off !== []) {
            $when[] = ['p.brand_id IN ('.self::marks($off).')', $off, 'brand_off'];
        }
        $config = self::configExcluded($storefrontId);
        if ($config !== []) {
            $when[] = ['p.id IN ('.self::marks($config).')', $config, 'config'];
        }
        $matched = 'COALESCE('.SearchExposure::effectiveSql('p').", '') IN ('hidden', 'restricted')";
        if ($allow) {
            $when[] = [$matched." AND COALESCE(ci.choice, '') = ''", [], 'search_allowed'];
        } else {
            $when[] = [$matched, [], 'search_rule'];
            $when[] = ['ci.title_flagged = 1 AND ci.title IS NOT NULL', [], 'search_title'];
        }
        $when[] = ["ci.choice = 'out'", [], 'chosen_out'];
        $when[] = ["ci.choice = 'in'", [], 'in_chosen'];
        foreach ($rules as $rule) {
            $clause = self::ruleSql($storefrontId, $rule, $paid);
            if ($clause !== null) {
                $when[] = $clause;
            }
        }
        $sql = 'CASE';
        $bindings = [];
        foreach ($when as [$condition, $values, $reason]) {
            $sql .= " WHEN {$condition} THEN '{$reason}'";
            $bindings = [...$bindings, ...$values];
        }

        return $inner->select('p.id')->selectRaw("{$sql} ELSE 'in' END AS reason", $bindings)->selectRaw("{$paid} AS paid");
    }

    /**
     * @param  array{kind: string, target_id: int|null, amount: float|null}  $rule
     * @param  literal-string  $paid
     * @return array{0: literal-string, 1: list<int|float|string>, 2: literal-string}|null
     */
    private static function ruleSql(int $storefrontId, array $rule, string $paid): ?array
    {
        switch ($rule['kind']) {
            case 'out_of_stock':
                return ['(p.in_stock = 0 OR p.stock_express + p.stock_market <= 0)', [], 'rule_stock'];   // the feeds' own "out of stock"
            case 'brand':
                return ['p.brand_id = ?', [(int) $rule['target_id']], 'rule_brand'];
            case 'category':
                return ['EXISTS (SELECT 1 FROM storefront_category_product scp JOIN storefront_categories sc ON sc.id = scp.storefront_category_id'
                    .' JOIN storefront_categories top ON top.id = ? WHERE scp.storefront_id = ? AND scp.product_id = p.id'
                    ." AND sc.path LIKE CONCAT(top.path, '%'))", [(int) $rule['target_id'], $storefrontId], 'rule_category'];
            case 'price_below':
                return ["{$paid} < ?", [(float) $rule['amount']], 'rule_price'];
            case 'price_above':
                return ["{$paid} > ?", [(float) $rule['amount']], 'rule_price'];
            default:
                return null;
        }
    }

    /**
     * @param  array<int, mixed>  $values
     * @return literal-string
     */
    private static function marks(array $values): string
    {
        $marks = '?';
        for ($i = 1, $n = count($values); $i < $n; $i++) {
            $marks .= ', ?';
        }

        return $marks;
    }

    /**
     * The product ids `config/feeds.php` leaves out of this shop's feeds.
     *
     * @return list<int>
     */
    private static function configExcluded(int $storefrontId): array
    {
        $code = DB::table('storefronts')->where('id', $storefrontId)->value('code');

        return Coerce::intList(is_string($code) ? config("feeds.meta.{$code}.exclude", []) : []);
    }

    /**
     * The products that are in, as a set.
     *
     * @return array<int, true>
     */
    public static function included(int $storefrontId): array
    {
        $out = [];
        foreach (DB::query()->fromSub(self::query($storefrontId), 'c')->whereIn('reason', self::IN)->pluck('id') as $id) {
            $out[Coerce::int($id)] = true;
        }

        return $out;
    }

    /**
     * How many products stand under each reason.
     *
     * @return array<string, int>
     */
    public static function counts(int $storefrontId): array
    {
        $out = [];
        foreach (DB::query()->fromSub(self::query($storefrontId), 'c')->groupBy('reason')->selectRaw('reason, COUNT(*) AS n')->get() as $r) {
            $out[Row::str($r, 'reason')] = Row::int($r, 'n');
        }

        return $out;
    }

    /**
     * How many products that are in now a new rule would take out.
     *
     * @param  array{kind: string, target_id: int|null, amount: float|null}  $rule
     */
    public static function ruleRemoves(int $storefrontId, array $rule): int
    {
        $now = self::rules($storefrontId);
        $in = [];
        foreach ([$now, [...$now, $rule]] as $rules) {
            $in[] = DB::query()->fromSub(self::query($storefrontId, $rules), 'c')->whereIn('reason', self::IN)->count();
        }

        return $in[0] - $in[1];
    }

    /**
     * What was set for these products' catalogue lines.
     *
     * @param  list<int>  $ids
     * @return array<int, array{title: string|null, description: string|null, image_path: string|null, label_3: string|null, label_4: string|null}>
     */
    public static function texts(int $storefrontId, array $ids): array
    {
        $out = [];
        foreach ($ids === [] ? [] : DB::table('storefront_ad_catalog_items')->where('storefront_id', $storefrontId)->whereIn('product_id', $ids)
            ->get(['product_id', 'title', 'description', 'image_path', 'label_3', 'label_4']) as $r) {
            $out[Row::int($r, 'product_id')] = ['title' => Row::nstr($r, 'title'), 'description' => Row::nstr($r, 'description'), 'image_path' => Row::nstr($r, 'image_path'),
                'label_3' => Row::nstr($r, 'label_3'), 'label_4' => Row::nstr($r, 'label_4')];
        }

        return $out;
    }

    /**
     * Does a title typed for the catalogue say what the search rule keeps out? Its words only: the product's own price and
     * brand were judged already.
     *
     * @return list<string>
     */
    public static function titleProblems(int $productId, string $title): array
    {
        $brand = DB::table('catalog_products as p')->join('catalog_brands as b', 'b.id', '=', 'p.brand_id')->where('p.id', $productId)->value('b.slug');
        $names = [];
        foreach (DB::table('catalog_brand_translations')->where('locale', 'en')->pluck('name') as $name) {
            $name = mb_strtolower(trim(Coerce::str($name)));
            if (mb_strlen($name) > 2 && $name !== 'generic') {
                $names[] = $name;
            }
        }

        return SearchExposure::reasons(Coerce::str($brand), 1e12, $title, $title, $names);
    }
}
