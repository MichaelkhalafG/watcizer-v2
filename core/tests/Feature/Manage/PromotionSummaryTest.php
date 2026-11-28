<?php

use App\Http\Controllers\Manage\PromotionController;
use Illuminate\Support\Facades\App;

/*
 * The promotions list's one-line summary (2026-11-28): it read "1 free items". Each count is said as each language says
 * it - English one or more; Arabic one, two, three to ten (and none), eleven and up.
 */

$phrase = function (string $method, int $n, string $locale): string {
    App::setLocale($locale);
    $m = new ReflectionMethod(PromotionController::class, $method);

    $out = $m->invoke(null, $n);

    return is_string($out) ? $out : '';
};

it('says one free item and one condition in English, and the plural otherwise', function () use ($phrase) {
    expect($phrase('unitsPhrase', 1, 'en'))->toBe('1 free item')
        ->and($phrase('unitsPhrase', 2, 'en'))->toBe('2 free items')
        ->and($phrase('unitsPhrase', 0, 'en'))->toBe('0 free items')
        ->and($phrase('unitsPhrase', 12, 'en'))->toBe('12 free items')
        ->and($phrase('conditionsPhrase', 1, 'en'))->toBe('1 condition')
        ->and($phrase('conditionsPhrase', 3, 'en'))->toBe('3 conditions');
});

it('uses the Arabic forms for one, two, three to ten and eleven up', function () use ($phrase) {
    expect($phrase('unitsPhrase', 1, 'ar'))->toBe('قطعة مجانية واحدة')
        ->and($phrase('unitsPhrase', 2, 'ar'))->toBe('قطعتان مجانيتان')
        ->and($phrase('unitsPhrase', 5, 'ar'))->toBe('5 قطع مجانية')
        ->and($phrase('unitsPhrase', 11, 'ar'))->toBe('11 قطعة مجانية')
        ->and($phrase('conditionsPhrase', 1, 'ar'))->toBe('شرط واحد')
        ->and($phrase('conditionsPhrase', 2, 'ar'))->toBe('شرطان')
        ->and($phrase('conditionsPhrase', 4, 'ar'))->toBe('4 شروط')
        ->and($phrase('conditionsPhrase', 20, 'ar'))->toBe('20 شرطًا');
});
