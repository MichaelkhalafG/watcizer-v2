<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * PRODUCT GROUPS (2 Jan 2027, App\Storefront\ProductGroups). Every colour or size is a normal product; a group links
 * them and has one page and one card of its own. Written only by the dashboard's Variants page (ProductGroupWriter).
 *
 * No foreign key to `catalog_products`, on purpose, as in the campaigns' tables: that table is transform output and these
 * are preserved. A product that is gone is not shown, and a purge takes it out of its group (ProductTrash).
 * Undo: the old code does not read these tables, so they may stay; down() drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('catalog_product_groups') or Schema::create('catalog_product_groups', function (Blueprint $t): void {
            $t->id();
            $t->boolean('by_color')->default(false);
            $t->boolean('by_size')->default(false);
            $t->boolean('by_other')->default(false);
            $t->string('other_name_ar', 60)->nullable();
            $t->string('other_name_en', 60)->nullable();
            $t->string('title_ar', 191);
            $t->string('title_en', 191);
            $t->text('description_ar')->nullable();
            $t->text('description_en')->nullable();
            $t->string('image_path', 255)->nullable();                 // one of its products' photos
            $t->unsignedBigInteger('default_product_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::hasTable('catalog_product_group_members') or Schema::create('catalog_product_group_members', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('group_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedInteger('position')->default(0);
            $t->unsignedBigInteger('color_id')->nullable();
            $t->unsignedBigInteger('size_id')->nullable();
            $t->string('other_ar', 60)->nullable();
            $t->string('other_en', 60)->nullable();
            $t->timestamps();
            $t->unique('product_id', 'cpgm_product_unique');            // a product is in ONE group
            $t->index(['group_id', 'position'], 'cpgm_group_position_idx');
            $t->foreign('group_id', 'cpgm_group_fk')->references('id')->on('catalog_product_groups')->cascadeOnDelete();
        });
        Schema::hasTable('storefront_product_groups') or Schema::create('storefront_product_groups', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('group_id');
            $t->unsignedBigInteger('storefront_id');
            $t->boolean('is_visible')->default(true);
            $t->string('slug', 191);
            $t->string('meta_title_ar', 191)->nullable();
            $t->string('meta_title_en', 191)->nullable();
            $t->string('meta_description_ar', 255)->nullable();
            $t->string('meta_description_en', 255)->nullable();
            $t->timestamps();
            $t->unique(['group_id', 'storefront_id'], 'spg_group_shop_unique');
            $t->unique(['storefront_id', 'slug'], 'spg_shop_slug_unique');
            $t->foreign('group_id', 'spg_group_fk')->references('id')->on('catalog_product_groups')->cascadeOnDelete();
            $t->foreign('storefront_id', 'spg_storefront_fk')->references('id')->on('storefronts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_product_groups');
        Schema::dropIfExists('catalog_product_group_members');
        Schema::dropIfExists('catalog_product_groups');
    }
};
