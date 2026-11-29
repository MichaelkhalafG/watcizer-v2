<?php

namespace App\Console\Commands;

use App\Domain\Analytics\TikTokEvents;
use Illuminate\Console\Command;

/**
 * tiktok:drain — send the TikTok Events API events that are due (2026-11-28). Every minute from routes/console.php:
 * the ONLY send path (a request only queues), and the retry path for an event TikTok did not accept. Each row is
 * claimed before it is sent, so an overlapping tick can never send it twice. With no shop set up (no token and pixel pair) it does nothing.
 */
final class TikTokDrainCommand extends Command
{
    protected $signature = 'tiktok:drain';

    protected $description = 'Send pending TikTok Events API events (every shop with a pixel and a token)';

    public function handle(TikTokEvents $tiktok): int
    {
        if (! TikTokEvents::enabled()) {
            return self::SUCCESS;
        }
        $r = $tiktok->drain();
        if ($r['sent'] + $r['not_sent'] > 0) {
            $this->line("tiktok:drain — sent {$r['sent']}, not accepted {$r['not_sent']} (see tiktok:check).");
        }

        return self::SUCCESS;
    }
}
