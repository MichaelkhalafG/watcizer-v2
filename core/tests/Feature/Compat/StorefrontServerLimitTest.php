<?php

use App\Support\StorefrontServerKey;

use function Pest\Laravel\withHeaders;

/*
 * The storefront SERVER's own rate limit (2026-09-30, option b).
 *
 * Every storefront page is rendered on one server that calls core once per page view, so under the
 * per-IP 60 a minute the whole site ran out at ~60 page views a minute and product pages 404'd. With
 * the server-only secret in `X-Storefront-Server-Key` the server gets its own, much higher bucket;
 * every other caller — browsers, bots, anyone who guesses at the header — keeps the per-IP 60.
 */

const SERVER_KEY = 'test-storefront-server-key-0123456789abcdef';

/** How many of `$n` requests from `$ip` got through before the first 429 (or $n if none did). */
function throughBefore429(int $n, string $ip, ?string $key): int
{
    for ($i = 1; $i <= $n; $i++) {
        // Always set the header (empty = a browser): withHeaders() persists between requests in a test.
        $headers = [StorefrontServerKey::HEADER => $key ?? ''];
        $status = withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson('/api/v2/watchizer/payment-methods')->status();
        if ($status === 429) {
            return $i - 1;
        }
    }

    return $n;
}

beforeEach(function () {
    config(['compat.server_key' => SERVER_KEY, 'compat.server_rate_per_minute' => 150]);
});

it('keeps a browser to 60 a minute', function () {
    expect(throughBefore429(65, '10.77.0.1', null))->toBe(60);
});

it('gives the storefront server its own, higher limit with the right key', function () {
    expect(throughBefore429(100, '10.77.0.2', SERVER_KEY))->toBe(100);
});

it('does not let the server\'s bucket and a browser\'s share one address\'s budget', function () {
    // The server used 100 of its 150; a browser at the SAME address still has its full 60.
    throughBefore429(100, '10.77.0.3', SERVER_KEY);
    expect(throughBefore429(65, '10.77.0.3', null))->toBe(60);
});

it('treats a wrong key, or a key configured too short to be a secret, as a plain browser', function () {
    expect(throughBefore429(65, '10.77.0.4', 'not-the-key-not-the-key-not-the-key'))->toBe(60);

    config(['compat.server_key' => 'short']);
    expect(throughBefore429(65, '10.77.0.5', 'short'))->toBe(60);

    config(['compat.server_key' => '']);
    expect(throughBefore429(65, '10.77.0.6', ''))->toBe(60);
});

it('keeps the key out of every browser bundle: one server-only file reads it, never as NEXT_PUBLIC_', function () {
    $root = dirname(base_path()).DIRECTORY_SEPARATOR.'Frontend-next';
    $readers = [];
    foreach (['src', 'app'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.DIRECTORY_SEPARATOR.$dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! $file instanceof SplFileInfo || ! preg_match('/\.(jsx?|mjs|ts|tsx)$/', $file->getFilename())) {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            expect(str_contains($src, 'NEXT_PUBLIC_STOREFRONT_SERVER_KEY'))->toBeFalse("{$file->getFilename()} would ship the key to browsers");
            if (str_contains($src, 'process.env.STOREFRONT_SERVER_KEY')) {
                $readers[] = $file->getFilename();
                expect(str_starts_with(ltrim($src), "'use client'"))->toBeFalse('a client component reads the server key');
            }
        }
    }
    expect($readers)->toBe(['serverFetch.js']);
});

/** The same, through a named API host: each shop's server calls core through its own (2026-12-06, item 1c). */
function throughBefore429OnHost(int $n, string $host, string $ip, ?string $key): int
{
    for ($i = 1; $i <= $n; $i++) {
        $headers = [StorefrontServerKey::HEADER => $key ?? ''];
        $status = withHeaders($headers)->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson("http://{$host}/api/v2/watchizer/payment-methods")->status();
        if ($status === 429) {
            return $i - 1;
        }
    }

    return $n;
}

it('gives each shop its own server bucket, though both servers share one address (item 1c)', function () {
    // one shop's server spends its whole 150 at the shared address; the other's still has all of its own
    expect(throughBefore429OnHost(160, 'api.shop-one.test', '10.77.0.9', SERVER_KEY))->toBe(150)
        ->and(throughBefore429OnHost(100, 'api.shop-two.test', '10.77.0.9', SERVER_KEY))->toBe(100);
});

it('counts core\'s 429s per host, bucket and minute: one line at 1 and at 10, never an address (item 13)', function () {
    /** @var ArrayObject<int, string> $lines */
    $lines = new ArrayObject;
    Illuminate\Support\Facades\Event::listen(Illuminate\Log\Events\MessageLogged::class, function (Illuminate\Log\Events\MessageLogged $m) use ($lines): void {
        if (str_starts_with($m->message, 'api 429 ')) {
            $lines[] = $m->message;
        }
    });
    $refused = 0;
    for ($i = 0; $i < 75; $i++) {                                          // 60 through, then 15 refused
        $status = withHeaders([StorefrontServerKey::HEADER => ''])->withServerVariables(['REMOTE_ADDR' => '10.77.0.10'])
            ->getJson('http://api.shop-one.test/api/v2/watchizer/payment-methods')->status();
        $refused += $status === 429 ? 1 : 0;
    }
    expect($refused)->toBe(15);

    $lines = $lines->getArrayCopy();
    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toMatch('/^api 429 host=api\.shop-one\.test bucket=visitor limit=general kind=other minute=\d{4}-\d\d-\d\d \d\d:\d\dZ count reached 1$/')
        ->and($lines[1])->toEndWith('count reached 10')
        ->and(implode("\n", $lines))->not->toContain('10.77.0.10');
});

it('writes the 429 counts to their own daily file while the main log takes errors only (29 Dec 2026)', function () {
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'api429-'.bin2hex(random_bytes(6));
    mkdir($dir);
    $main = $dir.DIRECTORY_SEPARATOR.'laravel.log';
    // production's setting: the main log at `error`. Only the two paths are the test's own.
    config(['logging.default' => 'single', 'logging.channels.single.level' => 'error', 'logging.channels.single.path' => $main,
        'logging.channels.throttle.path' => $dir.DIRECTORY_SEPARATOR.'api-429.log']);
    Illuminate\Support\Facades\Log::forgetChannel('single');
    Illuminate\Support\Facades\Log::forgetChannel('throttle');
    // forty older days on the disk: the file is kept 30 days
    for ($d = 1; $d <= 40; $d++) {
        touch($dir.DIRECTORY_SEPARATOR.'api-429-'.now()->subDays($d)->format('Y-m-d').'.log');
    }

    try {
        Illuminate\Support\Facades\Log::warning('a main warning');                 // dropped, as on production
        Illuminate\Support\Facades\Log::error('a main error');
        $answers = [];
        for ($i = 0; $i < 75; $i++) {
            $answers[] = withHeaders([StorefrontServerKey::HEADER => ''])->withServerVariables(['REMOTE_ADDR' => '10.77.0.11'])
                ->getJson('http://api.shop-one.test/api/v2/watchizer/payment-methods')->status();
        }
        expect(array_count_values($answers))->toBe([200 => 60, 429 => 15]);        // the limit itself: still 60 a minute
        Illuminate\Support\Facades\Log::forgetChannel('throttle');
        gc_collect_cycles();                                                       // the file is closed: old days are dropped then

        $file = $dir.DIRECTORY_SEPARATOR.'api-429-'.now()->format('Y-m-d').'.log';
        expect(is_file($file))->toBeTrue();
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        expect($lines)->toHaveCount(2)
            ->and($lines[0])->toMatch('/api 429 host=api\.shop-one\.test bucket=visitor limit=general kind=other minute=\d{4}-\d\d-\d\d \d\d:\d\dZ count reached 1\b/')
            ->and($lines[1])->toMatch('/count reached 10\b/')
            ->and(preg_match('/10\.77\.0\.11|payment-methods/', implode("\n", $lines)))->toBe(0);
        $mainText = (string) file_get_contents($main);
        expect($mainText)->toContain('a main error')
            ->and(preg_match('/a main warning|api 429/', $mainText))->toBe(0);
        expect(count(glob($dir.DIRECTORY_SEPARATOR.'api-429-*.log') ?: []))->toBe(30);
    } finally {
        Illuminate\Support\Facades\Log::forgetChannel('single');
        array_map(unlink(...), glob($dir.DIRECTORY_SEPARATOR.'*') ?: []);
        rmdir($dir);
    }
});

it('says which limit refused and whether the request was an order (29 Dec 2026)', function (string $path) {
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'api429-'.bin2hex(random_bytes(6));
    mkdir($dir);
    config(['logging.default' => 'single', 'logging.channels.single.level' => 'error', 'logging.channels.single.path' => $dir.DIRECTORY_SEPARATOR.'laravel.log',
        'logging.channels.throttle.path' => $dir.DIRECTORY_SEPARATOR.'api-429.log']);
    Illuminate\Support\Facades\Log::forgetChannel('single');
    Illuminate\Support\Facades\Log::forgetChannel('throttle');
    $post = fn (): int => withHeaders([StorefrontServerKey::HEADER => '', 'Api-Code' => config()->string('compat.api_key')])
        ->withServerVariables(['REMOTE_ADDR' => '10.77.0.12'])->postJson('http://api.shop-one.test'.$path, [])->status();

    try {
        // an empty order is refused by its own rules; the 11th in a minute by the order limit
        $answers = array_map(fn (): int => $post(), range(1, 12));
        expect(in_array(429, array_slice($answers, 0, 10), true))->toBeFalse()
            ->and(array_slice($answers, 10))->toBe([429, 429]);
        // the rest of the shared 60 goes; now the same order request is refused by the shared limit
        for ($i = 0; $i < 60; $i++) {
            withHeaders([StorefrontServerKey::HEADER => ''])->withServerVariables(['REMOTE_ADDR' => '10.77.0.12'])->getJson('http://api.shop-one.test/api/v2/watchizer/payment-methods');
        }
        expect($post())->toBe(429);
        // and so is any other request: general too, but not an order
        expect(withHeaders([StorefrontServerKey::HEADER => ''])->withServerVariables(['REMOTE_ADDR' => '10.77.0.12'])
            ->getJson('http://api.shop-one.test/api/v2/watchizer/payment-methods')->status())->toBe(429);
        Illuminate\Support\Facades\Log::forgetChannel('throttle');
        gc_collect_cycles();

        $text = implode('', array_map(fn (string $f): string => (string) file_get_contents($f), glob($dir.DIRECTORY_SEPARATOR.'api-429-*.log') ?: []));
        expect(preg_match_all('/bucket=visitor limit=order kind=order minute=\S+ \S+ count reached 1\b/', $text))->toBe(1)
            ->and(preg_match_all('/bucket=visitor limit=general kind=order minute=\S+ \S+ count reached 1\b/', $text))->toBe(1)
            ->and(preg_match_all('/bucket=visitor limit=general kind=other minute=\S+ \S+ count reached 1\b/', $text))->toBe(1)
            ->and(preg_match('/limit=order kind=other|10\.77\.0\.12|orders|add_order/', $text))->toBe(0);
    } finally {
        Illuminate\Support\Facades\Log::forgetChannel('single');
        array_map(unlink(...), glob($dir.DIRECTORY_SEPARATOR.'*') ?: []);
        rmdir($dir);
    }
})->with(['v2 orders' => '/api/v2/watchizer/orders', 'compat add_order' => '/api/add_order']);

it('fixes the level and the 30 days of the 429 file in the code, whatever LOG_LEVEL says', function () {
    $source = (string) file_get_contents(config_path('logging.php'));
    expect(preg_match("/'throttle' => \[(.*?)\n        \],/s", $source, $m))->toBe(1)
        ->and(str_contains($m[1] ?? 'env(', 'env('))->toBeFalse()
        ->and(config('logging.channels.throttle.level'))->toBe('info')
        ->and(config('logging.channels.throttle.days'))->toBe(30);
});

it('never lets the 429 counter break the 429 answer', function () {
    Illuminate\Support\Facades\Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));
    App\Support\ThrottleLog::record(Illuminate\Http\Request::create('http://api.shop-one.test/api/v2/watchizer/meta'));
    expect(true)->toBeTrue();
});
