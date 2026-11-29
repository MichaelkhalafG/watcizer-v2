<?php

use App\Console\Commands\SeoHeldTextsCommand;
use App\Domain\Content\SeoTexts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\SideDdl;
use Tests\Support\T;

/*
 * Item 6 (2026-11-28): our own dead links out of the page texts, and the held pages loaded from their copy files only
 * where both languages pass. The four passes of the data step, its guards, and the copy files themselves.
 */

const HELD_RUN_29 = 'bk_seo_texts_20261129';

beforeEach(function () {
    SideDdl::run(SeoHeldTextsCommand::backupDdl(HELD_RUN_29));
    SideDdl::run(SeoHeldTextsCommand::backupDdl(), freshSnapshot: true);
    DB::table(SeoHeldTextsCommand::BACKUP)->delete();
    DB::table(HELD_RUN_29)->delete();
});

/**
 * Production's Watchizer has no /subtypes/dress since the team renamed it (it answers 308 to /subtypes/classic-watch,
 * 29 Nov); the three copy files link the new address. This copy still has the old slug: the test gives it production's.
 */
function heldRenameDress(): void
{
    if (! DB::table('storefront_categories')->where('storefront_id', 1)->where('slug', 'classic-watch')->exists()) {
        DB::table('storefront_categories')->where('storefront_id', 1)->where('slug', 'dress')->update(['slug' => 'classic-watch']);
    }
}

$rows = fn (): array => DB::table(SeoTexts::TABLE)->orderBy('id')->get()->map(fn ($r): array => (array) $r)->all();

it('keeps the dead addresses out of every copy file', function () {
    $found = [];
    foreach (glob(database_path('seeders/content/seo/phase2/*.md')) ?: [] as $file) {
        $text = (string) file_get_contents($file);
        foreach (array_keys(SeoHeldTextsCommand::LINKS) as $dead) {
            if (str_contains($text, ']('.$dead.')') || str_contains($text, '](/ar'.$dead.')')) {
                $found[] = basename($file).' '.$dead;
            }
        }
    }
    expect($found)->toBe([]);
});

it('replaces exactly the dead addresses, in both languages, and nothing that only begins like one', function () {
    expect(SeoHeldTextsCommand::fixLinks('[a](/subtypes/audio) [b](/ar/subtypes/watches) [c](/subtypes/electronics?x=1) [d](/subtypes/audio-pro) [e](/subtypes/fashion)'))
        ->toBe('[a](/subtypes/earphones-headphones) [b](/ar/category/watches) [c](/category/electronics?x=1) [d](/subtypes/audio-pro) [e](/category/fashion)');
    expect(SeoHeldTextsCommand::fixLinks(null))->toBeNull();
});

it('corrects the links in four passes: a dry run that writes nothing, the apply, a second run with nothing to do, an exact undo', function () use ($rows) {
    // the three pages are out of this test (passed already); one Watchizer row and one Brand Fashion row carry dead links
    DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_type', 'category')->whereIn('subject_key', ['watches', 'watches/casual', 'watches/automatic'])
        ->update(['gate_status' => SeoTexts::PASSED]);
    foreach (array_keys(SeoHeldTextsCommand::LINKS) as $dead) {
        DB::table(SeoTexts::TABLE)->where('description', 'like', '%'.$dead.'%')->update(['description' => 'old text']);
        DB::table(SeoTexts::TABLE)->where('intro', 'like', '%'.$dead.'%')->update(['intro' => 'old intro']);
    }
    $wz = T::int(DB::table(SeoTexts::TABLE)->insertGetId(['storefront_id' => 1, 'subject_type' => 'brand', 'subject_key' => 'test-held-texts', 'locale' => 'en',
        'intro' => 'See [audio](/subtypes/audio).', 'description' => 'All [watches](/subtypes/watches) and [more](/ar/subtypes/electronics).', 'meta_description' => 'm',
        'gate_status' => 'passed', 'gate_report' => '[]', 'gate_checked_at' => '2026-11-20 10:00:00', 'created_at' => '2026-11-20 10:00:00', 'updated_at' => '2026-11-20 10:00:00']));
    $bf = T::int(DB::table(SeoTexts::TABLE)->insertGetId(['storefront_id' => 2, 'subject_type' => 'brand', 'subject_key' => 'test-held-texts', 'locale' => 'ar',
        'intro' => null, 'description' => 'نص [سماعات](/subtypes/audio) هنا.', 'meta_description' => null,
        'gate_status' => 'held', 'gate_report' => '["x"]', 'gate_checked_at' => null, 'created_at' => '2026-11-20 10:00:00', 'updated_at' => '2026-11-21 10:00:00']));
    $before = $rows();

    expect(Artisan::call('seo:held-texts'))->toBe(0);
    expect(Artisan::output())->toContain('link  shop 1 brand test-held-texts en: /subtypes/audio, /subtypes/watches, /subtypes/electronics')
        ->toContain('link  shop 2 brand test-held-texts ar: /subtypes/audio')->toContain('DRY RUN: 2 row(s) would get their links corrected and 0 page(s)');
    expect($rows())->toBe($before);

    expect(Artisan::call('seo:held-texts', ['--apply' => true]))->toBe(0);
    expect(Artisan::output())->toContain('APPLIED: 2 row(s) with their links corrected, 0 page(s) loaded (both languages); 0 left as found');
    $row = DB::table(SeoTexts::TABLE)->where('id', $wz)->first();
    expect(T::str($row->intro ?? null))->toBe('See [audio](/subtypes/earphones-headphones).')
        ->and(T::str($row->description ?? null))->toBe('All [watches](/category/watches) and [more](/ar/category/electronics).')
        // the verdict and the row's own dates stay: a link target is not a word of the text
        ->and(T::str($row->gate_status ?? null))->toBe('passed')->and(T::str($row->updated_at ?? null))->toBe('2026-11-20 10:00:00');
    expect(T::str(DB::table(SeoTexts::TABLE)->where('id', $bf)->value('description')))->toBe('نص [سماعات](/subtypes/earphones-headphones) هنا.');
    expect(DB::table(SeoHeldTextsCommand::BACKUP)->count())->toBe(2);
    $after = $rows();

    expect(Artisan::call('seo:held-texts', ['--apply' => true]))->toBe(0);
    expect(Artisan::output())->toContain('NOTHING TO DO');
    expect($rows())->toBe($after);

    expect(Artisan::call('seo:held-texts', ['--undo' => true]))->toBe(0);
    expect(Artisan::output())->toContain('UNDONE: 2 row(s) back to every column they had');
    expect($rows())->toBe($before);
});

it('leaves a text the team changed after the apply as the team set it, and keeps the backup', function () {
    DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_type', 'category')->whereIn('subject_key', ['watches', 'watches/casual', 'watches/automatic'])
        ->update(['gate_status' => SeoTexts::PASSED]);
    foreach (array_keys(SeoHeldTextsCommand::LINKS) as $dead) {
        DB::table(SeoTexts::TABLE)->where('description', 'like', '%'.$dead.'%')->update(['description' => 'old text']);
        DB::table(SeoTexts::TABLE)->where('intro', 'like', '%'.$dead.'%')->update(['intro' => 'old intro']);
    }
    $id = T::int(DB::table(SeoTexts::TABLE)->insertGetId(['storefront_id' => 1, 'subject_type' => 'brand', 'subject_key' => 'test-held-texts', 'locale' => 'en',
        'description' => 'All [watches](/subtypes/watches).', 'created_at' => now(), 'updated_at' => now()]));
    expect(Artisan::call('seo:held-texts', ['--apply' => true]))->toBe(0);
    DB::table(SeoTexts::TABLE)->where('id', $id)->update(['description' => 'The team rewrote it.']);
    expect(Artisan::call('seo:held-texts', ['--undo' => true]))->toBe(0);
    expect(Artisan::output())->toContain('UNDONE: 0 row(s) back; 1 left as the team set them since (the backup is kept): shop 1 brand test-held-texts en');
    expect(T::str(DB::table(SeoTexts::TABLE)->where('id', $id)->value('description')))->toBe('The team rewrote it.');
    expect(DB::table(SeoHeldTextsCommand::BACKUP)->count())->toBe(1);
});

it('never overwrites a page a language of which passed the gate already', function () {
    DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_type', 'category')->where('subject_key', 'watches')->where('locale', 'ar')
        ->update(['gate_status' => SeoTexts::PASSED]);
    $before = DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_key', 'watches')->orderBy('id')->get()->map(fn ($r): array => (array) $r)->all();
    expect(Artisan::call('seo:held-texts', ['--apply' => true]))->toBe(0);
    expect(Artisan::output())->toContain('page  watchizer-category-watches: left as it is (ar passed the gate already)');
    expect(DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_key', 'watches')->orderBy('id')->get()->map(fn ($r): array => (array) $r)->all())->toBe($before);
});

it('loads a held page from its copy files when both languages pass, and its undo gives back every column', function () use ($rows) {
    heldRenameDress();
    // casual alone: the other two pages are out of this test
    DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_type', 'category')->whereIn('subject_key', ['watches', 'watches/automatic'])
        ->update(['gate_status' => SeoTexts::PASSED]);
    foreach (array_keys(SeoHeldTextsCommand::LINKS) as $dead) {
        DB::table(SeoTexts::TABLE)->where('description', 'like', '%'.$dead.'%')->update(['description' => 'old text']);
        DB::table(SeoTexts::TABLE)->where('intro', 'like', '%'.$dead.'%')->update(['intro' => 'old intro']);
    }
    $where = fn () => DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_type', 'category')->where('subject_key', 'watches/casual');
    $where()->update(['intro' => null, 'description' => 'An old short text.', 'gate_status' => SeoTexts::HELD, 'gate_report' => '["too short"]', 'updated_at' => '2026-11-17 09:00:00']);
    $before = $rows();

    expect(Artisan::call('seo:held-texts', ['--apply' => true]))->toBe(0);
    $out = Artisan::output();
    expect($out)->toContain('page  watchizer-category-watches+casual en: PASSES')->toContain('page  watchizer-category-watches+casual ar: PASSES')
        ->toContain('APPLIED: 0 row(s) with their links corrected, 1 page(s) loaded (both languages)');
    foreach ($where()->get() as $r) {
        expect(T::str($r->gate_status ?? null))->toBe(SeoTexts::PASSED)
            ->and(T::str($r->description ?? null))->toContain('## ')
            ->and(T::str($r->intro ?? null))->not->toBe('');
    }
    expect(Artisan::call('seo:held-texts', ['--apply' => true]))->toBe(0);
    expect(Artisan::output())->toContain('page  watchizer-category-watches+casual: left as it is (en and ar passed the gate already)')->toContain('NOTHING TO DO');

    expect(Artisan::call('seo:held-texts', ['--undo' => true]))->toBe(0);
    expect(Artisan::output())->toContain('UNDONE: 2 row(s) back to every column they had');
    expect($rows())->toBe($before);
});

it('loads the three held Watchizer pages in the 29 Nov run only once their dress link is a page the shop has, into its own backup', function () use ($rows) {
    foreach (glob(database_path('seeders/content/seo/phase2/watchizer-category-watches{,+casual,+automatic}.{en,ar}.md'), GLOB_BRACE) ?: [] as $file) {
        $text = (string) file_get_contents($file);
        expect(str_contains($text, '](/subtypes/dress)'))->toBeFalse()->and(substr_count($text, '](/subtypes/classic-watch)'))->toBe(1);
    }
    $where = fn () => DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_type', 'category')->whereIn('subject_key', ['watches', 'watches/casual', 'watches/automatic']);
    $where()->update(['intro' => null, 'description' => 'An old short text.', 'gate_status' => SeoTexts::HELD, 'gate_report' => '["too short"]', 'updated_at' => '2026-11-17 09:00:00']);
    expect($where()->count())->toBe(6);
    $classic = DB::table('storefront_categories')->where('storefront_id', 1)->where('slug', 'classic-watch')->exists();
    if (! $classic) {
        // the shop has no such page: the gate holds all three, nothing would be written
        expect(Artisan::call('seo:held-texts', ['--run' => '20261129']))->toBe(0);
        $out = Artisan::output();
        expect(substr_count($out, 'SKIP (the gate holds'))->toBe(3)->and(str_contains($out, 'NOTHING TO DO'))->toBeTrue();
    }
    heldRenameDress();
    $before = $rows();

    expect(Artisan::call('seo:held-texts', ['--run' => '20261129']))->toBe(0);
    expect(str_contains(Artisan::output(), 'DRY RUN: 0 row(s) would get their links corrected and 3 page(s) would be loaded'))->toBeTrue();
    expect($rows())->toBe($before);

    expect(Artisan::call('seo:held-texts', ['--run' => '20261129', '--apply' => true]))->toBe(0);
    expect(str_contains(Artisan::output(), 'APPLIED: 0 row(s) with their links corrected, 3 page(s) loaded (both languages); 0 left as found'))->toBeTrue();
    foreach ($where()->get() as $r) {
        expect(T::str($r->gate_status ?? null))->toBe(SeoTexts::PASSED)->and(str_contains(T::str($r->description ?? null), '/subtypes/classic-watch)'))->toBeTrue();
    }
    // its own backup: the 28 Nov run's table is untouched, so that release's undo cannot reach these rows
    expect(DB::table(HELD_RUN_29)->count())->toBe(6)->and(DB::table(SeoHeldTextsCommand::BACKUP)->count())->toBe(0);

    expect(Artisan::call('seo:held-texts', ['--run' => '20261129', '--apply' => true]))->toBe(0);
    expect(str_contains(Artisan::output(), 'NOTHING TO DO'))->toBeTrue();
    expect(Artisan::call('seo:held-texts', ['--undo' => true]))->toBe(0);          // the OTHER run's undo: nothing of this one
    expect($where()->where('gate_status', SeoTexts::PASSED)->count())->toBe(6);
    expect(Artisan::call('seo:held-texts', ['--run' => '20261129', '--undo' => true]))->toBe(0);
    expect(str_contains(Artisan::output(), 'UNDONE: 6 row(s) back to every column they had'))->toBeTrue();
    expect($rows())->toBe($before);
});

it('refuses a run it does not know, and never corrects /subtypes/dress across the page texts', function () {
    expect(Artisan::call('seo:held-texts', ['--run' => '20270101']))->toBe(2);
    expect(SeoHeldTextsCommand::RUNS['20261129']['links'])->toBe([])
        ->and(SeoHeldTextsCommand::fixLinks('[d](/subtypes/dress)', SeoHeldTextsCommand::RUNS['20261129']['links']))->toBe('[d](/subtypes/dress)');
});
