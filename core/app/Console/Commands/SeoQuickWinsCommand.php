<?php

namespace App\Console\Commands;

use App\Domain\Seo\QuickWins;
use App\Domain\Seo\SearchData;
use App\Transform\Row;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** The dashboard's Quick wins (2026-12-04): every active shop's searches at positions 8 to 20, kept for the home page. Daily. */
final class SeoQuickWinsCommand extends Command
{
    protected $signature = 'seo:quick-wins';

    protected $description = 'Ask Search Console for every active shop\'s searches at positions 8 to 20 and keep the list the dashboard home shows';

    public function handle(): int
    {
        if (! SearchData::gscConnected()) {
            $this->line('Search Console is not connected (GSC_SERVICE_ACCOUNT_JSON is empty): nothing asked, nothing changed.');

            return self::SUCCESS;
        }
        foreach (DB::table('storefronts')->where('is_active', 1)->orderBy('id')->get(['id', 'code']) as $raw) {
            $r = Row::cast($raw);
            $kept = QuickWins::refresh(Row::int($r, 'id'));
            $this->line(Row::str($r, 'code').': '.($kept === null ? 'no answer (see the log); the last list is kept' : $kept.' rows kept'));
        }

        return self::SUCCESS;
    }
}
