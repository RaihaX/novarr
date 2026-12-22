<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many polls in a row the download client did not list a grab
 * (App\Downloads\DownloadPoller): a client that has just restarted can miss
 * one for a poll or two, so a grab is failed as missing only on the third.
 * Null: the last poll listed it (or it was never polled).
 *
 * Nullable, added at the end, no index. Guarded so a repeated run is
 * harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('download_grabs') || Schema::hasColumn('download_grabs', 'missing_polls')) {
            return;
        }
        Schema::table('download_grabs', fn(Blueprint $table) => $table->unsignedSmallInteger('missing_polls')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasTable('download_grabs') && Schema::hasColumn('download_grabs', 'missing_polls')) {
            Schema::table('download_grabs', fn(Blueprint $table) => $table->dropColumn('missing_polls'));
        }
    }
};
