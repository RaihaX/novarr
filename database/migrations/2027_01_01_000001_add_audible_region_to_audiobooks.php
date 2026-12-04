<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Audible store an audiobook's ASIN was found in
 * (App\Audiobooks\AudiobookEnricher):
 *
 *   audiobooks.audible_region  'us', 'uk', 'au', … (App\Audiobooks\Audible::
 *                              HOSTS): Audnexus' details and chapters for the
 *                              stored ASIN are asked of that store. Null =
 *                              the home store (novarr.audiobooks.
 *                              audible_region), as for every audiobook
 *                              identified before the other stores were asked.
 *
 * Nullable, added at the end. Guarded so a repeated run is harmless
 * (MariaDB DDL auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audiobooks') && !Schema::hasColumn('audiobooks', 'audible_region')) {
            Schema::table('audiobooks', fn(Blueprint $table) => $table->string('audible_region', 4)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('audiobooks') && Schema::hasColumn('audiobooks', 'audible_region')) {
            Schema::table('audiobooks', fn(Blueprint $table) => $table->dropColumn('audible_region'));
        }
    }
};
