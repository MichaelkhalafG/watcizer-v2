<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * THE GIFT GUIDE (the Christmas release, 2026-11-29; App\Domain\Gifts\GiftGuide). Two new tables, nothing existing
 * changes:
 *   storefront_gift_tiles   per shop: the gift guide's tiles (a title in both languages, a picture, a link, the order,
 *                           on/off). `seeded_key` names a tile the deploy's data step created (`gifts:default-tiles`),
 *                           so its undo removes exactly those; a tile the team adds has none.
 *   storefront_gift_picks   per shop: the products that carry the "Gift pick" tag and the product page's badge, in the
 *                           team's order.
 * Both are read by the shops only while a season is on. Authored by the dashboard, so neither is in the drop list
 * (AGENTS §2.20). Undo: down() drops them (the deploy's undo runs it as SQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('storefront_gift_tiles') or Schema::create('storefront_gift_tiles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->string('title_en', 60);
            $t->string('title_ar', 60);
            $t->string('image_path', 255)->nullable();
            $t->string('link', 255);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort_order')->default(1);
            $t->string('seeded_key', 40)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->index(['storefront_id', 'is_active', 'sort_order'], 'storefront_gift_tiles_shop_idx');
            $t->unique(['storefront_id', 'seeded_key'], 'storefront_gift_tiles_seeded_unique');
        });

        Schema::hasTable('storefront_gift_picks') or Schema::create('storefront_gift_picks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedInteger('sort_order')->default(1);
            $t->timestamp('created_at')->nullable();
            $t->unique(['storefront_id', 'product_id'], 'storefront_gift_picks_shop_product_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_gift_picks');
        Schema::dropIfExists('storefront_gift_tiles');
    }
};
