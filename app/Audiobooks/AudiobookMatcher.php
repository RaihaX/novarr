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
        // (Unabridged), (Abridged), (Audiobook), (Audio Book), (MP3), (Retail).
        $t = preg_replace('/\((?:un)?abridged[^)]*\)|\(\s*audio\s*-?\s*book[^)]*\)|\((?:mp3|m4b|aac|retail|audible)[^)]*\)/iu', ' ', $t) ?? $t;
        // "…, read by X", "- narrated by X", "(read by X)".
        $t = preg_replace('/[\s,(\-–—:]*\b(?:read|narrated|performed)\s+by\b.*$/iu', '', $t) ?? $t;
        // "- Audiobook", ": An Audiobook …", "Audiobook" as the last word
        // (not "The Audiobook Murders").
        $t = preg_replace('/\s*[,\-–—:]\s*(?:an?\s+)?audio\s*-?\s*book\b.*$|\s+audio\s*-?\s*book\s*$/iu', '', $t) ?? $t;
        // A bare "Unabridged" left at the end.
        $t = preg_replace('/[\s,\-–—:]*\b(?:un)?abridged\b\s*$/iu', '', $t) ?? $t;
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;

        return trim($t, " \t\n\r\0\x0B-–—:,.");
    }

    /**
     * Books for the owner's match search: title, author or series like $q
     * (books and books moved to Novels), up to $limit, best first: titles
     * that start with it, then the rest by title.
     *
     * @return \Illuminate\Support\Collection<int, Novel>
     */
    public static function searchBooks(string $q, int $limit = 20)
    {
        $q = trim($q);
        if ($q === '') {
            return collect();
        }
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';

        return Novel::with('file')
            ->where(fn($w) => $w->where('medium', Novel::MEDIUM_BOOK)->orWhere('translator_url', 'like', BookLibrary::URL_PREFIX . '%'))
            ->where(fn($w) => $w->where('name', 'like', $like)->orWhere('author', 'like', $like)->orWhere('series', 'like', $like))
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name', 'author', 'medium', 'translator_url', 'series', 'series_index'])
            ->sortBy(fn(Novel $n) => (Str::startsWith(mb_strtolower($n->name), mb_strtolower($q)) ? '0' : '1') . mb_strtolower($n->name))
            ->take($limit)
            ->values();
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
