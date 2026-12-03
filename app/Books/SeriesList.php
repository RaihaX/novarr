<?php

namespace App\Books;

/**
 * A book series' list as the owner pastes it (the series page's "Edit the
 * book list"; an author's website lists the books the catalogue lacks):
 * one book per line, its number first ("27. Title", "27) Title",
 * "27 - Title", "27<tab>Title", "#27 Title") or as a marker in brackets at
 * the end ("Title (SF27)", "Title (Book 27)", "Title [Vol. 3]"). A list with
 * no number at all is numbered 1, 2, 3… in its order. Pure: no database.
 */
final class SeriesList
{
    /** Lines read at most (non-blank ones: blank lines between books cost nothing). */
    public const MAX_LINES = 600;

    /** A title is cut at this many characters. */
    public const MAX_TITLE = 300;

    /**
     * The books of a pasted list, in its order.
     *
     * @return list<array{position: ?float, title: string}>
     */
    public static function parse(string $text): array
    {
        $out = [];
        $lines = preg_split('/\R/u', $text) ?: [];
        foreach ($lines as $line) {
            if (count($out) >= self::MAX_LINES) {
                break;
            }
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$number, $title] = static::line($line);
            $title = mb_substr(trim(preg_replace('/\s+/u', ' ', $title) ?? $title), 0, self::MAX_TITLE);
            if ($title === '') {
                continue;
            }
            $out[] = ['position' => BookSeries::index($number), 'title' => $title];
        }

        // No number anywhere: the order is the numbering.
        if ($out !== [] && array_filter($out, fn(array $e) => $e['position'] !== null) === []) {
            foreach ($out as $i => $entry) {
                $out[$i]['position'] = (float) ($i + 1);
            }
        }

        return $out;
    }

    /**
     * The text for the form: "<number>. <title>" per entry, the title alone
     * without a number. parse() reads it back (a list with no number at all
     * aside: parse() numbers that one).
     */
    public static function format(array $entries): string
    {
        $lines = [];
        foreach ($entries as $entry) {
            $title = trim((string) ($entry['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $number = BookSeries::formatIndex(BookSeries::index($entry['position'] ?? null));
            $lines[] = $number !== null ? "{$number}. {$title}" : $title;
        }

        return implode("\n", $lines);
    }

    /**
     * One trimmed line: [its number as written, or null; the rest]. A
     * leading number needs a separator (". ", ")", " - ", a tab; after "#"
     * a space will do): "2001: A Space Odyssey", "1984" and "11 22 63" are
     * titles. Else a bracket at the end with letters and/or "#" before the
     * number ("(SF27)", "[Book 2]"); "(2019)", "(3)" and "(1-4)" stay.
     *
     * @return array{0: ?string, 1: string}
     */
    private static function line(string $line): array
    {
        if (preg_match('/^(#?)(\d+(?:\.\d+)?)(\.\s+|\.$|\)\s*|\s+[-–—]\s+|\t\s*|\s+)(.*)$/u', $line, $m)) {
            // A bare number and a space is a title ("1984", "11 22 63"), unless it is "#27".
            if ($m[1] !== '' || !preg_match('/^[^\S\t]+$/u', $m[3])) {
                return [$m[2], $m[4]];
            }
        }
        if (preg_match('/^(.*?)\s*(?:\(\s*((?:\p{L}{1,8}\.?\s*#?|#)\s?)(\d+(?:\.\d+)?)\s*\)|\[\s*((?:\p{L}{1,8}\.?\s*#?|#)\s?)(\d+(?:\.\d+)?)\s*\])$/u', $line, $m)) {
            $number = ($m[3] ?? '') !== '' ? $m[3] : ($m[5] ?? '');

            return [$number, $m[1]];
        }

        return [null, $line];
    }
}
