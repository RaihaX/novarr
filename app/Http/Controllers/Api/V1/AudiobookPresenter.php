<?php

namespace App\Http\Controllers\Api\V1;

use App\Audiobook;
use App\AudiobookBookmark;
use App\AudiobookChapter;
use App\AudiobookPart;
use App\Audiobooks\AudiobookLanguage;
use App\Audiobooks\ListeningProgress;
use App\Support\SignedUrls;

/**
 * JSON shapes of the audiobooks API (the audiobooks contract, v1):
 *
 *   Summary  {id, novel_id, title, author, narrator, cover_url, duration_ms, progress, series, series_index, language, foreign_language}
 *   Detail   Summary + {description, year, size_bytes, parts, chapters, bookmarks, series, series_index, asin, language, foreign_language}
 *   progress null | {position_ms, finished, updated_at}
 *
 * series / series_index are the effective BOOK series (Audiobook::
 * effectiveSeries()): its book's, else the audiobook's own.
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
     * Load what summary() reads (the book and its cover) on these audiobooks.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, Audiobook>|Audiobook  $audiobooks
     */
    public static function load($audiobooks)
    {
        if ($audiobooks instanceof Audiobook) {
            return $audiobooks->loadMissing('novel.file');
        }
        // A soft-deleted book reads as none: the audiobook is standalone meanwhile.
        $audiobooks->loadMissing('novel.file');

        return $audiobooks;
    }

    public static function summary(Audiobook $audiobook, ?object $progress): array
    {
        $series = $audiobook->effectiveSeries();

        return [
            'id' => (int) $audiobook->id,
            'novel_id' => $audiobook->novel_id !== null && $audiobook->novel !== null ? (int) $audiobook->novel_id : null,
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
            'foreign_language' => static::foreignLanguage($audiobook),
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

        // The detail keeps its shape: the summary's keys, then these (series last, with the asin).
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
     * "German" for an audiobook in another language than the library's, null
     * for one in its language or unknown: what the apps' language tag shows,
     * so they need not know which language the library wants
     * (App\Audiobooks\AudiobookLanguage, as the web's audiobooks._language).
     */
    public static function foreignLanguage(Audiobook $audiobook): ?string
    {
        return AudiobookLanguage::name(AudiobookLanguage::foreignCode($audiobook->language));
    }
}
