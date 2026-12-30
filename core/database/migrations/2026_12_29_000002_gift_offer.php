<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * THE GIFT OFFER (release 29 Dec 2026, part C): buy a watch above a price, choose one free perfume. Three new tables,
 * nothing existing changed. The gift itself is an ordinary `order_items` row (is_reward = 1, price 0, no promotion
 * rule), so an order keeps its gift line even if these tables are dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        // one offer per shop
        Schema::hasTable('storefront_gift_offers') or Schema::create('storefront_gift_offers', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->boolean('is_active')->default(false);
            $t->dateTime('starts_at')->nullable();
            $t->dateTime('ends_at')->nullable();
            $t->decimal('threshold', 12, 2)->default(3000);
            $t->string('stock_mode', 8)->default('both');            // both | express
            $t->text('product_ids')->nullable();                     // the perfumes offered, in the team's order (JSON)
            $t->string('badge_en', 60)->nullable();
            $t->string('badge_ar', 60)->nullable();
            $t->string('title_en', 120)->nullable();
            $t->string('title_ar', 120)->nullable();
            $t->string('policy_en', 255)->nullable();
            $t->string('policy_ar', 255)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique('storefront_id', 'gift_offer_shop_unique');
        });
        // the cart's memory of the perfume chosen: one per cart
        Schema::hasTable('storefront_gift_choices') or Schema::create('storefront_gift_choices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('cart_id');
            $t->unsignedBigInteger('product_id');
            $t->timestamp('created_at')->nullable();
            $t->unique('cart_id', 'gift_choice_cart_unique');
        });
        // which watch line earned the order's gift line
        Schema::hasTable('order_gifts') or Schema::create('order_gifts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('gift_item_id');
            $t->unsignedBigInteger('watch_item_id')->nullable();
            $t->decimal('watch_price', 12, 2);                       // the watch's final unit price, after every discount
            $t->decimal('threshold', 12, 2);                         // the offer's threshold at that moment
            $t->timestamp('created_at')->nullable();
            $t->unique('order_id', 'order_gift_order_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_gifts');
        Schema::dropIfExists('storefront_gift_choices');
        Schema::dropIfExists('storefront_gift_offers');
    }
};
