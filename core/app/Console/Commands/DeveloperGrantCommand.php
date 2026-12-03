<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Access\DeveloperRole;
use App\Domain\Access\Role;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * developer:grant <email> - the ONLY way the developer role is granted (2026-12-03, App\Domain\Access\DeveloperRole).
 *
 * The account must exist; this never creates one. The grant covers every storefront. It is written to the activity log
 * and e-mailed to every account that holds the role. A failed e-mail is reported and does not undo the grant.
 */
final class DeveloperGrantCommand extends Command
{
    protected $signature = 'developer:grant {email : the EXISTING account that gets the developer role}';

    protected $description = 'Grant the developer role (server only; logged and e-mailed to the developer accounts)';

    public function handle(DeveloperRole $developers): int
    {
        $email = $this->argument('email');
        $user = is_string($email) && $email !== '' ? User::query()->where('email', $email)->first() : null;
        if (! $user instanceof User) {
            $this->error('No account with email ['.(is_string($email) ? $email : '').']. This command never creates users - the account must exist first.');

            return self::INVALID;
        }

        $result = $developers->grant($user);
        if (! $result['changed']) {
            $this->info("{$user->email} already holds the developer role: nothing written, no e-mail sent.");

            return self::SUCCESS;
        }

        $this->info("granted developer to {$user->email} on ALL storefronts.");
        $this->line('abilities: '.implode(', ', Role::Developer->abilities()));
        DeveloperRevokeCommand::reportMail($this, $result);

        return self::SUCCESS;
    }
}
