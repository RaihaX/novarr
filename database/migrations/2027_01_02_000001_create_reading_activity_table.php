<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reading per reader, day, hour (app timezone) and series: the streak's
 * reading side (App\Services\ReadingActivity), so that any reading counts,
 * not only finishing a chapter.
 *
 * Backfilled from what is already stored: each chapter's read time and
 * latest position time (chapter_reads, bulk marks left out) and each
 * series' latest position (reading_positions). Those keep only the latest
 * of each, so older days of partial reading or re-reading are not
 * recoverable; every finished chapter's day is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reading_activity')) {
            Schema::create('reading_activity', function (Blueprint $table) {
                $table->unsignedInteger('user_id');
                $table->date('day');
                $table->unsignedTinyInteger('hour');
                $table->unsignedInteger('novel_id');
                $table->unsignedInteger('events')->default(0);

                $table->primary(['user_id', 'day', 'hour', 'novel_id']);
                $table->index('novel_id', 'idx_reading_activity_novel');
            });
        }

        $this->backfill();
    }

    private function backfill(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        $add = function ($userId, $novelId, $at) use (&$rows, $now) {
            if ($at === null || $userId === null || $novelId === null) {
                return;
            }
            $at = substr((string) $at, 0, 19);
            if ($at > $now) {
                $at = $now;
            }
            $key = $userId . '|' . substr($at, 0, 10) . '|' . (int) substr($at, 11, 2) . '|' . $novelId;
            $rows[$key] = ($rows[$key] ?? 0) + 1;
        };

        DB::table('chapter_reads')->where('bulk', false)
            ->where(fn($q) => $q->whereNotNull('read_at')->orWhereNotNull('progress_at'))
            ->select(['user_id', 'novel_id', 'novel_chapter_id', 'read_at', 'progress_at'])
            ->orderBy('user_id')->orderBy('novel_chapter_id')
            ->chunk(5000, function ($chunk) use ($add) {
                foreach ($chunk as $r) {
                    $add($r->user_id, $r->novel_id, $r->read_at);
                    if ($r->progress_at !== null && $r->progress_at != $r->read_at) {
                        $add($r->user_id, $r->novel_id, $r->progress_at);
                    }
                }
            });

        if (Schema::hasTable('reading_positions')) {
            foreach (DB::table('reading_positions')->whereNotNull('recorded_at')->get(['user_id', 'novel_id', 'recorded_at']) as $r) {
                $add($r->user_id, $r->novel_id, $r->recorded_at);
            }
        }

        $insert = [];
        foreach ($rows as $key => $events) {
            [$userId, $day, $hour, $novelId] = explode('|', $key);
            $insert[] = ['user_id' => (int) $userId, 'day' => $day, 'hour' => (int) $hour, 'novel_id' => (int) $novelId, 'events' => $events];
        }
        foreach (array_chunk($insert, 1000) as $chunk) {
            DB::table('reading_activity')->insertOrIgnore($chunk);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reading_activity');
    }
};
