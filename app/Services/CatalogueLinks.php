<?php

namespace App\Services;

use App\Audiobook;
use App\Books\Epub;
use App\BookSeriesInfo;
use App\Comics\ComicIdentity;
use App\Novel;
use App\NovelRequest;
use App\Support\CatalogueLink;

/**
 * Which catalogue pages an item links to (App\Support\CatalogueLink has the
 * catalogues' names and addresses): the exact record a library item or a
 * request was made from, from what is stored about it. Only when nothing
 * stored identifies the record on a catalogue, one search on the most
 * fitting catalogue, labelled as a search. No request is made to any of them.
 *
 * Every list: the links of kind source (a site chapters are read from) only
 * for the owner; one link per catalogue (per site for the others), the
 * first found; the catalogues before the sources; at most MAX_LINKS. When
 * none of them is a catalogue's own page, the search is added last (so the
 * owner, who also sees the sources, never has less than a reader). Empty
 * only without a title.
 *
 * @phpstan-import-type Link from CatalogueLink
 */
class CatalogueLinks
{
    public const MAX_LINKS = 4;

    /** The novels columns forNovel() reads: a caller that selects columns adds these. */
    public const NOVEL_COLUMNS = [
        'medium', 'name', 'author', 'translator_url', 'web_source_url', 'novelupdates_url', 'novelupdates_match_score',
        'comicvine_id', 'comicvine_candidates', 'isbn', 'isbn_known',
    ];

    /** The audiobooks columns forRequests() reads. */
    private const AUDIOBOOK_COLUMNS = ['id', 'novel_id', 'title', 'author', 'asin', 'audible_region', 'deleted_at'];

    /**
     * A series', book's or comic's links. Reads NOVEL_COLUMNS (and the id):
     * a column that was not selected counts as empty, nothing is lazy-loaded.
     *
     *   - a comic's Comic Vine run, once identified;
     *   - a novel's NovelUpdates page, when the match is trusted (a weaker
     *     one is not shown as the record);
     *   - its source's page, or for a library file (a book, or one moved to
     *     Novels) where the story was published: the owner's, unless that
     *     is a catalogue;
     *   - a library file's ISBN on Open Library: the one stored with the
     *     book (read from its ePub), else the one of the request that added
     *     it (one query, only for a file without a stored one; $withRequest
     *     false: not read). None when Open Library has no page for the
     *     stored one (isbn_known false, `books:check-isbn`): the search.
     *
     * @param  bool  $owner  the viewer may see links of kind source (the admin view)
     * @return list<Link>
     */
    public static function forNovel(Novel $novel, bool $owner, bool $withRequest = true): array
    {
        $links = [];
        if ($novel->isComic() && $novel->comicvine_id) {
            $links[] = static::comicVine($novel);
        }
        if ($novel->medium === Novel::MEDIUM_NOVEL && $novel->hasConfidentNovelUpdatesMatch()) {
            $links[] = CatalogueLink::fromUrl($novel->novelupdates_url);
        }
        if (!$novel->hasLibraryFile()) {
            $links[] = CatalogueLink::fromUrl($novel->translator_url);
        } else {
            // fromUrl() makes it kind source unless the site is a catalogue.
            $links[] = CatalogueLink::fromUrl($novel->web_source_url);
            if ($novel->isbn_known !== false) {
                $links[] = static::isbn($novel->isbn) ?? ($withRequest ? static::isbn(static::isbnFromRequests($novel)) : null);
            }
        }

        return static::finish($links, $owner, (string) $novel->medium, (string) $novel->name, $novel->author);
    }

    /**
     * An audiobook's: its Audible page (in the store its ASIN is from), else
     * a search there. For every reader: Audible is a catalogue.
     *
     * @return list<Link>
     */
    public static function forAudiobook(Audiobook $audiobook): array
    {
        $links = [static::audible($audiobook)];

        return static::finish($links, false, NovelRequest::MEDIUM_AUDIOBOOK, $audiobook->displayTitle(), $audiobook->displayAuthor());
    }

    /**
     * A request's: the record it was made from (its candidates' pages; an
     * uploaded file's ISBN instead, whose candidates are only look-up
     * suggestions), the catalogue page given as its link, then the exact
     * links of what it became. The page of an ISBN Open Library is known
     * not to have (that of the book it became) is left out, wherever it came
     * from. $novel / $audiobook: that library item when the caller has it
     * (read here when not given; a deleted one is none).
     *
     * @param  bool  $owner  the viewer may see links of kind source (the admin view)
     * @return list<Link>
     */
    public static function forRequest(NovelRequest $request, bool $owner, ?Novel $novel = null, ?Audiobook $audiobook = null): array
    {
        $novel ??= $request->novel_id !== null ? Novel::find($request->novel_id) : null;
        $audiobook ??= $request->audiobook_id !== null ? Audiobook::find($request->audiobook_id) : null;

        return static::ofRequest($request, $owner, $novel, $audiobook);
    }

    /**
     * forRequest() for a page of requests: their series and audiobooks in
     * two queries at most, whatever the count.
     *
     * @param  iterable<NovelRequest>  $requests
     * @return array<int, list<Link>>  request id => its links
     */
    public static function forRequests(iterable $requests, bool $owner): array
    {
        $requests = collect($requests);
        $novelIds = $requests->pluck('novel_id')->filter()->unique()->values()->all();
        $audiobookIds = $requests->pluck('audiobook_id')->filter()->unique()->values()->all();
        $novels = $novelIds === [] ? collect()
            : Novel::whereIn('id', $novelIds)->get(array_merge(['id', 'deleted_at'], self::NOVEL_COLUMNS))->keyBy('id');
        $audiobooks = $audiobookIds === [] ? collect()
            : Audiobook::whereIn('id', $audiobookIds)->get(self::AUDIOBOOK_COLUMNS)->keyBy('id');

        $links = [];
        foreach ($requests as $request) {
            $links[(int) $request->id] = static::ofRequest(
                $request,
                $owner,
                $request->novel_id !== null ? $novels->get((int) $request->novel_id) : null,
                $request->audiobook_id !== null ? $audiobooks->get((int) $request->audiobook_id) : null
            );
        }

        return $links;
    }

    /**
     * A BOOK series': its Hardcover page when it came from there, else a
     * search there for its name ($author is not part of the search).
     *
     * @return list<Link>
     */
    public static function forSeries(string $name, ?string $author, ?BookSeriesInfo $info): array
    {
        return static::finish([CatalogueLink::fromUrl($info?->hardcoverUrl())], false, CatalogueLink::SERIES, $name, $author);
    }

    /** forRequest() with the library items as given: null is none, nothing is looked up. */
    private static function ofRequest(NovelRequest $request, bool $owner, ?Novel $novel, ?Audiobook $audiobook): array
    {
        $links = [];
        $upload = (array) ($request->upload_meta ?? []);
        if ($request->isUpload() && !empty($upload['sha1'])) {
            $links[] = static::isbn($upload['isbn'] ?? null)
                ?? static::isbn(((array) ($upload['requested'] ?? []))['isbn'] ?? null);
        } else {
            foreach ($request->candidateList() as $candidate) {
                $links[] = is_string($candidate['url'] ?? null) ? CatalogueLink::fromUrl($candidate['url']) : null;
            }
        }

        // Any other site a reader pasted stays the row's own "Link:" line.
        $pasted = static::isRecordPage($request->link) ? CatalogueLink::fromUrl($request->link) : null;
        if ($pasted !== null && $pasted['kind'] === CatalogueLink::KIND_CATALOGUE) {
            $links[] = $pasted;
        }

        if ($audiobook !== null) {
            $links[] = static::audible($audiobook);
        }
        if ($novel !== null) {
            array_push($links, ...array_filter(static::forNovel($novel, $owner, false), fn(array $link) => $link['exact']));
            $missing = $novel->isbn_known === false ? static::isbn($novel->isbn) : null;
            if ($missing !== null) {
                $links = array_filter($links, fn(?array $link) => $link === null || $link['url'] !== $missing['url']);
            }
        }

        return static::finish($links, $owner, (string) $request->medium, (string) $request->title, $request->author);
    }

    /**
     * The rules every list shares (class doc).
     *
     * @param  array<?array>  $links  best first, null for none
     * @return list<Link>
     */
    private static function finish(array $links, bool $owner, string $medium, string $title, ?string $author): array
    {
        $kept = [];
        foreach ($links as $link) {
            if ($link === null || ($link['kind'] === CatalogueLink::KIND_SOURCE && !$owner)) {
                continue;
            }
            $kept[$link['kind'] . ':' . ($link['kind'] === CatalogueLink::KIND_SOURCE ? $link['label'] : $link['catalogue'])] ??= $link;
        }
        // The catalogues first (each kind in the order found), so a row of sources never pushes one out.
        $kept = array_values($kept);
        $catalogues = array_filter($kept, fn(array $link) => $link['kind'] === CatalogueLink::KIND_CATALOGUE);
        $sources = array_filter($kept, fn(array $link) => $link['kind'] !== CatalogueLink::KIND_CATALOGUE);

        // What is collected above is always exact: a search only when no catalogue has its page.
        // It comes last, after the sources' own pages, and always has its place.
        $search = $catalogues === [] ? CatalogueLink::search($medium, $title, $author) : null;
        $exact = array_slice([...$catalogues, ...$sources], 0, self::MAX_LINKS - ($search !== null ? 1 : 0));

        return $search !== null ? [...$exact, $search] : $exact;
    }

    /**
     * Is a pasted address a page of its own, not a site's front page or a
     * search ("/", "/search?q=…", Amazon's "/s?k=…")? Only such a page can
     * be the record a request was made from.
     */
    private static function isRecordPage(?string $url): bool
    {
        $path = rtrim((string) parse_url(trim((string) $url), PHP_URL_PATH), '/');

        return $path !== '' && !preg_match('#^/(?:search|s|find)(?:/|$)#i', $path . '/');
    }

    /** An identified comic's run: the address Comic Vine gave for it, else one built from the id. */
    private static function comicVine(Novel $novel): ?array
    {
        $link = CatalogueLink::fromUrl(ComicIdentity::url($novel));

        return $link !== null && $link['catalogue'] === CatalogueLink::COMICVINE
            ? $link
            : CatalogueLink::page(Novel::MEDIUM_COMIC, CatalogueLink::COMICVINE, $novel->comicvine_id);
    }

    private static function audible(Audiobook $audiobook): ?array
    {
        return CatalogueLink::page(NovelRequest::MEDIUM_AUDIOBOOK, CatalogueLink::AUDIBLE, $audiobook->asin, ['region' => $audiobook->audible_region]);
    }

    /**
     * The ISBN of a library file by its requests, digits only: that of the
     * newest book request of the item that has a valid one, or null. For a
     * book that has none stored (`books:backfill-isbn` stores it).
     */
    public static function isbnFromRequests(Novel $novel): ?string
    {
        $requests = NovelRequest::where('novel_id', $novel->id)
            ->where('medium', Novel::MEDIUM_BOOK)
            ->whereNotNull('upload_meta')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'upload_meta']);
        foreach ($requests as $request) {
            $isbn = ((array) $request->upload_meta)['isbn'] ?? null;
            // Written as the link reads it (CatalogueLink): hyphens and spaces are allowed.
            $isbn = is_string($isbn) || is_int($isbn) ? strtoupper((string) preg_replace('/[\s-]+/', '', (string) $isbn)) : '';
            if (Epub::validIsbn($isbn)) {
                return $isbn;
            }
        }

        return null;
    }

    /** An ISBN's Open Library page, or null when it is not a valid one. */
    private static function isbn(mixed $isbn): ?array
    {
        return is_string($isbn) || is_int($isbn)
            ? CatalogueLink::page(Novel::MEDIUM_BOOK, CatalogueLink::OPENLIBRARY, 'isbn:' . $isbn)
            : null;
    }
}
