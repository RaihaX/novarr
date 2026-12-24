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
 * Three more, each from Hardcover's real lists (Aer-ki Jyr's):
 *
 *   - a series named after a later colon is no part of the title either
 *     ("Star Force: Evasion: Wayward Trilogy 2" is "Evasion");
 *   - a collection is its range and its name, whatever it calls itself:
 *     "Star Force: Origin Series Box Set (1-4)", "Star Force: Origin
 *     Series 1-4" and "Star Force: Origin Box Set #1-4" are one set, and
 *     none of them is the set of 5 to 8;
 *   - a work the library holds in numbered parts ("Star Force: Mak'to'ran
 *     (1)" to "(5)") is listed by Hardcover under the one title, once per
 *     part: findAll() gives the first such entry of a list part 1, the
 *     second part 2, and so on, and none a part the library lacks.
 *
 * What is left of a title without its series is a form only when it names
 * a work: never a number or a part ("Lightbringer: Book 2" is not
 * "Galactic Empire: Book 2"), a description ("A LitRPG Adventure") or a
 * bare set ("Box Set 1-3"): saysNothing(). A book of a series named by its
 * number alone is that series and number however it is written ("Dungeon
 * Life: Volume 1", "Dungeon Life 1", "Dungeon Life, Book 1"), and never
 * another number's. And a subtitle or a note that makes a title another
 * work stays part of it: "Dune: The Graphic Novel" is not "Dune".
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

    /** @var array<array-key, array<int, int>> a title without its part's number, as a form => the number => the unit */
    private array $parts = [];

    /** @var list<array{name: string, from: int, to: int, unit: int}> the library's sets: the name without what calls it a set, and its range */
    private array $sets = [];

    /** A subtitle or a note with one of these makes the title another work than the one before it. */
    private const ANOTHER_WORK = 'graphic novel|manga|comics?|adaptation|adapted|abridged|colou?ring book|screenplay|script|companion|guide|cookbook|sampler|excerpt|preview|summary|workbook|journal|anthology';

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
                if (($part = static::numbered((string) $title)) !== null) {
                    foreach ($this->forms($part[0]) as $form) {
                        $this->parts[$form][$part[1]] ??= $i;
                    }
                }
                if (($set = static::set(static::clean((string) $title))) !== null) {
                    $this->sets[] = ['name' => $set[0], 'from' => $set[1], 'to' => $set[2], 'unit' => $i];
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
     * find() for every entry of one series' list, in its order; an entry
     * find() does not know can be a part of a work the library numbers
     * (the class comment's last rule): the n-th entry of a title is part n.
     *
     * @param  list<array{title: string, authors?: list<string>}>  $entries
     * @return list<?array>  one per entry
     */
    public function findAll(array $entries): array
    {
        $nth = [];
        $units = [];
        foreach (array_values($entries) as $entry) {
            $unit = $this->find($entry);
            if ($unit === null && $this->parts !== []) {
                $title = static::full((string) $entry['title']);
                $nth[$title] = ($nth[$title] ?? 0) + 1;
                $unit = $this->part($entry, $nth[$title]);
            }
            $units[] = $unit;
        }

        return $units;
    }

    /** The library's part of that number of the work an entry names, or null. */
    private function part(array $entry, int $number): ?array
    {
        $authors = array_values(array_map('strval', (array) ($entry['authors'] ?? [])));
        foreach ($this->forms((string) $entry['title']) as $form) {
            $i = $this->parts[$form][$number] ?? null;
            if ($i !== null && static::sharesAuthor($authors, $this->units[$i]['authors'])) {
                return $this->units[$i];
            }
        }

        return null;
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
            if ((isset($this->leads[$head]) || isset($this->series[$head])) && !static::saysNothing($noted[1])) {
                $forms[$noted[1]] = true;
            }
        }

        $split = static::split($clean);
        $led = false;
        if ($split !== null) {
            [$lead, $rest] = $split;
            if (isset($this->leads[$lead]) || isset($this->series[$lead])) {
                // What follows a series' name is the title only when it names a work.
                if (!static::saysNothing($rest)) {
                    $forms[$rest] = true;
                }
                $led = true;
            }
        }
        // A series' name in front or in a trailing note, with or without the work's number.
        foreach ($this->series as $words => $name) {
            if (!str_contains(" {$whole} ", ' ' . $words . ' ')) {
                continue;
            }
            $plain = static::words(SeriesPage::plainTitle($clean, $name));
            // Not what is left of "Star Force: Foo Saga: Book 2" without its Foo Saga: the other series' name.
            $onlyLead = $split !== null && $plain === $split[0] && $this->namesSeries($plain, true);
            if ($plain !== '' && $plain !== $whole && !$onlyLead && !static::saysNothing($plain)) {
                $forms[$plain] = true;
                $led = $led || str_starts_with($whole . ' ', $words . ' ');
            }
        }
        // A subtitle, when what stands before the colon is the work's own name.
        if ($split !== null && !$led && !static::isPart($split[1]) && !static::isAnotherWork($split[1])) {
            $forms[$split[0]] = true;
        }
        // Between colons: what is left without the parts that only name a series.
        $segments = array_values(array_filter(array_map('trim', preg_split('/:(?=\s|$)/u', $clean) ?: []), fn(string $s) => $s !== ''));
        $own = array_values(array_filter($segments, fn(string $segment, int $at) => !$this->namesSeries(static::words($segment), $at === 0), ARRAY_FILTER_USE_BOTH));
        if ($own !== [] && count($own) < count($segments) && ($left = static::words(implode(': ', $own))) !== '' && !static::saysNothing($left)) {
            $forms[$left] = true;
        }
        // A collection: its range, and its name without what only calls it a set.
        if (($set = static::set($clean)) !== null) {
            $forms[$set[0] . ' {' . $set[1] . '-' . $set[2] . '}'] = true;
        } elseif (($numbered = static::seriesAndNumber($whole)) !== null) {
            // A book named by its series and number alone, however the number is written.
            $forms[$numbered] = true;
        }

        return array_map('strval', array_keys($forms));
    }

    /** Whether words are a series' name alone or with the work's number ("Wayward Trilogy 2", "Undying Mercenaries, Book 8"); a lead counts in front. */
    private function namesSeries(string $words, bool $first): bool
    {
        if ($first && isset($this->leads[$words])) {
            return true;
        }
        foreach ($this->series as $series => $name) {
            $series = (string) $series;
            if ($words === $series || (str_starts_with($words, $series . ' ') && static::isPart(substr($words, strlen($series) + 1)))) {
                return true;
            }
        }

        return false;
    }

    /** The words that only call a title a set. */
    private const SET_WORDS = 'box|boxed|boxset|set|omnibus|collection|collected|bundle|series|books?|volumes?|vols?|edition|complete';

    /**
     * A collection: the title's words without its range and without the
     * words that only call it a set ("star force origin"), and the range;
     * null for a title without a range of numbers.
     *
     * @return ?array{0: string, 1: int, 2: int}
     */
    private static function set(string $clean): ?array
    {
        if (!preg_match('/(?<![\d.])#?(\d{1,4})\s*[-\x{2013}\x{2014}]\s*#?(\d{1,4})(?![\d.])/u', $clean, $m) || (int) $m[1] >= (int) $m[2]) {
            return null;
        }
        $rest = static::withoutSetWords(static::words(str_replace($m[0], ' ', $clean)));

        return $rest === '' ? null : [$rest, (int) $m[1], (int) $m[2]];
    }

    private static function withoutSetWords(string $words): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\b(?:' . self::SET_WORDS . ')\b/', ' ', $words)));
    }

    /**
     * Whether what is left of a title without its series names no work: a
     * number or a part, a description (SeriesPage::namesNoWork()), or
     * nothing but a set's words and numbers ("box set 1 3").
     */
    private static function saysNothing(string $words): bool
    {
        return static::isPart($words)
            || SeriesPage::namesNoWork($words)
            || trim((string) preg_replace('/\b(?:\d+|the|and|to|of)\b/', ' ', static::withoutSetWords($words))) === '';
    }

    /** Whether a subtitle or a note makes the title another work (ANOTHER_WORK). */
    private static function isAnotherWork(string $words): bool
    {
        return preg_match('/\b(?:' . self::ANOTHER_WORK . ')\b/iu', $words) === 1;
    }

    /**
     * "dungeon life {#1}" for a title that is a name and a number alone
     * ("Dungeon Life 1", "Dungeon Life: Volume 1", "Dungeon Life, Book
     * 1"); null otherwise. A part ("Part 1") is not a book's number.
     */
    private static function seriesAndNumber(string $whole): ?string
    {
        if (!preg_match('/^(.+?) (?:(?:book|bk|volume|vol|number|no) )?(\d{1,3})$/u', $whole, $m) || (int) $m[2] < 1) {
            return null;
        }
        $name = trim($m[1]);

        return !preg_match('/\p{L}/u', $name) || static::isPart($name) ? null : $name . ' {#' . (int) $m[2] . '}';
    }

    /**
     * The library's set that holds a book the library lacks by itself: the
     * book stands at a whole number within the set's range, and the set is
     * of that series (its name without what calls it a set is the series',
     * or the library files it under a series of that name). Null: none.
     * "Dungeon Life Omnibus (1-3)" holds books 1 to 3 of Dungeon Life.
     *
     * @return ?array  the set's unit
     */
    public function setHolding(string $series, mixed $position): ?array
    {
        if ($this->sets === [] || !is_numeric($position) || (float) $position !== floor((float) $position)) {
            return null;
        }
        $name = static::withoutSetWords(static::words($series));
        foreach ($this->sets as $set) {
            if ((int) $position < $set['from'] || (int) $position > $set['to']) {
                continue;
            }
            $unit = $this->units[$set['unit']];
            $filed = static::withoutSetWords(static::words((string) (($unit['novel'] ?? null)?->series ?? '')));
            if ($name !== '' && ($set['name'] === $name || $filed === $name)) {
                return $unit;
            }
        }

        return null;
    }

    /**
     * A title that ends with a number alone in brackets, a part's ("Star
     * Force: Mak'to'ran (3)"): the title without it, and the number; null
     * otherwise.
     *
     * @return ?array{0: string, 1: int}
     */
    private static function numbered(string $title): ?array
    {
        if (!preg_match('/^(.*\p{L}.*?)\s*[\(\[]\s*#?(\d{1,3})\s*[\)\]]\s*$/u', trim($title), $m) || (int) $m[2] < 1) {
            return null;
        }

        return [trim($m[1]), (int) $m[2]];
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
            // "(Book 2)", "(Volume Two)": the book's number, as if it stood alone.
            if (($number = static::bookNumber($note)) !== null) {
                return ' ' . $number . ' ';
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
            || preg_match('/\b(?:part|parts|box|boxed|boxset|omnibus|collection|books|volumes)\b/iu', $note) === 1
            || static::isAnotherWork($note);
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

    /** The number a note gives a book ("Book 2", "Vol. Two", "#3"); null for anything else, a part ("Part 2") included. */
    private static function bookNumber(string $note): ?int
    {
        $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12];
        if (!preg_match('/^(?:#|(?:book|bk|volume|vol|number|no)\b\.?)\s*#?(\d{1,3}|' . implode('|', array_keys($words)) . ')$/iu', trim($note), $m)) {
            return null;
        }

        return is_numeric($m[1]) ? (int) $m[1] : $words[mb_strtolower($m[1])];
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
