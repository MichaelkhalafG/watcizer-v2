<?php

declare(strict_types=1);

namespace App\Domain\Modes;

use App\Domain\Access\DeveloperRole;
use App\Domain\Activity\ActivityLog;
use App\Domain\Notifications\StorefrontMailer;
use App\Mail\ModeNotice;
use App\Models\User;
use App\Support\Coerce;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * THE THREE MODES (2026-12-04). Developer only: the Modes page, and from the server's shell
 *
 *   php artisan mode:on <name> --reason="..."      php artisan mode:off <name>      php artisan mode:status
 *
 * TESTING (deploys). The shops are browsed as always (every page 200, nothing about SEO changes). Every WRITE from a
 * shop is closed with a short message in both languages: cart, checkout, account sign-up, sign-in and edits, reviews,
 * the wheel, forms, stock alerts. The dashboard is read-only for everybody but the developer. The scheduled jobs that
 * change orders or stock or send messages pause ({@see self::PAUSED}). Feeds, sitemaps, IndexNow and the caches run.
 *
 * EMERGENCY. No online payment can be STARTED on either shop: the online methods leave the checkout's list and an
 * order that names one is refused before it is written. Nothing of the payment settings is touched, so switching the
 * mode off restores them exactly. Cash on delivery and pickup work. Unpaid online orders are not expired meanwhile,
 * marketing messages pause, and every dashboard session but the developer's is signed out once.
 *
 * LOCK. The dashboard is closed to everybody but the developer: their sessions end at their next request and sign-in
 * is refused with a clear message. The shops are not affected.
 *
 * IN EVERY MODE the payment providers' callbacks are accepted and recorded: only starting a payment is ever blocked.
 *
 * WHERE THE STATE LIVES: one small JSON file under storage (config modes.file). Not the database and not the cache: a
 * page view costs no query and no connection for it, `cache:clear` in a deploy cannot switch a mode off, and
 * `mode:off` works with the database down. It is written whole, to a temporary file that is then renamed. A file that
 * cannot be read means NO mode is on, and says so in the log: a broken file must not close the shops.
 *
 * Every switch is written to the activity log and e-mailed to the developer accounts. Neither can stop the switch.
 */
final class Modes
{
    public const TESTING = 'testing';

    public const EMERGENCY = 'emergency';

    public const LOCK = 'lock';

    /** @var list<string> */
    public const NAMES = [self::TESTING, self::EMERGENCY, self::LOCK];

    /** The answer a closed write gets, and the key the shops look for. */
    public const TESTING_CODE = 'testing_mode';

    /** The session key the dashboard's sign-in writes: when this session signed in (unix time). */
    public const SESSION_LOGIN_AT = 'manage.login_at';

    /**
     * The scheduled commands each mode pauses, by the start of their artisan line. Everything not named runs.
     *
     * TESTING: what changes orders or stock, and what sends a message to a customer, the team or another service.
     * EMERGENCY: the expiry of unpaid online orders (a payment may still be on its way), and marketing messages.
     *
     * @var array<string, list<string>>
     */
    public const PAUSED = [
        self::TESTING => [
            'inventory:reconcile-cancellations', 'orders:expire-unpaid', 'orders:expire-pickups', 'orders:cancel-tests', 'integration:drain',
            'mail:drain', 'bulk-mail:drain', 'cart-reminders', 'campaigns:dispatch', 'reengagement plan', 'reengagement send',
            'meta:drain', 'tiktok:drain', 'reviews:request', 'blog:safety', 'blog:week', 'seo:weekly-report', 'blog:publish-due',
        ],
        self::EMERGENCY => [
            'orders:expire-unpaid', 'bulk-mail:drain', 'cart-reminders', 'campaigns:dispatch', 'reengagement plan',
            'reengagement send', 'reviews:request',
        ],
        self::LOCK => [],
    ];

    /** @var array{0: string, 1: int, 2: int, 3: array<string, array{on: bool, reason: string, by: string, at: string, cut_at: int}>}|null */
    private static ?array $memo = null;

    public static function file(): string
    {
        $path = Coerce::str(config('modes.file'));

        return $path !== '' ? $path : storage_path('app/modes/state.json');
    }

    /**
     * Every mode, on or off, as it stands.
     *
     * @return array<string, array{on: bool, reason: string, by: string, at: string, cut_at: int}>
     */
    public static function state(): array
    {
        $file = self::file();
        clearstatcache(true, $file);
        if (! is_file($file)) {
            return self::blank();
        }
        $mtime = (int) @filemtime($file);
        $size = (int) @filesize($file);
        if (self::$memo !== null && self::$memo[0] === $file && self::$memo[1] === $mtime && self::$memo[2] === $size) {
            return self::$memo[3];
        }
        $raw = @file_get_contents($file);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($json)) {
            Log::error('modes: the state file cannot be read, so NO mode is on. Run: php artisan mode:status');

            return self::blank();
        }
        $out = self::blank();
        foreach (self::NAMES as $name) {
            $row = Coerce::arr($json[$name] ?? []);
            $out[$name] = [
                'on' => ($row['on'] ?? false) === true,
                'reason' => Coerce::str($row['reason'] ?? ''),
                'by' => Coerce::str($row['by'] ?? ''),
                'at' => Coerce::str($row['at'] ?? ''),
                'cut_at' => Coerce::int($row['cut_at'] ?? 0),
            ];
        }
        self::$memo = [$file, $mtime, $size, $out];

        return $out;
    }

    public static function on(string $name): bool
    {
        return self::state()[$name]['on'] ?? false;
    }

    /**
     * The modes that are on, for the banner every dashboard page shows.
     *
     * @return list<array{name: string, reason: string, by: string, at: string}>
     */
    public static function active(): array
    {
        $out = [];
        foreach (self::state() as $name => $row) {
            if ($row['on']) {
                $out[] = ['name' => $name, 'reason' => $row['reason'], 'by' => $row['by'], 'at' => $row['at']];
            }
        }

        return $out;
    }

    /** Is this scheduled artisan line paused by a mode that is on? (routes/console.php asks for every event.) */
    public static function pausesScheduled(string $command): bool
    {
        foreach (self::PAUSED as $mode => $starts) {
            if ($starts === [] || ! self::on($mode)) {
                continue;
            }
            foreach ($starts as $start) {
                if (preg_match('/(^|[\s\'"])artisan[\'"]?\s+'.preg_quote($start, '/').'(\s|$)/', $command) === 1 || str_starts_with($command, $start)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Dashboard sessions that signed in before this moment are over, the developer's excepted: the latest switch-on of
     * Emergency or Lock that is still on. 0 = none.
     */
    public static function sessionsCutAt(): int
    {
        $cut = 0;
        foreach ([self::EMERGENCY, self::LOCK] as $name) {
            $row = self::state()[$name];
            if ($row['on']) {
                $cut = max($cut, $row['cut_at']);
            }
        }

        return $cut;
    }

    /**
     * Switch a mode. `$actor` is the signed-in developer, or null from the server's shell.
     *
     * @return array{changed: bool, mailed: list<string>, mail_failed: list<string>}
     *
     * @throws InvalidArgumentException an unknown mode, or switching on without a reason
     */
    public static function switch(string $name, bool $on, ?string $reason, ?User $actor = null): array
    {
        if (! in_array($name, self::NAMES, true)) {
            throw new InvalidArgumentException('unknown mode: '.$name.' (one of: '.implode(', ', self::NAMES).')');
        }
        $reason = trim((string) $reason);
        if ($on && $reason === '') {
            throw new InvalidArgumentException('a reason is required to switch a mode on');
        }
        $state = self::state();
        if ($state[$name]['on'] === $on) {
            return ['changed' => false, 'mailed' => [], 'mail_failed' => []];
        }

        $email = $actor?->getAttribute('email');
        $by = is_string($email) && $email !== '' ? $email : 'the server shell (artisan)';
        $was = $state[$name];
        $state[$name] = [
            'on' => $on,
            // switched off: why it was on stays readable in the activity log, not here
            'reason' => $on ? mb_substr($reason, 0, 500) : '',
            'by' => $by,
            'at' => now()->toIso8601String(),
            // Emergency and Lock end the other dashboard sessions from the second they are switched on
            'cut_at' => $on && in_array($name, [self::EMERGENCY, self::LOCK], true) ? time() : 0,
        ];
        self::write($state);

        // The audit row and the e-mail come AFTER the switch and can never undo it (the way back in on a bad day).
        ActivityLog::record('modes', null, ActivityLog::UPDATED,
            ['on' => $was['on'], 'reason' => $was['reason']],
            ['on' => $on, 'reason' => $on ? $state[$name]['reason'] : ($reason !== '' ? $reason : '')],
            label: $name.' mode '.($on ? 'ON' : 'off').' by '.$by);

        return ['changed' => true] + self::notify($name, $on, $on ? $state[$name]['reason'] : $reason, $by);
    }

    /** @return array<string, array{on: bool, reason: string, by: string, at: string, cut_at: int}> */
    private static function blank(): array
    {
        $out = [];
        foreach (self::NAMES as $name) {
            $out[$name] = ['on' => false, 'reason' => '', 'by' => '', 'at' => '', 'cut_at' => 0];
        }

        return $out;
    }

    /** @param  array<string, array{on: bool, reason: string, by: string, at: string, cut_at: int}>  $state */
    private static function write(array $state): void
    {
        $file = self::file();
        $dir = dirname($file);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('modes: cannot create '.$dir);
        }
        $tmp = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (file_put_contents($tmp, (string) json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false || ! @rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('modes: cannot write '.$file);
        }
        self::$memo = null;
    }

    /**
     * @return array{mailed: list<string>, mail_failed: list<string>}
     */
    private static function notify(string $name, bool $on, string $reason, string $by): array
    {
        $mailed = [];
        $failed = [];
        try {
            $holders = array_values(array_filter(array_map(fn (array $h): string => $h['email'], app(DeveloperRole::class)->holders()), fn (string $e): bool => $e !== ''));
            $storefrontId = DB::table('storefronts')->orderBy('id')->value('id');
            $now = array_map(fn (array $m): string => $m['name'], self::active());
            foreach ($holders as $to) {
                try {
                    StorefrontMailer::send(is_numeric($storefrontId) ? (int) $storefrontId : 0, $to,
                        new ModeNotice($name, $on, $reason, $by, now()->toDateTimeString().' '.now()->getTimezone()->getName(), $now));
                    $mailed[] = $to;
                } catch (Throwable $e) {
                    // The class only: a transport's message can quote the mailbox it could not open.
                    Log::warning('modes: the notice could not be sent.', ['mode' => $name, 'exception' => $e::class]);
                    $failed[] = $to;
                }
            }
        } catch (Throwable $e) {
            // the database down on a bad day: the switch stands, nobody is told by e-mail
            Log::warning('modes: the developer accounts could not be read for the notice.', ['mode' => $name, 'exception' => $e::class]);
        }

        return ['mailed' => $mailed, 'mail_failed' => $failed];
    }
}
