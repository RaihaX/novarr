<?php

use App\Audiobooks\ListeningBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * listening_activity.audio_seconds: book time heard per reader, day, hour
 * and audiobook (the audiobook's own seconds, whatever the speed), what
 * Stats counts as "hours listened" from now on; `seconds` stays the real
 * (wall-clock) time (App\Audiobooks\ListeningTime). Unsigned, default 0;
 * guarded.
 *
 * Then a one-time backfill (App\Audiobooks\ListeningBackfill): existing rows
 * converted at the reader's current speed, and listening from before the
 * table existed topped up from each unfinished position. down() drops the
 * column (the backfill goes with it).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('listening_activity')) {
            return;
        }
        if (!Schema::hasColumn('listening_activity', 'audio_seconds')) {
            Schema::table('listening_activity', fn(Blueprint $table) => $table->unsignedInteger('audio_seconds')->default(0));
        }

        (new ListeningBackfill())->run();
    }

    public function down(): void
    {
        if (Schema::hasColumn('listening_activity', 'audio_seconds')) {
            Schema::table('listening_activity', fn(Blueprint $table) => $table->dropColumn('audio_seconds'));
        }
    }
};
