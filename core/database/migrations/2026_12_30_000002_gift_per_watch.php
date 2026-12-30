<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ONE GIFT PER ELIGIBLE WATCH (30 Dec 2026). An order may carry several gifts, each tied to its own watch unit:
 *
 *  • `order_gifts` gains the unit of the watch line, and when the gift came back. Its rule "one row per order" becomes
 *    "one row per gift line"; no row is changed.
 *  • one new table: the perfume a cart chose for each watch unit. `storefront_gift_choices` (one per cart) stays, and is
 *    still read for a cart that chose before this release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('order_gifts', 'watch_unit') or Schema::table('order_gifts', function (Blueprint $t): void {
            $t->unsignedSmallInteger('watch_unit')->default(1);      // which unit of that watch line: 1, 2, 3
            $t->dateTime('returned_at')->nullable();                 // the perfume is back on the shelf
            $t->unsignedBigInteger('returned_by')->nullable();
        });
        // each on its own: an undo that found an order with two gifts leaves the plain index behind
        Schema::hasIndex('order_gifts', 'order_gift_item_unique') or Schema::table('order_gifts', function (Blueprint $t): void {
            $t->unique('gift_item_id', 'order_gift_item_unique');
        });
        Schema::hasIndex('order_gifts', 'order_gift_order_index') or Schema::table('order_gifts', function (Blueprint $t): void {
            $t->index('order_id', 'order_gift_order_index');
        });
        ! Schema::hasIndex('order_gifts', 'order_gift_order_unique') or Schema::table('order_gifts', function (Blueprint $t): void {
            $t->dropUnique('order_gift_order_unique');
        });
        Schema::hasTable('storefront_gift_unit_choices') or Schema::create('storefront_gift_unit_choices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('cart_id');
            $t->unsignedBigInteger('cart_item_id');
            $t->unsignedSmallInteger('unit');
            $t->unsignedBigInteger('product_id');
            $t->timestamp('created_at')->nullable();
            $t->unique(['cart_item_id', 'unit'], 'gift_unit_choice_unique');
            $t->index('cart_id', 'gift_unit_choice_cart');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_gift_unit_choices');
        Schema::table('order_gifts', function (Blueprint $t): void {
            $t->dropUnique('order_gift_item_unique');
            $t->dropColumn(['watch_unit', 'returned_at', 'returned_by']);
        });
    }
};
