<?php

use App\Console\Commands\CatalogFixNamesCommand;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\SideDdl;
use Tests\Support\T;

/*
 * M6 (2026-11-28): supplier junk out of the listed product names. Only the listed rows, keyed by wa_code and the exact
 * text (byte for byte: the tables' collation ignores case); a row changed since is left as found; four passes; an undo
 * that gives back the names and the search rows exactly, and leaves a name the team changed since as the team set it.
 */

beforeEach(function () {
    SideDdl::run(CatalogFixNamesCommand::backupDdl(), freshSnapshot: true);
    SideDdl::run(CatalogFixNamesCommand::searchBackupDdl());
    DB::table(CatalogFixNamesCommand::BACKUP)->delete();
    DB::table(CatalogFixNamesCommand::BACKUP_SEARCH)->delete();
});

afterEach(function () {
    foreach (glob(storage_path('framework/testing-fix-names-*.json')) ?: [] as $f) {
        unlink($f);
    }
});

/** @return array{0: int, 1: string, 2: int, 3: string} two products of the test database: [id, wa_code, id, wa_code] */
function fnProducts(): array
{
    $rows = DB::table('catalog_products')->whereNull('deleted_at')->whereNotNull('wa_code')
        ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('catalog_product_translations as t')->whereColumn('t.product_id', 'catalog_products.id')->where('t.locale', 'en'))
        ->orderBy('id')->limit(2)->get(['id', 'wa_code'])->all();

    return [T::int($rows[0]->id ?? null), T::str($rows[0]->wa_code ?? null), T::int($rows[1]->id ?? null), T::str($rows[1]->wa_code ?? null)];
}

/** @param  list<array<string, string|null>>  $rows */
function fnData(array $rows): string
{
    $file = storage_path('framework/testing-fix-names-'.getmypid().'.json');
    if (! is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, (string) json_encode(['rows' => $rows], JSON_UNESCAPED_UNICODE));

    return $file;
}

/** @return array<string, string|null> the cells this test touches, and the products' search rows */
function fnState(int $a, int $b): array
{
    $out = [];
    foreach (DB::table('catalog_product_translations')->whereIn('product_id', [$a, $b])->orderBy('id')->get() as $t) {
        $out['t'.T::int($t->id)] = T::str($t->title).'|'.(isset($t->model_name) ? T::str($t->model_name) : '~');
    }
    foreach (DB::table('catalog_products')->whereIn('id', [$a, $b])->orderBy('id')->get(['id', 'sku']) as $p) {
        $out['p'.T::int($p->id)] = isset($p->sku) ? T::str($p->sku) : null;
    }
    foreach (DB::table('catalog_product_search')->whereIn('product_id', [$a, $b])->orderBy('product_id')->orderBy('locale')->get() as $s) {
        $out['s'.T::int($s->product_id).T::str($s->locale)] = T::str($s->body);
    }

    return $out;
}

it('ships a data file of fix rows only, one per product, field and locale, each a real change', function () {
    $rows = CatalogFixNamesCommand::rows();
    expect(count($rows))->toBeGreaterThan(0);
    $keys = array_map(fn (array $r): string => CatalogFixNamesCommand::rowKey($r['wa_code'], $r['field'], $r['locale']), $rows);
    expect(count(array_unique($keys)))->toBe(count($keys));
    foreach ($rows as $r) {
        expect($r['wa_code'])->not->toBe('')->and($r['to'])->not->toBe($r['from'])->and(trim($r['to']))->not->toBe('');
    }
});

it('fixes exactly the listed rows in four passes, and undoes them exactly, search rows included', function () {
    [$a, $wa, $b, $wb] = fnProducts();
    DB::table('catalog_product_translations')->where('product_id', $a)->where('locale', 'en')->update(['title' => 'Original GUESSWomen Test Watch ORIGINAL', 'model_name' => 'Calvin Klei']);
    DB::table('catalog_products')->where('id', $b)->update(['sku' => 'Y3H168 YFH1E [4.1]']);
    DB::table('catalog_product_search')->where('product_id', $a)->update(['body' => 'an old index row']);
    $file = fnData([
        ['wa_code' => $wa, 'field' => 'title', 'locale' => 'en', 'from' => 'Original GUESSWomen Test Watch ORIGINAL', 'to' => 'GUESS Women Test Watch'],
        ['wa_code' => $wa, 'field' => 'model_name', 'locale' => 'en', 'from' => 'Calvin Klei', 'to' => 'Calvin Klein'],
        ['wa_code' => $wb, 'field' => 'sku', 'locale' => null, 'from' => 'Y3H168 YFH1E [4.1]', 'to' => 'Y3H168 YFH1E'],
        ['wa_code' => 'NO-SUCH-CODE', 'field' => 'title', 'locale' => 'en', 'from' => 'x', 'to' => 'y'],
    ]);
    $before = fnState($a, $b);

    expect(Artisan::call('catalog:fix-names', ['--data' => $file]))->toBe(0);
    expect(Artisan::output())->toContain('DRY RUN: 4 listed: 3 to fix, 0 already fixed, 0 changed since the list (left as found), 1 not found.');
    expect(fnState($a, $b))->toBe($before);

    Artisan::call('catalog:fix-names', ['--apply' => true, '--data' => $file]);
    expect(Artisan::output())->toContain('APPLIED: 3 name(s) fixed on 2 product(s)');
    expect(T::str(DB::table('catalog_product_translations')->where('product_id', $a)->where('locale', 'en')->value('title')))->toBe('GUESS Women Test Watch')
        ->and(T::str(DB::table('catalog_product_translations')->where('product_id', $a)->where('locale', 'en')->value('model_name')))->toBe('Calvin Klein')
        ->and(T::str(DB::table('catalog_products')->where('id', $b)->value('sku')))->toBe('Y3H168 YFH1E');
    // re-indexed from the new names
    expect(T::str(DB::table('catalog_product_search')->where('product_id', $a)->where('locale', 'en')->value('body')))->not->toBe('an old index row');
    $after = fnState($a, $b);

    Artisan::call('catalog:fix-names', ['--apply' => true, '--data' => $file]);
    expect(Artisan::output())->toContain('NOTHING TO DO: 4 listed: 0 to fix, 3 already fixed');
    expect(fnState($a, $b))->toBe($after);

    Artisan::call('catalog:fix-names', ['--undo' => true]);
    expect(Artisan::output())->toContain('UNDONE: 3 name(s) back to the text they had');
    expect(fnState($a, $b))->toBe($before);   // the old index row too
});

it('leaves a row that differs from the list as found - another case of the same letters counts as different', function () {
    [$a, $wa] = fnProducts();
    DB::table('catalog_product_translations')->where('product_id', $a)->where('locale', 'en')->update(['title' => 'original guesswomen test']);
    $file = fnData([['wa_code' => $wa, 'field' => 'title', 'locale' => 'en', 'from' => 'Original GUESSWomen Test', 'to' => 'GUESS Women Test']]);
    Artisan::call('catalog:fix-names', ['--apply' => true, '--data' => $file]);
    expect(Artisan::output())->toContain('NOTHING TO DO: 1 listed: 0 to fix, 0 already fixed, 1 changed since the list (left as found)');
    expect(T::str(DB::table('catalog_product_translations')->where('product_id', $a)->where('locale', 'en')->value('title')))->toBe('original guesswomen test');
});

it('keeps a name the team changed after the apply, on the undo, and keeps the backup', function () {
    [$a, $wa, $b, $wb] = fnProducts();
    DB::table('catalog_product_translations')->where('product_id', $a)->where('locale', 'en')->update(['title' => 'Original Test A']);
    DB::table('catalog_product_translations')->where('product_id', $b)->where('locale', 'en')->update(['title' => 'Original Test B']);
    $file = fnData([
        ['wa_code' => $wa, 'field' => 'title', 'locale' => 'en', 'from' => 'Original Test A', 'to' => 'Test A'],
        ['wa_code' => $wb, 'field' => 'title', 'locale' => 'en', 'from' => 'Original Test B', 'to' => 'Test B'],
    ]);
    Artisan::call('catalog:fix-names', ['--apply' => true, '--data' => $file]);
    DB::table('catalog_product_translations')->where('product_id', $b)->where('locale', 'en')->update(['title' => 'The team wrote this']);
    Artisan::call('catalog:fix-names', ['--undo' => true]);
    expect(Artisan::output())->toContain('UNDONE: 1 name(s) back; 1 left as the team set them since (the backup is kept)');
    expect(T::str(DB::table('catalog_product_translations')->where('product_id', $a)->where('locale', 'en')->value('title')))->toBe('Original Test A')
        ->and(T::str(DB::table('catalog_product_translations')->where('product_id', $b)->where('locale', 'en')->value('title')))->toBe('The team wrote this')
        ->and(DB::table(CatalogFixNamesCommand::BACKUP)->count())->toBe(2);
});

it('a NAMED RUN keeps its own backup: four passes, and its undo puts back its rows and nothing of the 28 Nov list', function () {
    SideDdl::run(CatalogFixNamesCommand::backupDdl('bk_product_names_testrun1'));
    SideDdl::run(CatalogFixNamesCommand::searchBackupDdl('bk_product_search_testrun1'));
    DB::table('bk_product_names_testrun1')->delete();
    DB::table('bk_product_search_testrun1')->delete();
    [$a, $wa, $b, $wb] = fnProducts();
    DB::table('catalog_product_translations')->updateOrInsert(['product_id' => $a, 'locale' => 'ar'], ['title' => '10']);
    DB::table('catalog_products')->where('id', $b)->update(['sku' => 'Y3H168 YFH1E [4.1]']);

    // the 28 Nov list, applied the old way: its backup holds one row
    $old = fnData([['wa_code' => $wb, 'field' => 'sku', 'locale' => null, 'from' => 'Y3H168 YFH1E [4.1]', 'to' => 'Y3H168 YFH1E']]);
    Artisan::call('catalog:fix-names', ['--apply' => true, '--data' => $old]);
    expect(DB::table(CatalogFixNamesCommand::BACKUP)->count())->toBe(1);
    $before = fnState($a, $b);

    // a run needs its file, and a plain name
    expect(Artisan::call('catalog:fix-names', ['--run' => 'testrun1']))->toBe(2)
        ->and(Artisan::call('catalog:fix-names', ['--run' => 'Bad-Name', '--data' => $old]))->toBe(2);

    $file = storage_path('framework/testing-fix-names-run-'.getmypid().'.json');
    file_put_contents($file, (string) json_encode(['rows' => [
        ['wa_code' => $wa, 'field' => 'title', 'locale' => 'ar', 'from' => '10', 'to' => 'ساعة هوغو بوس للرجال 1513852'],
    ]], JSON_UNESCAPED_UNICODE));

    Artisan::call('catalog:fix-names', ['--run' => 'testrun1', '--data' => $file]);
    expect(Artisan::output())->toContain('DRY RUN: 1 listed: 1 to fix');
    expect(fnState($a, $b))->toBe($before);

    Artisan::call('catalog:fix-names', ['--run' => 'testrun1', '--data' => $file, '--apply' => true]);
    expect(Artisan::output())->toContain('APPLIED: 1 name(s) fixed on 1 product(s)');
    expect(T::str(DB::table('catalog_product_translations')->where('product_id', $a)->where('locale', 'ar')->value('title')))->toBe('ساعة هوغو بوس للرجال 1513852')
        ->and(DB::table('bk_product_names_testrun1')->count())->toBe(1)
        ->and(DB::table(CatalogFixNamesCommand::BACKUP)->count())->toBe(1);   // the other list's backup is not touched

    Artisan::call('catalog:fix-names', ['--run' => 'testrun1', '--data' => $file, '--apply' => true]);
    expect(Artisan::output())->toContain('NOTHING TO DO: 1 listed: 0 to fix, 1 already fixed');

    Artisan::call('catalog:fix-names', ['--run' => 'testrun1', '--undo' => true]);
    expect(Artisan::output())->toContain('UNDONE: 1 name(s) back to the text they had');
    expect(fnState($a, $b))->toBe($before)                                     // the Arabic title is "10" again
        ->and(T::str(DB::table('catalog_products')->where('id', $b)->value('sku')))->toBe('Y3H168 YFH1E')   // the 28 Nov fix stands
        ->and(DB::table(CatalogFixNamesCommand::BACKUP)->count())->toBe(1);
    unlink($file);
});
