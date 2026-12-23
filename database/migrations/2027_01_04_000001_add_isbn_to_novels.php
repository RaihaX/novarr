<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ISBN of a book's own file:
 *
 *   novels.isbn  a valid ISBN-13 or ISBN-10, digits only (an ISBN-10 may end
 *                in X), as App\Books\Epub reads it from the ePub. Stored when
 *                the book is added (App\Books\BookLibrary) and, for the books
 *                already here, by `books:backfill-isbn`. Its Details link is
 *                that edition's page (App\Services\CatalogueLinks). Null: the
 *                file names none, or it is not a book.
 *
 * Nullable, added at the end, no index. Guarded so a repeated run is
 * harmless (MariaDB DDL auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('novels') && !Schema::hasColumn('novels', 'isbn')) {
            Schema::table('novels', fn(Blueprint $table) => $table->string('isbn', 13)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('novels') && Schema::hasColumn('novels', 'isbn')) {
            Schema::table('novels', fn(Blueprint $table) => $table->dropColumn('isbn'));
        }
    }
};
