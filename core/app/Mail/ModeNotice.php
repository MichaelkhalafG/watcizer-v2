<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;

/**
 * "A mode was switched on / off" (2026-12-04; App\Domain\Modes\Modes). Sent to every account that holds the developer
 * role on every switch, from the dashboard or from the server's shell. Internal, plain words, no link to click.
 */
final class ModeNotice extends Mailable
{
    /** @param  list<string>  $onNow  the modes that are on after the switch */
    public function __construct(
        private readonly string $mode,
        private readonly bool $on,
        private readonly string $reason,
        private readonly string $by,
        private readonly string $when,
        private readonly array $onNow,
    ) {}

    public function build(): self
    {
        $p = '<p style="font-family:Segoe UI,Arial,sans-serif;font-size:14px;line-height:1.6">';
        $name = ucfirst($this->mode).' Mode';
        $did = $name.' was switched '.($this->on ? 'ON' : 'OFF').' by '.e($this->by).'.';
        $now = $this->onNow === []
            ? 'No mode is on now.'
            : 'On now: '.e(implode(', ', $this->onNow)).'.';

        return $this->subject('[Dashboard] '.$name.' '.($this->on ? 'ON' : 'off'))
            ->html($p.$did.'</p>'
                .$p.'When: '.e($this->when).'.'.($this->reason !== '' ? ' Reason: '.e($this->reason) : '').'</p>'
                .$p.$now.'</p>'
                .$p.'If you did not expect this, run on the server: php artisan mode:status &nbsp; and &nbsp; php artisan mode:off '.e($this->mode).'</p>');
    }
}
