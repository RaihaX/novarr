<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Titles that are not out yet (pre-orders): a request of medium book or
 * audiobook knows the day its book comes out, and its wanted row is not
 * searched automatically before then (App\NovelRequest::isUnreleased(),
 * App\Downloads\WantedSearcher).
 *
 *   novel_requests.release_date        the book's release day (a full date
 *                                      from the catalogue: Hardcover, Google
 *                                      Books, Apple Books, a pasted book
 *                                      link); null when unknown or only a
 *                                      year is known.
 *   novel_requests.release_checked_at  when `requests:release-dates` last
 *                                      looked the title up (null: never).
 *
 * Nullable, added at the end of a small table; no index (the command reads
 * the few pending requests). Guarded so a repeated run is harmless (MariaDB
 * DDL auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('novel_requests', 'release_date')) {
            Schema::table('novel_requests', function (Blueprint $table) {
                $table->date('release_date')->nullable();
            });
        }
        if (!Schema::hasColumn('novel_requests', 'release_checked_at')) {
            Schema::table('novel_requests', function (Blueprint $table) {
                $table->timestamp('release_checked_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['release_checked_at', 'release_date'] as $column) {
            if (Schema::hasColumn('novel_requests', $column)) {
                Schema::table('novel_requests', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
