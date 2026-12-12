<?php

use App\Domain\Content\DataBlocks;
use App\Domain\Content\QualityGate;
use App\Domain\Content\SitePaths;
use App\Storefront\StorefrontCache;
use Illuminate\Support\Facades\DB;
use Tests\Support\CatalogFixture;
use Tests\Support\T;

/*
 * THE AUTOMATED QUALITY GATE (SEO Phases 2 and 4, 2026-11-14). A page text that meets every rule passes in both
 * languages; each kind of fault holds it with a reason a person can act on.
 */

/**
 * A page text that meets every rule: intro, 5 sections of prose with numbers, 4 questions with full answers, a meta description.
 *
 * @return array{intro: string|null, description: string|null, meta_description: string|null}
 */
function qgText(string $locale, string $extra = '', int $guideSentences = 60): array
{
    $en = $locale === 'en';
    $sentence = fn (int $i, int $j): string => $en
        ? "In part {$i} we look at point {$j}, which matters to buyers comparing ".($i * 7 + $j)." options in our two stores."
        : "في الجزء {$i} نتناول النقطة {$j} التي تهم من يقارن بين ".($i * 7 + $j).' خيارا في متجرينا بالقاهرة.';
    $body = '';
    $per = intdiv($guideSentences, 5);
    for ($s = 1; $s <= 5; $s++) {
        $body .= ($en ? "## Part {$s} of the guide\n\n" : "## الجزء {$s} من الدليل\n\n");
        for ($j = 1; $j <= $per; $j++) {
            $body .= $sentence($s, $j).' ';
        }
        $body .= "\n\n";
    }
    $body .= $extra."\n\n";                                       // a case's extra words, before the questions
    $body .= $en ? "## Questions and answers\n\n" : "## الأسئلة والأجوبة\n\n";
    for ($q = 1; $q <= 4; $q++) {
        $body .= ($en ? "### Question number {$q} about this page?\n" : "### السؤال رقم {$q} عن هذه الصفحة؟\n");
        $body .= str_repeat($sentence(9, $q).' ', 4)."\n\n";
    }
    $intro = trim(str_repeat($sentence(0, 1).' ', 4));

    return ['intro' => $intro, 'description' => $body,'meta_description' => $en ? 'A short, honest description of this page.' : 'وصف قصير وصادق لهذه الصفحة.'];
}

/**
 * @param  array{intro: string|null, description: string|null, meta_description: string|null}|null  $en
 * @param  array{intro: string|null, description: string|null, meta_description: string|null}|null  $ar
 * @return array{en: array{passed: bool, reasons: list<string>, stats: array<string, int>}, ar: array{passed: bool, reasons: list<string>, stats: array<string, int>}}
 */
function qgCheck(?array $en, ?array $ar): array
{
    SitePaths::forget();

    return app(QualityGate::class)->checkPage(2, 'landing', 'qg-test/men', $en, $ar, []);
}

it('passes a text that meets every rule, in both languages', function () {
    $r = qgCheck(qgText('en'), qgText('ar'));
    expect($r['en']['reasons'])->toBe([])->and($r['ar']['reasons'])->toBe([])
        ->and($r['en']['passed'])->toBeTrue()->and($r['ar']['passed'])->toBeTrue()
        ->and($r['en']['stats']['guide_words'])->toBeGreaterThanOrEqual(800);
});

it('holds a text for each kind of fault, with the reason', function () {
    $held = fn (string $extraEn, string $needle) => expect(implode(' | ', qgCheck(qgText('en', $extraEn), qgText('ar'))['en']['reasons']))->toContain($needle);

    $held("\n\nIn today's fast-paced world, a watch says a lot.", 'banned phrase');
    // an authorized-dealer claim for a brand the shop has not switched on (Michael, 2026-11-14: per brand, never blanket)
    $held("\n\nWe are an authorized dealer of every brand here.", 'authorized-dealer claim');
    $held("\n\nOrders over EGP 10,000 ship with free shipping on every order.", 'never make');
    $held("\n\nYou can return any item within 30 days.", 'return window');
    $held("\n\nDelivery takes 48 hours to most governorates.", 'delivery time');
    $held("\n\nThe ZZ98765 is our favourite model.", 'model number');
    $held("\n\nSee [this brand](/brand/no-such-brand-anywhere).", 'does not have');
    $held("\n\nRead more on [a blog](https://example.com/post).", 'outside the approved sources');
    $held("\n\nThe brand was founded in 1985 in New York.", 'no Sources section');
    expect(qgCheck(qgText('en', '', 30), qgText('ar'))['en']['reasons'][0] ?? '')->toContain('the guide is');
    expect(qgCheck(null, qgText('ar'))['en']['reasons'])->toBe(['no text in this language']);
});

it('accepts an external fact cited to an approved source, and holds English and Arabic that name different amounts', function () {
    $cited = "\n\nThe brand was founded in 1985 in New York.\n\n## Sources\n\n- [The brand's history](https://www.britannica.com/topic/example)\n";
    expect(qgCheck(qgText('en', $cited), qgText('ar', "\n\nتأسست الماركة عام ١٩٨٥.\n\n## المصادر\n\n- [المصدر](https://www.britannica.com/topic/example)\n"))['en']['reasons'])->toBe([]);

    $r = qgCheck(qgText('en', "\n\nMost cost about 2,500 a piece."), qgText('ar', "\n\nيبلغ سعر أغلبها نحو ٣٬٥٠٠ للقطعة."));
    expect(implode(' | ', $r['en']['reasons']))->toContain('English and Arabic name different')
        ->and($r['ar']['passed'])->toBeFalse();
});

it('treats a model code held only in sku as LIVE, for the gate and for a compare block (the item-4 merge, 2026-11-15)', function () {
    $code = 'QG'.random_int(10000, 99999);
    $id = CatalogFixture::product('watch', 2500.0);
    DB::table('catalog_products')->where('id', $id)->update(['sku' => $code, 'model_number' => null, 'search_class' => null]);
    CatalogFixture::onStorefront($id, true, 2);
    app(StorefrontCache::class)->flush(2);

    // the gate: the code is not "a model number the shop does not have LIVE"
    $r = qgCheck(qgText('en', "\n\nThe {$code} is a watch we stock."), qgText('ar', "\n\nالساعة {$code} من مجموعتنا."));
    expect(implode(' | ', [...$r['en']['reasons'], ...$r['ar']['reasons']]))->not->toContain('does not have LIVE')
        ->and($r['en']['passed'])->toBeTrue();
    // and a code no product carries is still held
    $held = qgCheck(qgText('en', "\n\nThe ZZ00000 is a watch."), qgText('ar', "\n\nالساعة ZZ00000."));
    expect(implode(' | ', $held['en']['reasons']))->toContain('does not have LIVE');

    // a compare block finds it by sku and shows that code on its card; an unknown code stays missing
    $blocks = DataBlocks::parse("{{compare models={$code},ZZ00000}}");
    $block = T::arr(DataBlocks::resolveAll(2, $blocks)[$blocks[0]['token']]);
    $items = T::arr($block['items']);
    expect($block['missing'])->toBe(['ZZ00000'])
        ->and(array_column($items, 'id'))->toBe([$id])
        ->and(T::arr($items[0])['model'])->toBe($code);
});

it('takes the shop\'s OWN WhatsApp number as its contact, in any written form, and still holds another shop\'s (item 12, 6 Dec 2026)', function () {
    // storefront 2 (Brand Fashion) speaks: its number, from its settings, is neither a model number nor an unapproved link
    $own = "\n\nWrite to us on WhatsApp at 01014179820, +20 101 417 9820 or 20-1014179820, or [send a message](https://wa.me/201014179820?text=hi).";
    $ownAr = "\n\nراسلنا على واتساب ٠١٠١٤١٧٩٨٢٠ أو [أرسل رسالة](https://wa.me/201014179820).";
    $r = qgCheck(qgText('en', $own), qgText('ar', $ownAr));
    expect($r['en']['reasons'])->toBe([])
        ->and($r['ar']['reasons'])->toBe([]);

    // Watchizer's number in a Brand Fashion text: still an unknown model number, and its wa.me link an unapproved host
    $held = qgCheck(qgText('en', "\n\nCall 01551096234 or [write](https://wa.me/201551096234)."), qgText('ar'))['en']['reasons'];
    expect(implode(' | ', $held))->toContain('model number the shop does not have LIVE: 01551096234')
        ->and(implode(' | ', $held))->toContain('outside the approved sources: wa.me');

    // a longer number that merely contains the shop's digits is not the shop's number
    expect(implode(' | ', qgCheck(qgText('en', "\n\nRef 9010141798201."), qgText('ar'))['en']['reasons']))->toContain('9010141798201');
});
