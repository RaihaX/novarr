<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's correction of whether a book is fiction:
 *
 *   novels.fiction_override  true: fiction; false: non-fiction; null: work
 *                            it out from the book's tags
 *                            (App\Support\LibraryGenres). Set on the edit
 *                            page; only read for books.
 *
 * Nullable, added at the end, no index. Guarded so a repeated run is
 * harmless (MariaDB DDL auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('novels') && !Schema::hasColumn('novels', 'fiction_override')) {
            Schema::table('novels', fn(Blueprint $table) => $table->boolean('fiction_override')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('novels') && Schema::hasColumn('novels', 'fiction_override')) {
            Schema::table('novels', fn(Blueprint $table) => $table->dropColumn('fiction_override'));
        }
    }
};
