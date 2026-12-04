<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Activity\ActivityLog;
use App\Domain\Content\QualityGate;
use App\Domain\Content\SeoTexts;
use App\Domain\Content\SitePaths;
use App\Domain\Seo\IndexNow;
use App\Storefront\StorefrontCache;
use App\Support\Coerce;
use App\Support\LegacySlug;
use App\Transform\Row;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * seo:held-texts — THE HELD PAGE TEXTS AND OUR OWN DEAD LINKS (item 6, 2026-11-28; RUN_2026-11-17.md, 28 Nov).
 *
 *  1. THE LINKS: Bing's Site Scan (27 Nov) found page texts linking /subtypes/audio and /subtypes/watches; Brand
 *     Fashion's Electronics text also links /subtypes/electronics, and Watchizer's jewelry text /subtypes/fashion: none
 *     of them is a page. Every row of core_seo_texts that carries one gets its live address instead (LINKS) — the copy
 *     files were corrected in the same change. Only the text columns change: the gate's verdict and updated_at stay (a
 *     link target is not a word of the text).
 *  2. THE PAGES (PAGES): each is loaded from its copy file exactly as seo:load-copy loads it, but ONLY where neither
 *     language has passed the gate yet (a text the team got through since is never overwritten) and ONLY when both
 *     languages pass the gate now (a page ships whole or not at all).
 *  3. A REPORT, nothing written: every /category/ and /subtypes/ link left in the page texts whose target is not an
 *     active category of that level on that shop.
 *
 * WRITES core_seo_texts (intro, description, meta_description; for a loaded page also its gate columns, updated_by and
 * updated_at), its own backup table, the activity log and the IndexNow queue (a loaded page). Four passes, as every
 * data step of this project:
 *   (default)  DRY RUN: what would change, the gate's verdict for each page. Writes nothing.
 *   --apply    every row is keyed by its id AND (shop, type, key, locale), backed up whole, and written only if its
 *              texts are still the ones read (an edit in between is left alone and counted).
 *   --apply    again: nothing to change.
 *   --undo     every backed-up row back to every column it had — only where it still holds what this step wrote (a text
 *              the team changed since is left as the team set it, and listed). The backup is dropped once all are back.
 * The shops' caches are flushed after a write.
 */
final class SeoHeldTextsCommand extends Command
{
    public const BACKUP = 'bk_seo_texts_20261128';

    /** our dead addresses → the live page (Watchizer's 24 Nov redirects and Brand Fashion's use the same targets) */
    public const LINKS = [
        '/subtypes/audio' => '/subtypes/earphones-headphones',
        '/subtypes/watches' => '/category/watches',
        '/subtypes/electronics' => '/category/electronics',
        // found by this step's own report on the 28 Nov copy (Watchizer's jewelry text; its 24 Nov rule redirects it)
        '/subtypes/fashion' => '/category/fashion',
    ];

    /**
     * The pages loaded from their copy files: [shop code, type, key]. Watchizer's three watch pages were written on 17 Nov
     * (95fed1a) and skipped on production on 18 Nov; the diver and GMT pages wait for Michael (MORNING DECISIONS, 28 Nov).
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    public const PAGES = [
        ['watchizer', 'category', 'watches'],
        ['watchizer', 'category', 'watches/casual'],
        ['watchizer', 'category', 'watches/automatic'],
    ];

    /** a row moved between the read and the write: its page's transaction is rolled back, the page left whole as found */
    private const MOVED = 'seo:held-texts: a row changed between the read and the write';

    /** @var list<string> */
    private const TEXT_COLUMNS = ['intro', 'description', 'meta_description'];

    /** @var list<string> */
    private const ALL_COLUMNS = ['intro', 'description', 'meta_description', 'gate_status', 'gate_report', 'gate_checked_at', 'updated_by', 'created_at', 'updated_at'];

    /**
     * THE RUNS (2026-11-29). Each has its own backup table, so one release's undo never reaches another's rows:
     *   20261128  the links and the three pages, as deployed on 29 Nov (the default: nothing about it changes);
     *   20261129  the three Watchizer watch pages again. Production's gate held them on 29 Nov: each linked
     *             /subtypes/dress, a page Watchizer does not have (it answers 308 to /subtypes/classic-watch). Their copy
     *             files now link /subtypes/classic-watch; this run loads them by the same rule (only where neither
     *             language passed, only when both pass now). No link correction: /subtypes/dress is a real page on
     *             Brand Fashion, so it is never replaced across the page texts.
     *   20261205  Watchizer's own /subtypes/dress links (5 Dec). The report of 4 Dec still listed them on production:
     *             Watchizer's sub-type is /subtypes/classic-watch since the team renamed it, the old address answers
     *             308. This run corrects the link in WATCHIZER's rows only (`shop`): Brand Fashion's /subtypes/dress
     *             is a real page and its rows are never read. No page is loaded.
     *
     * (PHP keeps a numeric string key as an int: the option is looked up the same way.)
     *
     * @var array<int, array{backup: string, links: array<string, string>, pages: list<array{0: string, 1: string, 2: string}>, shop?: string}>
     */
    public const RUNS = [
        '20261128' => ['backup' => self::BACKUP, 'links' => self::LINKS, 'pages' => self::PAGES],
        '20261129' => ['backup' => 'bk_seo_texts_20261129', 'links' => [], 'pages' => self::PAGES],
        '20261205' => ['backup' => 'bk_seo_texts_20261205', 'links' => ['/subtypes/dress' => '/subtypes/classic-watch'], 'pages' => [], 'shop' => 'watchizer'],
    ];

    private string $backupTable = self::BACKUP;

    /** @var array<string, string> */
    private array $links = self::LINKS;

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $pagesList = self::PAGES;

    /** the one shop whose rows a run's link correction may touch (null: every shop, the 28 Nov run) */
    private ?int $linkShop = null;

    protected $signature = 'seo:held-texts {--apply : write (default: a dry run)} {--undo : put every backed-up row back} {--run=20261128 : which run (20261128; 20261129: the three held Watchizer pages; 20261205: the /subtypes/dress links of Watchizer; each with its own backup)}';

    protected $description = 'Item 6: our dead links out of the page texts, and the held pages loaded where both languages pass; dry run unless --apply';

    /** The backup table's CREATE, public so a test can make it on another connection first (Tests\Support\SideDdl). */
    public static function backupDdl(string $table = self::BACKUP): string
    {
        if (preg_match('/^bk_seo_texts_[0-9]{8}$/', $table) !== 1) {
            throw new \InvalidArgumentException('not a backup table of this step: '.$table);
        }

        return 'CREATE TABLE IF NOT EXISTS '.$table.' (row_key VARCHAR(240) NOT NULL PRIMARY KEY, row_id BIGINT UNSIGNED NULL,'
            .' storefront_id BIGINT UNSIGNED NOT NULL, subject_type VARCHAR(16) NOT NULL, subject_key VARCHAR(191) NOT NULL, locale CHAR(2) NOT NULL,'
            .' step VARCHAR(8) NOT NULL, intro TEXT NULL, description TEXT NULL, meta_description VARCHAR(320) NULL, gate_status VARCHAR(8) NULL,'
            .' gate_report TEXT NULL, gate_checked_at TIMESTAMP NULL, updated_by BIGINT UNSIGNED NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,'
            .' written_sha CHAR(64) NOT NULL, backed_up_at TIMESTAMP NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    /** sha256 of a row's three text columns, the guard for the undo */
    public static function textSha(?string $intro, ?string $description, ?string $meta): string
    {
        return hash('sha256', (string) json_encode([$intro, $description, $meta], JSON_UNESCAPED_UNICODE));
    }

    /** the text with our dead addresses replaced (the /ar form too); an address that only begins like one is left alone */
    /** @param  array<string, string>|null  $links  the run's dead addresses (null: the 28 Nov run's) */
    public static function fixLinks(?string $text, ?array $links = null): ?string
    {
        if ($text === null) {
            return null;
        }
        foreach ($links ?? self::LINKS as $from => $to) {
            $text = (string) preg_replace('#\]\((/ar)?'.preg_quote($from, '#').'([)?\#/])#', ']($1'.$to.'$2', $text);
        }

        return $text;
    }

    public function handle(QualityGate $gate, StorefrontCache $cache): int
    {
        $run = self::RUNS[Coerce::str($this->option('run'))] ?? null;
        if ($run === null) {
            $this->error('--run must be one of: '.implode(', ', array_keys(self::RUNS)));

            return self::INVALID;
        }
        [$this->backupTable, $this->links, $this->pagesList] = [$run['backup'], $run['links'], $run['pages']];
        $this->linkShop = null;
        if (isset($run['shop'])) {
            $shopId = DB::table('storefronts')->where('code', $run['shop'])->value('id');
            if (! is_numeric($shopId)) {
                $this->error('seo:held-texts: no shop with the code '.$run['shop']);

                return self::FAILURE;
            }
            $this->linkShop = (int) $shopId;
        }
        if ((bool) $this->option('undo')) {
            return $this->undo($cache);
        }
        $apply = (bool) $this->option('apply');

        $links = $this->linkRows();
        foreach ($links as $l) {
            $this->line(sprintf('  link  shop %d %s %s %s: %s', $l['sf'], $l['type'], $l['key'], $l['locale'], implode(', ', $l['found'])));
        }
        $pages = $this->pages($gate);
        $this->report();

        $writes = count($links) + count($pages);
        if ($writes === 0) {
            $this->line('NOTHING TO DO: no dead link left and no page to load, 0 rows changed.');

            return self::SUCCESS;
        }
        if (! $apply) {
            $this->line(sprintf('DRY RUN: %d row(s) would get their links corrected and %d page(s) would be loaded. Nothing was written; run again with --apply.', count($links), count($pages)));

            return self::SUCCESS;
        }

        if (! DB::getSchemaBuilder()->hasTable($this->backupTable)) {
            DB::statement(self::backupDdl($this->backupTable));
        }
        $changed = 0;
        $moved = 0;
        $shops = [];
        foreach ($links as $l) {
            $ok = DB::transaction(function () use ($l): bool {
                $this->backup($l['row'], 'links', $l['new']);

                return $this->guardedUpdate($l['row'], $l['new']) === 1;
            });
            if ($ok) {
                $changed++;
                $shops[$l['sf']] = true;
                ActivityLog::record(SeoTexts::TABLE, null, ActivityLog::UPDATED, ['links_'.$l['locale'] => implode(', ', $l['found'])],
                    ['links_'.$l['locale'] => 'corrected'], label: "{$l['type']} {$l['key']} — seo:held-texts (links)", storefrontId: $l['sf']);
            } else {
                $moved++;
            }
        }
        $loaded = 0;
        foreach ($pages as $p) {
            try {
                $ok = DB::transaction(function () use ($p): bool {
                    foreach (['en', 'ar'] as $locale) {
                        $row = $p['rows'][$locale];
                        $new = $p['byLocale'][$locale] + ['gate_status' => SeoTexts::PASSED, 'gate_report' => '[]', 'gate_checked_at' => now(), 'updated_by' => null, 'updated_at' => now()];
                        if ($row === null) {
                            $this->backupAbsent($p['sf'], $p['type'], $p['key'], $locale, $new);
                            DB::table(SeoTexts::TABLE)->insert(['storefront_id' => $p['sf'], 'subject_type' => $p['type'], 'subject_key' => $p['key'], 'locale' => $locale, 'created_at' => now()] + $new);

                            continue;
                        }
                        $this->backup($row, 'page', $new);
                        if ($this->guardedUpdate($row, $new) !== 1) {
                            throw new \RuntimeException(self::MOVED);
                        }
                    }

                    return true;
                }, 1);
            } catch (\RuntimeException $e) {
                if ($e->getMessage() !== self::MOVED) {
                    throw $e;
                }
                $ok = false;
            }
            if ($ok) {
                $loaded++;
                $shops[$p['sf']] = true;
                foreach (['en', 'ar'] as $locale) {
                    ActivityLog::record(SeoTexts::TABLE, null, ActivityLog::UPDATED,
                        ['description_'.$locale => Row::nstr($p['rows'][$locale] ?? new \stdClass, 'description')],
                        ['description_'.$locale => $p['byLocale'][$locale]['description']],
                        label: "{$p['type']} {$p['key']} — seo:held-texts", storefrontId: $p['sf']);
                }
                app(IndexNow::class)->queue($p['sf'], [self::path($p['type'], $p['key'])], 'page text changed');
            } else {
                $moved++;
            }
        }
        foreach (array_keys($shops) as $sf) {
            $cache->flush($sf);
        }
        $this->line(sprintf('APPLIED: %d row(s) with their links corrected, %d page(s) loaded (both languages); %d left as found (changed by someone between the read and the write).',
            $changed, $loaded, $moved));

        return self::SUCCESS;
    }

    /**
     * Every row carrying one of our dead addresses, with its corrected texts.
     *
     * @return list<array{sf: int, type: string, key: string, locale: string, row: \stdClass, new: array<string, string|null>, found: list<string>}>
     */
    private function linkRows(): array
    {
        if ($this->links === []) {
            return [];                                  // a run with no link to correct (an empty OR group would match every row)
        }
        $q = DB::table(SeoTexts::TABLE)->where(function (Builder $w): void {
            foreach (array_keys($this->links) as $from) {
                foreach (self::TEXT_COLUMNS as $col) {
                    $w->orWhere($col, 'like', '%'.$from.'%');
                }
            }
        })->orderBy('id');
        if ($this->linkShop !== null) {
            $q->where('storefront_id', $this->linkShop);
        }
        $out = [];
        foreach ($q->get() as $raw) {
            $r = Row::cast($raw);
            $new = [];
            $found = [];
            foreach (self::TEXT_COLUMNS as $col) {
                $old = Row::nstr($r, $col);
                $fixed = self::fixLinks($old, $this->links);
                $new[$col] = $fixed;
                foreach (array_keys($this->links) as $from) {
                    if ($old !== null && $fixed !== $old && str_contains($old, $from)) {
                        $found[$from] = true;
                    }
                }
            }
            if ($found === []) {
                continue;
            }
            $out[] = ['sf' => Row::int($r, 'storefront_id'), 'type' => Row::str($r, 'subject_type'), 'key' => Row::str($r, 'subject_key'),
                'locale' => Row::str($r, 'locale'), 'row' => $r, 'new' => $new, 'found' => array_keys($found)];
        }

        return $out;
    }

    /**
     * The pages to load now, each checked by the gate (printed); a page with a passed language, the same texts already,
     * or a language the gate holds is left out.
     *
     * @return list<array{sf: int, type: string, key: string, byLocale: array{en: array{intro: string, description: string, meta_description: string}, ar: array{intro: string, description: string, meta_description: string}}, rows: array{en: \stdClass|null, ar: \stdClass|null}}>
     */
    private function pages(QualityGate $gate): array
    {
        $dir = database_path('seeders/content/seo/phase2');
        $out = [];
        foreach ($this->pagesList as [$shop, $type, $key]) {
            $id = $shop.'-'.$type.'-'.str_replace('/', '+', $key);
            $files = ['en' => "{$dir}/{$id}.en.md", 'ar' => "{$dir}/{$id}.ar.md"];
            if (! is_file($files['en']) || ! is_file($files['ar'])) {
                $this->line("  page  {$id}: SKIP (a copy file is missing)");

                continue;
            }
            $composed = SeoLoadCopyCommand::compose($shop, $type, $key, SeoLoadCopyCommand::read($files['en']), SeoLoadCopyCommand::read($files['ar']));
            if (is_string($composed)) {
                $this->line("  page  {$id}: SKIP ({$composed})");

                continue;
            }
            $sf = $composed['sf'];
            $rows = ['en' => null, 'ar' => null];
            foreach (['en', 'ar'] as $locale) {
                $raw = DB::table(SeoTexts::TABLE)->where('storefront_id', $sf)->where('subject_type', $type)->where('subject_key', $key)->where('locale', $locale)->first();
                $rows[$locale] = is_object($raw) ? Row::cast($raw) : null;
            }
            $passed = array_filter($rows, fn (?\stdClass $r): bool => $r !== null && Row::nstr($r, 'gate_status') === SeoTexts::PASSED);
            if ($passed !== []) {
                $this->line("  page  {$id}: left as it is (".implode(' and ', array_keys($passed)).' passed the gate already)');

                continue;
            }
            $same = true;
            foreach (['en', 'ar'] as $locale) {
                foreach (self::TEXT_COLUMNS as $col) {
                    if ($rows[$locale] === null || Row::nstr($rows[$locale], $col) !== $composed['byLocale'][$locale][$col]) {
                        $same = false;
                    }
                }
            }
            SitePaths::forget();
            $result = $gate->checkPage($sf, $type, $key, $composed['byLocale']['en'], $composed['byLocale']['ar'], QualityGate::scopeOf($sf, $type, $key));
            $held = [];
            foreach (['en', 'ar'] as $locale) {
                $r = $result[$locale];
                $stats = implode(', ', array_map(fn (string $k, int $v): string => "{$k} {$v}", array_keys($r['stats']), $r['stats']));
                $this->line(sprintf('  page  %s %s: %s (%s)%s', $id, $locale, $r['passed'] ? 'PASSES' : 'HELD', $stats, $r['passed'] ? '' : ' — '.implode('; ', $r['reasons'])));
                if (! $r['passed']) {
                    $held[] = $locale;
                }
            }
            if ($held !== []) {
                $this->line("  page  {$id}: SKIP (the gate holds ".implode(' and ', $held).'; a page ships only when both languages pass)');

                continue;
            }
            if ($same) {
                $this->line("  page  {$id}: its texts are the file's already (only the verdict is missing): left for seo:gate");

                continue;
            }
            $out[] = ['sf' => $sf, 'type' => $type, 'key' => $key, 'byLocale' => $composed['byLocale'], 'rows' => $rows];
        }

        return $out;
    }

    /** the internal category links left in the page texts (after this step's corrections) that are not a live page */
    private function report(): void
    {
        // A link is live when the shop has a page at that address. The shops route /subtypes/{x} and /category/{x} by
        // the slug of the node's ENGLISH NAME (LegacySlug, as the sitemap lists them), not by the table's own slug:
        // "Earphones & Headphones" lives at /subtypes/earphones-headphones while its row's slug is `audio` (the 16
        // false alarms of 4 Dec). Both spellings count; a link is reported only when neither names an active node.
        $levels = [];
        $nodes = DB::table('storefront_categories as c')
            ->leftJoin('storefront_category_translations as t', function (JoinClause $j): void {
                $j->on('t.storefront_category_id', '=', 'c.id')->where('t.locale', '=', 'en');
            })
            ->where('c.is_active', 1)->get(['c.storefront_id', 'c.slug', 'c.depth', 't.name']);
        foreach ($nodes as $raw) {
            $level = Row::int($raw, 'depth') <= 1 ? 'category' : 'subtypes';
            $sf = Row::int($raw, 'storefront_id');
            $levels[$sf][$level][Row::str($raw, 'slug')] = true;
            $byName = LegacySlug::make(Row::nstr($raw, 'name') ?? '');
            if ($byName !== '') {
                $levels[$sf][$level][$byName] = true;
            }
        }
        $bad = 0;
        foreach (DB::table(SeoTexts::TABLE)->orderBy('id')->get(['storefront_id', 'subject_type', 'subject_key', 'locale', 'intro', 'description']) as $raw) {
            $r = Row::cast($raw);
            $sf = Row::int($r, 'storefront_id');
            $mine = $this->linkShop === null || $this->linkShop === $sf ? $this->links : [];
            $text = (self::fixLinks(Row::nstr($r, 'intro'), $mine) ?? '').' '.(self::fixLinks(Row::nstr($r, 'description'), $mine) ?? '');
            preg_match_all('#\]\((?:/ar)?/(category|subtypes)/([^)?\#/\s]+)#u', $text, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                $target = rawurldecode($hit[2]);
                if (! isset($levels[$sf][$hit[1]][$target]) && ! isset($levels[$sf][$hit[1]][LegacySlug::make($target)])) {
                    $bad++;
                    $this->line(sprintf('  REPORT shop %d %s %s %s links /%s/%s: no active category of that level', $sf, Row::str($r, 'subject_type'), Row::str($r, 'subject_key'), Row::str($r, 'locale'), $hit[1], $hit[2]));
                }
            }
        }
        $this->line("  report: {$bad} category link(s) in the page texts without a live page of that level (nothing is changed for them)");
    }

    /** @param  array<string, mixed>  $written  the columns this step writes */
    private function backup(\stdClass $row, string $step, array $written): void
    {
        $values = [];
        foreach (self::ALL_COLUMNS as $col) {
            $values[$col] = Row::nstr($row, $col);
        }
        DB::table($this->backupTable)->insertOrIgnore([
            'row_key' => self::rowKey(Row::int($row, 'storefront_id'), Row::str($row, 'subject_type'), Row::str($row, 'subject_key'), Row::str($row, 'locale')),
            'row_id' => Row::int($row, 'id'), 'storefront_id' => Row::int($row, 'storefront_id'), 'subject_type' => Row::str($row, 'subject_type'),
            'subject_key' => Row::str($row, 'subject_key'), 'locale' => Row::str($row, 'locale'), 'step' => $step,
            'written_sha' => self::textSha(Coerce::nstr($written['intro'] ?? null), Coerce::nstr($written['description'] ?? null), Coerce::nstr($written['meta_description'] ?? null)),
            'backed_up_at' => now(),
        ] + $values);
    }

    /** @param  array<string, mixed>  $written */
    private function backupAbsent(int $sf, string $type, string $key, string $locale, array $written): void
    {
        DB::table($this->backupTable)->insertOrIgnore([
            'row_key' => self::rowKey($sf, $type, $key, $locale), 'row_id' => null, 'storefront_id' => $sf, 'subject_type' => $type,
            'subject_key' => $key, 'locale' => $locale, 'step' => 'page',
            'written_sha' => self::textSha(Coerce::nstr($written['intro'] ?? null), Coerce::nstr($written['description'] ?? null), Coerce::nstr($written['meta_description'] ?? null)),
            'backed_up_at' => now(),
        ]);
    }

    /**
     * Writes $new to the row only while its texts are still the ones read.
     *
     * @param  array<string, mixed>  $new
     */
    private function guardedUpdate(\stdClass $row, array $new): int
    {
        $q = DB::table(SeoTexts::TABLE)->where('id', Row::int($row, 'id'))->where('storefront_id', Row::int($row, 'storefront_id'))
            ->where('subject_type', Row::str($row, 'subject_type'))->where('subject_key', Row::str($row, 'subject_key'))->where('locale', Row::str($row, 'locale'));
        foreach (self::TEXT_COLUMNS as $col) {
            $v = Row::nstr($row, $col);
            $v === null ? $q->whereNull($col) : $q->where($col, $v);
        }

        return $q->update($new);
    }

    private function undo(StorefrontCache $cache): int
    {
        if (! DB::getSchemaBuilder()->hasTable($this->backupTable)) {
            $this->line('NOTHING TO UNDO: no backup table.');

            return self::SUCCESS;
        }
        $restored = 0;
        $kept = [];
        $shops = [];
        foreach (DB::table($this->backupTable)->orderBy('row_key')->get() as $raw) {
            $b = Row::cast($raw);
            $sf = Row::int($b, 'storefront_id');
            $where = ['storefront_id' => $sf, 'subject_type' => Row::str($b, 'subject_type'), 'subject_key' => Row::str($b, 'subject_key'), 'locale' => Row::str($b, 'locale')];
            $live = DB::table(SeoTexts::TABLE)->where($where)->first();
            $label = sprintf('shop %d %s %s %s', $sf, $where['subject_type'], $where['subject_key'], $where['locale']);
            $ours = is_object($live) && self::textSha(Row::nstr($live, 'intro'), Row::nstr($live, 'description'), Row::nstr($live, 'meta_description')) === Row::str($b, 'written_sha');
            if (! $ours) {
                $before = self::textSha(Row::nstr($b, 'intro'), Row::nstr($b, 'description'), Row::nstr($b, 'meta_description'));
                $alreadyBack = Row::nint($b, 'row_id') === null ? ! is_object($live)
                    : is_object($live) && self::textSha(Row::nstr($live, 'intro'), Row::nstr($live, 'description'), Row::nstr($live, 'meta_description')) === $before;
                if (! $alreadyBack) {
                    $kept[] = $label;
                }

                continue;
            }
            if (Row::nint($b, 'row_id') === null) {
                DB::table(SeoTexts::TABLE)->where($where)->where('id', Row::int($live, 'id'))->delete();
            } else {
                $values = [];
                foreach (self::ALL_COLUMNS as $col) {
                    $values[$col] = Row::nstr($b, $col);
                }
                DB::table(SeoTexts::TABLE)->where($where)->where('id', Row::int($b, 'row_id'))->update($values);
            }
            ActivityLog::record(SeoTexts::TABLE, null, ActivityLog::UPDATED, ['text_'.$where['locale'] => 'seo:held-texts'], ['text_'.$where['locale'] => 'as before it'],
                label: "{$where['subject_type']} {$where['subject_key']} — seo:held-texts --undo", storefrontId: $sf);
            $restored++;
            $shops[$sf] = true;
        }
        foreach (array_keys($shops) as $sf) {
            $cache->flush(Coerce::int($sf));
        }
        if ($kept === []) {
            DB::table($this->backupTable)->delete();
            // a DROP commits an open transaction (MariaDB): inside one (a test) the emptied table stays
            if (DB::transactionLevel() === 0) {
                DB::statement(self::dropDdl($this->backupTable));
            }
            $this->line("UNDONE: {$restored} row(s) back to every column they had; the backup is dropped.");

            return self::SUCCESS;
        }
        $this->line(sprintf('UNDONE: %d row(s) back; %d left as the team set them since (the backup is kept): %s', $restored, count($kept), implode('; ', array_slice($kept, 0, 50))));

        return self::SUCCESS;
    }

    private static function dropDdl(string $table): string
    {
        if (preg_match('/^bk_seo_texts_[0-9]{8}$/', $table) !== 1) {
            throw new \InvalidArgumentException('not a backup table of this step: '.$table);
        }

        return 'DROP TABLE IF EXISTS '.$table;
    }

    private static function rowKey(int $sf, string $type, string $key, string $locale): string
    {
        return $sf.'|'.$type.'|'.$key.'|'.$locale;
    }

    /** the storefront address of a category page (IndexNow), as SeoTexts::save names it */
    private static function path(string $type, string $key): string
    {
        return $type === 'category' ? (str_contains($key, '/') ? '/subtypes/'.substr((string) strrchr($key, '/'), 1) : '/category/'.$key) : '/brand/'.$key;
    }
}
