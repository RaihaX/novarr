<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * reading_positions.prev_*: the position a write from ANOTHER device
 * replaced (App\Services\ReadingPositions::record()), so "Jump to latest"
 * still finds the Kindle's place after this browser opened a chapter and
 * became the latest itself. Same types as the current columns; no address
 * or client for the previous position (the Readers pages show the current
 * one only). Rows from before stay empty. Guarded per column, so an
 * interrupted run can be repeated (MariaDB DDL auto-commits).
 */
return new class extends Migration
{
    /** column => definition */
    private function columns(): array
    {
        return [
            'prev_novel_chapter_id' => fn(Blueprint $t) => $t->unsignedBigInteger('prev_novel_chapter_id')->nullable(),
            'prev_progress' => fn(Blueprint $t) => $t->unsignedTinyInteger('prev_progress')->nullable(),
            'prev_device_id' => fn(Blueprint $t) => $t->string('prev_device_id', 64)->nullable(),
            'prev_device_name' => fn(Blueprint $t) => $t->string('prev_device_name', 40)->nullable(),
            'prev_recorded_at' => fn(Blueprint $t) => $t->timestamp('prev_recorded_at')->nullable(),
        ];
    }

    public function up(): void
    {
        foreach ($this->columns() as $column => $define) {
            if (!Schema::hasColumn('reading_positions', $column)) {
                Schema::table('reading_positions', fn(Blueprint $t) => $define($t));
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->columns()) as $column) {
            if (Schema::hasColumn('reading_positions', $column)) {
                Schema::table('reading_positions', fn(Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
