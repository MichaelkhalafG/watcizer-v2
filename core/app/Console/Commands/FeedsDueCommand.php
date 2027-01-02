<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\AdCatalog\AdCatalogBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Every minute: builds the Meta and Google files that the Ad catalog page asked for, and those a campaign's start or end
 * made old (their prices changed at that second). Nothing due = two small reads per shop.
 */
final class FeedsDueCommand extends Command
{
    protected $signature = 'feeds:due';

    protected $description = 'Build the ad catalogue files that were asked for, or whose campaign prices changed';

    public function handle(AdCatalogBuilder $builder): int
    {
        $failed = false;
        foreach ($builder->due() as $line) {
            $failed = $failed || str_contains($line, 'FAILED');
            $this->line($line);
            Log::channel('scheduled')->info('feeds:due '.$line);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
