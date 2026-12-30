<?php

namespace App\Console\Commands;

use App\Domain\Orders\OrderFulfilment;
use App\Domain\Orders\TestOrders;
use Illuminate\Console\Command;

/**
 * Cancel the TEST orders that are done and give their stock back (30 Dec 2026, TestOrders). Runs every ten minutes from
 * routes/console.php. It reads marked orders only: a real order can never be reached from here.
 *
 *   php artisan orders:cancel-tests --all     # every open test order now, whatever its age
 */
final class OrdersCancelTestsCommand extends Command
{
    protected $signature = 'orders:cancel-tests {--all : every open test order now, whatever its age}';

    protected $description = 'Cancel finished test orders and return their stock';

    public function handle(OrderFulfilment $fulfilment): int
    {
        $done = TestOrders::cancelDue($fulfilment, (bool) $this->option('all'));
        $this->info($done === [] ? 'No test order to cancel.' : count($done).' test order(s) cancelled: '.implode(', ', $done));

        return self::SUCCESS;
    }
}
