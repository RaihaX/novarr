<?php

namespace App\Books;

/**
 * Editions that sell one book in parts: Hardcover lists "Crescent City
 * (Split Volumes)" beside "Crescent City", with "House of Earth and Blood
 * (Split Volume), Part 1 of 2" and its second half as books of their own.
 * An author's page leaves them out when the whole book is there to be had
 * (in the library, or in another series of the author's), so "Add all"
 * never asks for halves. A part whose whole book is listed nowhere stays:
 * "The Sixth Realm, Part 1" may be the only way that book is sold.
 *
 * All pure.
 */
final class SplitEditions
{
    /** "Split Volumes", "Split-Volume Edition", "split edition", and Hardcover's own "Spilt Editions". */
    private const NOTE = 'sp(?:li|il)t[\s\-]*(?:volumes?|editions?)(?:\s+editions?)?';

    /** @var array<string, true> the whole books there are, as SeriesPage::titleWords() */
    private array $wholes = [];

    /** @var list<string> the names of the series that are not split ones, as words */
    private array $names = [];

    /**
     * @param  list<array>  $units  the author's works in the library (SeriesWorks::units())
     * @param  list<string>  $librarySeries  the names of the library's series of the author
     * @param  list<array{name: string, entries: list<array>}>  $series  Hardcover's (BookAuthorCatalogue::seriesList())
     */
    public function __construct(array $units, array $librarySeries, array $series)
    {
        $titles = array_merge([], ...array_map(fn(array $unit) => array_values($unit['titles']), $units));
        $names = $librarySeries;
        foreach ($series as $one) {
            if (!static::isSplitName((string) $one['name'])) {
                $names[] = (string) $one['name'];
                $titles = [...$titles, ...array_column($one['entries'], 'title')];
            }
        }
        foreach ($titles as $title) {
            if (static::wholeOf((string) $title) === null) {
                $this->wholes[SeriesPage::titleWords((string) $title)] = true;
            }
        }
        unset($this->wholes['']);
        $this->names = array_values(array_unique(array_filter(array_map([SeriesPage::class, 'titleWords'], $names), fn(string $name) => $name !== '')));
    }

    /** Whether a series' name calls it a split edition. */
    public static function isSplitName(string $name): bool
    {
        return preg_match('/\b' . self::NOTE . '\b/iu', $name) === 1;
    }

    /**
     * The whole book a part's title names: "House of Earth and Blood" for
     * "House of Earth and Blood (Split Volume), Part 1 of 2". Null when the
     * title is no part's.
     */
    public static function wholeOf(string $title): ?string
    {
        $whole = BookLookup::withoutPartMark($title);
        if ($whole === null) {
            return null;
        }
        $bare = trim((string) preg_replace('/\s*[\(\[]\s*' . self::NOTE . '\s*[\)\]]\s*$/iu', '', $whole));

        return $bare !== '' ? $bare : $whole;
    }

    /** Whether a title is a part of a book that can be had whole. */
    public function isPart(string $title): bool
    {
        $whole = static::wholeOf($title);

        return $whole !== null && isset($this->wholes[SeriesPage::titleWords($whole)]);
    }

    /**
     * Whether a series is the split edition of one listed whole: its name
     * says split, and it begins with another series' name ("Throne of Glass
     * Spilt Editions") or one of its books can be had whole ("Mockingjay:
     * split edition"). Everything in it goes then, a translated half with
     * no part's mark too.
     */
    public function isEdition(array $series): bool
    {
        if (!static::isSplitName((string) $series['name'])) {
            return false;
        }
        $words = SeriesPage::titleWords((string) $series['name']) . ' ';
        foreach ($this->names as $name) {
            if (str_starts_with($words, $name . ' ')) {
                return true;
            }
        }
        foreach ($series['entries'] as $entry) {
            if ($this->isPart((string) $entry['title'])) {
                return true;
            }
        }

        return false;
    }

    /** Whether the library holds the work as a part ("Dune: Part 1 of 2"), not as the whole book. */
    public static function isHeldPart(?array $unit): bool
    {
        foreach ($unit['titles'] ?? [] as $title) {
            if (static::wholeOf((string) $title) !== null) {
                return true;
            }
        }

        return false;
    }
}
