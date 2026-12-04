<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A PAYMENT THAT COULD NOT BE STARTED LEAVES A ROW (2026-12-04; App\Domain\Payment\StartFailure).
 *
 * Until now a refused start cancelled the order and wrote nothing: no attempt, no log line. Production lost its
 * Paymob payments for four days with no record of what Paymob had answered. One nullable column, nothing existing
 * changes: `payment_statuses.detail` holds the reason of an attempt whose outcome is `start_failed` (the provider's
 * HTTP status and its error code or message, with no secret and no customer data). Undo: down() drops the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_statuses', 'detail')) {
            Schema::table('payment_statuses', function (Blueprint $t): void {
                $t->string('detail', 500)->nullable()->after('outcome');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_statuses', 'detail')) {
            Schema::table('payment_statuses', function (Blueprint $t): void {
                $t->dropColumn('detail');
            });
        }
    }
};
