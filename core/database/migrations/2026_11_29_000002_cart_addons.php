<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * CART ADD-ONS (the Christmas release, 2026-11-29; App\Domain\Addons\CartAddons). Three new tables, nothing existing
 * changes:
 *   storefront_addons          per shop: what the team offers in the cart for a fixed price, once per order (gift wrapping
 *                              first): name and short line in both languages, an image, the price, on/off, the order
 *   storefront_addon_choices   which add-ons a cart has ticked (the cart remembers them across pages and sessions)
 *   order_addons               what an order was charged for: each chosen add-on's name and price AS THEY WERE at the
 *                              order, so a later edit or removal of the add-on never rewrites an old order
 * `orders` is not altered: an order's total (`total_price_for_order`) includes its add-ons, and OrderTotals reads the
 * lines from order_addons. The deploy creates no add-on: the team adds gift wrapping on the Cart add-ons page.
 * Authored by the dashboard, the shoppers and the checkout, so none is in the drop list (AGENTS §2.20).
 * Undo: down() drops them (the deploy's undo runs it as SQL: migrate:rollback is refused in every environment).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('storefront_addons') or Schema::create('storefront_addons', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->string('name_en', 80);
            $t->string('name_ar', 80);
            $t->string('line_en', 160)->nullable();
            $t->string('line_ar', 160)->nullable();
            $t->string('image_path', 255)->nullable();
            $t->decimal('price', 10, 2);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort_order')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->index(['storefront_id', 'is_active', 'sort_order'], 'storefront_addons_shop_active_idx');
        });

        Schema::hasTable('storefront_addon_choices') or Schema::create('storefront_addon_choices', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('cart_id');
            $t->unsignedBigInteger('addon_id');
            $t->timestamp('created_at')->nullable();
            $t->unique(['cart_id', 'addon_id'], 'storefront_addon_choices_cart_addon_unique');
            $t->index('addon_id', 'storefront_addon_choices_addon_idx');
        });

        Schema::hasTable('order_addons') or Schema::create('order_addons', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('addon_id')->nullable();
            $t->string('name_en', 80);
            $t->string('name_ar', 80);
            $t->decimal('price', 10, 2);
            $t->timestamp('created_at')->nullable();
            $t->index('order_id', 'order_addons_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_addons');
        Schema::dropIfExists('storefront_addon_choices');
        Schema::dropIfExists('storefront_addons');
    }
};
