<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the owner gave a book series its book list (the series page's "Edit
 * the book list", App\Books\SeriesList): a refresh from Hardcover then
 * keeps the owner's entries and book count, and sync never deletes the row
 * (BookSeriesInfo::isKept()). Null: the list, if any, is Hardcover's.
 *
 * Nullable, added at the end, no index: read with its row only. Guarded so
 * a repeated run is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('book_series_infos') || Schema::hasColumn('book_series_infos', 'entries_edited_at')) {
            return;
        }
        Schema::table('book_series_infos', fn(Blueprint $table) => $table->timestamp('entries_edited_at')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasTable('book_series_infos') && Schema::hasColumn('book_series_infos', 'entries_edited_at')) {
            Schema::table('book_series_infos', fn(Blueprint $table) => $table->dropColumn('entries_edited_at'));
        }
    }
};
