<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Modes\Modes;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * mode:off <name> - switch a mode off from the server's shell (2026-12-04). THE WAY BACK IN: `mode:off lock` always
 * reopens the dashboard, whoever switched it on and whatever the database or the mail is doing.
 */
final class ModeOffCommand extends Command
{
    protected $signature = 'mode:off {name : testing, emergency or lock} {--reason= : why (optional)}';

    protected $description = 'Switch a mode off (testing, emergency, lock); logged and e-mailed to the developer accounts';

    public function handle(): int
    {
        $name = $this->argument('name');
        $reason = $this->option('reason');
        try {
            $result = Modes::switch(is_string($name) ? $name : '', false, is_string($reason) ? $reason : '');
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }
        $name = is_string($name) ? $name : '';
        $this->info($result['changed'] ? "{$name} mode is off." : "{$name} mode was already off: nothing written, no e-mail sent.");
        ModeOnCommand::reportMail($this, $result);

        return self::SUCCESS;
    }
}
