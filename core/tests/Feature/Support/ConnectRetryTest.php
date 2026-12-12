<?php

use App\Support\Database\ConnectRetry;
use App\Support\Database\RetryingMariaDbConnector;
use App\Support\Database\RetryingMySqlConnector;
use Illuminate\Database\Connectors\MariaDbConnector;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * The database CONNECT tried again (2026-12-06, item 2 / B2, Michael's text): a REFUSED connect (2002, 2003,
 * "Operation not permitted") at 100/200/400/650 ms with jitter, under 1.4 s of waiting, then the error as today; only
 * the connect, never a query; one warning line with counts and the route template or command name.
 */

/** What one run did: how many knocks, the waits, the warning lines. */
final class ConnectProbe
{
    public int $calls = 0;

    /** @var list<int> */
    public array $waits = [];

    /** @var list<string> */
    public array $lines = [];

    /**
     * A connect that fails with these client codes first, then answers - or never answers ($then null).
     *
     * @param  list<int>  $codes
     */
    public function connect(array $codes, ?PDO $then): Closure
    {
        return function () use (&$codes, $then): PDO {
            $this->calls++;
            $code = array_shift($codes);
            if ($code !== null) {
                throw new PDOException("SQLSTATE[HY000] [{$code}] refused for this test");
            }
            if ($then === null) {
                throw new PDOException('SQLSTATE[HY000] [2002] Connection refused');
            }

            return $then;
        };
    }

    public function sleep(): Closure
    {
        return function (int $ms): void {
            $this->waits[] = $ms;
        };
    }

    public function listen(): self
    {
        Event::listen(MessageLogged::class, function (MessageLogged $m): void {
            if ($m->level === 'warning' && str_starts_with($m->message, 'db connect: ')) {
                $this->lines[] = $m->message;
            }
        });

        return $this;
    }
}

/** The refusal window's own count of knocks. */
final class RefusalWindow
{
    public int $knocks = 0;

    public ?float $first = null;
}

/**
 * Laravel's connector with the PDO connect REFUSED (a real-shaped 2002) for the first $refuseMs after the first knock.
 * $retrying picks the class under test (the retrying one) or Laravel's own (the control, = HEAD).
 */
function refusingConnector(bool $retrying, int $refuseMs, RefusalWindow $seen): MariaDbConnector
{
    $refuse = function () use ($refuseMs, $seen): void {
        $seen->knocks++;
        $seen->first ??= microtime(true);
        if ((microtime(true) - $seen->first) * 1000 < $refuseMs) {
            throw new PDOException('SQLSTATE[HY000] [2002] Connection refused');
        }
    };

    return $retrying
        ? new class($refuse) extends RetryingMariaDbConnector
        {
            public function __construct(private Closure $refuse) {}

            /** @param  array<int, mixed>  $options */
            protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options): PDO
            {
                ($this->refuse)();

                return parent::createPdoConnection($dsn, $username, $password, $options);
            }
        }
        : new class($refuse) extends MariaDbConnector
        {
            public function __construct(private Closure $refuse) {}

            /** @param  array<int, mixed>  $options */
            protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options): PDO
            {
                ($this->refuse)();

                return parent::createPdoConnection($dsn, $username, $password, $options);
            }
        };
}

/** One read on a NEW connection built by Laravel's own factory (the suite's connection stays in its transaction). */
function readThroughFactory(): int
{
    config(['database.connections.connect_probe' => config()->array('database.connections.'.config()->string('database.default'))]);
    try {
        $row = DB::connection('connect_probe')->selectOne('SELECT 1 AS one');

        return is_object($row) && isset($row->one) && is_numeric($row->one) ? (int) $row->one : 0;
    } finally {
        DB::purge('connect_probe');
    }
}

beforeEach(fn () => ConnectRetry::reset());
afterEach(function () {
    ConnectRetry::reset();
    app()->forgetInstance('db.connector.mariadb');
    app()->bind('db.connector.mariadb', RetryingMariaDbConnector::class);
});

function aPdo(): PDO
{
    return (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
}

it('knocks again after 100, 200 and 400 ms (+ at most 12 ms each) and logs one line without a host', function () {
    $probe = (new ConnectProbe)->listen();
    $pdo = aPdo();
    $got = ConnectRetry::run($probe->connect([2002, 2003, 2002], $pdo), $probe->sleep());

    expect($got)->toBe($pdo)
        ->and($probe->calls)->toBe(4)
        ->and(count($probe->waits))->toBe(3);
    foreach ([100, 200, 400] as $i => $base) {
        expect($probe->waits[$i])->toBeGreaterThanOrEqual($base)->toBeLessThanOrEqual($base + ConnectRetry::JITTER_MS);
    }
    expect($probe->lines)->toHaveCount(1)
        ->and($probe->lines[0])->toMatch('/^db connect: 3 retries \(codes 2002,2003,2002\), connected after \d+ ms, (command|route) \S+$/')
        ->and($probe->lines[0])->not->toContain('127.0.0.1');
});

it('retries a refusal reported only in words ("Operation not permitted")', function () {
    expect(ConnectRetry::code(new PDOException('SQLSTATE[HY000] [2002] Operation not permitted')))->toBe(2002)
        ->and(ConnectRetry::code(new PDOException('SQLSTATE[HY000] Operation not permitted')))->toBe(0)
        ->and(ConnectRetry::code(new PDOException("SQLSTATE[HY000] [2003] Can't connect to MySQL server")))->toBe(2003);
});

it('gives up after four waits, under 1.4 s of waiting, and throws the last error', function () {
    $probe = (new ConnectProbe)->listen();

    expect(fn () => ConnectRetry::run($probe->connect([], null), $probe->sleep()))->toThrow(PDOException::class, '[2002]')
        ->and($probe->calls)->toBe(5)
        ->and(count($probe->waits))->toBe(4)
        ->and(array_sum($probe->waits))->toBeLessThan(1400)
        ->and($probe->lines)->toHaveCount(1)
        ->and($probe->lines[0] ?? '')->toContain('4 retries')
        ->and($probe->lines[0] ?? '')->toContain('gave up');
});

it('retries a full server the same way (1040 too many connections, 1203 the user limit - Michael, 6 Dec)', function () {
    foreach ([1040, 1203] as $code) {
        ConnectRetry::reset();
        $probe = (new ConnectProbe)->listen();
        $pdo = aPdo();

        expect(ConnectRetry::run($probe->connect([$code, $code], $pdo), $probe->sleep()))->toBe($pdo)
            ->and($probe->calls)->toBe(3)
            ->and(count($probe->waits))->toBe(2)
            ->and($probe->lines)->toHaveCount(1)
            ->and($probe->lines[0] ?? '')->toContain("codes {$code}");

        ConnectRetry::reset();
        $full = (new ConnectProbe)->listen();
        expect(fn () => ConnectRetry::run($full->connect(array_fill(0, 9, $code), null), $full->sleep()))->toThrow(PDOException::class, "[{$code}]")
            ->and($full->calls)->toBe(5)
            ->and(array_sum($full->waits))->toBeLessThan(1400);
    }
});

it('fails at once, as today, on anything but a refused connect: wrong password, gone away, lost', function () {
    foreach ([1045, 2006, 2013] as $code) {
        ConnectRetry::reset();
        $probe = (new ConnectProbe)->listen();

        expect(fn () => ConnectRetry::run($probe->connect([$code], null), $probe->sleep()))->toThrow(PDOException::class, "[{$code}]")
            ->and($probe->calls)->toBe(1)
            ->and($probe->waits)->toBe([])
            ->and($probe->lines)->toBe([]);
    }
});

it('knocks only once, without waiting, when a connect gave up moments ago (Laravel reconnects once after a give-up)', function () {
    $first = (new ConnectProbe)->listen();
    expect(fn () => ConnectRetry::run($first->connect([], null), $first->sleep()))->toThrow(PDOException::class);

    $second = (new ConnectProbe)->listen();
    expect(fn () => ConnectRetry::run($second->connect([], null), $second->sleep()))->toThrow(PDOException::class, '[2002]')
        ->and($second->calls)->toBe(1)
        ->and($second->waits)->toBe([])
        ->and(array_sum($first->waits) + array_sum($second->waits))->toBeLessThan(1400);

    // a connect that then succeeds clears the hold: the next trouble gets the whole ladder again
    $third = new ConnectProbe;
    ConnectRetry::run($third->connect([], aPdo()), $third->sleep());
    $fourth = new ConnectProbe;
    ConnectRetry::run($fourth->connect([2002], aPdo()), $fourth->sleep());
    expect($fourth->calls)->toBe(2)->and(count($fourth->waits))->toBe(1);
});

it('connects at the first knock with no line at all', function () {
    $probe = (new ConnectProbe)->listen();
    ConnectRetry::run($probe->connect([], aPdo()), $probe->sleep());

    expect($probe->calls)->toBe(1)
        ->and($probe->lines)->toBe([]);
});

it('is what Laravel builds for every mariadb and mysql connection, and the real connection still works', function () {
    expect(app('db.connector.mariadb'))->toBeInstanceOf(RetryingMariaDbConnector::class)
        ->and(app('db.connector.mysql'))->toBeInstanceOf(RetryingMySqlConnector::class)
        ->and(readThroughFactory())->toBe(1);
});

it('BED: 500 ms of refused connects through Laravel\'s own factory - Laravel alone fails, the retrying connector reads', function () {
    // the control (= HEAD): Laravel's own connector knocks again at once (its lost-connection retries) and fails
    $plain = new RefusalWindow;
    app()->instance('db.connector.mariadb', refusingConnector(false, 500, $plain));
    expect(fn () => readThroughFactory())->toThrow(QueryException::class, '[2002]');
    $plainMs = (microtime(true) - ($plain->first ?? microtime(true))) * 1000;

    // the retrying connector: same refusals, the read succeeds after the waits
    $lines = (new ConnectProbe)->listen();
    $mine = new RefusalWindow;
    app()->instance('db.connector.mariadb', refusingConnector(true, 500, $mine));
    $t = microtime(true);
    expect(readThroughFactory())->toBe(1);
    $mineMs = (microtime(true) - $t) * 1000;

    // wall clock on a busy machine: a margin of 300 ms over the design budget (the waits themselves are asserted
    // exactly above, through the injected sleep); 300 ms is still less than the ladder's first two waits
    expect($plain->knocks)->toBeGreaterThan(1)                  // Laravel did retry - with no wait
        ->and($plainMs)->toBeLessThan(300)
        ->and($mine->knocks)->toBe(4)                          // 0, ~100, ~300, ~700 ms
        ->and($mineMs)->toBeGreaterThan(500)->toBeLessThan(1700)
        ->and($lines->lines)->toHaveCount(1);
});

it('BED: refusals longer than the ladder fail as today, within 1.4 s of waiting, with one line', function () {
    $lines = (new ConnectProbe)->listen();
    $seen = new RefusalWindow;
    app()->instance('db.connector.mariadb', refusingConnector(true, 5000, $seen));
    $t = microtime(true);
    expect(fn () => readThroughFactory())->toThrow(QueryException::class, '[2002]');
    $ms = (microtime(true) - $t) * 1000;

    expect($seen->knocks)->toBe(6)                              // the ladder (5), then Laravel's reconnect knocks once
        ->and($ms)->toBeLessThan(1900)                         // 1.4 s of waits + the knocks + a busy-machine margin
        ->and($lines->lines)->toHaveCount(1)
        ->and($lines->lines[0] ?? '')->toContain('gave up');
});
