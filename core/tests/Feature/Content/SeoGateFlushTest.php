<?php

use App\Domain\Content\SeoTexts;
use App\Http\Controllers\Manage\SeoTextController;
use App\Storefront\StorefrontCache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * seo:gate flushes a shop's cache ONLY when a verdict changed there (2026-12-06, B3). The hourly run used to flush
 * every shop's whole cache every hour with nothing changed - a refill stampede at :25 on 5 Dec.
 */

function gateOnce(string $key): string
{
    Artisan::call('seo:gate', ['--storefront' => [1], '--type' => ['brand'], '--key' => $key]);

    return Artisan::output();
}

it('flushes once for a new verdict, not again while the verdict stays, and again when it changes', function () {
    $cache = app(StorefrontCache::class);
    $brand = SeoTextController::brands(1)[0]['key'];
    SeoTexts::save(1, 'brand', $brand, ['en' => ['meta_description' => 'A short brand line for the gate flush probe.']], null);
    // the save itself may flush; measure from here
    $v0 = $cache->version(1);

    $first = gateOnce($brand);                                  // no verdict yet -> recorded -> changed -> one flush
    $v1 = $cache->version(1);
    $second = gateOnce($brand);                                 // the same verdict -> nothing flushed
    $v2 = $cache->version(1);

    $now = DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_type', 'brand')->where('subject_key', $brand)
        ->where('locale', 'en')->value('gate_status');
    DB::table(SeoTexts::TABLE)->where('storefront_id', 1)->where('subject_type', 'brand')->where('subject_key', $brand)
        ->where('locale', 'en')->update(['gate_status' => $now === SeoTexts::PASSED ? SeoTexts::HELD : SeoTexts::PASSED]);
    $third = gateOnce($brand);                                  // the stored verdict differs from the gate's -> flush
    $v3 = $cache->version(1);

    expect($v1)->toBe($v0 + 1)
        ->and($first)->toContain('flushed storefront 1')
        ->and($v2)->toBe($v1)
        ->and($second)->toContain('no verdict changed, no shop flushed')
        ->and($v3)->toBe($v2 + 1);
});

it('never flushes on a dry run', function () {
    $cache = app(StorefrontCache::class);
    $brand = SeoTextController::brands(1)[0]['key'];
    SeoTexts::save(1, 'brand', $brand, ['en' => ['meta_description' => 'A short brand line for the dry run probe.']], null);
    $v0 = $cache->version(1);

    Artisan::call('seo:gate', ['--storefront' => [1], '--type' => ['brand'], '--key' => $brand, '--dry-run' => true]);

    expect($cache->version(1))->toBe($v0)
        ->and(Artisan::output())->toContain('dry run');
});

it('runs at :37 and the every-5 / every-10 jobs on their own minute offsets, never on :00 (B3)', function () {
    $expr = [];
    foreach (app(Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
        if (preg_match('/artisan\W*\s+([a-z][a-z0-9:_-]*)/i', (string) $event->command, $m) === 1) {
            $expr[$m[1]] = $event->expression;
        }
    }

    expect($expr['seo:gate'] ?? null)->toBe('37 * * * *')
        ->and($expr['campaigns:dispatch'] ?? null)->toBe('1-59/5 * * * *')
        ->and($expr['bulk-mail:drain'] ?? null)->toBe('2-59/5 * * * *')
        ->and($expr['orders:expire-pickups'] ?? null)->toBe('3-59/5 * * * *')
        ->and($expr['catalog:warm'] ?? null)->toBe('4-59/5 * * * *')
        ->and($expr['indexnow:flush'] ?? null)->toBe('1-59/10 * * * *')
        ->and($expr['blog:publish-due'] ?? null)->toBe('2-59/10 * * * *');
});
