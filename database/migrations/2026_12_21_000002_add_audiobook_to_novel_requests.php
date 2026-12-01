<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audiobook requests (App\NovelRequest of medium 'audiobook'): a reader asks
 * for the audiobook of a title, fulfilled when an audiobook of it arrives
 * (App\Services\Requests\Requests::audiobookArrived()).
 *
 *   novel_requests.audiobook_id  the audiobook that fulfilled it (App\Audiobook);
 *                                null for every other request. Indexed (a
 *                                later match to a book finds its requests);
 *                                no foreign key, as the other columns here.
 *
 * The wanted list needs nothing new: a kind-audiobook download_wanted row
 * bound to the request (novel_request_id, and novel_id when a library book
 * matches its title) fits uniq_download_wanted_request (kind,
 * novel_request_id) and uniq_download_wanted_novel (kind, novel_id), whose
 * nulls never collide; download_grabs has plain indexes only.
 *
 * Nullable, added at the end of a small table. Guarded so a repeated run is
 * harmless (MariaDB DDL auto-commits).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('novel_requests', 'audiobook_id')) {
            Schema::table('novel_requests', function (Blueprint $table) {
                $table->unsignedInteger('audiobook_id')->nullable();
                $table->index('audiobook_id', 'idx_novel_requests_audiobook');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('novel_requests', 'audiobook_id')) {
            Schema::table('novel_requests', function (Blueprint $table) {
                $table->dropIndex('idx_novel_requests_audiobook');
                $table->dropColumn('audiobook_id');
            });
        }
    }
};
