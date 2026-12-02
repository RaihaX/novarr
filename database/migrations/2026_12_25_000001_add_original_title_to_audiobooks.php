<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audiobook titles follow the library's naming (App\Books\TitleNaming): the
 * work's own title, its series and number in their own columns. What the
 * files called it is kept beside it:
 *
 *   original_title  the title before the naming changed it ("Evershore:
 *                   Skyward Flight: Novella 3" of "Evershore"); null when
 *                   the title was never changed. Still searched and still
 *                   tried when matching it to a book or to Audible.
 *
 * Nullable, added at the end; guarded so a repeated run is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audiobooks') && !Schema::hasColumn('audiobooks', 'original_title')) {
            Schema::table('audiobooks', fn(Blueprint $table) => $table->string('original_title', 255)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('audiobooks') && Schema::hasColumn('audiobooks', 'original_title')) {
            Schema::table('audiobooks', fn(Blueprint $table) => $table->dropColumn('original_title'));
        }
    }
};
