<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;

/**
 * "The developer role was granted / revoked" (2026-12-03; App\Domain\Access\DeveloperRole). Sent to every account that
 * holds the role, and to the account it was taken from: the role opens the payment contracts, so a change nobody
 * expected must reach the people who can undo it. Internal, plain words, no link to click.
 */
final class DeveloperRoleNotice extends Mailable
{
    /** @param  list<string>  $holders  the e-mails that hold the role after the change */
    public function __construct(
        private readonly string $action,
        private readonly string $account,
        private readonly array $holders,
        private readonly string $when,
    ) {}

    public function build(): self
    {
        $p = '<p style="font-family:Segoe UI,Arial,sans-serif;font-size:14px;line-height:1.6">';
        $did = $this->action === 'granted'
            ? 'The developer role was GRANTED to '.e($this->account).'.'
            : 'The developer role was REVOKED from '.e($this->account).'.';
        $now = $this->holders === []
            ? 'Nobody holds the developer role now.'
            : 'It is now held by: '.e(implode(', ', $this->holders)).'.';

        return $this->subject('[Dashboard] Developer role '.$this->action.': '.$this->account)
            ->html($p.$did.'</p>'
                .$p.'When: '.e($this->when).'. How: an artisan command on the server (developer:grant / developer:revoke); '
                .'the dashboard and the API cannot change this role.</p>'
                .$p.$now.'</p>'
                .$p.'If you did not expect this, run on the server: php artisan developer:list</p>');
    }
}
