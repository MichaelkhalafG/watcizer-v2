<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Access\DeveloperRole;
use Illuminate\Console\Command;

/**
 * developer:list - who holds the developer role, and since when (2026-12-03). Reads only: nothing is written, logged or
 * e-mailed, so the deploy script and a person checking after a notice can run it as often as they like.
 */
final class DeveloperListCommand extends Command
{
    protected $signature = 'developer:list';

    protected $description = 'List the accounts that hold the developer role';

    public function handle(DeveloperRole $developers): int
    {
        $holders = $developers->holders();
        if ($holders === []) {
            $this->warn('Nobody holds the developer role. Grant it with: php artisan developer:grant <email>');

            return self::SUCCESS;
        }

        $this->table(['user', 'name', 'email', 'since'], array_map(
            fn (array $h): array => [$h['user_id'], $h['name'], $h['email'], $h['since']],
            $holders,
        ));

        return self::SUCCESS;
    }
}
