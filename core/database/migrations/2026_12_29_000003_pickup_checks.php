<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PICKUPS AWAITING CONFIRMATION (release 29 Dec 2026, part D). One new table: the confirmation state of each NEW
 * pay-at-the-store pickup. A reservation made before the release has no row here, so nothing ever cancels it by itself. Additive: no existing table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('pickup_checks') or Schema::create('pickup_checks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('storefront_id');
            $t->string('state', 12)->default('awaiting');       // awaiting | confirmed | cancelled | expired
            $t->dateTime('confirm_by');
            $t->dateTime('confirmed_at')->nullable();
            $t->unsignedBigInteger('confirmed_by')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->string('phone_key', 20);
            $t->char('ip_hash', 64)->nullable();                // keyed hashes, never the address or the device id itself
            $t->char('device_hash', 64)->nullable();
            $t->unsignedInteger('fill_seconds')->nullable();
            $t->string('reasons', 255)->default('[]');          // why it looks suspicious (JSON codes)
            $t->timestamp('created_at')->nullable();
            $t->unique('order_id', 'pickup_checks_order_unique');
            $t->index(['state', 'confirm_by'], 'pickup_checks_due');
            $t->index(['storefront_id', 'ip_hash', 'created_at'], 'pickup_checks_ip');
            $t->index(['storefront_id', 'device_hash', 'created_at'], 'pickup_checks_device');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pickup_checks');
    }
};
