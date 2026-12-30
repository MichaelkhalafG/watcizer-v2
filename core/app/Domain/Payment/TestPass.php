<?php

declare(strict_types=1);

namespace App\Domain\Payment;

use App\Domain\Access\Role;
use App\Domain\Access\Roles;
use App\Models\User;
use App\Transform\Row;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * WHO MAY SEE A PAYMENT CONTRACT THAT IS IN TEST MODE (30 Dec 2026).
 *
 * The shop's page knows nothing about the dashboard's sign-in: they are two hosts with two sessions. So the person who
 * may manage payments presses "Open the test checkout" on dashboard > Payments, and core gives THAT browser a pass:
 *
 *   • the pass is 48 random hex characters; the table keeps only its SHA-256;
 *   • it travels once, in the part of the address after `#`, which a browser never sends to any server, and the page
 *     takes it out of the address bar at once;
 *   • the link works for {@see self::LINK_SECONDS} seconds and for the FIRST browser that uses it: that browser's own
 *     random key is written beside it, so a copied link or a copied pass alone opens nothing;
 *   • it ends {@see self::MINUTES} minutes later, at sign-out, and the moment the person loses the right to manage
 *     payments: the account and its right are asked again on EVERY request, never remembered.
 *
 * It decides one thing only: whether the methods of a contract in test mode are listed and may be started. It is not a
 * sign-in, opens no account and no dashboard page. Without a valid pass the answer is null and the shop behaves as it
 * does for every customer.
 */
final class TestPass
{
    public const TABLE = 'payment_test_passes';

    /** `<pass>.<browser key>`, sent by the shop's checkout with the methods list and the order. */
    public const HEADER = 'X-Payment-Test';

    public const LINK_SECONDS = 120;

    public const MINUTES = 60;

    /** The shops whose checkout knows how to carry a pass (Watchizer's files are untouched by this release). */
    public const SHOPS = ['brandfashion'];

    /** A new pass for this person on this shop. Their earlier ones end. Returns the pass, the only time it exists in clear. */
    public static function issue(int $userId, int $storefrontId): string
    {
        self::revoke($userId);
        DB::table(self::TABLE)->where('expires_at', '<', now()->subDays(7))->delete();
        $token = bin2hex(random_bytes(24));
        DB::table(self::TABLE)->insert([
            'storefront_id' => $storefrontId,
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addSeconds(self::LINK_SECONDS),
            'created_at' => now(),
        ]);

        return $token;
    }

    /** End every pass of this person (sign-out, a new pass, the test switch turned off). */
    public static function revoke(int $userId): void
    {
        DB::table(self::TABLE)->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** The dashboard user behind this request, when it carries a valid pass for THIS shop; null for everybody else. */
    public static function tester(Request $request, int $storefrontId): ?int
    {
        $header = $request->header(self::HEADER);
        // no header: every customer's request. Not one query is made for it.
        if (! is_string($header) || preg_match('/^([a-f0-9]{48})\.([a-f0-9]{32,64})$/', $header, $m) !== 1) {
            return null;
        }
        $raw = DB::table(self::TABLE)->where('token_hash', hash('sha256', $m[1]))->first();
        if (! is_object($raw)) {
            return null;
        }
        $pass = Row::cast($raw);
        if (Row::int($pass, 'storefront_id') !== $storefrontId || Row::nstr($pass, 'revoked_at') !== null
            || Row::str($pass, 'expires_at') <= now()->toDateTimeString()) {
            return null;
        }
        $userId = Row::int($pass, 'user_id');
        if (! self::mayTest($userId, $storefrontId)) {
            return null;
        }
        $browser = hash('sha256', $m[2]);
        $owner = Row::nstr($pass, 'browser_hash');
        if ($owner === null) {
            // the first browser takes it; of two at the same instant, one UPDATE finds the column empty
            $won = DB::table(self::TABLE)->where('id', Row::int($pass, 'id'))->whereNull('browser_hash')->whereNull('revoked_at')
                ->update(['browser_hash' => $browser, 'claimed_at' => now(), 'expires_at' => now()->addMinutes(self::MINUTES)]);
            if ($won === 1) {
                return $userId;
            }
            $current = DB::table(self::TABLE)->where('id', Row::int($pass, 'id'))->whereNull('revoked_at')->value('browser_hash');
            $owner = is_string($current) ? $current : '';
        }

        return hash_equals($owner, $browser) ? $userId : null;
    }

    /** The right the Payments page itself asks for, on this shop, as it stands now. */
    private static function mayTest(int $userId, int $storefrontId): bool
    {
        $user = User::query()->whereKey($userId)->first();

        return $user instanceof User && app(Roles::class)->can($user, Role::MANAGE_PAYMENT_SETUP, $storefrontId);
    }
}
