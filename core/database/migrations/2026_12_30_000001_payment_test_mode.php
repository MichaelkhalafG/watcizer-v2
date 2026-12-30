<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * THE PROVIDER AN ORDER WAS SENT TO, AND THE TEST MODE OF A PAYMENT CONTRACT (release F, 30 Dec 2026). Additive.
 *
 *  • orders.payment_started_provider / payment_started_method: the contract and the method whose payment page was opened
 *    for the order (PaymentInitiator). NULL on every order placed before, and on an order that never opened one.
 *  • orders.payment_test_by: the dashboard user who placed the order through a contract in TEST mode. NULL = a real order.
 *  • storefront_payment_providers.is_test: the contract's test switch. 0 on every contract that exists.
 *  • payment_test_passes: the short-lived passes that let one signed-in dashboard user see test methods in one browser.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('storefront_payment_providers', 'is_test') or Schema::table('storefront_payment_providers', function (Blueprint $t): void {
            $t->boolean('is_test')->default(false)->after('is_enabled');
        });
        Schema::hasColumn('orders', 'payment_started_provider') or Schema::table('orders', function (Blueprint $t): void {
            $t->string('payment_started_provider', 32)->nullable();
            $t->string('payment_started_method', 32)->nullable();
            $t->unsignedBigInteger('payment_test_by')->nullable();
            $t->index('payment_test_by', 'orders_payment_test_by_index');
        });
        Schema::hasTable('payment_test_passes') or Schema::create('payment_test_passes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->unsignedBigInteger('user_id');
            $t->char('token_hash', 64)->unique('payment_test_passes_token_unique');   // never the token itself
            $t->char('browser_hash', 64)->nullable();                                 // set by the first browser that uses it
            $t->dateTime('expires_at');
            $t->dateTime('claimed_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index('user_id', 'payment_test_passes_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_test_passes');
        Schema::table('orders', function (Blueprint $t): void {
            $t->dropIndex('orders_payment_test_by_index');
            $t->dropColumn(['payment_started_provider', 'payment_started_method', 'payment_test_by']);
        });
        Schema::table('storefront_payment_providers', function (Blueprint $t): void {
            $t->dropColumn('is_test');
        });
    }
};
