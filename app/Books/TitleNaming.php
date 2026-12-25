<?php

namespace App\Books;

use App\Services\DuplicateSeries;

/**
 * One way of naming a work, for books and audiobooks alike: the TITLE is
 * the work's own title (no series name, no number in the series), and the
 * series and the work's number in it live in their own fields (series /
 * series_index), printed by BookSeries::label() ("Skyward Flight #3").
 *
 * Files and catalogues often write the series into the title: "Evershore:
 * Skyward Flight: Novella 3", "Return of the Thief (Queen's Thief Book 6)",
 * "Mistborn 1: The Final Empire". split() takes such a series note off and
 * says what it named. Pure: a title in, a title, series and number out;
 * the callers (App\Audiobooks\AudiobookNaming, BookLibrary's imports,
 * `library:titles`) decide what to keep.
 *
 * The rule over all the others: leaving a long title alone is harmless,
 * shortening one wrongly is harmful. When in doubt, the title stays.
 *
 * A NUMBER MARKER is book, bk, volume, vol, novella, novelette, story,
 * episode, ep, no or "#" (an optional dot and space), then a number as
 * SeriesInference reads them (digits, a small roman numeral, a number
 * word); or a bare trailing ", 3". A SERIES NOTE is:
 *   (a) a series name, then a number marker: "Skyward Flight: Novella 3",
 *       "Queen's Thief Book 6", "Mistborn #1", "The Stormlight Archive, 1".
 *       After a separator, the series is the note's LAST ": " part: in
 *       "Gonji: Red Blade From the East: The Deathwind Trilogy, Book One"
 *       the series is "The Deathwind Trilogy" and the title "Gonji: Red
 *       Blade From the East";
 *   (b) a bare number marker, "(Book 6)", "(Volume 1)", ": Book 2": only
 *       when the work's series is known, and never when what would be left
 *       is that series' own name ("Dragonvein (Book One)" of the series
 *       Dragonvein stays; its number is still returned). Without a known
 *       series it is left alone and no series is invented;
 *   (c) when the work's series is already known: that series ("Mistborn",
 *       after a separator only a name of two or more words: "Chapterhouse:
 *       Dune" is a title, "REV: REV Warriors" is not), "A Mistborn Novel"
 *       (novella, story, book, short story, tale, adventure), or text
 *       containing it with a number marker;
 *   (d) "A Novel" / "A Novella": a publication note, dropped.
 * Never a year ("2019"); never a part of one work ("Part 1", "Part 1 of
 * 2", "1 of 2": two halves of one book or recording, "To Green Angel Tower
 * (Part 1)"); never a bundle: several numbers, a range or a plural ("Books
 * 4, 5, 6", "Books 1-3", "Volumes 1 to 3": "Sorcerer's Ring Bundle (Books
 * 4, 5, 6)" is no place in a series).
 *
 * Where a note may sit: trailing brackets ("Title (note)", "Title [note]");
 * after the first ": " or " - " ("Dune: Part Two" is a title); or, only
 * when the series is known, leading: "Mistborn 1: The Final Empire",
 * "Skyward Flight 03 - Evershore". At most one bracket and one separator
 * are taken off; what is left must still be a title: a genre tagline alone
 * (isTagline()) is none, so "Mage Tank 5: A LitRPG Adventure" is "Mage Tank
 * 5", not one more "A LitRPG Adventure".
 */
final class TitleNaming
{
    /** Words that number a work in its series, longest first. */
    private const MARKER_WORDS = 'novelette|novella|episode|volume|story|book|vol|bk|ep|no';

    /** The same words in the plural: a note with one is a bundle ("Books 4, 5, 6"). */
    private const PLURAL_WORDS = 'novelettes|novellas|episodes|volumes|stories|books|parts|vols|bks|eps';

    /** "A Mistborn {word}": a description naming the series. */
    private const DESCRIBED = 'short\s+story|novella|novel|story|book|tale|adventure';

    /** What a tagline calls a genre; one is enough to make a tagline (isTagline()). Words as split at punctuation. */
    private const GENRES = 'lit ?rpg|game ?lit|progression|cultivation|xianxia|wuxia|isekai|fantasy|romantasy|science fiction|sci ?fi|space opera|dungeon core|system apocalypse|romance|mystery|thriller';

    /** Words that only qualify a genre: they may stand beside one, never make a tagline by themselves ("An Epic Tale" is a title). */
    private const QUALIFIERS = 'epic|dark|urban|portal|high|cozy|military|historical|paranormal|humorous|superhero|horror|steampunk|cyberpunk|dystopian|(?:post )?apocalyptic|apocalypse';

    /** What a tagline calls the work itself. */
    private const FORMS = 'novel|novella|story|tale|adventure|saga|series|trilogy|serial|book';

    /** Separators between a series name and its number marker. */
    private const SEPARATORS = " \t,:-\u{2013}";

    /**
     * The plain title of $title, and the series and number the title itself
     * named (null when it named none). $series is the series already known
     * for the work (Audible, the ePub, Calibre, the owner), or null: only
     * with it are "A Mistborn Novel" and a leading "Mistborn 1:" read.
     * When nothing applies: the title as given (whitespace collapsed) and
     * nulls. When the known series and the note's disagree, the note's are
     * returned all the same: the caller decides which to keep.
     *
     * @return array{title: string, series: ?string, series_index: ?float}
     */
    public static function split(string $title, ?string $series = null): array
    {
        $title = self::squash($title);
        $known = self::squash((string) $series);
        $known = $known !== '' && DuplicateSeries::normalize($known) !== '' ? $known : null;
        $unchanged = ['title' => $title, 'series' => null, 'series_index' => null];

        $plain = $title;
        $named = null;
        $index = null;

        // 1. Trailing brackets: any kind of series note.
        $bracket = DuplicateSeries::splitNote($plain);
        if ($bracket !== null && ($note = self::note($bracket['note'], $known, true)) !== null) {
            if ($note['kind'] === 'bare' && self::isSeries($bracket['title'], $known)) {
                // "Dragonvein (Book One)" of the series Dragonvein: the title stays, the number is told.
                return ['title' => $title, 'series' => null, 'series_index' => $note['index']];
            }
            $plain = $bracket['title'];
            [$named, $index] = [$note['series'], $note['index']];
        }

        // 2. After the first ": " / " - ": a named or known series, a bare
        // number (series known), or "A Novel".
        $cut = self::cut($plain);
        if ($cut !== null && ($note = self::note($cut['rest'], $known, false)) !== null) {
            if ($note['kind'] === 'bare' && self::isSeries($cut['lead'], $known)) {
                // "Dragonvein: Book 2" of the series Dragonvein: as above.
                return ['title' => $title, 'series' => null, 'series_index' => $index ?? $note['index']];
            }
            $plain = $cut['lead'];
            $series = $note['series'];
            if ($note['kind'] === 'novel' && $known !== null && ($lead = self::lead($cut['lead'], $known)) !== null) {
                // "Mistborn 1: A Novel": what is left still tells the series and number.
                [$series, $note['index']] = [$known, $lead['index']];
            }
            // (a) "Red Blade From the East: The Deathwind Trilogy, Book One":
            // the series is the last part; the parts before it stay in the title.
            if ($note['kind'] === 'named' && $series !== null
                && preg_match('/^(.*)(?::\s+|\s+[-–]\s+)(.+)$/su', $series, $m)
                && DuplicateSeries::normalize($m[2]) !== '') {
                $plain = $cut['lead'] . $cut['sep'] . trim($m[1]);
                $series = trim($m[2]);
            }
            $named ??= $series;
            $index ??= $note['index'];
        } elseif ($cut !== null && $known !== null && ($lead = self::lead($cut['lead'], $known)) !== null) {
            // 3. Leading, only for a known series: "Mistborn 1: The Final Empire".
            // Every book of a series may have the same tagline ("Mage Tank 5: A
            // LitRPG Adventure"): then the lead is the only name the book has.
            $plain = self::isTagline($cut['rest']) ? $cut['lead'] : $cut['rest'];
            $named ??= $known;
            $index ??= $lead['index'];
        }

        $plain = self::squash($plain);
        if ($plain === $title || mb_strlen($plain) < 2 || DuplicateSeries::normalize($plain) === '') {
            return $unchanged;
        }

        return ['title' => $plain, 'series' => $named, 'series_index' => $index];
    }

    /**
     * Is $text only a genre tagline, no title of a work: "A LitRPG
     * Adventure", "A Progression Fantasy", "An Epic Fantasy Saga"? It
     * starts with "A" / "An", every word is one of GENRES, QUALIFIERS and
     * FORMS (or "and" / "a" / "an"), and at least one is a genre. Stricter than
     * SeriesPage::namesNoWork(), which only judges a comparison and takes
     * "A Knight's Tale" for a description: here a real title would be lost.
     * ("A Novel" alone is the publication note of note().) Pure.
     */
    public static function isTagline(string $text): bool
    {
        $words = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
        $any = self::GENRES . '|' . self::QUALIFIERS . '|' . self::FORMS . '|and|an?';

        return preg_match('/^an?(?: (?:' . $any . '))+$/u', $words) === 1
            && preg_match('/\b(?:' . self::GENRES . ')\b/u', $words) === 1;
    }

    /**
     * Do two series names agree? Normalised (DuplicateSeries::normalize())
     * equal, or one contains the other ("The Stormlight Archive" and
     * "Stormlight Archive", "Cosmere: Mistborn" and "Mistborn"). Two empty
     * names never agree.
     */
    public static function seriesAgree(?string $a, ?string $b): bool
    {
        $a = DuplicateSeries::normalize((string) $a);
        $b = DuplicateSeries::normalize((string) $b);
        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || str_contains($a, $b) || str_contains($b, $a);
    }

    /**
     * Would two works look the same? A rename must never make two works by
     * one author look alike ("Desire: A LitRPG Adventure (Volume 1)" and
     * "(Volume 2)" would both be "Desire: A LitRPG Adventure"): true when
     * the titles are equal without case and surrounding space and the
     * authors are the same (AuthorNames::compatible(): they share a
     * person). A work with no author (or "Unknown") is the same only as
     * another with none.
     */
    public static function collides(string $title, ?string $author, string $otherTitle, ?string $otherAuthor): bool
    {
        if (self::titleKey($title) !== self::titleKey($otherTitle) || self::titleKey($title) === '') {
            return false;
        }
        $none = AuthorNames::people((string) $author) === [];
        $otherNone = AuthorNames::people((string) $otherAuthor) === [];

        return $none || $otherNone ? $none && $otherNone : AuthorNames::compatible($author, $otherAuthor);
    }

    /** A title compared for collides(): lower case, surrounding space trimmed. */
    public static function titleKey(string $title): string
    {
        return mb_strtolower(self::squash($title));
    }

    /**
     * The note's series and number when $text is a series note (see the
     * class comment), else null. kind: 'named' (a), 'bare' (b), 'known'
     * (c) or 'novel' (d). $bracketed: the note sits in trailing brackets
     * (there the known series alone is a note even when it is one word:
     * "Joshua's Walls (Jesse's)").
     *
     * @return ?array{series: ?string, index: ?float, kind: string}
     */
    private static function note(string $text, ?string $known, bool $bracketed): ?array
    {
        $text = self::squash($text);
        if ($text === '' || self::partOrBundle($text)) {
            return null;
        }
        // (d) A publication note: dropped, names nothing.
        if (preg_match('/^an?\s+novel(?:la)?$/iu', $text)) {
            return ['series' => null, 'index' => null, 'kind' => 'novel'];
        }
        // (c) The series already known.
        if ($known !== null && ($found = self::knownNote($text, $known, $bracketed)) !== null) {
            return $found + ['kind' => 'known'];
        }
        $marker = self::marker();
        // (a) A series name, then a number marker.
        if (preg_match('/^(.+?)[\s,:\-–]+' . $marker . '$/iu', $text, $m)) {
            $series = trim($m[1], self::SEPARATORS);
            if (DuplicateSeries::normalize($series) !== '' && ($number = SeriesInference::number($m['num'])) !== null) {
                return ['series' => $series, 'index' => $number, 'kind' => 'named'];
            }
        }
        // (a) "The Stormlight Archive, 1" (up to three digits: ", 2019" is a year).
        if (preg_match('/^(.+?)\s*,\s*(\d{1,3}(?:\.\d+)?)$/u', $text, $m)) {
            $series = trim($m[1], self::SEPARATORS);
            if (DuplicateSeries::normalize($series) !== '') {
                return ['series' => $series, 'index' => (float) $m[2], 'kind' => 'named'];
            }
        }
        // (b) A bare number marker, "Book 6", "#3": only for a known series.
        if ($known !== null && preg_match('/^' . $marker . '$/iu', $text, $m) && ($number = SeriesInference::number($m['num'])) !== null) {
            return ['series' => null, 'index' => $number, 'kind' => 'bare'];
        }

        return null;
    }

    /**
     * Is $text a part of one work or a bundle, never a place in a series?
     * "Part 1", "Pt. 2", "Part 1 of 2", "1 of 2" (two halves of one book or
     * recording); a plural ("Books 4, 5, 6", "Volumes"); a range ("Book
     * 1-3", "1 to 3"); or several numbers ("also 1, 2, 3 / 7, 8, 9").
     */
    private static function partOrBundle(string $text): bool
    {
        $number = SeriesInference::numberPattern();

        return preg_match('/\d+\s+of\s+\d+/iu', $text)
            || preg_match('/\b(?:part|pt)\b\.?\s*(?:' . $number . ')\b/iu', $text)
            || preg_match('/\b(?:' . self::PLURAL_WORDS . ')\b/iu', $text)
            || preg_match('/\d\s*(?:[-–&]|\bto\b|\bthrough\b|\bthru\b|\band\b)\s*\d/iu', $text)
            || preg_match_all('/\d+(?:\.\d+)?/u', $text) >= 2;
    }

    /** Is $text the known series' own name (normalised)? */
    private static function isSeries(string $text, ?string $known): bool
    {
        return $known !== null && DuplicateSeries::normalize($text) === DuplicateSeries::normalize($known);
    }

    /**
     * (c): $text names the known series: it is the series, "A {series}
     * Novel" (and the like), or contains it with a number marker at the end.
     * The series alone, after a separator ($bracketed false), only when its
     * name has two or more words: "REV: REV Warriors" is "REV", but
     * "Chapterhouse: Dune" is a title.
     *
     * @return ?array{series: string, index: ?float}
     */
    private static function knownNote(string $text, string $known, bool $bracketed): ?array
    {
        $series = DuplicateSeries::normalize($known);
        $normal = DuplicateSeries::normalize($text);
        if ($normal === $series) {
            $words = preg_match_all('/[\p{L}\p{N}]+/u', str_replace(["'", "\u{2019}"], '', $known));

            return $bracketed || $words >= 2 ? ['series' => $known, 'index' => null] : null;
        }
        if (preg_match('/^an?\s+(.+?)\s+(?:' . self::DESCRIBED . ')$/iu', $text, $m) && DuplicateSeries::normalize($m[1]) === $series) {
            return ['series' => $known, 'index' => null];
        }
        if (str_contains($normal, $series) && preg_match('/(?:^|[\s,:\-–(])' . self::marker() . '$/iu', $text, $m)
            && ($number = SeriesInference::number($m['num'])) !== null) {
            return ['series' => $known, 'index' => $number];
        }

        return null;
    }

    /**
     * Form 3: the text before the first separator is the known series WITH
     * the work's number ("Mistborn 1", "Mistborn, Book 1", "Skyward Flight
     * 03"). Its number, else null when it is not that. The series alone is
     * not enough: "Skyward Flight: the Collection" and "Mistborn: Secret
     * History" are titles that begin with their series, and what follows
     * the colon ("the Collection") is no title by itself.
     *
     * @return ?array{index: float}
     */
    private static function lead(string $lead, string $known): ?array
    {
        $series = DuplicateSeries::normalize($known);
        $number = '(?<num>' . SeriesInference::numberPattern() . ')';
        if (preg_match('/^(.*?)(?:[\s,]+(?:(?:' . self::MARKER_WORDS . ')\.?\s*|#\s*)?|\s*#\s*)' . $number . '$/iu', $lead, $m)
            && DuplicateSeries::normalize($m[1]) === $series
            && ($index = SeriesInference::number($m['num'])) !== null) {
            return ['index' => $index];
        }

        return null;
    }

    /**
     * The title cut at its first ": " or " - " / " – ": ['lead' => before,
     * 'sep' => the separator, 'rest' => after], or null without one (or
     * nothing on a side).
     *
     * @return ?array{lead: string, sep: string, rest: string}
     */
    private static function cut(string $title): ?array
    {
        if (!preg_match('/^(.*?)(:\s+|\s+[-–]\s+)(.*)$/u', $title, $m)) {
            return null;
        }
        $lead = trim($m[1]);
        $rest = trim($m[3]);

        return $lead !== '' && $rest !== '' ? ['lead' => $lead, 'sep' => $m[2], 'rest' => $rest] : null;
    }

    /** A number marker at the end of a pattern; its number is the group "num". */
    private static function marker(): string
    {
        return '(?:(?:' . self::MARKER_WORDS . ')\.?\s*|#\s*)(?<num>' . SeriesInference::numberPattern() . ')';
    }

    /** Whitespace collapsed and trimmed. */
    private static function squash(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
