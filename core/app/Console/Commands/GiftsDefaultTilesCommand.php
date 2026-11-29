<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Gifts\GiftGuide;
use App\Storefront\ProductCards;
use App\Storefront\StorefrontCache;
use App\Transform\Row;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * gifts:default-tiles — THE GIFT GUIDE'S FOUR DEFAULT TILES, per active shop (the Christmas release, 2026-11-29).
 *
 *   For him    →  /listing?gender=Men      a photo of a men's product on sale on the shop
 *   For her    →  /listing?gender=Women    a photo of a women's product
 *   Perfumes   →  /subtypes/perfumes       a photo of a real PERFUME of the catalogue
 *   Watches    →  /category/watches        a photo of a watch
 *
 * A tile is created only where its page exists on that shop (the category is active there; the gender has a product
 * on sale there) and a product with a photo is found for it; otherwise it is SKIPPED and said so. The photo is an
 * existing catalogue image, named by its path: nothing is uploaded or copied. The team changes any of it afterwards on
 * the Gift guide page.
 *
 * WRITES storefront_gift_tiles only (rows with `seeded_key = default:<tile>`), the activity log and the shops' cache
 * version. Four passes, as every data step of this project:
 *   (default)  DRY RUN: what would be created or skipped. Writes nothing.
 *   --apply    creates each missing default tile. A tile that exists (by its key) is left exactly as it is.
 *   --apply    again: nothing to do.
 *   --undo     deletes the default tiles that still hold what this step wrote; one the team changed since is left as
 *              the team set it, and listed.
 * The shops show the gift guide only while a season is on, so creating these changes no page until then.
 */
final class GiftsDefaultTilesCommand extends Command
{
    /**
     * key => [title EN, title AR, link, the set its photo comes from]
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const TILES = [
        'him' => ['Gifts for him', 'هدايا له', '/listing?gender=Men', 'gender:Men'],   // i18n-exempt: storefront content, the spec's own copy
        'her' => ['Gifts for her', 'هدايا لها', '/listing?gender=Women', 'gender:Women'],   // i18n-exempt: storefront content, the spec's own copy
        'perfumes' => ['Perfumes', 'عطور', '/subtypes/perfumes', 'category:perfumes'],   // i18n-exempt: storefront content, the spec's own copy
        'watches' => ['Watches', 'ساعات', '/category/watches', 'category:watches'],   // i18n-exempt: storefront content, the spec's own copy
    ];

    protected $signature = 'gifts:default-tiles {--apply : write (default: a dry run)} {--undo : delete the default tiles this step created}';

    protected $description = 'The gift guide\'s four default tiles per shop (for him, for her, perfumes, watches); dry run unless --apply';

    public function handle(GiftGuide $guide, StorefrontCache $cache): int
    {
        if ((bool) $this->option('undo')) {
            return $this->undo($cache);
        }
        $apply = (bool) $this->option('apply');
        $todo = [];
        foreach (DB::table('storefronts')->where('is_active', 1)->orderBy('id')->get(['id', 'code']) as $raw) {
            $shop = Row::cast($raw);
            $sf = Row::int($shop, 'id');
            $code = Row::str($shop, 'code');
            $n = 0;
            foreach (self::TILES as $key => [$en, $ar, $link, $set]) {
                $n++;
                $seeded = 'default:'.$key;
                if (DB::table('storefront_gift_tiles')->where('storefront_id', $sf)->where('seeded_key', $seeded)->exists()) {
                    $this->line("  {$code} {$key}: there already, left as it is");

                    continue;
                }
                $image = self::photoFor($sf, $set);
                if ($image === null) {
                    $this->line("  {$code} {$key}: SKIP (the shop has no such page, or no product with a photo for it: {$set})");

                    continue;
                }
                $this->line("  {$code} {$key}: {$en} -> {$link}, photo {$image}");
                $todo[] = ['sf' => $sf, 'key' => $seeded, 'data' => ['title_en' => $en, 'title_ar' => $ar, 'image_path' => $image, 'link' => $link, 'is_active' => true, 'sort_order' => $n]];
            }
        }
        if ($todo === []) {
            $this->line('NOTHING TO DO: every default tile is there (or its page is not), 0 rows changed.');

            return self::SUCCESS;
        }
        if (! $apply) {
            $this->line(sprintf('DRY RUN: %d tile(s) would be created. Nothing was written; run again with --apply.', count($todo)));

            return self::SUCCESS;
        }
        foreach ($todo as $t) {
            $guide->createTile($t['sf'], $t['data'], null, $t['key']);
        }
        $this->line(sprintf('APPLIED: %d tile(s) created.', count($todo)));

        return self::SUCCESS;
    }

    /**
     * The image path of the first product of the set that is on sale on the shop and has a photo (featured first, then
     * the shop's own order), or null: the set's page does not exist there, or nothing in it has a photo.
     */
    public static function photoFor(int $storefrontId, string $set): ?string
    {
        [$kind, $name] = explode(':', $set, 2) + [1 => ''];
        $q = ProductCards::visibleOn(DB::table('storefront_product as sp')->join('catalog_products as p', 'p.id', '=', 'sp.product_id'), $storefrontId)
            ->where('p.in_stock', 1);
        if ($kind === 'gender') {
            $gender = DB::table('catalog_gender_translations')->where('locale', 'en')->where('name', $name)->value('gender_id');
            if (! is_numeric($gender)) {
                return null;
            }
            $q->whereExists(fn (Builder $w) => $w->selectRaw('1')->from('catalog_product_gender as pg')->whereColumn('pg.product_id', 'p.id')->where('pg.gender_id', (int) $gender));
        } else {
            $node = DB::table('storefront_categories')->where('storefront_id', $storefrontId)->where('slug', $name)->where('is_active', 1)->first(['id', 'path']);
            if ($node === null) {
                return null;
            }
            $path = Row::str(Row::cast($node), 'path');
            // the node and everything under it (a top-level category's products are filed under its sub-categories)
            $q->whereExists(fn (Builder $w) => $w->selectRaw('1')->from('storefront_category_product as cp')
                ->join('storefront_categories as c', 'c.id', '=', 'cp.storefront_category_id')
                ->whereColumn('cp.product_id', 'p.id')->where('cp.storefront_id', $storefrontId)
                // a materialised path ends with a slash (`/2/24/`), so the prefix is the node itself and its whole subtree
                ->where('c.path', 'like', $path.'%'));
        }
        $image = $q->whereExists(fn (Builder $w) => $w->selectRaw('1')->from('catalog_product_images as ci')->whereColumn('ci.product_id', 'p.id'))
            ->orderByDesc('sp.is_featured')->orderBy('sp.sort_order')->orderBy('p.id')->limit(1)
            ->selectRaw('(SELECT ci.path FROM catalog_product_images ci WHERE ci.product_id = p.id ORDER BY ci.is_cover DESC, ci.sort, ci.id LIMIT 1) AS cover')
            ->value('cover');

        return is_string($image) && $image !== '' ? $image : null;
    }

    private function undo(StorefrontCache $cache): int
    {
        $deleted = 0;
        $kept = [];
        $shops = [];
        foreach (DB::table('storefront_gift_tiles as t')->join('storefronts as s', 's.id', '=', 't.storefront_id')->where('t.seeded_key', 'like', 'default:%')
            ->orderBy('t.id')->get(['t.id', 't.storefront_id', 't.seeded_key', 't.title_en', 't.title_ar', 't.link', 't.is_active', 't.updated_by', 's.code']) as $raw) {
            $row = Row::cast($raw);
            $key = substr(Row::str($row, 'seeded_key'), strlen('default:'));
            $def = self::TILES[$key] ?? null;
            // still what this step wrote: its own titles and link, switched on, touched by nobody
            $ours = $def !== null && Row::str($row, 'title_en') === $def[0] && Row::str($row, 'title_ar') === $def[1] && Row::str($row, 'link') === $def[2]
                && Row::bool($row, 'is_active') && Row::nint($row, 'updated_by') === null;
            if (! $ours) {
                $kept[] = Row::str($row, 'code').' '.$key;

                continue;
            }
            DB::table('storefront_gift_tiles')->where('id', Row::int($row, 'id'))->delete();
            $shops[Row::int($row, 'storefront_id')] = true;
            $deleted++;
        }
        foreach (array_keys($shops) as $sf) {
            $cache->flush($sf);
        }
        if ($deleted === 0 && $kept === []) {
            $this->line('NOTHING TO UNDO: no default tile is there.');

            return self::SUCCESS;
        }
        $this->line($kept === []
            ? "UNDONE: {$deleted} default tile(s) deleted."
            : sprintf('UNDONE: %d default tile(s) deleted; %d left as the team set them since: %s', $deleted, count($kept), implode('; ', $kept)));

        return self::SUCCESS;
    }
}
