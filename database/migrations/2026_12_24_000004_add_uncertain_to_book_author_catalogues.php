<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the Hardcover author of a row is a guess:
 *
 *   book_author_catalogues.uncertain  true: picked by name alone, none of the
 *                                     library's series or titles were found on
 *                                     its records (AuthorCatalogue::pick());
 *                                     false: found by one of them, chosen or
 *                                     confirmed by the owner, or no author found
 *
 * Rows checked before this column say false until their next check. Guarded
 * so a repeated run is harmless (MariaDB DDL auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('book_author_catalogues') && !Schema::hasColumn('book_author_catalogues', 'uncertain')) {
            Schema::table('book_author_catalogues', fn(Blueprint $table) => $table->boolean('uncertain')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('book_author_catalogues') && Schema::hasColumn('book_author_catalogues', 'uncertain')) {
            Schema::table('book_author_catalogues', fn(Blueprint $table) => $table->dropColumn('uncertain'));
        }
    }
};
