<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Activity\ActivityLog;
use App\Domain\Catalog\ProductIndexer;
use App\Domain\Catalog\ProductWriter;
use App\Support\Coerce;
use App\Transform\Row;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * catalog:fix-names — SUPPLIER JUNK OUT OF PRODUCT NAMES (2026-11-28, Michael's M6; RUN_2026-11-17.md, 28 Nov, day).
 *
 * The rows of database/seeders/content/catalog/product_names_20261128.json and nothing else: the `fix` rows of the list
 * Michael reviews (checkpoints/2026-11-28_day/m6/M6_PRODUCT_NAMES_20261128b.md, the second list of 29 Nov: no "original"
 * rule, every such word stays; the `unsure` rows are listed there and never here). Each row names a product by its wa_code (the imported Brand Fashion products' ids differ between copies of
 * the database, their wa_code does not), a field (a translation's title or model_name in one locale, or the product's
 * sku) and its text NOW, byte for byte: a row whose text is anything else - the team changed it since, or it is already
 * fixed - is left as found and counted. Product names only: no customer data is read or written.
 *
 * WRITES catalog_product_translations (title, model_name), catalog_products (sku), its two backup tables and the
 * activity log; each changed product is re-indexed for search and its caches flushed (ProductWriter::flush, the
 * dashboard's own invalidation). The search rows of every product it touches are backed up first: a re-index rebuilds
 * a row that was built by an older indexer, so the undo puts those rows back as they were rather than re-index again.
 * Four passes, as every data step of this project:
 *   (default)  DRY RUN: what would change. Writes nothing.
 *   --apply    every row backed up, then written only where its text is still the listed one.
 *   --apply    again: nothing to change.
 *   --undo     every backed-up row back to its text - only where it still holds what this step wrote (a text the team
 *              changed since is left as the team set it, and listed). The backup is dropped once all are back.
 */
final class CatalogFixNamesCommand extends Command
{
    public const BACKUP = 'bk_product_names_20261128';

    public const BACKUP_SEARCH = 'bk_product_search_20261128';

    public const DATA = 'seeders/content/catalog/product_names_20261128.json';

    protected $signature = 'catalog:fix-names {--apply : write (default: a dry run)} {--undo : put every backed-up row back}'
        .' {--data= : another data file (a test), instead of the release one}';

    protected $description = 'M6: supplier junk out of the listed product names (keyed by wa_code and the exact text); dry run unless --apply';

    /** The backup table's CREATE, public so a test can make it on another connection first (Tests\Support\SideDdl). */
    public static function backupDdl(): string
    {
        return 'CREATE TABLE IF NOT EXISTS '.self::BACKUP.' (row_key VARCHAR(160) NOT NULL PRIMARY KEY, product_id BIGINT UNSIGNED NOT NULL,'
            .' field VARCHAR(16) NOT NULL, locale CHAR(2) NULL, before_value VARCHAR(255) NULL, written_value VARCHAR(255) NULL,'
            .' backed_up_at TIMESTAMP NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';
    }

    /** The search rows' backup table (catalog_product_search as it was, per product touched). */
    public static function searchBackupDdl(): string
    {
        return 'CREATE TABLE IF NOT EXISTS '.self::BACKUP_SEARCH.' (product_id BIGINT UNSIGNED NOT NULL, locale CHAR(2) NOT NULL, body TEXT NOT NULL,'
            .' PRIMARY KEY (product_id, locale)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';
    }

    /** a product's search rows into the backup, once (the first apply's copy is the one kept) */
    private static function backupSearch(int $productId): void
    {
        if (DB::table(self::BACKUP_SEARCH)->where('product_id', $productId)->exists()) {
            return;
        }
        foreach (DB::table('catalog_product_search')->where('product_id', $productId)->get(['locale', 'body']) as $r) {
            DB::table(self::BACKUP_SEARCH)->insertOrIgnore(['product_id' => $productId, 'locale' => Row::str(Row::cast($r), 'locale'), 'body' => Row::str(Row::cast($r), 'body')]);
        }
    }

    /**
     * The listed rows.
     *
     * @return list<array{wa_code: string, field: string, locale: string|null, from: string, to: string}>
     */
    public static function rows(?string $file = null): array
    {
        $json = Coerce::arr(json_decode((string) file_get_contents($file ?? database_path(self::DATA)), true));
        $out = [];
        foreach (Coerce::arr($json['rows'] ?? []) as $r) {
            $r = Coerce::arr($r);
            $field = Coerce::str($r['field'] ?? '');
            $locale = isset($r['locale']) ? Coerce::str($r['locale']) : null;
            if (! in_array($field, ['title', 'model_name', 'sku'], true) || ($field === 'sku') !== ($locale === null) || ($locale !== null && ! in_array($locale, ['en', 'ar'], true))) {
                throw new \RuntimeException('catalog:fix-names: a row of the data file names no known field: '.json_encode($r));
            }
            $out[] = ['wa_code' => Coerce::str($r['wa_code'] ?? ''), 'field' => $field, 'locale' => $locale, 'from' => Coerce::str($r['from'] ?? ''), 'to' => Coerce::str($r['to'] ?? '')];
        }

        return $out;
    }

    public static function rowKey(string $waCode, string $field, ?string $locale): string
    {
        return $waCode.'|'.$field.'|'.($locale ?? '-');
    }

    /** the query of one row's cell (one translation, or the product) */
    private static function cell(int $productId, string $field, ?string $locale): Builder
    {
        return $field === 'sku'
            ? DB::table('catalog_products')->where('id', $productId)
            : DB::table('catalog_product_translations')->where('product_id', $productId)->where('locale', $locale);
    }

    /** the cell's text now (null: no such translation) */
    private static function now(int $productId, string $field, ?string $locale): ?string
    {
        $v = self::cell($productId, $field, $locale)->value($field);

        return $v === null ? null : Coerce::str($v);
    }

    /** write $to where the cell holds exactly $from, byte for byte (the tables' collation ignores case); 1 = written */
    private static function guarded(int $productId, string $field, ?string $locale, string $from, string $to): int
    {
        $col = match ($field) {
            'title' => 'title',
            'model_name' => 'model_name',
            default => 'sku',
        };

        return self::cell($productId, $field, $locale)->whereRaw("CAST({$col} AS BINARY) = CAST(? AS BINARY)", [$from])->update([$col => $to]);
    }

    public function handle(ProductIndexer $indexer, ProductWriter $writer): int
    {
        if ((bool) $this->option('undo')) {
            return $this->undo($indexer, $writer);
        }
        $apply = (bool) $this->option('apply');
        $data = $this->option('data');
        $rows = self::rows(is_string($data) && $data !== '' ? $data : null);
        $ids = DB::table('catalog_products')->whereIn('wa_code', array_values(array_unique(array_column($rows, 'wa_code'))))->pluck('id', 'wa_code');
        $todo = [];
        $count = ['done' => 0, 'changed' => 0, 'missing' => 0];
        $left = [];
        foreach ($rows as $r) {
            $pid = isset($ids[$r['wa_code']]) ? Coerce::int($ids[$r['wa_code']]) : 0;
            $now = $pid === 0 ? null : self::now($pid, $r['field'], $r['locale']);
            $label = $r['wa_code'].' '.$r['field'].($r['locale'] !== null ? ' '.$r['locale'] : '');
            if ($pid === 0 || $now === null) {
                $count['missing']++;
                $left[] = "{$label}: no such product or text";
            } elseif ($now === $r['to']) {
                $count['done']++;
            } elseif ($now !== $r['from']) {
                $count['changed']++;
                $left[] = "{$label}: changed since the list";
            } else {
                $todo[] = $r + ['product_id' => $pid];
            }
        }
        foreach (array_slice($left, 0, 40) as $l) {
            $this->line('  left as found  '.$l);
        }
        $summary = sprintf('%d listed: %d to fix, %d already fixed, %d changed since the list (left as found), %d not found.',
            count($rows), count($todo), $count['done'], $count['changed'], $count['missing']);
        if ($todo === []) {
            $this->line('NOTHING TO DO: '.$summary);

            return self::SUCCESS;
        }
        if (! $apply) {
            foreach (array_slice($todo, 0, 15) as $t) {
                $this->line(sprintf('  would fix  %s %s%s: %s  ->  %s', $t['wa_code'], $t['field'], $t['locale'] !== null ? ' '.$t['locale'] : '', $t['from'], $t['to']));
            }
            $this->line('DRY RUN: '.$summary.' Nothing was written; run again with --apply.');

            return self::SUCCESS;
        }
        if (! DB::getSchemaBuilder()->hasTable(self::BACKUP)) {
            DB::statement(self::backupDdl());
        }
        if (! DB::getSchemaBuilder()->hasTable(self::BACKUP_SEARCH)) {
            DB::statement(self::searchBackupDdl());
        }
        $written = 0;
        $moved = 0;
        $products = [];
        foreach ($todo as $t) {
            $ok = DB::transaction(function () use ($t): bool {
                self::backupSearch($t['product_id']);
                DB::table(self::BACKUP)->insertOrIgnore([
                    'row_key' => self::rowKey($t['wa_code'], $t['field'], $t['locale']), 'product_id' => $t['product_id'], 'field' => $t['field'],
                    'locale' => $t['locale'], 'before_value' => $t['from'], 'written_value' => $t['to'], 'backed_up_at' => now(),
                ]);

                return self::guarded($t['product_id'], $t['field'], $t['locale'], $t['from'], $t['to']) === 1;
            });
            if (! $ok) {
                $moved++;

                continue;
            }
            $written++;
            $products[$t['product_id']] = true;
            $key = $t['field'].($t['locale'] !== null ? '_'.$t['locale'] : '');
            ActivityLog::record('catalog_products', $t['product_id'], ActivityLog::UPDATED, [$key => $t['from']], [$key => $t['to']], label: "{$t['wa_code']} — catalog:fix-names");
        }
        foreach (array_keys($products) as $pid) {
            $indexer->reindex($pid);
            $writer->flush($pid);
        }
        $this->line(sprintf('APPLIED: %d name(s) fixed on %d product(s); %d left as found (changed between the read and the write). %s', $written, count($products), $moved, $summary));

        return self::SUCCESS;
    }

    private function undo(ProductIndexer $indexer, ProductWriter $writer): int
    {
        if (! DB::getSchemaBuilder()->hasTable(self::BACKUP)) {
            $this->line('NOTHING TO UNDO: no backup table.');

            return self::SUCCESS;
        }
        $restored = 0;
        $kept = [];
        $products = [];
        foreach (DB::table(self::BACKUP)->orderBy('row_key')->get() as $raw) {
            $b = Row::cast($raw);
            $pid = Row::int($b, 'product_id');
            $field = Row::str($b, 'field');
            $locale = Row::nstr($b, 'locale');
            $before = Row::str($b, 'before_value');
            $now = self::now($pid, $field, $locale);
            if ($now === $before) {
                continue;                                   // already back
            }
            if ($now !== Row::str($b, 'written_value') || self::guarded($pid, $field, $locale, Row::str($b, 'written_value'), $before) !== 1) {
                $kept[] = Row::str($b, 'row_key');

                continue;
            }
            $restored++;
            $products[$pid] = true;
            $key = $field.($locale !== null ? '_'.$locale : '');
            ActivityLog::record('catalog_products', $pid, ActivityLog::UPDATED, [$key => Row::str($b, 'written_value')], [$key => $before], label: 'catalog:fix-names --undo');
        }
        // the search rows: as they were, for a product whose names are all back; a product with a name the team changed
        // since is re-indexed from its names as they are now
        $hasSearch = DB::getSchemaBuilder()->hasTable(self::BACKUP_SEARCH);
        $keptProducts = [];
        foreach ($kept as $k) {
            $keptProducts[Coerce::int(DB::table(self::BACKUP)->where('row_key', $k)->value('product_id'))] = true;
        }
        $backedUp = $hasSearch ? array_map(fn (mixed $v): int => Coerce::int($v), DB::table(self::BACKUP_SEARCH)->distinct()->pluck('product_id')->all()) : [];
        foreach (array_unique([...array_keys($products), ...$backedUp]) as $pid) {
            if ($hasSearch && ! isset($keptProducts[$pid]) && in_array($pid, $backedUp, true)) {
                DB::transaction(function () use ($pid): void {
                    DB::table('catalog_product_search')->where('product_id', $pid)->delete();
                    foreach (DB::table(self::BACKUP_SEARCH)->where('product_id', $pid)->get(['locale', 'body']) as $r) {
                        DB::table('catalog_product_search')->insert(['product_id' => $pid, 'locale' => Row::str(Row::cast($r), 'locale'), 'body' => Row::str(Row::cast($r), 'body')]);
                    }
                });
            } else {
                $indexer->reindex($pid);
            }
            $writer->flush($pid);
        }
        if ($kept === []) {
            DB::table(self::BACKUP)->delete();
            if ($hasSearch) {
                DB::table(self::BACKUP_SEARCH)->delete();
            }
            // a DROP commits an open transaction (MariaDB): inside one (a test) the emptied tables stay
            if (DB::transactionLevel() === 0) {
                DB::statement('DROP TABLE IF EXISTS '.self::BACKUP);
                DB::statement('DROP TABLE IF EXISTS '.self::BACKUP_SEARCH);
            }
            $this->line("UNDONE: {$restored} name(s) back to the text they had; the backup is dropped.");

            return self::SUCCESS;
        }
        $this->line(sprintf('UNDONE: %d name(s) back; %d left as the team set them since (the backup is kept): %s', $restored, count($kept), implode('; ', array_slice($kept, 0, 50))));

        return self::SUCCESS;
    }
}
