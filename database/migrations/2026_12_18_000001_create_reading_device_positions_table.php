<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * reading_device_positions: each device's own last place in each series,
 * one row per (reader, novel, device), written alongside reading_positions
 * by App\Services\ReadingPositions::record(). "Jump to latest" and the
 * "read on another device" prompt go to the FURTHEST place another device
 * reached (ReadingPositions::furthest()), so opening an old chapter on one
 * device never pulls the others back. device_id '' = a write without one.
 *
 * Backfilled from reading_positions (the current and prev_* positions).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reading_device_positions')) {
            Schema::create('reading_device_positions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('novel_id');
                $table->string('device_id', 64)->default('');
                $table->string('device_name', 40)->nullable();
                $table->unsignedBigInteger('novel_chapter_id');
                $table->unsignedTinyInteger('progress')->nullable();
                $table->timestamp('recorded_at')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'novel_id', 'device_id'], 'reading_device_positions_unique');
            });
        }

        $now = now();
        DB::table('reading_positions')->orderBy('id')->chunk(500, function ($rows) use ($now) {
            foreach ($rows as $row) {
                $places = [[$row->device_id, $row->device_name, $row->novel_chapter_id, $row->progress, $row->recorded_at]];
                if ($row->prev_novel_chapter_id !== null) {
                    $places[] = [$row->prev_device_id, $row->prev_device_name, $row->prev_novel_chapter_id, $row->prev_progress, $row->prev_recorded_at];
                }
                foreach ($places as [$device, $name, $chapter, $progress, $at]) {
                    if ($chapter === null) {
                        continue;
                    }
                    $key = ['user_id' => $row->user_id, 'novel_id' => $row->novel_id, 'device_id' => $device ?? ''];
                    if (DB::table('reading_device_positions')->where($key)->exists()) {
                        continue; // re-run: keep what is there
                    }
                    DB::table('reading_device_positions')->insert($key + [
                        'device_name' => $device === null ? null : $name,
                        'novel_chapter_id' => $chapter,
                        'progress' => $progress,
                        'recorded_at' => $at,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reading_device_positions');
    }
};
