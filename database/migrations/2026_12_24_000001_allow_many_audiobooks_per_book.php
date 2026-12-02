<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A book can have many audiobooks: "Skyward Flight: the Collection" (three
 * novellas in one ePub) with "Sunreach", "ReDawn" and "Evershore", each an
 * audiobook of its own, all linked to that one book as its parts.
 *
 *   audiobooks.novel_id  the unique index uniq_audiobooks_novel becomes the
 *                        plain index idx_audiobooks_novel.
 *
 * On MariaDB / MySQL the foreign key fk_audiobooks_novel needs an index on
 * the column at every moment, so the plain index is added first and the
 * unique one dropped after it. SQLite (the tests) does the same in the same
 * order. Guarded so a repeated run is harmless (MariaDB DDL auto-commits).
 *
 * down() puts the unique index back only while no book has two audiobooks
 * (live or soft-deleted: the index counts every row); otherwise it leaves
 * the plain index, because the unique one could not be built.
 */
return new class extends Migration
{
    private const TABLE = 'audiobooks';

    private const UNIQUE = 'uniq_audiobooks_novel';

    private const PLAIN = 'idx_audiobooks_novel';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        if (!Schema::hasIndex(self::TABLE, self::PLAIN)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index('novel_id', self::PLAIN);
            });
        }
        if (Schema::hasIndex(self::TABLE, self::UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::UNIQUE);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        $shared = DB::table(self::TABLE)->whereNotNull('novel_id')
            ->groupBy('novel_id')->havingRaw('COUNT(*) > 1')->limit(1)->pluck('novel_id');
        if ($shared->isNotEmpty()) {
            // A book has two or more audiobooks: the unique index cannot be
            // built, so the plain one stays (unlink the extra parts first to
            // go back all the way).
            return;
        }
        if (!Schema::hasIndex(self::TABLE, self::UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique('novel_id', self::UNIQUE);
            });
        }
        if (Schema::hasIndex(self::TABLE, self::PLAIN)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(self::PLAIN);
            });
        }
    }
};
