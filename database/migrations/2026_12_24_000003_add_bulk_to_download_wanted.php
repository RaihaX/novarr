<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A wanted book the owner added with many others (App\Services\Requests\
 * Requests::addWantedMany()): searched again on a slower backoff, within a
 * share of the day's searches, and after every single book (App\Downloads\
 * WantedList::due(), App\Downloads\SearchBudget). Rows from before this
 * column are single ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('download_wanted', 'bulk')) {
            return;
        }

        Schema::table('download_wanted', function (Blueprint $table) {
            $table->boolean('bulk')->default(false)->after('monitored');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('download_wanted', 'bulk')) {
            return;
        }

        Schema::table('download_wanted', function (Blueprint $table) {
            $table->dropColumn('bulk');
        });
    }
};
