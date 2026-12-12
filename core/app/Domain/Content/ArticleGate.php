<?php

namespace App\Domain\Content;

use App\Transform\Row;
use Illuminate\Support\Facades\DB;

/**
 * THE QUALITY GATE for one dashboard article (2026-12-06, D1 + CHECKUP L5): the same check blog:import runs
 * (QualityGate::checkArticle), on the article as STORED - both languages, its shop, its slug, its brand and family.
 * Schedule and Publish now run it, because blog:publish-due publishes every due `scheduled` row and checks nothing.
 *
 * The verdict is recorded on the row (gate_report, gate_checked_at) as blog:import records it, so the list shows the
 * reasons. Not final, so a screen test about something else can bind one that passes.
 */
class ArticleGate
{
    public function __construct(private readonly QualityGate $gate) {}

    /**
     * @return array{passed: bool, reasons: list<string>}  reasons prefixed by their language ("EN: ...", "AR: ...")
     */
    public function check(int $blogId): array
    {
        $blog = Row::cast(DB::table('core_blogs')->where('id', $blogId)->first(['storefront_id', 'slug', 'brand_id', 'family']) ?? new \stdClass);
        $texts = ['en' => null, 'ar' => null];
        foreach (DB::table('core_blog_translations')->where('blog_id', $blogId)->get(['locale', 'title', 'meta_title', 'meta_description', 'body']) as $raw) {
            $t = Row::cast($raw);
            $locale = Row::str($t, 'locale');
            if ($locale === 'en' || $locale === 'ar') {
                $texts[$locale] = [
                    'title' => Row::nstr($t, 'title') ?? '',
                    'meta_title' => Row::nstr($t, 'meta_title') ?? '',
                    'meta_description' => Row::nstr($t, 'meta_description') ?? '',
                    'body' => Row::nstr($t, 'body') ?? '',
                ];
            }
        }
        $report = $this->gate->checkArticle(Row::int($blog, 'storefront_id'), Row::str($blog, 'slug'), $texts['en'], $texts['ar'], [
            'brand_id' => Row::nint($blog, 'brand_id'),
            'family' => Row::nstr($blog, 'family'),
        ]);
        DB::table('core_blogs')->where('id', $blogId)->update([
            'gate_report' => json_encode($report, JSON_UNESCAPED_UNICODE),
            'gate_checked_at' => now(),
        ]);

        $reasons = [];
        foreach (['en' => 'EN', 'ar' => 'AR'] as $locale => $tag) {
            foreach ($report[$locale]['reasons'] as $reason) {
                $reasons[] = $tag.': '.$reason;
            }
        }

        return ['passed' => $report['en']['passed'] && $report['ar']['passed'], 'reasons' => $reasons];
    }
}
