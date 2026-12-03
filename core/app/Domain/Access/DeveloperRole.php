<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Notifications\StorefrontMailer;
use App\Mail\DeveloperRoleNotice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * THE DEVELOPER ROLE, FROM THE SERVER ONLY (2026-12-03).
 *
 * The role opens the Storefronts, Seasons and Payment methods pages - the payment contracts among them. Since
 * 2026-11-29 the dashboard could neither grant nor remove it; it was still one of the roles `manage:role` and
 * `Roles::assign()` would write for any caller. Now this class is the ONLY writer:
 *
 *   php artisan developer:grant <email>      php artisan developer:revoke <email>      php artisan developer:list
 *
 * `Roles::assign()` and `Roles::revoke()` refuse the role for everybody else (the dashboard, any API, `manage:role`),
 * so a new screen or endpoint that reaches for them cannot hand it out by accident. Each grant and each revoke is
 * written to the activity log (by `Roles`, as every grant is) and e-mailed to every account that holds the role and to
 * the account it was taken from.
 *
 * The e-mail never decides the outcome: this is the way back in on a bad day, and it must work with the mail down. A
 * send that fails is reported to the caller and logged, and the grant stands.
 */
final class DeveloperRole
{
    public function __construct(private readonly Roles $roles) {}

    /**
     * @return array{changed: bool, mailed: list<string>, mail_failed: list<string>}
     */
    public function grant(User $user, bool $notify = true): array
    {
        $grant = $this->roles->writeDeveloperGrant($user);
        $changed = $grant->wasRecentlyCreated;

        return ['changed' => $changed] + ($changed && $notify
            ? $this->notify('granted', self::emailOf($user), [])
            : ['mailed' => [], 'mail_failed' => []]);
    }

    /**
     * @return array{changed: bool, mailed: list<string>, mail_failed: list<string>}
     */
    public function revoke(User $user, bool $notify = true): array
    {
        $changed = $this->roles->removeDeveloperGrant($user) > 0;

        return ['changed' => $changed] + ($changed && $notify
            // the account it was taken from hears about it too
            ? $this->notify('revoked', self::emailOf($user), [self::emailOf($user)])
            : ['mailed' => [], 'mail_failed' => []]);
    }

    /**
     * Who holds the role, oldest grant first.
     *
     * @return list<array{user_id: int, name: string, email: string, since: string}>
     */
    public function holders(): array
    {
        $out = [];
        foreach (
            DB::table('core_user_roles as r')->join('users as u', 'u.id', '=', 'r.user_id')
                ->where('r.role', Role::Developer->value)->orderBy('r.id')
                ->get(['r.user_id', 'r.created_at', 'u.first_name', 'u.last_name', 'u.email']) as $row
        ) {
            $out[] = [
                'user_id' => is_numeric($row->user_id) ? (int) $row->user_id : 0,
                'name' => trim((is_scalar($row->first_name) ? (string) $row->first_name : '').' '.(is_scalar($row->last_name) ? (string) $row->last_name : '')),
                'email' => is_scalar($row->email) ? (string) $row->email : '',
                'since' => is_scalar($row->created_at) ? (string) $row->created_at : '',
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $also  recipients beyond the current holders
     * @return array{mailed: list<string>, mail_failed: list<string>}
     */
    private function notify(string $action, string $account, array $also): array
    {
        $holders = array_values(array_filter(array_map(fn (array $h): string => $h['email'], $this->holders()), fn (string $e): bool => $e !== ''));
        $recipients = array_values(array_unique(array_filter(array_merge($holders, $also), fn (string $e): bool => $e !== '')));
        $storefrontId = DB::table('storefronts')->orderBy('id')->value('id');
        $mailed = [];
        $failed = [];
        foreach ($recipients as $to) {
            try {
                StorefrontMailer::send(
                    is_numeric($storefrontId) ? (int) $storefrontId : 0,
                    $to,
                    new DeveloperRoleNotice($action, $account, $holders, now()->toDateTimeString().' '.now()->getTimezone()->getName()),
                );
                $mailed[] = $to;
            } catch (Throwable $e) {
                // The class only: a transport's message can quote the mailbox it could not open.
                Log::warning('developer role: the notice could not be sent.', ['action' => $action, 'exception' => $e::class]);
                $failed[] = $to;
            }
        }

        return ['mailed' => $mailed, 'mail_failed' => $failed];
    }

    private static function emailOf(User $user): string
    {
        $email = $user->getAttribute('email');

        return is_string($email) ? $email : '';
    }
}
