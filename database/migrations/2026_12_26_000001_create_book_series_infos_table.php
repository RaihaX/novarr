<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the library knows about a BOOK series (Skyward, Mistborn), one row
 * per series name its books and audiobooks use (App\BookSeriesInfo,
 * App\Books\SeriesCatalogue):
 *
 *   key          the name normalised (BookSeriesInfo::keyOf(): lower case,
 *                trimmed, inner whitespace collapsed), unique: "Skyward
 *                Flight" on a book and "skyward  flight" on an audiobook
 *                are one series
 *   name         as displayed: the spelling most of the library's books use
 *   author, description, books_count (the series' main books), completed
 *                from the catalogue (Hardcover) or the owner
 *   entries      the reading order from the catalogue (JSON list)
 *   source       'hardcover' | 'manual' | null (nothing known yet)
 *   checked_at   when Hardcover was last asked, found or not
 *   description_edited_at  the owner wrote the description: a refresh keeps it
 *
 * Guarded so a repeated run is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('book_series_infos')) {
            return;
        }
        Schema::create('book_series_infos', function (Blueprint $table) {
            $table->id();
            $table->string('key', 255)->unique();
            $table->string('name', 255);
            $table->string('author', 255)->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('books_count')->nullable();
            $table->boolean('completed')->nullable();
            // JSON as text: MariaDB 10.11's JSON is LONGTEXT anyway, and SQLite has none.
            $table->longText('entries')->nullable();
            $table->string('source', 20)->nullable();
            $table->unsignedBigInteger('hardcover_id')->nullable();
            $table->string('hardcover_slug', 255)->nullable();
            $table->timestamp('checked_at')->nullable()->index();
            $table->timestamp('description_edited_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_series_infos');
    }
};
