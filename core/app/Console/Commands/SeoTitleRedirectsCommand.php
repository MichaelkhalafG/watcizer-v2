<?php

namespace App\Console\Commands;

use App\Domain\Catalog\TitleRedirects;
use App\Support\LegacySlug;
use App\Transform\Row;
use Illuminate\Console\Command;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Every product whose TITLE's URL is not its stored address gets a 301 from the title's URL (2026-12-06, the Tissot
 * ads; TitleRedirects has the rule). Run once after the release that moved every link to the stored slug: the Meta
 * feed, Watchizer's sitemaps and cards linked the title's URL until then, and ads and shares still carry them.
 *
 * Dry run by default: counts per storefront and outcome, nothing written. --write writes; run again, it writes
 * nothing new ('kept'). Counts only - no slug, title or id is printed.
 */
final class SeoTitleRedirectsCommand extends Command
{
    protected $signature = 'seo:title-redirects {--write : write the redirects (default: count only)}';

    protected $description = "301 from each product's title URL to its stored slug (dry run unless --write)";

    public function handle(): int
    {
        $write = (bool) $this->option('write');
        $this->line($write ? 'WRITING' : 'DRY RUN (nothing written; --write to write)');
        $storefronts = DB::table('storefronts')->orderBy('id')->pluck('code', 'id')->all();
        foreach ($storefronts as $sfId => $code) {
            $live = [];
            foreach (DB::table('storefront_product')->where('storefront_id', $sfId)->pluck('slug') as $slug) {
                $live[is_string($slug) ? $slug : ''] = true;
            }
            $held = [];
            foreach (DB::table('storefront_redirects')->where('storefront_id', $sfId)->get(['from_hash', 'to_path', 'source']) as $r) {
                $row = Row::cast($r);
                $held[Row::str($row, 'from_hash')] = [Row::str($row, 'source'), Row::str($row, 'to_path')];
            }
            $counts = ['written' => 0, 'same' => 0, 'empty' => 0, 'live' => 0, 'other' => 0, 'kept' => 0];
            $rows = DB::table('storefront_product as sp')
                ->leftJoin('catalog_product_translations as t', function (JoinClause $j): void {
                    $j->on('t.product_id', '=', 'sp.product_id')->where('t.locale', '=', 'en');
                })
                ->where('sp.storefront_id', $sfId)->orderBy('sp.product_id')
                ->get(['sp.slug', 't.title']);
            foreach ($rows as $r) {
                $row = Row::cast($r);
                $titleSlug = LegacySlug::make(Row::nstr($row, 'title') ?? '');
                $stored = trim(Row::str($row, 'slug'));
                if ($write) {
                    $counts[TitleRedirects::record((int) $sfId, $titleSlug, $stored)]++;

                    continue;
                }
                // the same decisions as record(), from memory, without a write
                if ($titleSlug === '' || $stored === '') {
                    $counts['empty']++;
                } elseif ($titleSlug === $stored) {
                    $counts['same']++;
                } elseif (isset($live[$titleSlug])) {
                    $counts['live']++;
                } else {
                    $h = $held[sha1(mb_strtolower('/product/'.$titleSlug))] ?? null;
                    $counts[$h === null ? 'written' : ($h[0] !== TitleRedirects::SOURCE ? 'other' : ($h[1] === '/product/'.$stored ? 'kept' : 'written'))]++;
                }
            }
            $this->line(sprintf(
                '%s: %d placements - %s %d, already the stored slug %d, held by another product %d, held by another redirect %d, already there %d, no title/slug %d',
                is_string($code) ? $code : (string) $sfId, $rows->count(), $write ? 'written' : 'would write', $counts['written'],
                $counts['same'], $counts['live'], $counts['other'], $counts['kept'], $counts['empty'],
            ));
        }

        return self::SUCCESS;
    }
}
