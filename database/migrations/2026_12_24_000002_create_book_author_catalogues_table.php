<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Hardcover lists as an author's BOOK series, one row per author of
 * the library's books and audiobooks (App\BookAuthorCatalogue,
 * App\Books\AuthorCatalogue):
 *
 *   key                 the author normalised (AuthorNames::listingKey()),
 *                       unique: "B.V. Larson" and "B. V. Larson" are one
 *   name                as the library writes it
 *   hardcover_ids       the Hardcover author records taken (JSON list of
 *                       ints, the main one first): one person may have several
 *   hardcover_name, hardcover_slug  the main record's
 *   linked_by_owner_at  the owner chose the Hardcover author: the search
 *                       never picks another
 *   hidden_by_owner_at  the owner hid Hardcover's list for this author
 *   series              the cleaned list of series (JSON)
 *   checked_at          when Hardcover last answered, found or not
 *   tried_at            when it was last asked, answered or not: an author
 *                       it keeps failing on goes to the back of the queue
 *
 * Guarded so a repeated run is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('book_author_catalogues')) {
            return;
        }
        Schema::create('book_author_catalogues', function (Blueprint $table) {
            $table->id();
            $table->string('key', 191)->unique();
            $table->string('name', 255);
            // JSON as text: MariaDB 10.11's JSON is LONGTEXT anyway, and SQLite has none.
            $table->text('hardcover_ids')->nullable();
            $table->string('hardcover_name', 255)->nullable();
            $table->string('hardcover_slug', 255)->nullable();
            $table->timestamp('linked_by_owner_at')->nullable();
            $table->timestamp('hidden_by_owner_at')->nullable();
            $table->longText('series')->nullable();
            $table->timestamp('checked_at')->nullable()->index();
            $table->timestamp('tried_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_author_catalogues');
    }
};
