<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Trash (App\Services\SeriesTrash):
 *   novels.purge_requested_at — "Delete permanently" was asked for: the
 *     series is being removed and can no longer be restored (its chapters go
 *     in chunks, so it may already be incomplete). Null for everything else.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('novels', 'purge_requested_at')) {
            Schema::table('novels', fn(Blueprint $t) => $t->timestamp('purge_requested_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('novels', 'purge_requested_at')) {
            Schema::table('novels', fn(Blueprint $t) => $t->dropColumn('purge_requested_at'));
        }
    }
};
