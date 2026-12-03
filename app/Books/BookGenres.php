<?php

namespace App\Books;

/**
 * The shelves and genres Discover → Books can be browsed by: Fiction and
 * Non-fiction, each with its genres, every one an Open Library search
 * expression (App\Sources\BookCatalogueSource::genrePage()).
 *
 * Open Library's subject tags are noisy (a "science fiction" tag alone
 * brings Harry Potter, a "history" tag alone brings novels and self-help),
 * so each query was checked by hand against Open Library's first page:
 * a fiction genre always ANDs subject:fiction, and a non-fiction genre
 * always excludes it (and, where self-help crowded in, self-help too).
 * Some use a library cataloguer's tag ("fantasy fiction", "world history")
 * because it gave a cleaner first page than the plain word; others use the
 * plain word because the cataloguer's tag is rarely on new books, which
 * left the Recent chart all but empty.
 *
 * A genre travels as one flat string (the `genre` parameter of the browse
 * API): a shelf alone ("fiction", "nonfiction": All fiction / All
 * non-fiction) or a shelf and a genre ("fiction:fantasy"). normalize()
 * answers null for anything else, which callers treat as no genre at all.
 */
final class BookGenres
{
    public const FICTION = 'fiction';

    public const NONFICTION = 'nonfiction';

    /** Between the shelf and the genre in the flat form ("fiction:fantasy"). */
    public const SEPARATOR = ':';

    /** A shelf: its name, the "All …" name, its own query and its genres, in display order. */
    public const SHELVES = [
        self::FICTION => [
            'name' => 'Fiction',
            'all' => 'All fiction',
            'query' => 'subject:fiction',
            'genres' => [
                ['id' => 'fantasy', 'name' => 'Fantasy', 'query' => 'subject:fiction subject:"fantasy fiction"'],
                ['id' => 'science-fiction', 'name' => 'Science fiction', 'query' => 'subject:fiction subject:"fiction, science fiction, general" -subject:horror -subject:"fantasy fiction"'],
                ['id' => 'mystery', 'name' => 'Mystery & crime', 'query' => 'subject:fiction subject:"fiction, mystery & detective, general"'],
                ['id' => 'thriller', 'name' => 'Thriller', 'query' => 'subject:fiction subject:"fiction, thrillers, general" -subject:fantasy'],
                ['id' => 'romance', 'name' => 'Romance', 'query' => 'subject:fiction subject:romance -subject:fantasy -subject:"young adult fiction"'],
                ['id' => 'horror', 'name' => 'Horror', 'query' => 'subject:fiction subject:horror -subject:romance -subject:"young adult fiction"'],
                ['id' => 'historical-fiction', 'name' => 'Historical fiction', 'query' => 'subject:fiction subject:"historical fiction"'],
                ['id' => 'young-adult', 'name' => 'Young adult', 'query' => 'subject:fiction subject:"young adult fiction"'],
                ['id' => 'literary', 'name' => 'Literary fiction', 'query' => 'subject:fiction subject:"literary fiction"'],
                ['id' => 'humour', 'name' => 'Humour', 'query' => 'subject:fiction subject:"fiction, humorous" -subject:"juvenile fiction"'],
            ],
        ],
        self::NONFICTION => [
            'name' => 'Non-fiction',
            'all' => 'All non-fiction',
            'query' => 'subject:nonfiction -subject:fiction',
            'genres' => [
                ['id' => 'biography', 'name' => 'Biography & memoir', 'query' => 'subject:biography -subject:fiction'],
                ['id' => 'history', 'name' => 'History', 'query' => 'subject:"world history" -subject:fiction -subject:"political science"'],
                ['id' => 'science', 'name' => 'Science', 'query' => '(subject:"popular science" OR (subject:science subject:"popular works")) -subject:fiction -subject:"self-help" -subject:biography'],
                ['id' => 'business', 'name' => 'Business & money', 'query' => 'subject:business -subject:fiction -subject:"self-help" -subject:success'],
                ['id' => 'self-help', 'name' => 'Self-help', 'query' => 'subject:"self-help" -subject:fiction'],
                ['id' => 'psychology', 'name' => 'Psychology', 'query' => '(subject:"cognitive psychology" OR subject:"social psychology") -subject:fiction -subject:"self-help"'],
                ['id' => 'philosophy', 'name' => 'Philosophy', 'query' => 'subject:philosophy -subject:fiction -subject:"self-help" -subject:"spiritual life" -subject:science -subject:biography'],
                ['id' => 'health', 'name' => 'Health', 'query' => 'subject:health -subject:fiction -subject:"self-help" -subject:biography'],
                ['id' => 'true-crime', 'name' => 'True crime', 'query' => 'subject:"true crime" -subject:fiction'],
                ['id' => 'travel', 'name' => 'Travel', 'query' => '(subject:"description and travel" OR subject:"travel writing" OR subject:"voyages and travels") -subject:fiction'],
                ['id' => 'politics', 'name' => 'Politics', 'query' => 'subject:politics -subject:fiction -subject:"self-help" -subject:biography -subject:business'],
            ],
        ],
    ];

    /**
     * The charts a shelf (with or without a genre) offers, in display order:
     * the browse list ids already used elsewhere, so a request made from a
     * genre page names a list the API knows. Open Library's own "trending"
     * sort is too noisy to use.
     */
    public const CHARTS = [
        'popular' => ['name' => 'Most read', 'sort' => 'readinglog'],
        'trending' => ['name' => 'Reading now', 'sort' => 'currently_reading'],
        'top' => ['name' => 'Top rated', 'sort' => 'rating'],
        'new' => ['name' => 'Recent', 'sort' => 'readinglog'],
    ];

    /** The chart Recent covers this many calendar years, this one included. */
    public const RECENT_YEARS = 2;

    /** The longest flat genre string accepted (request validation). */
    public const MAX_LENGTH = 64;

    /** The flat form of a known shelf or shelf + genre, or null for anything else (absent, unknown, not a string). */
    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));
        if ($value === '' || strlen($value) > self::MAX_LENGTH) {
            return null;
        }
        [$shelf, $genre] = array_pad(explode(self::SEPARATOR, $value, 2), 2, null);
        if (!isset(self::SHELVES[$shelf])) {
            return null;
        }
        if ($genre === null) {
            return $shelf;
        }

        return self::genre($shelf, $genre) !== null ? $shelf . self::SEPARATOR . $genre : null;
    }

    /** The shelf of a normalized genre string ("fiction" for "fiction:fantasy"). */
    public static function shelfOf(string $genre): string
    {
        return explode(self::SEPARATOR, $genre, 2)[0];
    }

    /** What the reader sees for a normalized genre: "Fantasy", or "All fiction" for the shelf alone. */
    public static function name(string $genre): string
    {
        $found = self::find($genre);

        return $found === null ? '' : ($found['genre']['name'] ?? $found['shelf']['all']);
    }

    /** The Open Library search expression of a normalized genre, or null when it is not one. */
    public static function query(string $genre): ?string
    {
        $found = self::find($genre);

        return $found === null ? null : ($found['genre']['query'] ?? $found['shelf']['query']);
    }

    /**
     * The search.json parameters q and sort for one chart of a genre, or
     * null for an unknown genre or chart. Recent narrows the query to works
     * first published this year or the year before ($year: this year,
     * passed by tests).
     *
     * @return ?array{q: string, sort: string}
     */
    public static function search(string $genre, string $chart, ?int $year = null): ?array
    {
        $query = self::query($genre);
        if ($query === null || !isset(self::CHARTS[$chart])) {
            return null;
        }
        if ($chart === 'new') {
            $year ??= (int) now()->year;
            $query .= ' first_publish_year:[' . ($year - self::RECENT_YEARS + 1) . ' TO ' . $year . ']';
        }

        return ['q' => $query, 'sort' => self::CHARTS[$chart]['sort']];
    }

    /** @return array<int, array{id: string, name: string}> the charts, as the browse API lists them */
    public static function charts(): array
    {
        return array_map(fn(string $id) => ['id' => $id, 'name' => self::CHARTS[$id]['name']], array_keys(self::CHARTS));
    }

    /**
     * The whole taxonomy for API clients: the shelves (id, name, the "All …"
     * name), their genres (id in the flat form to send back, and name), and
     * the charts offered once a shelf is chosen.
     *
     * @return array{shelves: array<int, array{id: string, name: string, all_name: string, genres: array<int, array{id: string, name: string}>}>, lists: array<int, array{id: string, name: string}>}
     */
    public static function taxonomy(): array
    {
        $shelves = [];
        foreach (self::SHELVES as $id => $shelf) {
            $shelves[] = [
                'id' => $id,
                'name' => $shelf['name'],
                'all_name' => $shelf['all'],
                'genres' => array_map(fn(array $g) => ['id' => $id . self::SEPARATOR . $g['id'], 'name' => $g['name']], $shelf['genres']),
            ];
        }

        return ['shelves' => $shelves, 'lists' => self::charts()];
    }

    /** @return ?array{shelf: array, genre: ?array} */
    private static function find(string $genre): ?array
    {
        [$shelfId, $genreId] = array_pad(explode(self::SEPARATOR, $genre, 2), 2, null);
        $shelf = self::SHELVES[$shelfId] ?? null;
        if ($shelf === null) {
            return null;
        }
        if ($genreId === null) {
            return ['shelf' => $shelf, 'genre' => null];
        }
        $found = self::genre($shelfId, $genreId);

        return $found === null ? null : ['shelf' => $shelf, 'genre' => $found];
    }

    private static function genre(string $shelf, string $id): ?array
    {
        foreach (self::SHELVES[$shelf]['genres'] ?? [] as $genre) {
            if ($genre['id'] === $id) {
                return $genre;
            }
        }

        return null;
    }
}
