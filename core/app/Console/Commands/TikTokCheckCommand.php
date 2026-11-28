<?php

namespace App\Console\Commands;

use App\Domain\Analytics\TikTokEvents;
use App\Support\Coerce;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * tiktok:check — is the TikTok Events API set up right? (2026-11-28, the twin of meta:capi-check)
 *
 *   1. CONFIG  token and pixel present (the token is never printed: its length and a fingerprint are, so a rotation can
 *              be seen to have landed); the test event code present or not;
 *   2. CHARS   every character of the token that is not A–Z, a–z, 0–9 (a look-alike letter pasted through a chat);
 *   3. EVENTS  with --send-test: ONE CompletePayment to Events Manager → Test events. Refused unless
 *              TIKTOK_EVENTS_TEST_EVENT_CODE is set, so this can never put a fake sale in the shop's statistics.
 * Plus the outbox: what is waiting, pending, sent or failed, and the last error.
 *
 *   php artisan tiktok:check              # config, characters, outbox
 *   php artisan tiktok:check --send-test  # … and one test event
 */
final class TikTokCheckCommand extends Command
{
    protected $signature = 'tiktok:check {--send-test : also send one CompletePayment with the test event code}';

    protected $description = 'Check the TikTok Events API token, pixel and outbox (never prints the token)';

    public function handle(TikTokEvents $tiktok): int
    {
        $cfg = config()->array('services.tiktok_events');
        $token = trim(Coerce::str($cfg['token'] ?? ''));
        $pixel = trim(Coerce::str($cfg['pixel_id'] ?? ''));
        $test = trim(Coerce::str($cfg['test_event_code'] ?? ''));
        if (! TikTokEvents::enabled()) {
            $this->error('CONFIG  OFF — TIKTOK_EVENTS_TOKEN or TIKTOK_EVENTS_PIXEL_ID is empty: nothing is queued or sent. Set the token in core/.env, then php artisan config:cache.');

            return self::FAILURE;
        }
        $this->line(sprintf('CONFIG  token: %d chars, fingerprint %s · pixel %s · test code %s', mb_strlen($token), substr(hash('sha256', $token), 0, 8), $pixel, $test === '' ? 'none (events count as real)' : 'set (events go to Test events)'));
        $odd = [];
        foreach (mb_str_split($token) as $i => $ch) {
            if (preg_match('/^[A-Za-z0-9]$/', $ch) !== 1) {
                $odd[] = sprintf('position %d: U+%04X', $i + 1, mb_ord($ch));
            }
        }
        $this->line($odd === [] ? 'CHARS   OK — letters and digits only' : 'CHARS   CHECK — '.implode('; ', $odd));

        if ((bool) $this->option('send-test')) {
            if ($test === '') {
                $this->error('EVENTS  REFUSED — set TIKTOK_EVENTS_TEST_EVENT_CODE first (Events Manager → the pixel → Test events), so the test never counts as a sale.');

                return self::FAILURE;
            }
            $r = $tiktok->send([
                'event' => 'CompletePayment',
                'event_time' => now()->getTimestamp(),
                'event_id' => 'tiktok-check-'.now()->getTimestamp(),
                'user' => ['ip' => '127.0.0.1', 'user_agent' => 'tiktok:check'],
                'properties' => ['currency' => 'EGP', 'value' => 1.0, 'content_type' => 'product', 'contents' => [['content_id' => 'tiktok-check', 'quantity' => 1, 'price' => 1.0]]],
                'page' => ['url' => 'https://watchizereg.com/'],
            ]);
            $this->line($r['ok'] ? 'EVENTS  OK — TikTok accepted the test event: look in Events Manager → Test events' : 'EVENTS  FAIL — '.($r['error'] ?? 'unknown'));
            if (! $r['ok']) {
                return self::FAILURE;
            }
        }

        $counts = DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $this->line('OUTBOX  '.($counts->isEmpty() ? 'empty' : $counts->map(fn (mixed $n, mixed $s): string => Coerce::str($s).' '.Coerce::int($n))->implode(', ')));
        $last = DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->whereNotNull('last_error')->orderByDesc('id')->value('last_error');
        if (is_string($last)) {
            $this->line('LAST ERROR  '.$last);
        }

        return self::SUCCESS;
    }
}
