<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Modes\Modes;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * mode:on <name> --reason="..." - switch Testing, Emergency or Lock Mode on from the server's shell (2026-12-04,
 * App\Domain\Modes\Modes). The same switch as the dashboard's Modes page: logged and e-mailed to the developer
 * accounts. The deploy and undo scripts switch Testing Mode on with it. Needs no database to take effect.
 */
final class ModeOnCommand extends Command
{
    protected $signature = 'mode:on {name : testing, emergency or lock} {--reason= : why (required)}';

    protected $description = 'Switch a mode on (testing, emergency, lock); logged and e-mailed to the developer accounts';

    public function handle(): int
    {
        $name = $this->argument('name');
        $reason = $this->option('reason');
        try {
            $result = Modes::switch(is_string($name) ? $name : '', true, is_string($reason) ? $reason : '');
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage().'. Example: php artisan mode:on testing --reason="deploy"');

            return self::INVALID;
        }
        $name = is_string($name) ? $name : '';
        $this->info($result['changed'] ? "{$name} mode is ON." : "{$name} mode was already on: nothing written, no e-mail sent.");
        self::reportMail($this, $result);

        return self::SUCCESS;
    }

    /** @param  array{changed: bool, mailed: list<string>, mail_failed: list<string>}  $result */
    public static function reportMail(Command $command, array $result): void
    {
        if ($result['mailed'] !== []) {
            $command->line('e-mailed: '.implode(', ', $result['mailed']));
        }
        if ($result['mail_failed'] !== []) {
            $command->warn('the e-mail FAILED for: '.implode(', ', $result['mail_failed']).' (the switch stands; see the log)');
        }
    }
}
