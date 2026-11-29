<?php

namespace App\Console\Commands;

use App\Domain\Analytics\TikTokEvents;
use App\Support\Coerce;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * tiktok:check — is the TikTok Events API set up right? (2026-11-28, the twin of meta:capi-check; per shop since 2026-11-29)
 *
 *   1. CONFIG  the shop's token and pixel present (the token is never printed: its length and a fingerprint are, so a
 *              rotation can be seen to have landed); the test event code present or not;
 *   2. CHARS   every character of the token that is not A–Z, a–z, 0–9 (a look-alike letter pasted through a chat);
 *   3. SHOP    one line per OTHER shop: on (its pixel) or off;
 *   4. EVENTS  with --send-test: ONE CompletePayment to Events Manager → Test events, to the shop's pixel. Refused unless
 *              TIKTOK_EVENTS_TEST_EVENT_CODE is set, so this can never put a fake sale in the shop's statistics.
 * Plus the outbox (every shop's rows): what is waiting, pending, sent or failed, a plain FAILED line when events were
 * refused for good, and the last error.
 *
 *   php artisan tiktok:check                      # Watchizer: config, characters, outbox
 *   php artisan tiktok:check --shop=brandfashion  # the same for Brand Fashion
 *   php artisan tiktok:check --send-test          # … and one test event
 */
final class TikTokCheckCommand extends Command
{
    protected $signature = 'tiktok:check {--shop=watchizer : the shop whose pixel and token are checked} {--send-test : also send one CompletePayment with the test event code}';

    protected $description = 'Check a shop\'s TikTok Events API token, pixel and the outbox (never prints the token)';

    public function handle(TikTokEvents $tiktok): int
    {
        $shop = Coerce::str($this->option('shop')) ?: TikTokEvents::PRIMARY;
        if (! in_array($shop, TikTokEvents::codes(), true)) {
            $this->error('CONFIG  NO SUCH SHOP — '.$shop.' is not one of: '.implode(', ', TikTokEvents::codes()));

            return self::FAILURE;
        }
        $test = trim(Coerce::str(config()->array('services.tiktok_events')['test_event_code'] ?? ''));
        $pair = TikTokEvents::pair($shop);
        if ($pair === null) {
            $this->error(sprintf('CONFIG  OFF — %s has no TikTok token or no pixel id (%s): nothing is queued or sent for it. Set both in core/.env (set-tiktok-pixel.sh), then php artisan config:cache.', $shop, self::keys($shop)));

            return self::FAILURE;
        }
        $token = $pair['token'];
        $this->line(sprintf('CONFIG  token: %d chars, fingerprint %s · pixel %s · test code %s', mb_strlen($token), substr(hash('sha256', $token), 0, 8), $pair['pixel_id'], $test === '' ? 'none (events count as real)' : 'set (events go to Test events)'));
        $odd = [];
        foreach (mb_str_split($token) as $i => $ch) {
            if (preg_match('/^[A-Za-z0-9]$/', $ch) !== 1) {
                $odd[] = sprintf('position %d: U+%04X', $i + 1, mb_ord($ch));
            }
        }
        $this->line($odd === [] ? 'CHARS   OK — letters and digits only' : 'CHARS   CHECK — '.implode('; ', $odd));
        foreach (TikTokEvents::codes() as $other) {
            if ($other !== $shop) {
                $p = TikTokEvents::pair($other);
                $this->line('SHOP    '.$other.': '.($p === null ? 'off (no token or no pixel id)' : 'on, pixel '.$p['pixel_id']));
            }
        }

        if ((bool) $this->option('send-test')) {
            if ($test === '') {
                $this->error('EVENTS  REFUSED — set TIKTOK_EVENTS_TEST_EVENT_CODE first (Events Manager → the pixel → Test events), so the test never counts as a sale.');

                return self::FAILURE;
            }
            $domain = Coerce::str(DB::table('storefronts')->where('code', $shop)->value('domain')) ?: 'watchizereg.com';
            $r = $tiktok->send([
                'event' => 'CompletePayment',
                'event_time' => now()->getTimestamp(),
                'event_id' => 'tiktok-check-'.now()->getTimestamp(),
                'user' => ['ip' => '127.0.0.1', 'user_agent' => 'tiktok:check'],
                'properties' => ['currency' => 'EGP', 'value' => 1.0, 'content_type' => 'product', 'contents' => [['content_id' => 'tiktok-check', 'quantity' => 1, 'price' => 1.0]]],
                'page' => ['url' => 'https://'.$domain.'/'],
            ], $shop);
            $this->line($r['ok'] ? 'EVENTS  OK — TikTok accepted the test event: look in Events Manager → Test events' : 'EVENTS  FAIL — '.($r['error'] ?? 'unknown'));
            if (! $r['ok']) {
                return self::FAILURE;
            }
        }

        $counts = DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $this->line('OUTBOX  '.($counts->isEmpty() ? 'empty' : $counts->map(fn (mixed $n, mixed $s): string => Coerce::str($s).' '.Coerce::int($n))->implode(', ')));
        $failed = Coerce::int($counts['failed'] ?? 0);
        if ($failed > 0) {
            $newest = DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->where('status', 'failed')->max('processed_at');
            $this->line(sprintf('FAILED  %d event(s) were refused by TikTok and are NOT sent again (the newest at %s UTC). Read LAST ERROR below: fix the token or the pixel id it names, then decide about these rows — nothing resends them by itself.', $failed, Coerce::str($newest) ?: 'an unknown time'));
        }
        $last = DB::table('integration_outbox')->where('channel', TikTokEvents::CHANNEL)->whereNotNull('last_error')->orderByDesc('id')->value('last_error');
        if (is_string($last)) {
            $this->line('LAST ERROR  '.$last);
        }

        return self::SUCCESS;
    }

    /** the two .env lines of a shop, for the OFF sentence */
    private static function keys(string $shop): string
    {
        $mid = $shop === TikTokEvents::PRIMARY ? '' : strtoupper($shop).'_';

        return 'TIKTOK_EVENTS_'.$mid.'TOKEN, TIKTOK_EVENTS_'.$mid.'PIXEL_ID';
    }
}
