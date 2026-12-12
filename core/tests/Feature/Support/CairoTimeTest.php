<?php

use App\Support\CairoTime;

/*
 * The dashboard's clock (2026-12-06, B4): stored on the app clock (UTC on production), read and typed in Africa/Cairo
 * from the tz database. These tests pin the stored clock to UTC as production has it (the local .env says Cairo).
 */

beforeEach(function () {
    $GLOBALS['b4_zone_before'] = config()->string('app.timezone');
    config(['app.timezone' => 'UTC']);
    date_default_timezone_set('UTC');
});
afterEach(function () {
    $zone = $GLOBALS['b4_zone_before'] ?? 'UTC';
    config(['app.timezone' => is_string($zone) && $zone !== '' ? $zone : 'UTC']);
    date_default_timezone_set(is_string($zone) && $zone !== '' ? $zone : 'UTC');
});

it('shows a time just before midnight UTC on the NEXT Cairo date (winter, +2)', function () {
    expect(CairoTime::show('2026-12-05 22:30:00'))->toBe('2026-12-06 00:30:00')
        ->and(CairoTime::show('2026-12-05 21:59:59', 'Y-m-d'))->toBe('2026-12-05');
});

it('shows a July time at +3 (Egypt\'s summer time), never a fixed +2', function () {
    expect(CairoTime::show('2026-07-15 12:00:00', 'H:i'))->toBe('15:00')
        ->and(CairoTime::show('2026-01-15 12:00:00', 'H:i'))->toBe('14:00');
});

it('turns a picked Cairo day into its stored-clock bounds, in both seasons', function () {
    expect(CairoTime::dayStart('2026-12-05'))->toBe('2026-12-04 22:00:00')
        ->and(CairoTime::dayEnd('2026-12-05'))->toBe('2026-12-05 21:59:59')
        ->and(CairoTime::dayStart('2026-07-15'))->toBe('2026-07-14 21:00:00')
        ->and(CairoTime::dayEnd('2026-07-15'))->toBe('2026-07-15 20:59:59')
        ->and(CairoTime::dayStart('5 Dec'))->toBeNull()
        ->and(CairoTime::dayEnd(null))->toBeNull();
});

it('stores a typed Cairo time on the app clock and gives it back for the form unchanged', function () {
    expect(CairoTime::fromInput('2026-12-10T09:00'))->toBe('2026-12-10 07:00:00')
        ->and(CairoTime::fromInput('2026-07-10 09:00'))->toBe('2026-07-10 06:00:00')
        ->and(CairoTime::toInput(CairoTime::fromInput('2026-12-10T09:00')))->toBe('2026-12-10T09:00')
        ->and(CairoTime::fromInput(''))->toBeNull()
        ->and(CairoTime::fromInput('not a time'))->toBeNull();
});

it('converts nothing on a machine whose app clock is already Cairo', function () {
    config(['app.timezone' => 'Africa/Cairo']);
    expect(CairoTime::show('2026-12-05 22:30:00'))->toBe('2026-12-05 22:30:00')
        ->and(CairoTime::dayStart('2026-12-05'))->toBe('2026-12-05 00:00:00');
});

it('passes an unreadable value through instead of breaking the screen', function () {
    expect(CairoTime::show('garbage'))->toBe('garbage')
        ->and(CairoTime::show(null))->toBeNull()
        ->and(CairoTime::show(''))->toBeNull();
});
