<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which Comic Vine run a comic series is (App\Comics\ComicIdentity), and the
 * owner's own comic files uploaded from the web (App\Comics\ComicUploads):
 *
 *   novels.comicvine_issues      the run's issue count on Comic Vine
 *   novels.comicvine_status      identified (by Novarr) | chosen (by the owner) |
 *                                ambiguous (the owner must choose) | none (no
 *                                run of that name) | rejected ("None of these")
 *   novels.comicvine_candidates  the runs of its name Comic Vine answered
 *                                (JSON: id, name, start_year, publisher, issues,
 *                                url, cover_url, people, evidence): the picker
 *                                shows them without asking Comic Vine again
 *
 *   comic_uploads                one row per uploaded file: its chunks arrive
 *                                in {inbox}/.uploads/{id}.part, then it becomes
 *                                an entry of the comics inbox (entry_name),
 *                                bound to its series (novel_id) when uploaded
 *                                from the series page, and says what the
 *                                comics scan made of it.
 *
 * Nullable columns at the end; guarded; reversible (MariaDB and SQLite).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'comicvine_issues' => fn(Blueprint $t) => $t->unsignedInteger('comicvine_issues')->nullable(),
            'comicvine_status' => fn(Blueprint $t) => $t->string('comicvine_status', 16)->nullable(),
            'comicvine_candidates' => fn(Blueprint $t) => $t->json('comicvine_candidates')->nullable(),
        ] as $column => $add) {
            if (!Schema::hasColumn('novels', $column)) {
                Schema::table('novels', fn(Blueprint $table) => $add($table));
            }
        }

        if (!Schema::hasTable('comic_uploads')) {
            Schema::create('comic_uploads', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('user_id');
                // The series it was uploaded for ("Upload issues" on its page); null = any (by name).
                $table->unsignedInteger('novel_id')->nullable();
                // uploading | waiting (in the inbox, for the scan) | imported | failed
                $table->string('status', 16)->default('uploading');
                // The browser's file name, cleaned (display only).
                $table->string('file_name', 255);
                // Its name in the comics inbox once complete.
                $table->string('entry_name', 255)->nullable();
                $table->unsignedBigInteger('size');
                $table->unsignedInteger('chunk_size');
                $table->unsignedBigInteger('received_bytes')->default(0);
                // What became of it: "Issue #1 of Dune", or why it was not imported.
                $table->string('result', 1000)->nullable();
                $table->string('error', 1000)->nullable();
                // The series it went into.
                $table->unsignedInteger('imported_novel_id')->nullable();
                $table->timestamps();

                $table->index('status', 'idx_comic_uploads_status');
                $table->index('novel_id', 'idx_comic_uploads_novel');
                $table->index('entry_name', 'idx_comic_uploads_entry');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('comic_uploads');
        foreach (['comicvine_issues', 'comicvine_status', 'comicvine_candidates'] as $column) {
            if (Schema::hasColumn('novels', $column)) {
                Schema::table('novels', fn(Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
