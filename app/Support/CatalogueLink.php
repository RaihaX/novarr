<?php

namespace App\Support;

use App\Audiobooks\Audible;
use App\Audiobooks\AudibleCatalogue;
use App\Books\AppleBooks;
use App\Books\BookLookup;
use App\Books\Epub;
use App\Books\Hardcover;
use App\BookSeriesInfo;
use App\Novel;
use App\NovelRequest;
use App\Sources\MangaDexSource;

/**
 * A link to a work's page on a catalogue (its "IMDb"): Comic Vine, Open
 * Library, Hardcover, Audible… The one place that knows the catalogues'
 * names and addresses; which link an item gets is App\Services\
 * CatalogueLinks' (this class reads no database and asks no one).
 *
 * A link is {catalogue, label, url, exact, kind}:
 *
 *   exact  true: the record's own page. false: a search, and the label then
 *          says so ("Search Comic Vine"), so a client that prints only the
 *          label cannot mistake it for the record.
 *   kind   catalogue: a neutral catalogue, for every reader. source: a site
 *          Novarr reads chapters from, or one not recognised: the owner's
 *          only (as the source link of a series' page, SourceLabel).
 *
 * An address on the owner's network (SourceLabel::isLocalHost()), or one
 * that is not http(s), never becomes a link.
 *
 * @phpstan-type Link array{catalogue: string, label: string, url: string, exact: bool, kind: string}
 */
final class CatalogueLink
{
    public const NOVELUPDATES = 'novelupdates';

    public const MANGAUPDATES = 'mangaupdates';

    public const MANGADEX = 'mangadex';

    public const COMICVINE = 'comicvine';

    public const OPENLIBRARY = 'openlibrary';

    public const GOOGLE = 'google';

    public const HARDCOVER = 'hardcover';

    public const ITUNES = 'itunes';

    public const AUDIBLE = 'audible';

    public const GOODREADS = 'goodreads';

    public const AMAZON = 'amazon';

    /** Catalogue key => name (the book catalogues' keys are BookLookup's). */
    public const NAMES = [
        self::NOVELUPDATES => 'NovelUpdates',
        self::MANGAUPDATES => 'MangaUpdates',
        self::MANGADEX => 'MangaDex',
        self::COMICVINE => 'Comic Vine',
        self::OPENLIBRARY => BookLookup::SOURCE_NAMES['openlibrary'],
        self::GOOGLE => BookLookup::SOURCE_NAMES['google'],
        self::HARDCOVER => BookLookup::SOURCE_NAMES['hardcover'],
        self::ITUNES => BookLookup::SOURCE_NAMES['itunes'],
        self::AUDIBLE => 'Audible',
        self::GOODREADS => 'Goodreads',
        self::AMAZON => 'Amazon',
    ];

    /** The pseudo-medium of a BOOK series (its Hardcover series page). */
    public const SERIES = 'series';

    /** A neutral catalogue: every reader may see the link. */
    public const KIND_CATALOGUE = 'catalogue';

    /** A site chapters are read from, or an unrecognised one: the owner's only. */
    public const KIND_SOURCE = 'source';

    /** The `catalogue` of a link to a site that is none of NAMES. */
    public const OTHER_SOURCE = 'source';

    /** Media whose record is a book's: the book catalogues have a page for them. */
    private const BOOK_MEDIA = [Novel::MEDIUM_BOOK, Novel::MEDIUM_COMIC, NovelRequest::MEDIUM_AUDIOBOOK];

    /** Amazon's stores (what follows "amazon."): a look-alike on another domain is not Amazon. */
    private const AMAZON_STORES = [
        'com', 'ca', 'com.mx', 'com.br', 'co.uk', 'ie', 'de', 'fr', 'it', 'es', 'nl', 'se', 'pl', 'com.be',
        'com.tr', 'ae', 'sa', 'eg', 'co.za', 'in', 'co.jp', 'sg', 'com.au',
    ];

    /** Added to an Audible address: without it Audible sends a visitor to their own country's store, where the ASIN may not exist. */
    private const AUDIBLE_STAY = 'ipRedirectOverride';

    /** The catalogue's name, or null for an unknown key. */
    public static function name(string $catalogue): ?string
    {
        return self::NAMES[$catalogue] ?? null;
    }

    /**
     * The exact link of a catalogue's own id, or null: the catalogue has no
     * page of that kind for the medium, or the id is not one of its ids (an
     * address is never built from junk).
     *
     * Ids: a slug (NovelUpdates, Hardcover), a uuid (MangaDex), a volume
     * number (Comic Vine), "OL…W" / "OL…M" / "isbn:…" (Open Library), a
     * volume id (Google Books), a number (Apple Books), an ASIN (Audible).
     *
     * @param  array{region?: ?string}  $options  region: the Audible store the ASIN is from (null = the home store)
     * @return ?Link
     */
    public static function page(string $medium, string $catalogue, string|int|null $id, array $options = []): ?array
    {
        $id = (string) $id;
        $book = in_array($medium, self::BOOK_MEDIA, true);
        $slug = preg_match('/^[a-z0-9-]+$/D', $id) === 1;

        $url = match (true) {
            $catalogue === self::NOVELUPDATES && $medium === Novel::MEDIUM_NOVEL => $slug
                ? "https://www.novelupdates.com/series/{$id}/" : null,
            $catalogue === self::MANGADEX && $medium === Novel::MEDIUM_MANGA => preg_match('/^' . MangaDexSource::UUID . '$/Di', $id)
                ? MangaDexSource::seriesUrl(strtolower($id)) : null,
            $catalogue === self::COMICVINE && $medium === Novel::MEDIUM_COMIC => preg_match('/^[1-9]\d*$/D', $id)
                ? "https://comicvine.gamespot.com/volume/4050-{$id}/" : null,
            $catalogue === self::HARDCOVER && $medium === self::SERIES => $slug ? BookSeriesInfo::HARDCOVER_SERIES_URL . $id : null,
            $catalogue === self::HARDCOVER && $book => $slug ? Hardcover::BOOK_URL . $id : null,
            $catalogue === self::OPENLIBRARY && $book => self::openLibraryUrl($id),
            $catalogue === self::GOOGLE && $book => preg_match('/^[A-Za-z0-9_-]+$/D', $id)
                ? "https://books.google.com/books?id={$id}" : null,
            $catalogue === self::ITUNES && $book => preg_match('/^\d+$/D', $id)
                ? 'https://books.apple.com/' . AppleBooks::country() . "/book/id{$id}" : null,
            $catalogue === self::AUDIBLE && $medium === NovelRequest::MEDIUM_AUDIOBOOK => strlen($id) === 10 && Audible::validAsin($id)
                ? self::stayInStore(AudibleCatalogue::storeUrl($id, $options['region'] ?? null)) : null,
            default => null,
        };

        return $url !== null ? self::link($catalogue, $url) : null;
    }

    /**
     * A stored page address as an exact link, named by its host: one of
     * NAMES when it is that catalogue's, else its host (kind source). Null
     * for none, one that is not http(s), or one on the owner's network.
     * The address is kept as it is stored, but for an Audible product's,
     * which is told to stay in its store.
     *
     * An address may be one a reader pasted, so one that a browser and PHP
     * could read as two different hosts (a backslash, white space, a user
     * name before the host) is no link at all.
     *
     * @return ?Link
     */
    public static function fromUrl(?string $url): ?array
    {
        $url = trim((string) $url);
        if (!preg_match('#^https?://#i', $url) || preg_match('/[\s\\\\\x00-\x1f\x7f]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        $host = is_array($parts) ? rtrim(strtolower((string) ($parts['host'] ?? '')), '.') : '';
        if ($host === '' || isset($parts['user']) || isset($parts['pass']) || SourceLabel::isLocalHost($host)) {
            return null;
        }
        $path = (string) ($parts['path'] ?? '');

        $catalogue = self::catalogueOf($host, $path);
        if ($catalogue === null) {
            return [
                'catalogue' => self::OTHER_SOURCE,
                'label' => (string) SourceLabel::forUrl($url),
                'url' => $url,
                'exact' => true,
                'kind' => self::KIND_SOURCE,
            ];
        }
        if ($catalogue === self::AUDIBLE && str_starts_with($path, '/pd/')) {
            $url = self::stayInStore($url);
        }

        return self::link($catalogue, $url);
    }

    /**
     * A search for the title on $catalogue (the medium's defaultCatalogue()
     * when not given): exact false, labelled "Search …". The book
     * catalogues and Audible are asked for the title and its first author,
     * the others (and a book series) for the title alone. Null without a
     * title, or for a catalogue with no search page of its own.
     *
     * @return ?Link
     */
    public static function search(string $medium, string $title, ?string $author = null, ?string $catalogue = null): ?array
    {
        $title = trim($title);
        if ($title === '') {
            return null;
        }
        $catalogue ??= self::defaultCatalogue($medium);
        $first = $medium === self::SERIES ? '' : self::firstAuthor($author);
        $withAuthor = $first !== '' ? "{$title} {$first}" : $title;

        [$page, $query] = match ($catalogue) {
            self::NOVELUPDATES => ['https://www.novelupdates.com/series-finder/', ['sf' => 1, 'sh' => $title]],
            self::MANGAUPDATES => ['https://www.mangaupdates.com/site/search/result', ['search' => $title]],
            self::MANGADEX => ['https://mangadex.org/search', ['q' => $title]],
            self::COMICVINE => ['https://comicvine.gamespot.com/search/', ['i' => 'volume', 'q' => $title]],
            self::OPENLIBRARY => ['https://openlibrary.org/search', ['q' => $withAuthor]],
            self::HARDCOVER => ['https://hardcover.app/search', ['q' => $withAuthor]],
            self::GOOGLE => ['https://www.google.com/search', ['tbm' => 'bks', 'q' => $withAuthor]],
            self::AUDIBLE => [
                'https://' . self::audibleHost(Audible::region()) . '/search',
                ['keywords' => $withAuthor, self::AUDIBLE_STAY => 'true'],
            ],
            default => [null, []],
        };

        return $page !== null
            ? self::link($catalogue, $page . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986), false)
            : null;
    }

    /**
     * The catalogue a medium is searched on. A book's (and only a book's)
     * depends on the catalogues switched on: Hardcover (it needs a token),
     * else Open Library, else Google Books.
     */
    public static function defaultCatalogue(string $medium): string
    {
        return match ($medium) {
            Novel::MEDIUM_MANGA => self::MANGAUPDATES,
            Novel::MEDIUM_COMIC => self::COMICVINE,
            NovelRequest::MEDIUM_AUDIOBOOK => self::AUDIBLE,
            Novel::MEDIUM_BOOK => array_values(array_intersect(
                [self::HARDCOVER, self::OPENLIBRARY, self::GOOGLE],
                BookLookup::sources()
            ))[0] ?? self::OPENLIBRARY,
            self::SERIES => self::HARDCOVER,
            default => self::NOVELUPDATES,
        };
    }

    /** @return Link */
    private static function link(string $catalogue, string $url, bool $exact = true): array
    {
        return [
            'catalogue' => $catalogue,
            'label' => ($exact ? '' : 'Search ') . self::NAMES[$catalogue],
            'url' => $url,
            'exact' => $exact,
            // MangaDex is one of Novarr's own scrape sources.
            'kind' => $catalogue === self::MANGADEX ? self::KIND_SOURCE : self::KIND_CATALOGUE,
        ];
    }

    /** Whose page a public host's is: one of NAMES' keys, or null. $host in lower case. */
    private static function catalogueOf(string $host, string $path): ?string
    {
        $on = fn(string $domain): bool => $host === $domain || str_ends_with($host, '.' . $domain);
        foreach ([
            'comicvine.gamespot.com' => self::COMICVINE,
            'openlibrary.org' => self::OPENLIBRARY,
            'hardcover.app' => self::HARDCOVER,
            'books.apple.com' => self::ITUNES,
            'itunes.apple.com' => self::ITUNES,
            'mangaupdates.com' => self::MANGAUPDATES,
            'novelupdates.com' => self::NOVELUPDATES,
            'goodreads.com' => self::GOODREADS,
            'mangadex.org' => self::MANGADEX,
        ] as $domain => $catalogue) {
            if ($on($domain)) {
                return $catalogue;
            }
        }
        foreach (array_keys(Audible::HOSTS) as $region) {
            if ($on(preg_replace('/^www\./', '', self::audibleHost($region)))) {
                return self::AUDIBLE;
            }
        }

        // Google Books: books.google.<tld>, the Play store's books, and google.<tld>/books/….
        $google = '(?:com|[a-z]{2}|com?\.[a-z]{2})';
        if (preg_match("/^books\.google\.{$google}$/D", $host)
            || ($host === 'play.google.com' && preg_match('#^/store/books(?:/|$)#', $path))
            || (preg_match("/^(?:www\.)?google\.{$google}$/D", $host) && preg_match('#^/books(?:/|$)#', $path))) {
            return self::GOOGLE;
        }

        return preg_match('/^(?:www\.|smile\.)?amazon\.(.+)$/D', $host, $m) && in_array($m[1], self::AMAZON_STORES, true)
            ? self::AMAZON
            : null;
    }

    /** A work's (OL…W), an edition's (OL…M) or an ISBN's (isbn:…, hyphens and spaces allowed) page, or null. */
    private static function openLibraryUrl(string $id): ?string
    {
        if (preg_match('/^OL\d+([WM])$/D', $id, $m)) {
            return 'https://openlibrary.org/' . ($m[1] === 'W' ? 'works' : 'books') . "/{$id}";
        }
        if (!str_starts_with($id, 'isbn:')) {
            return null;
        }
        $isbn = strtoupper((string) preg_replace('/[\s-]+/', '', substr($id, 5)));

        return Epub::validIsbn($isbn) ? "https://openlibrary.org/isbn/{$isbn}" : null;
    }

    /** A region's store ("www.audible.co.uk"), from the API's host. */
    private static function audibleHost(string $region): string
    {
        return (string) preg_replace('/^api\./', 'www.', Audible::HOSTS[$region]);
    }

    /** An Audible address with AUDIBLE_STAY, unless it already says; its other parameters and its fragment kept. */
    private static function stayInStore(string $url): string
    {
        [$page, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$path, $query] = array_pad(explode('?', $page, 2), 2, '');
        parse_str($query, $params);
        if (isset($params[self::AUDIBLE_STAY])) {
            return $url;
        }
        $query = rtrim($query, '&');

        return $path . '?' . ($query !== '' ? $query . '&' : '') . self::AUDIBLE_STAY . '=true'
            . ($fragment !== null ? '#' . $fragment : '');
    }

    /** "Terry Pratchett" of "Terry Pratchett & Neil Gaiman" (also "…, …" and "… and …"); '' for none. */
    private static function firstAuthor(?string $author): string
    {
        return trim((preg_split('/,| & | and /iu', trim((string) $author), 2) ?: [''])[0]);
    }
}
