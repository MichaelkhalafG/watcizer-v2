<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * THE AD CATALOG (2 Jan 2027, App\Domain\AdCatalog): what goes to Meta's and Google's product catalogues, decided on the
 * dashboard per shop. Four new tables, empty at first: an empty one changes nothing in the two files.
 *
 * No foreign key to `catalog_products`, as in the campaigns' tables (transform output). Undo: the old code does not read them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('storefront_ad_catalog_items') or Schema::create('storefront_ad_catalog_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->unsignedBigInteger('product_id');
            $t->string('choice', 3)->nullable();                       // in | out | null = by the rules
            $t->string('title', 255)->nullable();                      // the catalogue's own texts and photo: null = the product's
            $t->text('description')->nullable();
            $t->string('image_path', 255)->nullable();
            $t->string('label_3', 100)->nullable();
            $t->string('label_4', 100)->nullable();
            $t->boolean('title_flagged')->default(false);              // the edited title matches the search rule
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['storefront_id', 'product_id'], 'saci_shop_product_unique');
            $t->index('product_id', 'saci_product_idx');
            $t->foreign('storefront_id', 'saci_storefront_fk')->references('id')->on('storefronts')->cascadeOnDelete();
        });
        Schema::hasTable('storefront_ad_catalog_rules') or Schema::create('storefront_ad_catalog_rules', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->string('kind', 16);                                    // out_of_stock | brand | category | price_below | price_above
            $t->unsignedBigInteger('target_id')->nullable();
            $t->decimal('amount', 12, 2)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['storefront_id', 'kind'], 'sacr_shop_kind_idx');
            $t->foreign('storefront_id', 'sacr_storefront_fk')->references('id')->on('storefronts')->cascadeOnDelete();
        });
        Schema::hasTable('storefront_ad_catalog_builds') or Schema::create('storefront_ad_catalog_builds', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->string('feed', 8);                                     // meta | google
            $t->string('cause', 16);                                   // schedule | refresh | campaign
            $t->string('prices', 40)->default('');                     // which campaign prices were live (CampaignPrices::liveKey)
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->unsignedInteger('items')->nullable();
            $t->unsignedInteger('bytes')->nullable();
            $t->boolean('changed')->nullable();
            $t->unsignedInteger('warnings')->nullable();
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->index(['storefront_id', 'feed', 'id'], 'sacb_shop_feed_idx');
            $t->index('started_at', 'sacb_started_idx');
            $t->foreign('storefront_id', 'sacb_storefront_fk')->references('id')->on('storefronts')->cascadeOnDelete();
        });
        Schema::hasTable('storefront_ad_catalog_settings') or Schema::create('storefront_ad_catalog_settings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->boolean('allow_search_rule')->default(false);
            $t->unsignedBigInteger('allowed_by')->nullable();
            $t->timestamp('allowed_at')->nullable();
            $t->timestamp('rebuild_at')->nullable();                   // asked for; feeds:due builds and clears it
            $t->unsignedBigInteger('rebuild_by')->nullable();
            $t->timestamps();
            $t->unique('storefront_id', 'sacs_shop_unique');
            $t->foreign('storefront_id', 'sacs_storefront_fk')->references('id')->on('storefronts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['settings', 'builds', 'rules', 'items'] as $name) {
            Schema::dropIfExists('storefront_ad_catalog_'.$name);
        }
    }
};
