<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use Throwable;

/**
 * The database CONNECT, tried again a few times (2026-12-06, item 2 / B2, Michael's text: "retry a refused MySQL
 * CONNECT (2002/2003/'Operation not permitted') at 100/200/400/650 ms with jitter, under 1.4 s total, then fail as
 * today. Only the connect, never a query that ran. One warning line per request or command (counts, route or command
 * name only)"). The deploy minute of 5 Dec and the bursts around it: a page's first query found MariaDB refusing for a
 * moment and the visitor got a 500 in well under a second.
 *
 * ONLY the connect is repeated - never a statement - so nothing can be written twice (an order, a stock movement):
 * when this runs no query has been sent on the connection yet. Waits 100, 200, 400, 650 ms (+ 0-12 ms jitter each,
 * so two processes do not knock in step), 1.4 s at most in all, then the last error goes up as before. Only a REFUSED
 * connect (2002, 2003, "Operation not permitted") or a full server (1040 too many connections, 1203 the user's
 * connection limit - added 6 Dec by Michael); a wrong password, an unknown database, a lost connection fail at once
 * as today. One warning line per connect that needed a retry: the counts, the time and the route TEMPLATE or
 * the command's name - never a path, a host, a user or a password.
 *
 * Laravel itself reconnects ONCE when a query finds the connection lost (Connection::tryAgainIfCausedByLostConnection,
 * no wait) - and the first query is what opens the lazy connection, so a connect that gave up here would run this
 * whole ladder a second time (2.7 s, seen on the bed with nine dropped connects). A connect that gave up in this
 * process less than GAVE_UP_HOLD_S ago therefore knocks once, without waiting: 1.4 s of waiting at most, all told.
 */
final class ConnectRetry
{
    /** @var list<int> */
    public const WAITS_MS = [100, 200, 400, 650];

    public const JITTER_MS = 12;

    /**
     * MySQL/MariaDB codes of a connect the server did not take: no socket / refused (2002), cannot reach the host
     * (2003), and - Michael, 6 Dec - the server's own "too many connections" (1040) and "user has more than
     * max_user_connections" (1203), both refused at the greeting, before any query (shared hosting: 150 per user)
     */
    public const CODES = [2002, 2003, 1040, 1203];

    /** ...and a refusal the client reports in words, whatever its code (seen on shared hosting) */
    public const REFUSED_TEXT = 'Operation not permitted';

    public const GAVE_UP_HOLD_S = 5.0;

    private static float $gaveUpAt = 0.0;

    /**
     * @param  Closure(): PDO  $connect
     * @param  (Closure(int): void)|null  $sleep  milliseconds; tests pass a recorder
     */
    public static function run(Closure $connect, ?Closure $sleep = null): PDO
    {
        if (ShopReads::active()) {
            return ShopReads::connect($connect, $sleep);        // W2, 29 Dec 2026: a shop's public read has its own, tighter rules
        }
        $sleep ??= static function (int $ms): void {
            usleep($ms * 1000);
        };
        $started = microtime(true);
        $codes = [];
        $ladder = $started - self::$gaveUpAt < self::GAVE_UP_HOLD_S ? [null] : [...self::WAITS_MS, null];
        foreach ($ladder as $wait) {
            try {
                $pdo = $connect();
                self::$gaveUpAt = 0.0;
                if ($codes !== []) {
                    self::line(count($codes), $codes, 'connected', $started);
                }

                return $pdo;
            } catch (PDOException $e) {
                $code = self::code($e);
                if ($code === null || $wait === null) {
                    if ($codes !== []) {
                        $codes[] = $code ?? 0;
                        self::line(count($codes) - 1, $codes, 'gave up', $started);
                    }
                    if ($code !== null) {
                        self::$gaveUpAt = microtime(true);
                    }
                    throw $e;
                }
                $codes[] = $code;
                $sleep($wait + random_int(0, self::JITTER_MS));
            }
        }

        throw new PDOException('unreachable');   // the loop always returns or throws
    }

    /** Tests: forget a give-up from an earlier test. */
    public static function reset(): void
    {
        self::$gaveUpAt = 0.0;
    }

    /** The client code of a REFUSED connect (0 when only the words say so), else null: not retried. */
    public static function code(Throwable $e): ?int
    {
        $code = preg_match('/\[(\d{4})\]/', $e->getMessage(), $m) === 1 ? (int) $m[1] : 0;
        if (in_array($code, self::CODES, true) || str_contains($e->getMessage(), self::REFUSED_TEXT)) {
            return $code;
        }

        return null;
    }

    /** What was running: the route's TEMPLATE (api/v2/{code}/product/{slug}) or the command's name - never a path or arguments. */
    public static function where(): string
    {
        try {
            if (app()->runningInConsole()) {
                $argv = $_SERVER['argv'] ?? [];
                $name = is_array($argv) && is_string($argv[1] ?? null) ? $argv[1] : '';

                return 'command '.(preg_match('/^[a-z][a-z0-9:_-]*$/i', $name) === 1 ? $name : 'artisan');
            }
            $route = app('request')->route();

            return $route instanceof Route ? 'route '.$route->uri() : 'request before routing';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /** @param  list<int>  $codes */
    private static function line(int $retries, array $codes, string $outcome, float $started): void
    {
        try {
            Log::warning(sprintf('db connect: %d retr%s (codes %s), %s after %d ms, %s', $retries, $retries === 1 ? 'y' : 'ies',
                implode(',', $codes), $outcome, (int) round((microtime(true) - $started) * 1000), self::where()));
        } catch (Throwable) {
            // the line is a nicety; the connection (or its error) is what matters
        }
    }
}
