<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\Books\BookLibrary;
use App\Novel;
use App\Services\DuplicateSeries;
use Illuminate\Support\Str;

/**
 * Which book an audiobook is the audiobook of.
 *
 * Automatic (autoMatch(), right after an import): the title (album tag,
 * else title tag, else the file / folder name) cleaned of what audiobook
 * releases add to it ("(Unabridged)", "[…]", "- Audiobook", "read by …"),
 * and the author (album_artist / artist tags), looked up with the Books
 * library's own rule (App\Books\BookLibrary::existing(): the same
 * normalised title among the books, incl. books moved to Novels, sharing
 * an author's surname). A folder named "Author - Title" is tried both ways
 * round when the tags say nothing.
 *
 * Linked automatically only when it is confident: the title matches AND
 * both sides name an author that agrees. Otherwise the audiobook is
 * `unmatched` with a note saying why, for the owner to decide on the
 * Audiobooks page (match()): a book, or standalone (no book).
 *
 * A book can have several audiobooks (the stories of a collection), but
 * only the owner links more than one: an import that confidently matches a
 * book which already has an audiobook stays unmatched ("this book already
 * has an audiobook": it is probably another edition of the same recording),
 * and the owner decides (match(): "Add as another part"). suggestions()
 * points the owner at the collection an audiobook is probably a part of
 * (a book named after its series); it is never applied by itself.
 */
class AudiobookMatcher
{
    public const NOTE_ALREADY_LINKED = 'this book already has an audiobook';

    public const NOTE_NO_BOOK = 'no book in the library has this title and author';

    public const NOTE_NO_AUTHOR = 'a book has this title, but the author could not be compared';

    /** The Books library as suggestions() reads it (id, name, author), once per matcher. */
    private ?\Illuminate\Support\Collection $suggestionBooks = null;

    /**
     * Link $audiobook to its book when confident, else mark it unmatched
     * with the reason. Saves it.
     *
     * @param  array{title?: ?string, author?: ?string, source_name?: ?string}  $hints  the import's raw title / author
     */
    public function autoMatch(Audiobook $audiobook, array $hints = []): Audiobook
    {
        [$book, $note] = $this->find($audiobook, $hints);

        if ($book !== null) {
            $audiobook->forceFill(['novel_id' => (int) $book->id, 'status' => Audiobook::STATUS_READY, 'match_note' => null]);
        } else {
            $audiobook->forceFill(['novel_id' => null, 'status' => Audiobook::STATUS_UNMATCHED, 'match_note' => $note]);
        }
        $audiobook->save();

        return $audiobook;
    }

    /**
     * A book was just added to the library (BookLibrary::import()): the
     * audiobooks still waiting for the owner (unmatched; never a standalone
     * one, that was the owner's choice) that are probably of it (one of
     * candidates()' titles is sameTitle() as its name) are matched again
     * with the usual confident rule (find()). Those it finds are linked;
     * the others are left exactly as they were (status and note). A book
     * that already has an audiobook is not linked a second one (find()).
     *
     * @return int  how many were linked
     */
    public function recheckFor(Novel $book): int
    {
        $name = (string) $book->name;
        // A name with nothing to compare would be "the same title" as any (sameTitle()).
        if (DuplicateSeries::normalize(static::cleanTitle($name)) === '') {
            return 0;
        }
        $linked = 0;
        foreach (Audiobook::where('status', Audiobook::STATUS_UNMATCHED)->whereNull('novel_id')->orderBy('id')->get() as $audiobook) {
            $titles = array_map(fn(array $pair) => $pair[0], $this->candidates($audiobook));
            if (!collect($titles)->contains(fn(string $title) => static::sameTitle($title, $name))) {
                continue;
            }
            [$found] = $this->find($audiobook);
            if ($found === null) {
                continue;
            }
            $audiobook->forceFill(['novel_id' => (int) $found->id, 'status' => Audiobook::STATUS_READY, 'match_note' => null])->save();
            $linked++;
        }

        return $linked;
    }

    /**
     * The expected book for this inbox entry: the owner grabbed the download
     * for $novelId (App\Downloads\AudiobookGrabs), so it is linked to that
     * book without guessing, also when the book already has audiobooks (the
     * owner went looking for another part of it). When that cannot be (the
     * book is gone, or is not a book) it is matched as any other import
     * (autoMatch()).
     */
    public function expected(Audiobook $audiobook, int $novelId, array $hints = []): Audiobook
    {
        // The files can overrule the grab: a download whose own title names
        // ANOTHER book of the library ("A Court of Splintered Harmony",
        // grabbed for "A Court of Thorns and Roses") is linked to that book.
        // Tags that name no library book ("TFE Unabr") do not overrule it.
        $expectedBook = \App\Novel::find($novelId);
        $fileTitle = $hints['title'] ?? $audiobook->title;
        if ($expectedBook !== null && !static::sameTitle($fileTitle, (string) $expectedBook->name)) {
            [$other] = $this->find($audiobook, $hints);
            if ($other !== null && (int) $other->id !== (int) $expectedBook->id) {
                \Illuminate\Support\Facades\Log::info("Audiobooks: #{$audiobook->id} was grabbed for “{$expectedBook->name}”, but its files are “{$fileTitle}”, which the library has: linked to that book.");
                $audiobook->forceFill(['novel_id' => (int) $other->id, 'status' => Audiobook::STATUS_READY, 'match_note' => null])->save();

                return $audiobook->refresh();
            }
        }

        $refused = $this->match($audiobook, $novelId);
        if ($refused === null) {
            return $audiobook->refresh();
        }
        \Illuminate\Support\Facades\Log::info("Audiobooks: #{$audiobook->id} was grabbed for book {$novelId}, but: {$refused} Matching it as usual.");

        return $this->autoMatch($audiobook, $hints);
    }

    /**
     * The confident book for $audiobook, or [null, why not].
     *
     * @return array{0: ?Novel, 1: ?string}
     */
    public function find(Audiobook $audiobook, array $hints = []): array
    {
        $note = self::NOTE_NO_BOOK;
        foreach ($this->candidates($audiobook, $hints) as [$title, $author]) {
            $book = BookLibrary::existing($title, $author);
            if ($book === null) {
                continue;
            }
            if (trim((string) $author) === '' || trim((string) $book->author) === '') {
                $note = self::NOTE_NO_AUTHOR;

                continue;
            }
            if (Audiobook::where('novel_id', $book->id)->whereKeyNot($audiobook->id ?? 0)->exists()) {
                $note = self::NOTE_ALREADY_LINKED;

                continue;
            }

            return [$book, null];
        }

        return [null, $note];
    }

    /**
     * The (title, author) pairs tried, best first: the cleaned title with
     * the tags' author (the import's raw title, the stored title, then
     * original_title, the files' own before the library renamed it), then the catalogue's title / author (hints
     * catalogue_title / catalogue_author: Audible's, AudiobookEnricher),
     * then an "Author - Title" name read both ways, then a "Series 01 -
     * Title" name's last piece with the tags' author.
     *
     * @return list<array{0: string, 1: ?string}>
     */
    public function candidates(Audiobook $audiobook, array $hints = []): array
    {
        $author = $hints['author'] ?? $audiobook->author;
        $titles = array_values(array_unique(array_filter([
            static::cleanTitle((string) ($hints['title'] ?? $audiobook->title)),
            static::cleanTitle((string) $audiobook->title),
            // What the files called it before the library's naming (AudiobookNaming).
            static::cleanTitle((string) $audiobook->original_title),
        ])));

        $out = [];
        foreach ($titles as $title) {
            $out[] = [$title, $author];
        }
        // Then the catalogue's (Audible's) canonical title and author, when it was found there.
        $catalogueTitle = static::cleanTitle((string) ($hints['catalogue_title'] ?? ''));
        if ($catalogueTitle !== '') {
            $catalogueAuthor = $hints['catalogue_author'] ?? null;
            $out[] = [$catalogueTitle, $catalogueAuthor ?: $author];
            if ($catalogueAuthor && $author) {
                $out[] = [$catalogueTitle, $author];
            }
            foreach ($titles as $title) {
                if ($catalogueAuthor) {
                    $out[] = [$title, $catalogueAuthor];
                }
            }
        }

        // "Brandon Sanderson - The Final Empire": no author tag, the name says it.
        foreach (array_filter([$hints['source_name'] ?? null, $audiobook->source_name, $audiobook->title]) as $name) {
            $name = static::cleanTitle(pathinfo((string) $name, PATHINFO_EXTENSION) !== '' && AudiobookLibrary::isAudio((string) $name)
                ? pathinfo((string) $name, PATHINFO_FILENAME)
                : (string) $name);
            $pieces = preg_split('/\s+[-–—]\s+/u', $name) ?: [];
            if (count($pieces) === 2) {
                [$a, $b] = array_map('trim', $pieces);
                $out[] = [$b, $a];
                $out[] = [$a, $b];
            }
            // "Skyward 01 - Skyward" whose tags call it "Skyward 01": the
            // name's last piece is the title, by the tags' author. Only the
            // last piece: the first is as often the series, which can be
            // another book's title ("Dune - Dune Messiah").
            if (count($pieces) >= 2 && trim((string) $author) !== '') {
                $out[] = [trim((string) end($pieces)), $author];
            }
        }

        $seen = [];

        return array_values(array_filter($out, function ($pair) use (&$seen) {
            $key = DuplicateSeries::normalize($pair[0]) . '|' . mb_strtolower((string) $pair[1]);
            if ($pair[0] === '' || isset($seen[$key])) {
                return false;
            }

            return $seen[$key] = true;
        }));
    }

    /**
     * Link $audiobook to the book $novelId, or leave it standalone (null).
     * Either way it is the owner's decision: status ready. A book that
     * already has audiobooks takes this one as another part of it.
     *
     * @return ?string  null when done, else why not (plain words)
     */
    public function match(Audiobook $audiobook, ?int $novelId): ?string
    {
        if ($novelId === null) {
            $audiobook->forceFill(['novel_id' => null, 'status' => Audiobook::STATUS_READY, 'match_note' => null])->save();

            return null;
        }

        $book = Novel::find($novelId);
        if ($book === null || !$book->hasLibraryFile()) {
            return 'That is not a book in the library.';
        }

        $audiobook->forceFill(['novel_id' => (int) $book->id, 'status' => Audiobook::STATUS_READY, 'match_note' => null])->save();

        return null;
    }

    /**
     * Books $audiobook is probably a PART of (a collection or omnibus in one
     * ePub, named after the audiobook's series): shown to the owner, never
     * applied by itself. A book is suggested when:
     *   - the audiobook has a series (Audible's or its tags'), which
     *     normalised (DuplicateSeries::normalize(), a leading "the" ignored)
     *     has 4 characters or more;
     *   - the book is in the Books library (searchBooks()'s scope) with its
     *     file;
     *   - its normalised name IS that series, or starts with it as whole
     *     words ("Skyward Flight: the Collection" for the series "Skyward
     *     Flight"). Being in the same series is not enough: that would
     *     suggest every sibling volume;
     *   - its name is not the audiobook's own cleaned title (that is the
     *     book it is the whole of, matched the usual way);
     *   - the authors do not contradict (both named: they must agree, as
     *     App\Books\BookLibrary::existing() compares them).
     * By name, at most $limit. Two statements, whatever the library's size
     * (one per further call on the same matcher: the books are read once).
     *
     * @return \Illuminate\Support\Collection<int, Novel>
     */
    public function suggestions(Audiobook $audiobook, int $limit = 3)
    {
        $series = static::comparable((string) $audiobook->series);
        if (mb_strlen($series) < 4 || $limit < 1) {
            return collect();
        }
        $own = static::comparable(static::cleanTitle((string) $audiobook->title));
        $author = trim((string) $audiobook->author);

        // The Books library, read once per matcher (a page asking for many
        // audiobooks' suggestions reads it once).
        $this->suggestionBooks ??= Novel::query()
            ->where(fn($w) => $w->where('medium', Novel::MEDIUM_BOOK)->orWhere('translator_url', 'like', BookLibrary::URL_PREFIX . '%'))
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'author', 'medium', 'translator_url']);
        $ids = $this->suggestionBooks
            ->filter(function (Novel $book) use ($series, $own, $author) {
                if (!$book->hasLibraryFile() || static::comparable((string) $book->name) === $own) {
                    return false;
                }
                if (!static::namedAfter((string) $book->name, $series)) {
                    return false;
                }
                $theirs = trim((string) $book->author);

                return $author === '' || $theirs === '' || BookLibrary::authorsAgree($author, $theirs);
            })
            ->take($limit)
            ->pluck('id')
            ->all();
        if ($ids === []) {
            return collect();
        }

        return Novel::with('file')->whereIn('id', $ids)->orderBy('name')->orderBy('id')->get()->values();
    }

    /**
     * A title in the form suggestions() compares: DuplicateSeries::normalize()
     * (which already ignores a leading "the", so "The Stormlight Archive"
     * and "Stormlight Archive" agree).
     */
    private static function comparable(string $title): string
    {
        return DuplicateSeries::normalize($title);
    }

    /**
     * Is $name the series $series (normalised), or does it start with it as
     * whole words? normalize() drops the spaces, so the name's leading
     * words are compared one more at a time: "Skyward Flight: the
     * Collection" is tried as "Skyward", "Skyward Flight" (a hit), …
     */
    private static function namedAfter(string $name, string $series): bool
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $prefix = '';
        foreach ($words as $word) {
            $prefix = trim($prefix . ' ' . $word);
            $key = static::comparable($prefix);
            if ($key === $series) {
                return true;
            }
        }

        return false;
    }

    /**
     * A title as audiobook releases write it, cleaned for matching:
     * "Mistborn [Dramatized] (Unabridged) - Audiobook, read by Michael
     * Kramer" → "Mistborn". Underscores read as spaces.
     */
    public static function cleanTitle(string $title): string
    {
        $t = str_replace('_', ' ', $title);
        // […] and {…}: release groups, formats, years, "[Dramatized]".
        $t = preg_replace('/\[[^\]]*\]|\{[^}]*\}/u', ' ', $t) ?? $t;
        // (Unabridged), (Abridged), (Audiobook), (Audio Book), (MP3), (Retail);
        // German (ungekürzt) / (gekürzt), also written "ue" ("ungekuerzt").
        $t = preg_replace('/\((?:un)?abridged[^)]*\)|\((?:un)?gek(?:ü|ue|u)rzt[^)]*\)|\(\s*audio\s*-?\s*book[^)]*\)|\((?:mp3|m4b|aac|retail|audible)[^)]*\)/iu', ' ', $t) ?? $t;
        // "…, read by X", "- narrated by X", "(read by X)".
        $t = preg_replace('/[\s,(\-–—:]*\b(?:read|narrated|performed)\s+by\b.*$/iu', '', $t) ?? $t;
        // "- Audiobook", ": An Audiobook …", "Audiobook" as the last word
        // (not "The Audiobook Murders").
        $t = preg_replace('/\s*[,\-–—:]\s*(?:an?\s+)?audio\s*-?\s*book\b.*$|\s+audio\s*-?\s*book\s*$/iu', '', $t) ?? $t;
        // A bare "Unabridged" (German "ungekürzt") left at the end.
        $t = preg_replace('/[\s,\-–—:]*\b(?:(?:un)?abridged|(?:un)?gek(?:ü|ue|u)rzt)\b\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;

        return trim($t, " \t\n\r\0\x0B-–—:,.");
    }

    /** Words the "closest" fallback of searchBooksDetailed() ignores in the query. */
    public const SEARCH_STOP_WORDS = ['the', 'a', 'an', 'of', 'and', 'by'];

    /**
     * Books for the owner's match search (books and books moved to Novels),
     * up to $limit, best first. searchBooksDetailed() says how it matches
     * and whether the list is full matches or only the closest ones.
     *
     * @return \Illuminate\Support\Collection<int, Novel>
     */
    public static function searchBooks(string $q, int $limit = 20)
    {
        return static::searchBooksDetailed($q, $limit)['books'];
    }

    /**
     * The match search, word by word. The query and every book's title,
     * author and series are read the same way (searchWords(): lower case,
     * accents folded, apostrophes dropped, other punctuation a space), so
     * "The Way of Shadows Brent Weeks" finds the book by its title and
     * author together, in any order, and "Shadows Edge" finds "Shadow's
     * Edge". A query word is found in a book when one of the book's words
     * starts with it ("shad" finds "shadows"), or, for a word of 5 letters
     * or more, is one letter off ("radience" finds "radiance").
     *
     * A book matches when EVERY query word is found in its title, author or
     * series (exact: true). When no book does, the closest are listed
     * instead (exact: false): books with at least half (rounded up) of the
     * query's words, "the", "a", "an", "of", "and" and "by" left out, one of
     * them in the title.
     *
     * Best first: the title is the query (or the query is the title then
     * its author); the title starts with the query's words; every query
     * word is in the title; the rest. Then more words found, then title
     * A–Z, then number in the series.
     *
     * The library's books are read once (id, name, author, series) and
     * compared here: a few thousand rows, and the same on every database.
     *
     * With $author (the match page's own Author box, filled in from the
     * audiobook): a full match must also be by that author (searchAuthorAgrees():
     * the library's own rule, a shared name, or every word typed found in
     * the book's author), and $q may be empty (every book by the author).
     * The closest are then stricter, so a title that merely shares a word
     * with another author's book is not listed: books that have every word
     * of $q but another (or no) author, and books by that author with half
     * of $q's words, one of them in the title.
     *
     * @return array{books: \Illuminate\Support\Collection<int, Novel>, exact: bool}
     */
    public static function searchBooksDetailed(string $q, int $limit = 20, ?string $author = null): array
    {
        $words = static::searchWords($q);
        $author = trim((string) $author);
        $authorWords = static::searchWords($author);
        $byAuthor = $authorWords !== [];
        if (($words === [] && !$byAuthor) || $limit < 1) {
            return ['books' => collect(), 'exact' => true];
        }

        $books = Novel::query()
            ->where(fn($w) => $w->where('medium', Novel::MEDIUM_BOOK)->orWhere('translator_url', 'like', BookLibrary::URL_PREFIX . '%'))
            ->get(['id', 'name', 'author', 'medium', 'translator_url', 'series', 'series_index']);

        // Each book's words, read once: the title alone, and title + author + series.
        $read = [];
        foreach ($books as $book) {
            $title = static::searchWords((string) $book->name);
            $read[] = [
                'book' => $book,
                'title' => $title,
                'all' => array_merge($title, static::searchWords((string) $book->author), static::searchWords((string) $book->series)),
                // By the asked author? (true for every book when none is asked.)
                'by' => !$byAuthor || static::searchAuthorAgrees($author, $authorWords, (string) $book->author),
            ];
        }

        // Every query word found, by the asked author: the full matches.
        $hits = [];
        foreach ($read as $entry) {
            $found = static::wordsFound($words, $entry['all']);
            if ($found === count($words) && $entry['by']) {
                $hits[] = $entry + ['found' => $found];
            }
        }
        $exact = $hits !== [];

        if (!$exact) {
            // The closest: half the query's words that say something, one of them in the title.
            $content = array_values(array_diff($words, self::SEARCH_STOP_WORDS));
            $needed = (int) ceil(count($content) / 2);
            foreach ($read as $entry) {
                if ($byAuthor && !$entry['by']) {
                    // Another (or no) author: only a book with every word of the title asked.
                    $found = static::wordsFound($words, $entry['all']);
                    if ($words !== [] && $found === count($words)) {
                        $hits[] = $entry + ['found' => $found];
                    }

                    continue;
                }
                if ($content === []) {
                    continue;
                }
                $found = static::wordsFound($content, $entry['all']);
                if ($found >= $needed && static::wordsFound($content, $entry['title']) > 0) {
                    $hits[] = $entry + ['found' => $found];
                }
            }
        }

        // The order as one key per book: group, more words found, title A–Z, series number (none last), id.
        $key = fn(array $hit) => [
            static::searchRank($words, $hit['title']),
            -$hit['found'],
            mb_strtolower((string) $hit['book']->name),
            $hit['book']->series_index !== null ? (float) $hit['book']->series_index : PHP_FLOAT_MAX,
            (int) $hit['book']->id,
        ];
        foreach ($hits as $i => $hit) {
            $hits[$i]['key'] = $key($hit);
        }
        usort($hits, fn(array $a, array $b) => $a['key'] <=> $b['key']);

        $chosen = new \Illuminate\Database\Eloquent\Collection(array_map(fn(array $hit) => $hit['book'], array_slice($hits, 0, $limit)));
        $chosen->load('file');

        return ['books' => $chosen->values(), 'exact' => $exact];
    }

    /**
     * Text as the match search compares it, in words: lower case, accents
     * folded to plain letters, apostrophes (straight and curly) dropped
     * ("Shadow's" is "shadows"), every other mark a space.
     *
     * @return list<string>
     */
    public static function searchWords(string $text): array
    {
        $apostrophes = ["'", '’', '‘', 'ʼ', '`', '´'];
        $t = str_replace($apostrophes, '', mb_strtolower($text));
        $t = str_replace($apostrophes, '', mb_strtolower(Str::ascii($t)));
        $t = trim(preg_replace('/[^a-z0-9]+/', ' ', $t) ?? '');

        return $t === '' ? [] : explode(' ', $t);
    }

    /**
     * Is a book by the author asked for in the match search? The library's
     * own rule first (BookLibrary::authorsAgree(): the two share a name,
     * "Sanderson, Brandon" and "Brandon Sanderson"), else every word typed
     * is found in the book's author as the search finds words ("sand" or
     * "sandersen" for Sanderson). A book without an author never agrees.
     *
     * @param  list<string>  $authorWords  searchWords($author)
     */
    private static function searchAuthorAgrees(string $author, array $authorWords, string $bookAuthor): bool
    {
        if (BookLibrary::authorsAgree($author, $bookAuthor)) {
            return true;
        }
        $theirs = static::searchWords($bookAuthor);

        return $theirs !== [] && static::wordsFound($authorWords, $theirs) === count($authorWords);
    }

    /** Is the query word $q found as the book word $word: its start, or (5 letters or more) one letter off? */
    private static function wordFound(string $q, string $word): bool
    {
        return str_starts_with($word, $q) || (strlen($q) >= 5 && levenshtein($q, $word) === 1);
    }

    /** How many of the query words $words are found among $bookWords. */
    private static function wordsFound(array $words, array $bookWords): int
    {
        $found = 0;
        foreach ($words as $q) {
            foreach ($bookWords as $word) {
                if (static::wordFound($q, $word)) {
                    $found++;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * A book's group in the search order (lower is better):
     *   0  the title is the query, or the query is the title then more
     *      words (its author): every title word is the query's word there;
     *   1  the title starts with the query: word for word from the first,
     *      as far as both go, each query word found in the title's word;
     *   2  every query word is in the title;
     *   3  the rest.
     */
    private static function searchRank(array $words, array $title): int
    {
        if ($title === []) {
            return 3;
        }
        if (count($title) <= count($words) && array_slice($words, 0, count($title)) === $title) {
            return 0;
        }
        $leading = min(count($words), count($title));
        $starts = true;
        for ($i = 0; $i < $leading; $i++) {
            if (!static::wordFound($words[$i], $title[$i])) {
                $starts = false;
                break;
            }
        }
        if ($starts) {
            return 1;
        }

        return static::wordsFound($words, $title) === count($words) ? 2 : 3;
    }

    /**
     * Do two titles name the same book? Normalised (DuplicateSeries), the
     * cleaned file title and the book's name equal, or one contains the
     * other ("Project Hail Mary: A Novel" / "Project Hail Mary"). An empty
     * title from the files cannot disagree.
     */
    public static function sameTitle(?string $fromFiles, string $bookName): bool
    {
        $files = \App\Services\DuplicateSeries::normalize(static::cleanTitle((string) $fromFiles));
        $book = \App\Services\DuplicateSeries::normalize(static::cleanTitle($bookName));
        if ($files === '' || $book === '') {
            return true;
        }

        return $files === $book || str_contains($files, $book) || str_contains($book, $files);
    }
}
