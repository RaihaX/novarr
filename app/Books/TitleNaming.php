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
 * A NUMBER MARKER is book, bk, volume, vol, part, pt, novella, novelette,
 * story, episode, ep, no or "#" (an optional dot and space), then a number
 * as SeriesInference reads them (digits, a small roman numeral, a number
 * word); or a bare trailing ", 3". A SERIES NOTE is:
 *   (a) a series name, then a number marker: "Skyward Flight: Novella 3",
 *       "Queen's Thief Book 6", "Mistborn #1", "The Stormlight Archive, 1";
 *   (b) a bare number marker: "Book 6", "#3" (only in trailing brackets);
 *   (c) when the work's series is already known: that series ("Mistborn"),
 *       "A Mistborn Novel" (novella, story, book, short story, tale,
 *       adventure), or text containing it with a number marker;
 *   (d) "A Novel" / "A Novella": a publication note, dropped.
 * Never a year ("2019") or the parts of one recording ("1 of 2", "Part 1
 * of 2": they tell two halves of one audiobook apart).
 *
 * Where a note may sit: trailing brackets ("Title (note)", "Title [note]");
 * after the first ": " or " - " (only (a), (c) and (d): "Dune: Part Two" is
 * a title); or, only when the series is known, leading: "Mistborn 1: The
 * Final Empire", "Skyward Flight 03 - Evershore". At most one bracket and
 * one separator are taken off; what is left must still be a title.
 */
final class TitleNaming
{
    /** Words that number a work in its series, longest first. */
    private const MARKER_WORDS = 'novelette|novella|episode|volume|story|book|part|vol|bk|pt|ep|no';

    /** "A Mistborn {word}": a description naming the series. */
    private const DESCRIBED = 'short\s+story|novella|novel|story|book|tale|adventure';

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
            $plain = $bracket['title'];
            [$named, $index] = [$note['series'], $note['index']];
        }

        // 2. After the first ": " / " - ": a named or known series, or "A Novel".
        $cut = self::cut($plain);
        if ($cut !== null && ($note = self::note($cut['rest'], $known, false)) !== null) {
            $plain = $cut['lead'];
            $named ??= $note['series'];
            $index ??= $note['index'];
        } elseif ($cut !== null && $known !== null && ($lead = self::lead($cut['lead'], $known)) !== null) {
            // 3. Leading, only for a known series: "Mistborn 1: The Final Empire".
            $plain = $cut['rest'];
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
     * The note's series and number when $text is a series note (see the
     * class comment), else null. $bracketed: a bare number marker counts
     * (only inside trailing brackets).
     *
     * @return ?array{series: ?string, index: ?float}
     */
    private static function note(string $text, ?string $known, bool $bracketed): ?array
    {
        $text = self::squash($text);
        // The parts of one recording ("1 of 2", "Part 1 of 2") belong to the title.
        if ($text === '' || preg_match('/\d+\s+of\s+\d+/iu', $text)) {
            return null;
        }
        // (d) A publication note: dropped, names nothing.
        if (preg_match('/^an?\s+novel(?:la)?$/iu', $text)) {
            return ['series' => null, 'index' => null];
        }
        // (c) The series already known.
        if ($known !== null && ($found = self::knownNote($text, $known)) !== null) {
            return $found;
        }
        $marker = self::marker();
        // (a) A series name, then a number marker.
        if (preg_match('/^(.+?)[\s,:\-–]+' . $marker . '$/iu', $text, $m)) {
            $series = trim($m[1], self::SEPARATORS);
            if (DuplicateSeries::normalize($series) !== '' && ($number = SeriesInference::number($m['num'])) !== null) {
                return ['series' => $series, 'index' => $number];
            }
        }
        // (a) "The Stormlight Archive, 1" (up to three digits: ", 2019" is a year).
        if (preg_match('/^(.+?)\s*,\s*(\d{1,3}(?:\.\d+)?)$/u', $text, $m)) {
            $series = trim($m[1], self::SEPARATORS);
            if (DuplicateSeries::normalize($series) !== '') {
                return ['series' => $series, 'index' => (float) $m[2]];
            }
        }
        // (b) A bare number marker, "Book 6", "#3".
        if ($bracketed && preg_match('/^' . $marker . '$/iu', $text, $m) && ($number = SeriesInference::number($m['num'])) !== null) {
            return ['series' => null, 'index' => $number];
        }

        return null;
    }

    /**
     * (c): $text names the known series: it is the series, "A {series}
     * Novel" (and the like), or contains it with a number marker at the end.
     *
     * @return ?array{series: string, index: ?float}
     */
    private static function knownNote(string $text, string $known): ?array
    {
        $series = DuplicateSeries::normalize($known);
        $normal = DuplicateSeries::normalize($text);
        if ($normal === $series) {
            return ['series' => $known, 'index' => null];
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
     * 'rest' => after], or null without one (or nothing on a side).
     *
     * @return ?array{lead: string, rest: string}
     */
    private static function cut(string $title): ?array
    {
        if (!preg_match('/^(.*?)(?::\s+|\s+[-–]\s+)(.*)$/u', $title, $m)) {
            return null;
        }
        $lead = trim($m[1]);
        $rest = trim($m[2]);

        return $lead !== '' && $rest !== '' ? ['lead' => $lead, 'rest' => $rest] : null;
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
