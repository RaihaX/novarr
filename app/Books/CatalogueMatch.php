<?php

namespace App\Books;

use Illuminate\Support\Str;

/**
 * Which of an author's works in the library a book of Hardcover's list is,
 * by its title, and strictly: a book wrongly said to be in the library is
 * never offered, never added, and can hide a whole series, while one
 * wrongly said to be missing only shows a button nobody has to press.
 *
 * So no title is taken for another it merely resembles ("Dust World" and
 * "Rust World", "Dungeon Life 2" and "Dungeon Life 3"), and nothing is cut
 * from a title that could be its own name ("Star Force: Inception" and
 * "Star Force: Integration" are not both "Star Force", as they are to
 * BookLookup::cleanTitle()). Two titles are the same work when one of
 * their forms (forms()) is the same, word for word:
 *
 *   - the whole title;
 *   - without the series' name in front ("Star Force: Inception" is
 *     "Inception"): a series the library or Hardcover names for this author
 *     (SeriesPage::plainTitle()), or what stands before the colon of
 *     several of the author's titles;
 *   - without a subtitle ("The Black Prism: Book One of Lightbringer"),
 *     only when what stands before the colon is no such series.
 *
 * A note in brackets is dropped ("(Lightbringer #1)", "(SF1)") unless it
 * tells one book from another: a number alone stays as that number, a
 * range or a part stays whole ("Box Set (1-4)", "(Part 2)"), and a note
 * after a series' name is the title itself ("Star Force: Wayward Trilogy
 * (Evasion)" is "Evasion"). A form that several different works of the
 * library share says nothing of which one it is, and is none's.
 *
 * One per author's page: the forms of the library's works are worked out
 * once, and an entry is found in constant time.
 */
final class CatalogueMatch
{
    /** @var list<array> SeriesWorks::units()'s */
    private array $units;

    /** @var array<array-key, string> a series' name as words => as written */
    private array $series = [];

    /** @var array<array-key, true> what stands before the colon of several different titles */
    private array $leads = [];

    /** @var array<array-key, array<int, true>> a form => the units that have it */
    private array $byForm = [];

    /** @var array<string, ?array> */
    private array $found = [];

    /**
     * @param  list<array>  $units  the author's works (SeriesWorks::units())
     * @param  list<string>  $seriesNames  every series named for the author, the library's and Hardcover's
     * @param  list<string>  $entryTitles  the titles of everything that will be looked up
     */
    public function __construct(array $units, array $seriesNames, array $entryTitles = [])
    {
        $this->units = array_values($units);
        foreach ($seriesNames as $name) {
            $words = static::words((string) $name);
            if ($words !== '') {
                $this->series[$words] ??= trim((string) $name);
            }
        }

        $rests = [];
        $titles = array_merge($entryTitles, ...array_column($this->units, 'titles'));
        foreach ($titles as $title) {
            $split = static::split(static::clean((string) $title));
            if ($split !== null) {
                $rests[$split[0]][$split[1]] = true;
            }
            // "Wayward Trilogy (Evasion)", "Wayward Trilogy (Lost Destiny)": the notes are the titles.
            $noted = static::noted((string) $title);
            foreach ($noted[0] ?? [] as $head) {
                $rests[$head][$noted[1]] = true;
            }
        }
        foreach ($rests as $lead => $after) {
            if (count($after) > 1) {
                $this->leads[$lead] = true;
            }
        }

        $fulls = [];   // per unit: its titles with nothing dropped
        foreach ($this->units as $i => $unit) {
            foreach ($unit['titles'] as $title) {
                $fulls[$i][static::full((string) $title)] = true;
                foreach ($this->forms((string) $title) as $form) {
                    $this->byForm[$form][$i] = true;
                }
            }
        }
        // A form of several works is theirs only when they are one work (a title in common: two copies of a
        // book); otherwise it is the work's whose whole title it is ("Dune" beside "Dune (Deluxe Edition)"),
        // or nobody's ("Wayward Trilogy" of its three books).
        foreach ($this->byForm as $form => $units) {
            if (count($units) < 2 || array_intersect_key(...array_map(fn(int $i) => $fulls[$i], array_keys($units))) !== []) {
                continue;
            }
            $this->byForm[$form] = array_filter($units, fn(int $i) => isset($fulls[$i][$form]), ARRAY_FILTER_USE_KEY);
        }
    }

    /**
     * The library's work an entry is, or null: of several, one with a book
     * (an audiobook alone has no page of its own).
     *
     * @param  array{title: string, authors?: list<string>}  $entry
     */
    public function find(array $entry): ?array
    {
        $authors = array_values(array_map('strval', (array) ($entry['authors'] ?? [])));
        $id = json_encode([$entry['title'], $authors], JSON_INVALID_UTF8_SUBSTITUTE) ?: (string) $entry['title'];
        if (array_key_exists($id, $this->found)) {
            return $this->found[$id];
        }
        $audiobook = null;
        foreach ($this->forms((string) $entry['title']) as $form) {
            foreach (array_keys($this->byForm[$form] ?? []) as $i) {
                $unit = $this->units[$i];
                if (!static::sharesAuthor($authors, $unit['authors'])) {
                    continue;
                }
                if (($unit['novel'] ?? null) !== null) {
                    return $this->found[$id] = $unit;
                }
                $audiobook ??= $unit;
            }
        }

        return $this->found[$id] = $audiobook;
    }

    /**
     * The forms of a title (the class comment's), as words.
     *
     * @return list<string>
     */
    public function forms(string $title): array
    {
        $clean = static::clean($title);
        $whole = static::words($clean);
        if ($whole === '') {
            return [];
        }
        // The most exact first: find() takes the first form a work has.
        $forms = [static::full($title) => true, $whole => true];

        // A note after a series' name is the title.
        $noted = static::noted($title);
        foreach ($noted[0] ?? [] as $head) {
            if (isset($this->leads[$head]) || isset($this->series[$head])) {
                $forms[$noted[1]] = true;
            }
        }

        $split = static::split($clean);
        $led = false;
        if ($split !== null) {
            [$lead, $rest] = $split;
            if (isset($this->leads[$lead]) || isset($this->series[$lead])) {
                $forms[$rest] = true;
                $led = true;
            }
        }
        // A series' name in front or in a trailing note, with or without the work's number.
        foreach ($this->series as $words => $name) {
            if (!str_contains(" {$whole} ", ' ' . $words . ' ')) {
                continue;
            }
            $plain = static::words(SeriesPage::plainTitle($clean, $name));
            if ($plain !== '' && $plain !== $whole) {
                $forms[$plain] = true;
                $led = $led || str_starts_with($whole . ' ', $words . ' ');
            }
        }
        // A subtitle, when what stands before the colon is the work's own name.
        if ($split !== null && !$led && !static::isPart($split[1])) {
            $forms[$split[0]] = true;
        }

        return array_map('strval', array_keys($forms));
    }

    /**
     * A title without the bracketed notes that tell nothing of which book
     * it is; a number alone, a range and a part stay, as words.
     */
    private static function clean(string $title): string
    {
        $title = (string) preg_replace_callback('/\s*[\(\[]([^\)\]]*)[\)\]]\s*/u', function (array $m) {
            $note = trim($m[1]);
            if (preg_match('/^\d{1,4}(?:\.\d+)?$/', $note)) {
                return ' ' . $note . ' ';
            }
            return static::tells($note) ? ' ' . $note . ' ' : ' ';
        }, $title);

        return trim((string) preg_replace('/\s+/u', ' ', $title));
    }

    /** A title with nothing dropped, as words: what tells two works of one form apart. */
    private static function full(string $title): string
    {
        return static::words((string) preg_replace('/[\(\)\[\]]/u', ' ', $title));
    }

    /**
     * A title that ends with a note in brackets naming something (letters,
     * no part or number): what stands before it, whole and without what
     * leads it up to a colon, and the note, as words; null otherwise.
     *
     * @return ?array{0: list<string>, 1: string}
     */
    private static function noted(string $title): ?array
    {
        if (!preg_match('/^(.*\S)\s*[\(\[]([^\(\)\[\]]+)[\)\]]\s*$/u', trim($title), $m)) {
            return null;
        }
        $note = static::words($m[2]);
        $head = static::words($m[1]);
        if ($head === '' || $note === '' || !preg_match('/\p{L}{3}/u', $note) || static::isPart($note) || static::tells($m[2])) {
            return null;
        }
        $heads = [$head];
        if (($split = static::split($m[1])) !== null) {
            $heads[] = $split[1];
        }

        return [$heads, $note];
    }

    /** Whether a note tells one book from another by a range or a part ("1-4", "Books 1 to 3", "Part 2"). */
    private static function tells(string $note): bool
    {
        return preg_match('/\d\s*(?:[-\x{2013}\x{2014}&,]|to|and)\s*\d/iu', $note) === 1
            || preg_match('/\b(?:part|parts|box|boxed|boxset|omnibus|collection|books|volumes)\b/iu', $note) === 1;
    }

    /**
     * What stands before and after a title's first colon, as words; null
     * without a colon (a time, "10:30", is none).
     *
     * @return ?array{0: string, 1: string}
     */
    private static function split(string $clean): ?array
    {
        if (!preg_match('/^(.+?)\s*:\s+(\S.*)$/u', $clean, $m)) {
            return null;
        }
        $lead = static::words($m[1]);
        $rest = static::words($m[2]);

        return $lead === '' || $rest === '' ? null : [$lead, $rest];
    }

    /** Whether what follows a colon only numbers a part ("Part Two", "Book 2", "3"). */
    private static function isPart(string $words): bool
    {
        $figure = '(?:\d+|[ivxlc]+|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)';

        return preg_match('/^(?:(?:part|book|bk|volume|vol|episode|number|no) )?' . $figure . '$/u', $words) === 1;
    }

    /**
     * A title as its words: plain letters, lower case, no apostrophes
     * ("Shadow's Edge" is "shadows edge"), "&" as "and", without a leading
     * article.
     */
    public static function words(string $title): string
    {
        $title = str_replace(["'", '`'], '', Str::ascii($title));   // ascii() writes the curly ones straight
        $title = str_replace('&', ' and ', $title);
        $words = SeriesPage::titleWords($title);

        return (string) preg_replace('/^(?:the|a|an) (?=\S)/', '', $words);
    }

    /** Whether two works can be by the same person: yes when either names nobody. */
    private static function sharesAuthor(array $theirs, array $ours): bool
    {
        if ($theirs === [] || $ours === []) {
            return true;
        }

        return BookLookup::sameAuthor($ours, $theirs)
            || AuthorNames::compatible(implode('; ', array_map('strval', $ours)), implode('; ', $theirs));
    }
}
