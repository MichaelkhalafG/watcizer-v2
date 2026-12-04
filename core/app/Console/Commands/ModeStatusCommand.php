<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Modes\Modes;
use Illuminate\Console\Command;

/** mode:status - which modes are on, since when, by whom and why (2026-12-04). Reads the state file only: no database. */
final class ModeStatusCommand extends Command
{
    protected $signature = 'mode:status';

    protected $description = 'Show which modes are on (testing, emergency, lock), since when, by whom and why';

    public function handle(): int
    {
        foreach (Modes::state() as $name => $row) {
            $this->line($row['on']
                ? sprintf('%-9s ON   since %s by %s: %s', $name, $row['at'], $row['by'], $row['reason'])
                : sprintf('%-9s off%s', $name, $row['at'] !== '' ? '  (switched off '.$row['at'].' by '.$row['by'].')' : ''));
        }
        $this->line('state file: '.Modes::file().(is_file(Modes::file()) ? '' : ' (not written yet: no mode was ever switched)'));

        return self::SUCCESS;
    }
}
