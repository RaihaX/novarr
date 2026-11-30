<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Re-homing a manga or comic whose series address died
 * (App\Scraping\SeriesRehome, `php artisan manga:rehome`):
 *
 *   novels.rehome_checked_at  when the series was last looked up at a new
 *                             address (null: never); a series nothing was
 *                             found for is looked up again after
 *                             novarr.manga.rehome_search_days
 *   novels.rehome_note        the calm line of the last look-up that found
 *                             nothing ("Not found at a new address on …");
 *                             null after a move
 *   novels.rehomed_from       the series' previous address (translator_url)
 *                             when it was moved
 *   novels.rehomed_at         when it was moved
 *   novels.rehomed_note       the move in plain words ("Moved from MangaFire
 *                             to MangaPill on 30 Nov 2026")
 *
 * Nullable, at the end; guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'rehome_checked_at' => fn(Blueprint $t) => $t->timestamp('rehome_checked_at')->nullable(),
            'rehome_note' => fn(Blueprint $t) => $t->string('rehome_note', 255)->nullable(),
            'rehomed_from' => fn(Blueprint $t) => $t->text('rehomed_from')->nullable(),
            'rehomed_at' => fn(Blueprint $t) => $t->timestamp('rehomed_at')->nullable(),
            'rehomed_note' => fn(Blueprint $t) => $t->string('rehomed_note', 255)->nullable(),
        ] as $column => $add) {
            if (!Schema::hasColumn('novels', $column)) {
                Schema::table('novels', fn(Blueprint $table) => $add($table));
            }
        }
    }

    public function down(): void
    {
        foreach (['rehome_checked_at', 'rehome_note', 'rehomed_from', 'rehomed_at', 'rehomed_note'] as $column) {
            if (Schema::hasColumn('novels', $column)) {
                Schema::table('novels', fn(Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
