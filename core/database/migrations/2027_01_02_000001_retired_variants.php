<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * THE OLD OPTIONS ARE RETIRED (2 Jan 2027). A colour or a size is a product of its own now, and products are linked as a
 * group. An old row with `retired_at` is history: an old order, its e-mail and the stock log still read its name and code,
 * and nothing sells, counts or shows it. The rows are retired by `catalog:retire-variants`, never by this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('catalog_product_variants', 'retired_at') or Schema::table('catalog_product_variants', function (Blueprint $t): void {
            $t->dateTime('retired_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('catalog_product_variants', function (Blueprint $t): void {
            $t->dropColumn('retired_at');
        });
    }
};
