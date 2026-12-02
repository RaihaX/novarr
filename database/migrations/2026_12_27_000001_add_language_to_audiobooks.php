<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An audiobook's language (App\Audiobooks\AudiobookLanguage):
 *
 *   language         ISO 639-1 ("de", "en"); null = unknown, which counts
 *                    as the library's language (novarr.downloads.language)
 *   language_source  how it is known: tags (the files say), name (a marker
 *                    in the title or release name: "ungekürzt"), text (the
 *                    chapter titles' / description's words), audible (its
 *                    product) or manual (the owner: never detected over)
 *
 * A foreign-language audiobook fulfils no request and does not stop the
 * book's audiobook being wanted. Nullable, added at the end; guarded so a
 * repeated run is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('audiobooks')) {
            return;
        }
        if (!Schema::hasColumn('audiobooks', 'language')) {
            Schema::table('audiobooks', fn(Blueprint $table) => $table->string('language', 8)->nullable());
        }
        if (!Schema::hasColumn('audiobooks', 'language_source')) {
            Schema::table('audiobooks', fn(Blueprint $table) => $table->string('language_source', 16)->nullable());
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('audiobooks')) {
            return;
        }
        foreach (['language_source', 'language'] as $column) {
            if (Schema::hasColumn('audiobooks', $column)) {
                Schema::table('audiobooks', fn(Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
