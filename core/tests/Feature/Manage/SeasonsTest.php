<?php

use App\Domain\Campaigns\CampaignPrices;
use App\Domain\Seasons\Seasons;
use App\Storefront\StorefrontCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\travelTo;

/*
 * THE SEASON OF EACH SHOP (the Christmas release, 2026-11-29): chosen on the developer's Seasons page, with an optional
 * window in Africa/Cairo that switches it on and off by itself; told to the shops in the cache-stamp answer, whose
 * stamp it is part of. With no season a shop's stamp is the one it always was. (That an administrator and data-entry
 * are answered 403 on both routes is DeveloperRoleTest's: the routes are in its list.)
 */

beforeEach(function () {
    DB::table('storefront_seasons')->delete();
    Cache::forget(Seasons::cacheKey(1));
    Cache::forget(Seasons::cacheKey(2));
});

/** @return array{stamp: string, season: string} */
function seasonAnswer(string $code): array
{
    $res = getJson("/api/v2/{$code}/cache-stamp")->assertOk();

    return ['stamp' => T::str($res->json('data.stamp')), 'season' => T::str($res->json('data.season'))];
}

it('is none for a shop nobody chose a season for, and leaves its stamp the one it always was', function () {
    expect(Seasons::active(1))->toBe('none')->and(Seasons::active(2))->toBe('none')
        ->and(Seasons::codes())->toBe(['none', 'xmas']);
    $cache = app(StorefrontCache::class);
    $edits = Cache::get(StorefrontCache::editsKeyFor(1));
    // the stamp of 28 Nov, computed as that release computed it: the season adds nothing to it while none is on
    $old = substr(hash('sha256', $cache->version(1).'|'.(is_int($edits) ? $edits : 0).'|'.CampaignPrices::liveKey(1)), 0, 20);
    expect(seasonAnswer('watchizer'))->toBe(['stamp' => $old, 'season' => 'none']);
});

it('lets the developer switch a shop\'s season on: that shop\'s stamp changes and its answer names the season, the other shop\'s does not move', function () {
    $wz = seasonAnswer('watchizer');
    $bf = seasonAnswer('brandfashion');
    actingAs(Staff::developer())->put('/manage/seasons/1', ['season' => 'xmas', 'starts_at' => null, 'ends_at' => null])
        ->assertRedirect()->assertSessionHasNoErrors();
    $after = seasonAnswer('watchizer');
    expect($after['season'])->toBe('xmas')->and($after['stamp'])->not->toBe($wz['stamp'])
        ->and(seasonAnswer('brandfashion'))->toBe($bf);
    expect(DB::table('storefront_seasons')->count())->toBe(1);
    $log = DB::table('core_activity_log')->where('subject_type', 'storefront_seasons')->orderByDesc('id')->first();
    expect($log)->not->toBeNull()->and(str_contains(T::str($log->changes ?? ''), 'xmas'))->toBeTrue();

    // and off again: the answer says none, and the stamp is a new one once more (the save flushed the shop)
    actingAs(Staff::developer())->put('/manage/seasons/1', ['season' => 'none', 'starts_at' => null, 'ends_at' => null])->assertSessionHasNoErrors();
    $off = seasonAnswer('watchizer');
    expect($off['season'])->toBe('none')->and($off['stamp'])->not->toBe($after['stamp']);
    expect(DB::table('storefront_seasons')->count())->toBe(1);
});

it('switches a season on at its start and off at its end by itself, on Cairo dates, with no write at either moment', function () {
    travelTo(CarbonImmutable::parse('2026-11-29 12:00:00', 'UTC'));
    actingAs(Staff::developer())->put('/manage/seasons/2', ['season' => 'xmas', 'starts_at' => '2026-12-01T00:00', 'ends_at' => '2027-01-08T00:00'])
        ->assertSessionHasNoErrors();
    // Cairo is UTC+2 in December and January: stored in UTC
    $row = DB::table('storefront_seasons')->where('storefront_id', 2)->first();
    expect(T::str($row->starts_at ?? null))->toBe('2026-11-30 22:00:00')->and(T::str($row->ends_at ?? null))->toBe('2027-01-07 22:00:00');

    $before = seasonAnswer('brandfashion');
    expect($before['season'])->toBe('none');
    $rows = DB::table('storefront_seasons')->get()->map(fn ($r): array => (array) $r)->all();
    $version = app(StorefrontCache::class)->version(2);

    travelTo(CarbonImmutable::parse('2026-11-30 21:59:59', 'UTC'));
    expect(seasonAnswer('brandfashion'))->toBe($before);
    travelTo(CarbonImmutable::parse('2026-11-30 22:00:00', 'UTC'));           // 1 December 00:00 in Cairo
    $on = seasonAnswer('brandfashion');
    expect($on['season'])->toBe('xmas')->and($on['stamp'])->not->toBe($before['stamp']);
    travelTo(CarbonImmutable::parse('2027-01-07 21:59:59', 'UTC'));           // 7 January 23:59:59 in Cairo: still on
    expect(seasonAnswer('brandfashion'))->toBe($on);
    travelTo(CarbonImmutable::parse('2027-01-07 22:00:00', 'UTC'));           // 8 January 00:00 in Cairo: off
    expect(seasonAnswer('brandfashion'))->toBe($before);
    // nothing was written at either moment: the same rows, the same cache version
    expect(DB::table('storefront_seasons')->get()->map(fn ($r): array => (array) $r)->all())->toBe($rows)
        ->and(app(StorefrontCache::class)->version(2))->toBe($version);
});

it('refuses a season it does not know, a malformed date and an end that is not after its start, and writes nothing', function () {
    $dev = Staff::developer();
    actingAs($dev)->put('/manage/seasons/1', ['season' => 'easter', 'starts_at' => null, 'ends_at' => null])->assertSessionHasErrors('season');
    actingAs($dev)->put('/manage/seasons/1', ['season' => 'xmas', 'starts_at' => '1 December', 'ends_at' => null])->assertSessionHasErrors('starts_at');
    actingAs($dev)->put('/manage/seasons/1', ['season' => 'xmas', 'starts_at' => '2026-12-10T00:00', 'ends_at' => '2026-12-10T00:00'])->assertSessionHasErrors('ends_at');
    actingAs($dev)->put('/manage/seasons/1', ['season' => 'xmas', 'starts_at' => '2026-12-10T00:00', 'ends_at' => '2026-12-01T00:00'])->assertSessionHasErrors('ends_at');
    expect(DB::table('storefront_seasons')->count())->toBe(0)->and(Seasons::active(1))->toBe('none');
    expect(fn () => Seasons::save(1, 'easter', null, null))->toThrow(InvalidArgumentException::class);
});

it('shows the developer each shop with what is chosen and what is on now, in Cairo time', function () {
    travelTo(CarbonImmutable::parse('2026-11-29 12:00:00', 'UTC'));
    Seasons::save(1, 'xmas', null, null);
    Seasons::save(2, 'xmas', '2026-12-01T00:00', null);
    actingAs(Staff::developer())->get('/manage/seasons')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Manage/Seasons/Index')
        ->has('shops', 2)
        ->where('shops.0.season', 'xmas')->where('shops.0.active', 'xmas')->where('shops.0.starts_at', null)
        ->where('shops.1.season', 'xmas')->where('shops.1.active', 'none')->where('shops.1.starts_at', '2026-12-01T00:00')
        ->where('options.0.value', 'none')->where('options.1.value', 'xmas')
        ->where('timezone', 'Africa/Cairo')->where('now', '2026-11-29T14:00'));
});
