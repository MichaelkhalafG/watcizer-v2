<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use Throwable;

/**
 * A PUBLIC READ OF A SHOP (29 Dec 2026, W2): the mode a request is in while it answers a catalogue, menu, article or
 * sitemap GET (App\Http\Middleware\ShopRead decides which). In it the database is used under limits that nothing else
 * has - never the cart, the checkout, an order, a payment, the dashboard or a command:
 *
 *  - one connection, not two: `legacy` names the same database, so it answers with the default connection;
 *  - a new connection waits for its turn (ConnectSlots: so many a second for every shop read together);
 *  - a refused connect is tried once more after a random pause, a timed-out one never, and a request that gave up does
 *    not knock again (ConnectRetry);
 *  - connecting, reading and each statement have a time limit, and no statement starts after the request's own limit.
 *
 * Why: from 15 to 27 Dec the host refused 888 connections of this application at once, up to 49 in one second, nearly all
 * from product pages rebuilt together after a cache flush; and a read with no limit could hold a request for hours.
 *
 * The state is per request: PHP starts it off, begin() turns it on, end() turns it off.
 */
final class ShopReads
{
    private static bool $active = false;

    /** a copy can be served instead, so a connect does not wait long or try twice (StorefrontCache) */
    private static bool $fallback = false;

    private static float $deadline = 0.0;

    private static ?PDOException $gaveUp = null;

    public static function begin(): void
    {
        self::$active = true;
        self::$fallback = false;
        self::$gaveUp = null;
        self::$deadline = microtime(true) + self::seconds('request_seconds', 12);
        if (config('storefront.reads.one_connection', true) === true) {
            self::oneConnection();
        }
        // building the connection object opens nothing: the connect happens at the first statement
        DB::connection()->beforeExecuting(function (): void {
            if (self::$active && microtime(true) > self::$deadline) {
                throw new ShopReadUnavailable('The time limit of a shop read has passed.');
            }
        });
    }

    public static function end(): void
    {
        self::$active = false;
        self::$fallback = false;
        self::$gaveUp = null;
    }

    public static function active(): bool
    {
        return self::$active;
    }

    /**
     * Run a build whose failure is covered by a copy: its connect gives way quickly instead of waiting.
     *
     * @template T
     *
     * @param  callable(): T  $run
     * @return T
     */
    public static function covered(bool $covered, callable $run): mixed
    {
        $before = self::$fallback;
        self::$fallback = $before || $covered;
        try {
            return $run();
        } finally {
            self::$fallback = $before;
        }
    }

    /**
     * One connect of a shop read (ConnectRetry hands it over).
     *
     * @param  callable(): PDO  $connect
     * @param  (callable(int): void)|null  $sleep  milliseconds; tests pass a recorder
     */
    public static function connect(callable $connect, ?callable $sleep = null): PDO
    {
        if (self::$gaveUp !== null) {
            throw self::$gaveUp;
        }
        $sleep ??= static function (int $ms): void {
            usleep($ms * 1000);
        };
        // the driver reads this when it connects; it is put back at once, so nothing else in the process is limited by it
        $was = ini_get('mysqlnd.net_read_timeout');
        ini_set('mysqlnd.net_read_timeout', (string) self::seconds('read_seconds', 6));
        try {
            for ($try = 1; ; $try++) {
                // a connect may take read_seconds to fail, so it starts only while that still ends inside the request's limit
                $left = (int) ((self::$deadline - microtime(true) - self::seconds('read_seconds', 6)) * 1000);
                if ($left <= 0) {
                    throw new ShopReadUnavailable('No time is left in this shop read to connect.');
                }
                if (! ConnectSlots::take(min($left, self::$fallback ? self::seconds('slot_wait_covered_ms', 300) : self::seconds('slot_wait_ms', 4000)))) {
                    throw new PDOException('SQLSTATE[HY000] [2002] shop read: no connection slot is free, '.ConnectRetry::REFUSED_TEXT);
                }
                try {
                    $pdo = $connect();
                    break;
                } catch (PDOException $e) {
                    if (self::timedOut($e)) {
                        ConnectSlots::pause(self::seconds('pause_seconds', 3));
                    }
                    if (ConnectRetry::code($e) === null || $try > 1 || self::$fallback || self::timedOut($e)) {
                        if (! self::$fallback) {
                            self::$gaveUp = $e;                 // this request does not knock again
                        }
                        throw $e;
                    }
                    $sleep(random_int(300, 900));
                }
            }
        } finally {
            if (is_string($was)) {
                ini_set('mysqlnd.net_read_timeout', $was);
            }
        }
        try {
            $pdo->exec('SET SESSION max_statement_time = '.self::seconds('statement_seconds', 5));
        } catch (PDOException $e) {
            Log::warning('shop read: the statement time limit was not accepted', ['code' => $e->getCode()]);
        }

        return $pdo;
    }

    /**
     * The connector's options with the connect time limit of a shop read.
     *
     * @param  array<int, mixed>  $options
     * @return array<int, mixed>
     */
    public static function options(array $options): array
    {
        return self::$active ? [PDO::ATTR_TIMEOUT => self::seconds('connect_seconds', 3)] + $options : $options;
    }

    /** The database could not answer in time or at all - not "there is no such thing", and not a mistake in the code. */
    public static function isUnavailable(Throwable $e): bool
    {
        for ($at = $e; $at !== null; $at = $at->getPrevious()) {
            if ($at instanceof ShopReadUnavailable) {
                return true;
            }
            if ($at instanceof PDOException && (ConnectRetry::code($at) !== null
                || preg_match('/\b(1969|3024|2006|2013|1205)\b|server has gone away|lost connection/i', $at->getMessage()) === 1)) {
                return true;
            }
        }

        return false;
    }

    private static function timedOut(PDOException $e): bool
    {
        return preg_match('/timed out|did not properly respond|gone away|lost connection|reading initial communication|\[(2006|2013)\]/i', $e->getMessage()) === 1;
    }

    private static function seconds(string $key, int $default): int
    {
        $v = config('storefront.reads.'.$key);

        return is_int($v) && $v > 0 ? $v : $default;
    }

    /** `legacy` is the same database under a second name: a shop read answers it with the connection it already has. */
    private static function oneConnection(): void
    {
        $default = DB::getDefaultConnection();
        $connections = config('database.connections');
        if ($default === 'legacy' || ! is_array($connections) || array_key_exists('legacy', DB::getConnections())) {
            return;
        }
        $a = $connections[$default] ?? null;
        $b = $connections['legacy'] ?? null;
        if (! is_array($a) || ! is_array($b)) {
            return;
        }
        foreach (['host', 'port', 'database', 'username', 'unix_socket', 'url', 'prefix'] as $k) {
            if (($a[$k] ?? null) != ($b[$k] ?? null)) {
                return;                                         // really another database: left as it is
            }
        }
        DB::extend('legacy', fn () => DB::connection($default));
    }
}
