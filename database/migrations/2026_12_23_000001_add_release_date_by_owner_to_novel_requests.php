<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Coming soon": the owner can set a request's release day by hand (PUT
 * /api/v1/requests/{id}/release-date, App\Services\Requests\ReleaseDates).
 *
 *   novel_requests.release_date_by_owner  true when the owner set (or
 *                                         cleared) release_date: no lookup
 *                                         (`requests:release-dates`, the one
 *                                         before the first search) changes
 *                                         it again until the owner hands it
 *                                         back to the catalogues.
 *
 * Added at the end of a small table with a default, so every existing
 * request reads false. Guarded so a repeated run is harmless (MariaDB DDL
 * auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('novel_requests', 'release_date_by_owner')) {
            Schema::table('novel_requests', function (Blueprint $table) {
                $table->boolean('release_date_by_owner')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('novel_requests', 'release_date_by_owner')) {
            Schema::table('novel_requests', function (Blueprint $table) {
                $table->dropColumn('release_date_by_owner');
            });
        }
    }
};
