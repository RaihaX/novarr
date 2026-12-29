<?php

namespace App\Audiobooks;

use App\Books\AuthorNames;
use App\Books\BookLookup;
use App\Services\DuplicateSeries;

/**
 * Is there an audiobook of this title at all? Asked before one is requested
 * (App\Services\Requests\Requests) or wanted (App\Downloads\WantedList), so
 * Novarr never looks forever for a recording nobody made. "Exists" is:
 * Audible's catalogue lists one, in the home store or a fallback store
 * (Audible::region(), fallbackRegions()).
 *
 * The rule is lenient, as a wrong "no" blocks a real request and a wrong
 * "yes" only allows one as before. Audible matches the words of the title
 * (over its title and subtitle) and of the author itself, but wants EVERY
 * author word: a co-author, a pen name or a middle initial it does not list
 * would hide the book. So it is asked by surname, one person at a time
 * (AuthorNames::people()), and a product counts when its authors do not
 * contradict the whole author field (AuthorNames::compatible(): the same
 * surname alone is not the same person) or name one of its people the other
 * way round (AuthorNames::turnedRound(): "Liu Cixin" is Audible's "Cixin
 * Liu"), whatever its exact title ("The
 * Final Empire", subtitle "Mistborn Book 1", is "Mistborn: The Final
 * Empire"). Without an author on either side (none given, "Unknown"), the
 * title must be the same. A podcast, or an edition in another language than
 * the library's, never counts.
 *
 * A title typed with its author ("Dune by Frank Herbert", no author given)
 * is also read as the two, in each store that has nothing under the title
 * as typed.
 *
 * What could not be told is null, and the callers allow it: switched off,
 * or a search Audible did not answer (the first one ends it, so a hanging
 * Audible costs one timeout). Off with novarr.audiobooks.require_existing,
 * or when Audible is not one of novarr.audiobooks.sources.
 */
class AudiobookExistence
{
    /** Products read of a search with an author, and of one by title alone (podcasts crowd its first ones). */
    private const RESULTS = 10;
    private const TITLE_ONLY_RESULTS = 25;

    /** People of an author field asked for, at most. */
    private const MAX_PEOPLE = 3;

    public function __construct(private Audible $audible)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('novarr.audiobooks.require_existing', true) && AudiobookEnricher::enabled('audible');
    }

    /**
     * True: Audible lists an audiobook of it. False: Audible was asked and
     * lists none. Null: could not tell (not enabled(), no usable title, or
     * a search was not answered before one was found).
     */
    public function exists(string $title, ?string $author): ?bool
    {
        if (!static::enabled() || static::titles($title) === []) {
            return null;
        }
        $typed = trim((string) $author) === '' ? static::splitAuthor($title) : null;
        foreach ([Audible::region(), ...Audible::fallbackRegions()] as $region) {
            $listed = $this->listed($title, $author, $region);
            if ($listed === false && $typed !== null) {
                $listed = $this->listed($typed['title'], $typed['author'], $region);
            }
            if ($listed !== false) {
                return $listed;
            }
        }

        return false;
    }

    /** Does $region's store list it? Null as soon as a search is not answered. */
    private function listed(string $title, ?string $author, string $region): ?bool
    {
        $surnames = array_slice(array_values(array_unique(array_column(AuthorNames::people((string) $author), 'surname'))), 0, self::MAX_PEOPLE);
        // Nobody named: one search by title alone.
        $author = $surnames !== [] ? $author : null;
        foreach (static::titles($title) as $variant) {
            foreach ($surnames ?: [null] as $surname) {
                $products = $this->audible->search($variant, $surname, $surname !== null ? self::RESULTS : self::TITLE_ONLY_RESULTS, $region);
                if ($products === null) {
                    return null;
                }
                foreach ($products as $product) {
                    if (static::counts($product, $variant, $author)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** What everybody is told when exists() is false. */
    public static function refusal(string $title, ?string $author): string
    {
        $by = trim((string) $author) !== '' ? ' by ' . trim((string) $author) : '';

        return "No audiobook of \u{201C}" . trim($title) . "\u{201D}{$by} is listed on Audible, so there is nothing to look for. If one comes out later, ask again then.";
    }

    /**
     * The titles searched for: the title without a trailing bracketed note
     * ("Dune (Dune #1)"), then what is before and after its first ": "
     * ("Mistborn: The Final Empire"); each once, of two characters or more.
     *
     * @return list<string>
     */
    private static function titles(string $title): array
    {
        $title = trim($title);
        $title = DuplicateSeries::splitNote($title)['title'] ?? $title;
        $titles = [];
        foreach ([$title, ...(str_contains($title, ': ') ? explode(': ', $title, 2) : [])] as $variant) {
            $variant = trim($variant);
            if (mb_strlen($variant) >= 2) {
                $titles[mb_strtolower($variant)] ??= $variant;
            }
        }

        return array_values($titles);
    }

    /**
     * "Dune by Frank Herbert" as its title and author, at the last " by "
     * with two characters or more on each side; null when it has none.
     *
     * @return ?array{title: string, author: string}
     */
    private static function splitAuthor(string $title): ?array
    {
        return preg_match('/^(.{2,})\s+by\s+(.{2,})$/isu', trim($title), $m) ? ['title' => trim($m[1]), 'author' => trim($m[2])] : null;
    }

    /** Is this product (Audible::product()) an audiobook of the title searched for? See the class comment. */
    private static function counts(array $product, string $title, ?string $author): bool
    {
        if ($product['podcast']) {
            return false;
        }
        // As AudibleCatalogue::inLibraryLanguage(): no language given counts, one that cannot be read does not.
        if ($product['language'] !== null && AudibleCatalogue::languageCode($product['language']) !== AudiobookLanguage::wanted()) {
            return false;
        }
        if ($author !== null && $product['authors'] !== []) {
            $theirs = implode(', ', $product['authors']);

            return AuthorNames::compatible($author, $theirs) || AuthorNames::turnedRound($author, $theirs);
        }
        $names = [$product['title']];
        if ($product['subtitle'] !== null) {
            $names[] = $product['title'] . ': ' . $product['subtitle'];
        }
        foreach ($names as $name) {
            if (BookLookup::sameTitleAndAuthor($title, [], $name, [])) {
                return true;
            }
        }

        return false;
    }
}
