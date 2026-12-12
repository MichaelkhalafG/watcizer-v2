<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A BRAND SWITCHED OFF ON ONE SHOP (Michael, 12 Dec 2026; App\Storefront\BrandsOff).
 *
 * One row = that brand is not shown on that shop: none of its products in any list, its product pages and brand pages
 * answer 404, its logo and its banners are gone, it leaves the shop's sitemaps and feeds. No row = shown, which is
 * every brand on every shop the moment this table is created - nothing changes on deploy. The other shop is never
 * read. Who switched it and when is kept on the row; every change (both ways) is in the activity log.
 * Undo: down() drops the table - every brand is shown again on both shops.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('storefront_brands_off')) {
            return;
        }
        Schema::create('storefront_brands_off', function (Blueprint $t): void {
            $t->unsignedBigInteger('storefront_id');
            $t->unsignedBigInteger('brand_id');
            $t->unsignedBigInteger('switched_off_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->primary(['storefront_id', 'brand_id']);
            $t->index('brand_id', 'sbo_brand_idx');
            $t->foreign('storefront_id', 'sbo_storefront_fk')->references('id')->on('storefronts')->cascadeOnDelete();
            $t->foreign('brand_id', 'sbo_brand_fk')->references('id')->on('catalog_brands')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_brands_off');
    }
};
