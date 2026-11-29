<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * THE SEASON OF EACH SHOP (the Christmas release, 2026-11-29; App\Domain\Seasons\Seasons). One new table, nothing
 * existing changes:
 *   storefront_seasons   per shop: the season chosen on the dashboard's Seasons page (developer only) and the optional
 *                        window, stored in UTC, that switches it on and off by itself.
 * NO ROW MEANS "none": the migration and the deploy write nothing, so both shops stay exactly as they are until the
 * developer picks a season. Authored by the dashboard, so it is in CoreChecksumCommand::DASHBOARD_TABLES and never in
 * the drop list, and its creation is guarded (AGENTS §2.20).
 * Undo: down() drops it (the deploy's undo runs it as SQL: migrate:rollback is refused in every environment).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('storefront_seasons') or Schema::create('storefront_seasons', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('storefront_id');
            $t->string('season', 20)->default('none');
            $t->dateTime('starts_at')->nullable();
            $t->dateTime('ends_at')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique('storefront_id', 'storefront_seasons_storefront_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_seasons');
    }
};
