<?php

namespace App\Downloads;

use App\Books\BookLibrary;
use App\Books\Epub;
use App\NovelRequest;
use App\Services\DuplicateSeries;

/**
 * Which ePub of a download is the book it was downloaded for. A download may
 * hold a whole series under one book's name ("The Stormlight Archive 04 -
 * Rhythm of War": six books, Oathbringer the largest), so its ePubs are
 * compared with the request, best first:
 *
 *   3. the ePub's own title is the request's;
 *   2. one part of its own title is ("Stormlight Archive 05 - Wind and
 *      Truth", "The Crown Tower: Book 1 of the Riyria Chronicles");
 *   1. one part of its file name is.
 *
 * An ePub whose own author is somebody else is never it. Two different books
 * equally good (every part of a series named after its first book) are no
 * answer. Then, as when nothing matches or there is no request, it is the
 * largest, and unsure says that it is a guess among several: BookDownloads
 * then neither adds it nor closes the request by itself.
 */
final class EpubChoice
{
    private const OWN_TITLE = 3;
    private const PART_OF_TITLE = 2;
    private const PART_OF_FILE_NAME = 1;

    private function __construct(
        public readonly string $path,
        /** How many ePubs the download holds. */
        public readonly int $count,
        /** A guess: several ePubs, and none is clearly the request's book. */
        public readonly bool $unsure,
    ) {
    }

    /** @param list<string> $epubs  the download's ePubs, largest first */
    public static function among(array $epubs, ?NovelRequest $request): ?self
    {
        if ($epubs === []) {
            return null;
        }
        if (count($epubs) === 1 || $request === null) {
            return new self($epubs[0], count($epubs), false);
        }

        $best = 0;
        $found = []; // the best ones' own titles → the largest file with that title
        foreach ($epubs as $file) {
            [$score, $title] = self::score($file, $request);
            if ($score === 0 || $score < $best) {
                continue;
            }
            if ($score > $best) {
                $best = $score;
                $found = [];
            }
            $found[$title] ??= $file;
        }

        return count($found) === 1
            ? new self(reset($found), count($epubs), false)
            : new self($epubs[0], count($epubs), true);
    }

    /** @return array{0: int, 1: string}  how well the ePub matches (0: not), and its comparable title */
    private static function score(string $file, NovelRequest $request): array
    {
        $wanted = DuplicateSeries::normalize((string) $request->title);
        $name = str_replace('_', ' ', pathinfo($file, PATHINFO_FILENAME));
        if ($wanted === '') {
            return [0, ''];
        }
        try {
            $epub = Epub::open($file);
            try {
                $metadata = $epub->metadata();
            } finally {
                $epub->close();
            }
        } catch (\Throwable) {
            // A damaged one is still known by its name: taking it says what is wrong with it.
            $metadata = [];
        }

        $title = (string) ($metadata['title'] ?? '');
        $authors = implode(', ', (array) ($metadata['authors'] ?? []));
        if ($authors !== '' && (string) $request->author !== '' && !BookLibrary::authorsAgree($authors, $request->author)) {
            return [0, ''];
        }
        $own = DuplicateSeries::normalize($title);
        $key = $own !== '' ? $own : DuplicateSeries::normalize($name);

        return [match (true) {
            $own === $wanted => self::OWN_TITLE,
            in_array($wanted, self::parts($title), true) => self::PART_OF_TITLE,
            in_array($wanted, self::parts($name), true) => self::PART_OF_FILE_NAME,
            default => 0,
        }, $key];
    }

    /**
     * The parts of a title or file name, comparable: cut at colons, spaced
     * dashes, brackets and " by ".
     *
     * @return list<string>
     */
    private static function parts(string $text): array
    {
        $parts = preg_split('/\s*[:\[\]()]\s*|\s+[-\x{2013}\x{2014}]+\s+|\s+by\s+/iu', $text) ?: [];

        return array_values(array_filter(array_map(fn (string $part) => DuplicateSeries::normalize($part), $parts), fn (string $part) => $part !== ''));
    }
}
