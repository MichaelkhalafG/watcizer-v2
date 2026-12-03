<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Access\DeveloperRole;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * developer:revoke <email> - the ONLY way the developer role is removed (2026-12-03, App\Domain\Access\DeveloperRole).
 *
 * Written to the activity log and e-mailed to every account that still holds the role and to the account it was taken
 * from. Removing the last developer is allowed and said aloud: developer:grant from this same shell brings one back.
 */
final class DeveloperRevokeCommand extends Command
{
    protected $signature = 'developer:revoke {email : the account that loses the developer role}';

    protected $description = 'Revoke the developer role (server only; logged and e-mailed to the developer accounts)';

    public function handle(DeveloperRole $developers): int
    {
        $email = $this->argument('email');
        $user = is_string($email) && $email !== '' ? User::query()->where('email', $email)->first() : null;
        if (! $user instanceof User) {
            $this->error('No account with email ['.(is_string($email) ? $email : '').'].');

            return self::INVALID;
        }

        $result = $developers->revoke($user);
        if (! $result['changed']) {
            $this->warn("nothing to revoke: {$user->email} does not hold the developer role.");

            return self::SUCCESS;
        }

        $this->info("revoked developer from {$user->email}. Its other roles, if any, are as they were.");
        self::reportMail($this, $result);
        if ($developers->holders() === []) {
            $this->warn('Nobody holds the developer role now: the Storefronts, Seasons and Payment methods pages are closed to everyone until developer:grant.');
        }

        return self::SUCCESS;
    }

    /** @param  array{changed: bool, mailed: list<string>, mail_failed: list<string>}  $result */
    public static function reportMail(Command $command, array $result): void
    {
        if ($result['mailed'] !== []) {
            $command->line('e-mailed: '.implode(', ', $result['mailed']));
        }
        if ($result['mail_failed'] !== []) {
            $command->warn('the e-mail could NOT be sent to: '.implode(', ', $result['mail_failed']).' (the change stands; it is in the activity log).');
        }
    }
}
