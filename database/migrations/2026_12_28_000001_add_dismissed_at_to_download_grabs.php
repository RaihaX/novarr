<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a failed download stopped needing the owner (App\Downloads\
 * SettledFailures): what it was for arrived another way, or the owner
 * pressed Dismiss on Downloads → Needs you. Null: it is listed in "Failed
 * this week" while it is a week old or less. The History still shows it.
 *
 * Nullable, added at the end, no index: the failed list reads at most a
 * week of failures, found by status first. Guarded so a repeated run is
 * harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('download_grabs') || Schema::hasColumn('download_grabs', 'dismissed_at')) {
            return;
        }
        Schema::table('download_grabs', fn(Blueprint $table) => $table->timestamp('dismissed_at')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasTable('download_grabs') && Schema::hasColumn('download_grabs', 'dismissed_at')) {
            Schema::table('download_grabs', fn(Blueprint $table) => $table->dropColumn('dismissed_at'));
        }
    }
};
