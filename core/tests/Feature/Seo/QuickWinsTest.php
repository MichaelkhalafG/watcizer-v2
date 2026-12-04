<?php

use App\Domain\Seo\QuickWins;
use App\Domain\Seo\SearchData;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\Props;
use Tests\Support\Staff;
use Tests\Support\T;

use function Pest\Laravel\actingAs;

/*
 * THE DASHBOARD'S QUICK WINS (2026-12-04): the searches a shop is shown for at positions 8 to 20. Google is never
 * called here: every answer is faked, and the service account below is a made-up one whose token is already "kept",
 * so nothing is signed and nothing leaves the machine.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    Cache::forget('seo:quick-wins:1');
    Cache::forget('seo:quick-wins:2');
    config(['seo.gsc_service_account' => (string) json_encode(['client_email' => 'test@example.invalid', 'private_key' => 'not-a-key'])]);
    Cache::put('seo:gsc:token', 'test-token', 600);
});

/**
 * @param  list<array{0: string, 1: string, 2: int, 3: int, 4: float}>  $rows  query, page, clicks, impressions, position
 * @return array{rows: list<array<string, mixed>>}
 */
function qwAnswer(array $rows): array
{
    return ['rows' => array_map(fn (array $r): array => ['keys' => [$r[0], $r[1]], 'clicks' => $r[2], 'impressions' => $r[3], 'position' => $r[4]], $rows)];
}

it('keeps only positions 8 to 20 with enough impressions, the most seen first', function () {
    $picked = QuickWins::pick([
        ['query' => 'page one already', 'page' => 'https://x.test/a', 'clicks' => 9, 'impressions' => 900, 'position' => 7.9],
        ['query' => 'edge of page one', 'page' => 'https://x.test/b', 'clicks' => 2, 'impressions' => 50, 'position' => 8.0],
        ['query' => 'page two', 'page' => 'https://x.test/c', 'clicks' => 1, 'impressions' => 400, 'position' => 14.2],
        ['query' => 'end of page two', 'page' => 'https://x.test/d', 'clicks' => 0, 'impressions' => 50, 'position' => 20.0],
        ['query' => 'page three', 'page' => 'https://x.test/e', 'clicks' => 0, 'impressions' => 700, 'position' => 20.1],
        ['query' => 'noise', 'page' => 'https://x.test/f', 'clicks' => 0, 'impressions' => QuickWins::MIN_IMPRESSIONS - 1, 'position' => 12.0],
        ['query' => '', 'page' => 'https://x.test/g', 'clicks' => 0, 'impressions' => 99, 'position' => 12.0],
    ]);

    // on equal impressions the one nearer to page one comes first
    expect(array_column($picked, 'query'))->toBe(['page two', 'edge of page one', 'end of page two']);
});

it('never keeps more rows than the card shows', function () {
    $rows = [];
    for ($i = 0; $i < QuickWins::ROWS + 15; $i++) {
        $rows[] = ['query' => 'q'.$i, 'page' => 'https://x.test/'.$i, 'clicks' => 0, 'impressions' => 100 + $i, 'position' => 10.0];
    }

    expect(QuickWins::pick($rows))->toHaveCount(QuickWins::ROWS);
});

it('asks Search Console by query and page, keeps the list, and the home page reads the kept copy only', function () {
    $asked = [];
    Http::fake(function (Request $request) use (&$asked) {
        $asked[] = [$request->url(), T::arr($request->data())];

        return Http::response(qwAnswer([
            ['ساعة رجالي', 'https://shop.test/ar/watches/men', 3, 320, 11.4],
            ['top of page', 'https://shop.test/en', 40, 5000, 2.1],
        ]));
    });

    expect(Artisan::call('seo:quick-wins'))->toBe(0);

    // one question per active shop, with the two dimensions, and only to Google's Search Console address
    expect($asked)->not->toBe([]);
    foreach ($asked as [$url, $body]) {
        expect($url)->toStartWith('https://www.googleapis.com/webmasters/v3/sites/')
            ->and($body['dimensions'] ?? null)->toBe(['query', 'page']);
    }

    $kept = QuickWins::read(1);
    expect($kept)->not->toBeNull()
        ->and(array_column($kept['rows'] ?? [], 'query'))->toBe(['ساعة رجالي'])
        ->and($kept['rows'][0]['position'] ?? null)->toBe(11.4);

    // the page: no request to anybody (stray requests are refused above), the kept rows as they are
    Http::fake(fn () => throw new RuntimeException('the dashboard home must not call Google'));
    $wins = T::arr(Props::of(actingAs(Staff::admin())->get('/manage?storefront=1')->assertOk())['quick_wins'] ?? []);
    $shops = T::arr($wins['shops'] ?? []);

    expect($wins['connected'] ?? null)->toBeTrue()
        ->and($shops)->toHaveCount(1)
        ->and(T::arr(T::arr(T::arr($shops[0] ?? [])['rows'] ?? [])[0] ?? [])['impressions'] ?? null)->toBe(320);
});

it('leaves the kept list alone when Search Console does not answer', function () {
    Cache::forever('seo:quick-wins:1', ['at' => '2026-12-01T06:40:00+00:00', 'from' => '2026-11-01', 'to' => '2026-11-28',
        'rows' => [['query' => 'kept', 'page' => 'https://shop.test/k', 'clicks' => 1, 'impressions' => 20, 'position' => 9.0]]]);
    Http::fake(fn () => Http::response(['error' => 'backend'], 500));

    expect(QuickWins::refresh(1))->toBeNull()
        ->and(array_column(QuickWins::read(1)['rows'] ?? [], 'query'))->toBe(['kept']);
});

it('asks nobody and shows an empty, honest card while Search Console is not connected', function () {
    config(['seo.gsc_service_account' => '']);
    Http::fake(fn () => throw new RuntimeException('not connected: nothing may be asked'));

    expect(SearchData::gscConnected())->toBeFalse()
        ->and(Artisan::call('seo:quick-wins'))->toBe(0)
        ->and(QuickWins::read(1))->toBeNull();

    $wins = T::arr(Props::of(actingAs(Staff::admin())->get('/manage')->assertOk())['quick_wins'] ?? []);
    expect($wins['connected'] ?? null)->toBeFalse();
    foreach (T::arr($wins['shops'] ?? []) as $shop) {
        expect(T::arr($shop)['rows'] ?? null)->toBe([])->and(T::arr($shop)['at'] ?? null)->toBeNull();
    }
});
