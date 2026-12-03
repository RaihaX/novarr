<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Ask for the ebook" on an unmatched audiobook's match page
 * (App\Services\Requests\Requests::createBookForAudiobook()):
 *
 *   audiobooks.book_request_id  the pending book request (App\NovelRequest)
 *                               the audiobook waits on; when that request is
 *                               approved with a book, the audiobook is
 *                               matched to it and this is cleared (also when
 *                               the request is declined, cancelled or
 *                               deleted). Null for every other audiobook.
 *                               Indexed (an approval finds its audiobooks);
 *                               no foreign key, as novel_requests.audiobook_id.
 *
 * Nullable, added at the end. Guarded so a repeated run is harmless
 * (MariaDB DDL auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audiobooks') && !Schema::hasColumn('audiobooks', 'book_request_id')) {
            Schema::table('audiobooks', function (Blueprint $table) {
                $table->unsignedBigInteger('book_request_id')->nullable();
                $table->index('book_request_id', 'idx_audiobooks_book_request');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('audiobooks') && Schema::hasColumn('audiobooks', 'book_request_id')) {
            Schema::table('audiobooks', function (Blueprint $table) {
                $table->dropIndex('idx_audiobooks_book_request');
                $table->dropColumn('book_request_id');
            });
        }
    }
};
