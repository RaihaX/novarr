<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether Open Library has a page for a book's ISBN (`books:check-isbn`):
 *
 *   novels.isbn_known       true: it has one, false: it answered "not found"
 *                           (the book's Details link is then a search,
 *                           App\Services\CatalogueLinks), null: not known yet
 *   novels.isbn_checked_at  when it answered; null: never asked
 *
 * Both are about the stored ISBN: they go back to null when it changes
 * (App\Novel). Nullable, added at the end, no index. Guarded so a repeated
 * run is harmless (MariaDB DDL auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('novels')) {
            return;
        }
        if (!Schema::hasColumn('novels', 'isbn_known')) {
            Schema::table('novels', fn(Blueprint $table) => $table->boolean('isbn_known')->nullable());
        }
        if (!Schema::hasColumn('novels', 'isbn_checked_at')) {
            Schema::table('novels', fn(Blueprint $table) => $table->timestamp('isbn_checked_at')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['isbn_checked_at', 'isbn_known'] as $column) {
            if (Schema::hasTable('novels') && Schema::hasColumn('novels', $column)) {
                Schema::table('novels', fn(Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
