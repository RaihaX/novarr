<?php

namespace App\Services;

use App\Books\AuthorNames;
use App\Novel;
use App\Sources\SourceResolver;

/**
 * Is a series already in the library? The one matcher every add path uses
 * (Discover marking, the web add forms, POST /api/v1/novels, novel:create),
 * so the same work is not added twice from two sources.
 *
 * A candidate is the library series it duplicates when:
 *   - its URL is the same source page (per-source slug, else the normalised
 *     URL) — `by` "source"; or
 *   - its title, or one of its alternative titles, normalises (normalize())
 *     to the title of a series of the same medium (for a book, also to one
 *     of the book's alternative titles: its names before the library's
 *     naming) — `by` "title".
 *
 * Books also match through a trailing series note (seriesNote()): a
 * catalogue's "Return of the Thief (Queen's Thief Book 6)" is the library's
 * "Return of the Thief" (and the other way round) when the note is a series
 * note for that book (isSeriesNote(): a numbered position, the book's own
 * series, or "A Novel") and the authors do not contradict
 * (App\Books\AuthorNames::compatible(); an unknown author never does).
 * Only one side may carry the note: "X (Book 1)" and "X (Book 2)" stay apart,
 * as do "Title (2019)" and "Title". Novels, manga and comics never use it.
 *
 * Otherwise exact match on the normalised form only, never similarity: "Solo
 * Leveling" and "Solo Leveling: Ragnarok" stay different works. Two works
 * can still share a title, so a title match is a warning the add paths let
 * the user override (force); a source match is the same page and is not.
 *
 * Soft-deleted novels are not in the library and never match.
 */
class DuplicateSeries
{
    /**
     * Trailing bracketed tags that say how a copy is published, not which
     * work it is: "Solo Leveling (Official)", "Berserk [Colored]". Only
     * these words are dropped, so "Title (2019)" stays apart from "Title".
     */
    public const TAGS = [
        'official', 'colored', 'coloured', 'full color', 'full colour', 'color', 'colour',
        'manga', 'manhwa', 'manhua', 'webtoon', 'comic', 'novel', 'light novel', 'web novel',
        'wn', 'ln', 'raw', 'english', 'eng', 'en', 'digital', 'remastered', 'uncensored',
    ];

    /** The kinds of match match() reports. */
    public const BY_SOURCE = 'source';
    public const BY_TITLE = 'title';

    /**
     * The comparable form of a title: lower case, accents and punctuation
     * dropped, no whitespace at all, "&" read as "and", a leading "the"
     * ignored, trailing publication tags (TAGS) removed. '' when nothing
     * comparable is left.
     */
    public static function normalize(string $title): string
    {
        $title = html_entity_decode(trim($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = mb_strtolower($title);

        // Accents: decompose, then drop the combining marks ("é" → "e").
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($title, \Normalizer::FORM_KD);
            if (is_string($decomposed)) {
                $title = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $title;
            }
        }

        // Trailing "(Official)" / "[Colored]" / "(WN)" … possibly several.
        $tags = implode('|', array_map(fn($tag) => preg_quote($tag, '/'), self::TAGS));
        do {
            $before = $title;
            $title = preg_replace('/\s*[\(\[\{]\s*(?:' . $tags . ')\s*[\)\]\}]\s*$/u', '', $title) ?? $title;
        } while ($title !== $before);

        $title = str_replace('&', ' and ', $title);
        // Words only: punctuation becomes a separator, for the "the" check.
        $title = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', str_replace(["'", "\u{2019}"], '', $title)) ?? '');
        $title = preg_replace('/^the\s+/u', '', $title) ?? $title;

        return str_replace(' ', '', $title);
    }

    /**
     * The library, for any number of match() calls from one query: per-source
     * slugs (Source::librarySlug()), normalised URLs, and normalised titles
     * per medium, each mapping to a novel id. The lowest id wins a shared key.
     * For the series-note pass (books only): each book's author, series and
     * own note ("books": id => {author, series, note}), the books without a
     * note by normalised name ("bare": name => ids) and the books whose name
     * ends in a bracketed note by their normalised bare name ("noted":
     * bare name => ids); ids lowest first.
     *
     * "book_titles" lists every book of a normalised title (its name and
     * alternative titles; id => id, lowest first), where "titles" keeps one.
     *
     * @return array{slugs: array<string, array<string, int>>, urls: array<string, int>, titles: array<string, array<string, int>>, books: array<int, array{author: ?string, series: ?string, note: ?string}>, bare: array<string, list<int>>, noted: array<string, list<int>>, book_titles: array<string, array<int, int>>}
     */
    public function index(): array
    {
        $index = ['slugs' => [], 'urls' => [], 'titles' => [], 'books' => [], 'bare' => [], 'noted' => [], 'book_titles' => []];
        $sources = SourceResolver::all();

        foreach (Novel::query()->orderBy('id')->get(['id', 'name', 'translator_url', 'medium', 'author', 'series', 'alternative_titles']) as $novel) {
            $id = (int) $novel->id;
            $url = (string) $novel->translator_url;
            if ($url !== '') {
                $index['urls'][Discover::normalizeUrl($url)] ??= $id;
                foreach ($sources as $key => $source) {
                    if (($slug = $source->librarySlug($url, stored: true)) !== null) {
                        $index['slugs'][$key][$slug] ??= $id;
                    }
                }
            }

            // Its name; for a book also its alternative titles (the names it
            // had before the library's naming, BookLibrary::naming(), so
            // "Evershore: Skyward Flight: Novella 3" is still the library's
            // "Evershore"). Other media's alternative titles are NovelUpdates'
            // names of a series, and stay out of this index.
            $title = self::normalize((string) $novel->name);
            if ($title !== '') {
                $index['titles'][(string) ($novel->medium ?: Novel::MEDIUM_NOVEL)][$title] ??= $id;
            }
            if ($novel->medium === Novel::MEDIUM_BOOK) {
                foreach ((array) ($novel->alternative_titles ?? []) as $alternative) {
                    if (is_string($alternative) && ($key = self::normalize($alternative)) !== '') {
                        $index['titles'][Novel::MEDIUM_BOOK][$key] ??= $id;
                        $index['book_titles'][$key][$id] = $id;
                    }
                }
                // Every book of a title, not only the first: two authors can
                // share one ("Defiant"), and match() tells them apart.
                if ($title !== '') {
                    $index['book_titles'][$title][$id] = $id;
                }
            }

            if ($novel->medium === Novel::MEDIUM_BOOK && $title !== '') {
                $split = self::noteOf((string) $novel->name);
                $index['books'][$id] = [
                    'author' => trim((string) $novel->author) !== '' ? (string) $novel->author : null,
                    'series' => trim((string) $novel->series) !== '' ? (string) $novel->series : null,
                    'note' => $split['note'] ?? null,
                ];
                if ($split !== null) {
                    $index['noted'][self::normalize($split['title'])][] = $id;
                } else {
                    $index['bare'][$title][] = $id;
                }
            }
        }

        return $index;
    }

    /**
     * The library series a candidate is, against an index(): the same source
     * page first, then a title (or alternative title) of the same medium
     * (a book's only when $author, if known, does not contradict the library
     * book's: bookOfTitle()), then, for a book, a title that differs only by
     * a trailing series note
     * (seriesNoteMatch(); $author, when known, must not contradict the
     * library book's). A null medium compares titles across both libraries
     * (exact titles only).
     *
     * @param  string[]  $titles  the title, then any alternative titles
     * @return ?array{id: int, by: string}
     */
    public function match(array $index, ?string $medium, array $titles, ?string $url = null, ?string $author = null): ?array
    {
        $url = trim((string) $url);
        if ($url !== '') {
            foreach ($index['slugs'] as $key => $slugs) {
                $slug = SourceResolver::get($key)?->librarySlug($url);
                if ($slug !== null && isset($slugs[$slug])) {
                    return ['id' => $slugs[$slug], 'by' => self::BY_SOURCE];
                }
            }
            $normalized = Discover::normalizeUrl($url);
            if (isset($index['urls'][$normalized])) {
                return ['id' => $index['urls'][$normalized], 'by' => self::BY_SOURCE];
            }
        }

        $byMedium = $medium !== null ? [$index['titles'][$medium] ?? []] : array_values($index['titles']);
        foreach ($titles as $title) {
            $key = self::normalize((string) $title);
            if ($key === '') {
                continue;
            }
            foreach ($byMedium as $known) {
                if (!isset($known[$key])) {
                    continue;
                }
                $id = $known[$key];
                // A book's title alone can be two books: when both sides name
                // an author they must not contradict (bookOfTitle()).
                if (isset($index['books'][$id])) {
                    $id = self::bookOfTitle($index, $key, $id, $author);
                    if ($id === null) {
                        continue;
                    }
                }

                return ['id' => $id, 'by' => self::BY_TITLE];
            }
        }

        if ($medium === Novel::MEDIUM_BOOK) {
            foreach ($titles as $title) {
                $id = $this->seriesNoteMatch($index, (string) $title, $author);
                if ($id !== null) {
                    return ['id' => $id, 'by' => self::BY_TITLE];
                }
            }
        }

        return null;
    }

    /**
     * The library book of this normalised title that $author may have
     * written: the first (lowest id) whose author does not contradict
     * (AuthorNames::compatible(): a side that names nobody never does), or
     * null when every book of the title is by somebody else. "Defiant" by
     * Brandon Sanderson is not the library's "Defiant" by another author,
     * so it can still be asked for; without an author the title decides, as
     * it always did.
     */
    private static function bookOfTitle(array $index, string $key, int $first, ?string $author): ?int
    {
        foreach ($index['book_titles'][$key] ?? [$first] as $id) {
            $book = $index['books'][$id] ?? null;
            if ($book === null || AuthorNames::compatible($author, $book['author'])) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * The library book (lowest id) this book title is apart from a trailing
     * series note on one side only: "Return of the Thief (Queen's Thief
     * Book 6)" against the library's "Return of the Thief", or "Return of the
     * Thief" against the library's "Return of the Thief (Book 6)". The note
     * must be a series note for that book (isSeriesNote()) and the authors
     * must not contradict. Null when none.
     */
    private function seriesNoteMatch(array $index, string $title, ?string $author): ?int
    {
        $books = $index['books'] ?? [];
        $split = self::noteOf($title);
        if ($split !== null) {
            // (a) The title carries the note; the library book has none.
            $note = $split['note'];
            $ids = $index['bare'][self::normalize($split['title'])] ?? [];
        } else {
            // (b) The library book carries the note; the title has none.
            $note = null;
            $ids = $index['noted'][self::normalize($title)] ?? [];
        }

        foreach ($ids as $id) {
            $book = $books[$id] ?? null;
            if ($book === null || ($note ?? $book['note']) === null) {
                continue;
            }
            if (self::isSeriesNote($note ?? $book['note'], $book['series']) && AuthorNames::compatible($author, $book['author'])) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * Can two titles name the same book? Yes when they are equal
     * (normalize()), or when only one of them carries more: a trailing series
     * note ("Drumindor (The Rise and Fall, Book 2)", isSeriesNote(); $series
     * when known) or a subtitle after ": " or " - " ("Drumindor: A Novel").
     * Two different notes or subtitles are two books, and so are two titles
     * by one author. A title with nothing comparable is never the same.
     */
    public static function sameBookTitle(string $a, string $b, ?string $series = null): bool
    {
        $keyA = self::normalize($a);
        $keyB = self::normalize($b);
        if ($keyA === '' || $keyB === '') {
            return false;
        }

        return $keyA === $keyB
            || in_array($keyB, self::shorterTitles($a, $series), true)
            || in_array($keyA, self::shorterTitles($b, $series), true);
    }

    /**
     * A book title's normalised forms without its series note, and without
     * its subtitle (sameBookTitle()).
     *
     * @return list<string>
     */
    private static function shorterTitles(string $title, ?string $series): array
    {
        $forms = [];
        $split = self::noteOf($title);
        if ($split !== null && self::isSeriesNote($split['note'], $series)) {
            $title = $split['title'];
            $forms[] = self::normalize($title);
        }
        // Every separator: "Star Wars: Thrawn: Alliances" is also "Star Wars: Thrawn".
        preg_match_all('/:\s+|\s[-\x{2013}\x{2014}]\s+/u', $title, $separators, PREG_OFFSET_CAPTURE);
        foreach ($separators[0] as [, $at]) {
            $forms[] = self::normalize(substr($title, 0, (int) $at));
        }

        return array_values(array_filter($forms, fn(string $form) => $form !== ''));
    }

    /**
     * splitNote(), when the note is more than a publication tag (TAGS, which
     * normalize() already drops: "Dune (Novel)" is plain "Dune") and the
     * bare title has a comparable form; else null.
     *
     * @return ?array{title: string, note: string}
     */
    private static function noteOf(string $title): ?array
    {
        $split = self::splitNote($title);
        if ($split === null) {
            return null;
        }
        $bare = self::normalize($split['title']);

        return $bare !== '' && $bare !== self::normalize($title) ? $split : null;
    }

    /**
     * A title's trailing bracketed note, "(...)" or "[...]" at the very end:
     * ['title' => the bare title before it, 'note' => the text inside],
     * both trimmed. Null when the title does not end in one, or nothing is
     * left on either side.
     *
     * @return ?array{title: string, note: string}
     */
    public static function splitNote(string $title): ?array
    {
        if (!preg_match('/^(.*?)\s*(?:\(([^()]*)\)|\[([^\[\]]*)\])\s*$/su', trim($title), $m)) {
            return null;
        }
        $bare = trim($m[1]);
        $note = trim(($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));

        return $bare !== '' && $note !== '' ? ['title' => $bare, 'note' => $note] : null;
    }

    /**
     * Is a bracketed note a series note for a book of this series? It gives
     * a numbered position ("Book 6", "Bk. 2", "Volume 3", "Vol 1", "Part 2",
     * "#1", "Dune #1", "The Stormlight Archive, 1"); or it names the book's
     * series (normalised, the series at least 3 characters: "Tales of the
     * Frostborn Short Story" for "Frostborn"); or it is "A Novel". A year
     * ("2019") is not.
     */
    public static function isSeriesNote(string $note, ?string $series = null): bool
    {
        $note = trim($note);
        if ($note === '') {
            return false;
        }
        if (preg_match('/^a\s+novel$/iu', $note)) {
            return true;
        }
        if (preg_match('/(?:\b(?:book|bk|volume|vol|part)\.?\s*|#\s*)\d+(?:\.\d+)?\b/iu', $note)
            || preg_match('/,\s*\d+(?:\.\d+)?$/u', $note)) {
            return true;
        }
        $series = self::normalize((string) $series);

        return mb_strlen($series) >= 3 && str_contains(self::normalize($note), $series);
    }

    /**
     * The library series a new title/URL would duplicate, or null. The
     * medium is the URL's source's when not given (novel without a URL).
     *
     * @param  string[]  $alternativeTitles
     * @return ?array{novel: Novel, by: string}
     */
    public function find(string $title, ?string $medium = null, array $alternativeTitles = [], ?string $url = null): ?array
    {
        $medium ??= self::mediumFor($url);
        $match = $this->match($this->index(), $medium, array_merge([$title], $alternativeTitles), $url);
        if ($match === null) {
            return null;
        }

        $novel = Novel::find($match['id']);

        return $novel === null ? null : ['novel' => $novel, 'by' => $match['by']];
    }

    /** The medium a series from this URL is (its source's); a novel without one. */
    public static function mediumFor(?string $url): string
    {
        $url = trim((string) $url);

        return $url !== '' ? SourceResolver::mediumForUrl($url) : Novel::MEDIUM_NOVEL;
    }

    /**
     * The existing series as the API and the web refusal describe it:
     * id, title and source (the host of its source URL; null without one).
     *
     * @return array{id: int, title: string, source: ?string}
     */
    public static function describe(Novel $novel): array
    {
        return [
            'id' => (int) $novel->id,
            'title' => (string) $novel->name,
            'source' => self::sourceHost((string) $novel->translator_url),
        ];
    }

    /** "mangadex.org" for "https://www.mangadex.org/title/…"; null without a host. */
    public static function sourceHost(string $url): ?string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return preg_replace('/^www\./i', '', strtolower($host));
    }

    /**
     * "“Solo Leveling” is already in your library (from mangadex.org)." —
     * the one sentence every add path shows for a duplicate.
     */
    public static function message(Novel $novel): string
    {
        $source = self::sourceHost((string) $novel->translator_url);

        return "\u{201C}{$novel->name}\u{201D} is already in your library" . ($source !== null ? " (from {$source})" : '') . '.';
    }
}
