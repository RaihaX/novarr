<?php

namespace App\Http\Controllers\Api\V1;

use App\Audiobook;
use App\AudiobookBookmark;
use App\AudiobookChapter;
use App\AudiobookPart;
use App\Audiobooks\AudiobookLanguage;
use App\Audiobooks\ListeningProgress;
use App\Novel;
use App\Services\CatalogueLinks;
use App\Support\LibraryGenres;
use App\Support\SignedUrls;

/**
 * JSON shapes of the audiobooks API (the audiobooks contract, v1):
 *
 *   Summary  {id, novel_id, title, author, narrator, cover_url, duration_ms, progress, series, series_index, language, foreign_language, status, ebook_asked, genres, fiction}
 *   Detail   Summary + {description, year, size_bytes, parts, chapters, bookmarks, series, series_index, asin, language, foreign_language, catalogue_links}
 *            (status, ebook_asked, genres and fiction stay where the summary has them)
 *   progress null | {position_ms, finished, updated_at}
 *
 * catalogue_links is [{catalogue, label, url, exact, kind}]: its Audible
 * page, or a search there (exact false) without an ASIN (App\Services\
 * CatalogueLinks).
 *
 * series / series_index are the effective BOOK series (Audiobook::
 * effectiveSeries()): its book's, else the audiobook's own.
 *
 * language is the code ("de", null for unknown); foreign_language is the
 * language TAG to show (foreignLanguage()): its language's name when it is
 * another than the library's, or the library's own when the same book also
 * has an audiobook in another language; null otherwise.
 *
 * genres / fiction are its book's (App\Support\LibraryGenres, always read
 * as a book), for the Listen filters: [] and null without one.
 *
 * author / cover are the matched book's when it has one (the audiobook's
 * own tags otherwise); title is the book's name when this is the book's
 * only audiobook, its own when the book has several (the parts of a
 * collection: App\Audiobook::displayTitle()). novel_id is the book either
 * way. A part's url is absolute, on the
 * request's origin, and signed for the reader for a day
 * (SignedUrls::temporaryRoute()), so <audio> and ExoPlayer stream it
 * without headers; the bearer header works on it too.
 */
class AudiobookPresenter
{
    /**
     * The relations summary() reads of an audiobook's book: its cover and
     * its tags' names (the genres).
     *
     * @return array<int|string, mixed>
     */
    public static function bookRelations(): array
    {
        return ['novel.file', 'novel.tags' => fn($q) => $q->select('tags.id', 'tags.name')];
    }

    /**
     * Load what summary() reads (the book with its cover and tags, and the
     * book request of those waiting on one) on these audiobooks. A fixed
     * number of statements, whatever their number.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, Audiobook>|Audiobook  $audiobooks
     */
    public static function load($audiobooks)
    {
        if ($audiobooks instanceof Audiobook) {
            $audiobooks->loadMissing(static::bookRelations());
            if ($audiobooks->novel_id === null && $audiobooks->book_request_id !== null) {
                $audiobooks->loadMissing('bookRequest');
            }

            return $audiobooks;
        }
        // A soft-deleted book reads as none: the audiobook is standalone meanwhile.
        $audiobooks->loadMissing(static::bookRelations());
        // ebook_asked: one query for those waiting on a book request, none when none is.
        $waiting = $audiobooks->filter(fn(Audiobook $a) => $a->novel_id === null && $a->book_request_id !== null);
        if ($waiting->isNotEmpty()) {
            $waiting->loadMissing('bookRequest');
        }

        return $audiobooks;
    }

    public static function summary(Audiobook $audiobook, ?object $progress): array
    {
        $series = $audiobook->effectiveSeries();
        /** @var ?Novel $book */
        $book = $audiobook->novel_id !== null ? $audiobook->novel : null;
        $tagNames = $book?->tags->pluck('name')->all() ?? [];

        return [
            'id' => (int) $audiobook->id,
            'novel_id' => $book !== null ? (int) $audiobook->novel_id : null,
            'title' => $audiobook->displayTitle(),
            'author' => $audiobook->displayAuthor(),
            'narrator' => $audiobook->narrator ?: null,
            'cover_url' => Presenter::url($audiobook->coverUrl('md')),
            'duration_ms' => (int) $audiobook->duration_ms,
            'progress' => ListeningProgress::present($progress),
            // The BOOK series it belongs to (Audiobook::effectiveSeries(): its book's,
            // else its own, from Audible or its tags): the Listen tiles show "Series #N".
            'series' => $series['series'],
            'series_index' => $series['series_index'],
            // ISO 639-1 ("de"), null when unknown (counts as the library's): App\Audiobooks\AudiobookLanguage.
            'language' => $audiobook->language ?: null,
            // The language tag to show ("German"; "English" beside one in another
            // language on the same book; else null): foreignLanguage().
            'foreign_language' => static::foreignLanguage($audiobook),
            // ready | unmatched (Audiobook::STATUS_*).
            'status' => (string) $audiobook->status,
            // Without a book and waiting on a pending book request ("Ask for the ebook"): Audiobook::ebookAskedFor().
            'ebook_asked' => $audiobook->ebookAskedFor(),
            // Its book's genres, and whether that is fiction (true / false, null
            // when nothing settles it): App\Support\LibraryGenres. Without a book: [] and null.
            'genres' => $book !== null ? LibraryGenres::forTags($tagNames, true, $book->fiction_override) : [],
            'fiction' => $book !== null ? LibraryGenres::fiction($tagNames, $book->fiction_override) : null,
        ];
    }

    /**
     * @param  iterable<AudiobookBookmark>  $bookmarks  the reader's, in position order
     */
    public static function detail(Audiobook $audiobook, ?object $progress, iterable $bookmarks): array
    {
        $parts = $audiobook->parts->map(fn(AudiobookPart $p) => [
            'index' => (int) $p->idx,
            'url' => Presenter::url(SignedUrls::temporaryRoute('api.v1.audiobooks.parts.show', ['id' => $audiobook->id, 'index' => $p->idx])),
            'mime' => (string) $p->mime,
            'duration_ms' => (int) $p->duration_ms,
            'start_ms' => (int) $p->start_ms,
            'size_bytes' => (int) $p->size_bytes,
        ])->values()->all();

        $chapters = $audiobook->chapters->map(fn(AudiobookChapter $c) => [
            'index' => (int) $c->idx,
            'title' => (string) $c->title,
            'start_ms' => (int) $c->start_ms,
            'end_ms' => (int) $c->end_ms,
        ])->values()->all();

        $series = $audiobook->effectiveSeries();

        // The detail keeps its shape: the summary's keys, then these (catalogue_links last).
        return array_diff_key(static::summary($audiobook, $progress), ['series' => 1, 'series_index' => 1, 'language' => 1, 'foreign_language' => 1]) + [
            'description' => $audiobook->description ?: null,
            'year' => $audiobook->year !== null ? (int) $audiobook->year : null,
            'size_bytes' => (int) $audiobook->size_bytes,
            'parts' => $parts,
            'chapters' => $chapters,
            'bookmarks' => collect($bookmarks)->map(fn(AudiobookBookmark $b) => static::bookmark($b))->values()->all(),
            // The effective series, as in the summary (its book's, else its own); null for none.
            'series' => $series['series'],
            'series_index' => $series['series_index'],
            'asin' => $audiobook->asin ?: null,
            'language' => $audiobook->language ?: null,
            'foreign_language' => static::foreignLanguage($audiobook),
            'catalogue_links' => CatalogueLinks::forAudiobook($audiobook),
        ];
    }

    public static function bookmark(AudiobookBookmark $bookmark): array
    {
        return [
            'id' => (int) $bookmark->id,
            'position_ms' => (int) $bookmark->position_ms,
            'note' => $bookmark->note !== null && $bookmark->note !== '' ? (string) $bookmark->note : null,
            'created_at' => Presenter::timestamp($bookmark->created_at),
        ];
    }

    /**
     * The language tag to show (the key keeps its old name, foreign_language,
     * for the released apps, which show it as a badge as it is): "German"
     * for an audiobook in another language than the library's; the
     * library's own ("English") for one in its language (or unknown) whose
     * book also has an audiobook in another language, so the two can be
     * told apart; else null. AudiobookLanguage::tag(), as the web's
     * audiobooks._language; the set of such books is cached (no query).
     */
    public static function foreignLanguage(Audiobook $audiobook): ?string
    {
        return AudiobookLanguage::tag($audiobook->language, $audiobook->novel_id !== null ? (int) $audiobook->novel_id : null);
    }
}
