<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W2 (29 Dec 2026): a photo is looked up by its path (an article's hero picture, the media library) and nothing indexed
 * it, so each lookup read the table. One more index on catalog_product_images; no column and no row changes.
 */
return new class extends Migration
{
    public const INDEX = 'cpi_path_idx';

    public function up(): void
    {
        if (! Schema::hasIndex('catalog_product_images', self::INDEX)) {
            Schema::table('catalog_product_images', fn (Blueprint $t) => $t->index('path', self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('catalog_product_images', self::INDEX)) {
            Schema::table('catalog_product_images', fn (Blueprint $t) => $t->dropIndex(self::INDEX));
        }
    }
};
