<?php

namespace App\Books;

use Illuminate\Support\Str;

/**
 * Do two author fields contradict each other? The test an audiobook found
 * by title alone must pass to be "the same book" as a request or a search
 * result (App\Services\Requests\Requests: the in_library check, fulfilment
 * by title). Pure.
 *
 * compatible($a, $b) is true when either side is empty or unknown
 * ("Unknown", "Various", "Anonymous"…), or when the two share at least one
 * person. Each field is normalised (accents, case, punctuation, bracketed
 * parts such as "(Narrator)" dropped) and split into people on `;`, `&`,
 * `/`, " and " and `,`; a field of exactly two comma parts whose first is
 * one word ("Tolkien, J.R.R.") is also read as "Surname, Given names", and
 * every reading counts (when in doubt, compatible). Two people are the same
 * when their surnames (the last word, a "Jr" or "III" left out) are equal
 * and their given names are compatible: either has none, or the first
 * given names start with the same letter and one is an initial or the
 * start of the other ("J. R. R." ~ "JRR" ~ "John"; "Rob" ~ "Robert";
 * "John" ≠ "Jane"). So "J. R. R. Tolkien", "JRR Tolkien" and "Tolkien,
 * J.R.R." agree; "Stephen King" and "Stephen Fry" do not.
 *
 * listed($field) and listingKey($person) are for LISTING authors under
 * headings (App\Books\SeriesIndex), where every reading at once would make
 * people who do not exist: listed() gives one reading, each person as
 * written, and listingKey() what two spellings of one person share (case,
 * accents, dots and spaces of initials, a "Jr" left out; nothing fuzzy:
 * "John Smith" and "J. Smith" are two). A comma separates two people there,
 * because the Calibre import joins a book's authors with ", " ("Michael
 * Anderle, Ts Paul"), except where a group of exactly two parts can only be
 * "Surname, Given": one word, then one word or initials ("King, Stephen",
 * "Tolkien, J.R.R."). A part that is only a suffix ("King, Jr.") belongs to
 * the name before it.
 */
class AuthorNames
{
    /** Author fields that name nobody. */
    private const UNKNOWN = ['unknown', 'unknown author', 'various', 'various authors', 'anonymous', 'anon', 'n a', 'na', 'none'];

    /**
     * UNKNOWN, for what must agree with it: the Kindle plugin leaves out
     * "More by …" for these names itself (its Authors.NOBODY, held to this
     * list by tests/Unit/KindleNobodyAuthorsTest.php).
     *
     * @return list<string>
     */
    public static function unknownNames(): array
    {
        return self::UNKNOWN;
    }

    /** Name suffixes that are not the surname. */
    private const SUFFIXES = ['jr', 'sr', 'ii', 'iii', 'iv', 'phd', 'md'];

    public static function compatible(?string $a, ?string $b): bool
    {
        $mine = self::people((string) $a);
        $theirs = self::people((string) $b);
        if ($mine === [] || $theirs === []) {
            return true;
        }
        foreach ($mine as $person) {
            foreach ($theirs as $other) {
                if (self::samePerson($person, $other)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Do two author fields share a person whose name is written the other
     * way round, the family name first ("Liu Cixin" / "Cixin Liu")? The
     * same words, two or more, all of them. Not part of compatible(): two
     * people can have each other's names ("James Henry" / "Henry James").
     */
    public static function turnedRound(?string $a, ?string $b): bool
    {
        $names = function (?string $field): array {
            $out = [];
            foreach (self::people((string) $field) as $person) {
                $words = [...$person['given'], $person['surname']];
                sort($words);
                if (count($words) > 1) {
                    $out[] = implode(' ', $words);
                }
            }

            return $out;
        };

        return array_intersect($names($a), $names($b)) !== [];
    }

    /**
     * The people an author field may name, each [given names..., surname]
     * as lowercase ASCII words (initials one letter each). [] when it names
     * nobody comparable.
     *
     * @return list<array{given: list<string>, surname: string}>
     */
    public static function people(string $field): array
    {
        $field = trim(html_entity_decode($field, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $field = trim(preg_replace('/[(\[][^)\]]*[)\]]/u', ' ', $field) ?? '');
        if ($field === '' || in_array(self::plain($field), self::UNKNOWN, true)) {
            return [];
        }

        $people = [];
        foreach (preg_split('/\s*(?:[;&\/]|\band\b)\s*/iu', $field) ?: [] as $group) {
            $parts = array_values(array_filter(array_map('trim', explode(',', $group)), fn($p) => $p !== ''));
            if ($parts === []) {
                continue;
            }
            // "Tolkien, J.R.R.": one person, turned round (also read as two below).
            if (count($parts) === 2 && count(self::words($parts[0])) === 1) {
                $people[] = self::person($parts[1] . ' ' . $parts[0]);
            }
            foreach ($parts as $part) {
                $people[] = self::person($part);
            }
        }

        return array_values(array_filter($people));
    }

    /**
     * The people an author field names, each as written, one string per
     * person (the class comment's comma rule), in the field's order, each
     * once. [] when it names nobody.
     *
     * @return list<string>
     */
    public static function listed(?string $field): array
    {
        $field = trim(html_entity_decode((string) $field, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $field = trim(preg_replace('/[(\[][^)\]]*[)\]]/u', ' ', $field) ?? '');
        if ($field === '' || in_array(self::plain($field), self::UNKNOWN, true)) {
            return [];
        }

        $people = [];
        foreach (preg_split('/\s*(?:[;&\/]|\band\b)\s*/iu', $field) ?: [] as $group) {
            $parts = [];
            foreach (explode(',', $group) as $part) {
                $part = trim(preg_replace('/\s+/u', ' ', $part) ?? '');
                if (self::listingKey($part) === '') {
                    continue;
                }
                $words = self::words($part);
                if ($words !== [] && array_diff($words, self::SUFFIXES) === []) {
                    // "Jr." is no person: it ends the name before it.
                    if ($parts !== []) {
                        $parts[count($parts) - 1] .= ' ' . $part;
                    }
                    continue;
                }
                $parts[] = $part;
            }
            $given = count($parts) === 2 ? self::words($parts[1]) : [];
            if (count($parts) === 2 && !str_contains($parts[0], ' ')
                && (!str_contains($parts[1], ' ') || ($given !== [] && max(array_map('strlen', $given)) === 1))) {
                $parts = [$parts[1] . ' ' . $parts[0]];
            }
            foreach ($parts as $person) {
                $key = self::listingKey($person);
                if ($key !== '' && !in_array(self::plain($person), self::UNKNOWN, true)) {
                    $people[$key] ??= $person;
                }
            }
        }

        return array_values($people);
    }

    /**
     * The key two spellings of one person share: "B.V. Larson", "B. V.
     * Larson" and "BV Larson" are "bv larson". '' when the name has no words.
     *
     * The words are the name's own, lower case and ASCII, with every run of
     * one-letter words joined. words() is not used: it reads two or three
     * capitals as initials, so "AER-KI JYR" (a title page in capitals) would
     * not be "Aer-Ki Jyr". A name no Latin letters can be read from (Chinese,
     * Japanese) is its own key, lower case, so it keeps a heading of its own.
     */
    public static function listingKey(string $person): string
    {
        $words = [];
        foreach (preg_split('/[\s.\-]+/u', Str::ascii($person)) ?: [] as $word) {
            $word = preg_replace('/[^a-z0-9]+/', '', strtolower($word)) ?? '';
            if ($word !== '') {
                $words[] = $word;
            }
        }
        if ($words === []) {
            $own = trim(preg_replace('/\s+/u', ' ', $person) ?? $person);

            return preg_match('/[\p{L}\p{N}]/u', $own) === 1 ? mb_substr(mb_strtolower($own), 0, 255) : '';
        }
        while (count($words) > 1 && in_array(end($words), self::SUFFIXES, true)) {
            array_pop($words);
        }
        $out = [];
        $initials = false;
        foreach ($words as $word) {
            $initial = strlen($word) === 1;
            if ($initial && $initials) {
                $out[count($out) - 1] .= $word;
            } else {
                $out[] = $word;
            }
            $initials = $initial;
        }

        return implode(' ', $out);
    }

    /** @param  array{given: list<string>, surname: string}  $a */
    private static function samePerson(array $a, array $b): bool
    {
        if ($a['surname'] !== $b['surname']) {
            return false;
        }
        $x = $a['given'][0] ?? null;
        $y = $b['given'][0] ?? null;
        if ($x === null || $y === null) {
            return true;
        }
        if ($x[0] !== $y[0]) {
            return false;
        }

        return strlen($x) === 1 || strlen($y) === 1 || str_starts_with($x, $y) || str_starts_with($y, $x);
    }

    /** @return ?array{given: list<string>, surname: string} */
    private static function person(string $name): ?array
    {
        $words = self::words($name);
        while (count($words) > 1 && in_array(end($words), self::SUFFIXES, true)) {
            array_pop($words);
        }
        if ($words === []) {
            return null;
        }
        $surname = array_pop($words);

        return ['given' => $words, 'surname' => $surname];
    }

    /**
     * A name's words, lowercase ASCII: "J.R.R." and "JRR" (two or three
     * capitals, not the last word) become initials (j, r, r); other
     * punctuation goes.
     *
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $out = [];
        $tokens = array_values(array_filter(preg_split('/[\s.\-]+/u', Str::ascii($name)) ?: [], fn($t) => $t !== ''));
        foreach ($tokens as $i => $token) {
            if ($i < count($tokens) - 1 && preg_match('/^[A-Z]{2,3}$/', $token)) {
                foreach (str_split(strtolower($token)) as $initial) {
                    $out[] = $initial;
                }
                continue;
            }
            $token = preg_replace('/[^a-z0-9]+/', '', strtolower($token)) ?? '';
            if ($token !== '') {
                $out[] = $token;
            }
        }

        return $out;
    }

    private static function plain(string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))) ?? '');
    }
}
