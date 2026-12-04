<?php

namespace App\Audiobooks;

use App\Services\DuplicateSeries;

/**
 * How many audiobooks one upload holds (AudiobookUploads::process()): a
 * reader who picks a folder of several books' folders ("Licanius Trilogy/
 * The Shadow of What Was Lost/…", "…/An Echo of Things To Come/…") sends
 * them as one upload, and each should be reviewed and imported on its own.
 * Pure: names and tags in, groups out, no files touched.
 *
 * The rule, over the audio files only:
 *   - the folders every file shares are set aside; the files are grouped by
 *     the first folder left after them. A file with no folder left (it sits
 *     beside the book folders) means one book;
 *   - each group's key is its first file's album tag, without a trailing
 *     disc / part note, normalised as DuplicateSeries compares titles. A
 *     group without an album means one book. The title tag is never used:
 *     the files of one book stored in a folder per chapter each carry their
 *     own title ("Chapter 1", "Chapter 2"), and would look like two books;
 *   - every key must differ from every other: CD1 / CD2 folders of one book
 *     share an album;
 *   - no group's folder may be named like a disc ("CD1", "Disc 2", "Part-03").
 *
 * When in doubt it is one book: splitting one book wrongly (its discs
 * reviewed and imported apart) is worse than leaving several books in one
 * upload, which the owner can still decline.
 */
class UploadBooks
{
    /** A folder named like one disc of a book: "CD1", "Disc 2", "Part-03", "Side 1", "pt.4". */
    private const DISC_FOLDER = '/^(?:cd|disc|disk|part|pt|side)[\s._-]*\d+$/iu';

    /**
     * A trailing disc / part note on an album tag: "(Disc 1)", "- CD 2",
     * ", Part 3", "Disk 01", "[Part 2 of 3]", "(1 of 2)".
     */
    private const DISC_NOTE = '/\s*[-–—,:]?\s*(?:[\(\[]\s*(?:(?:cd|disc|disk|part|pt)\.?\s*\d+(?:\s*(?:of|\/)\s*\d+)?|\d+\s*(?:of|\/)\s*\d+)\s*[\)\]]|(?<![\p{L}\p{N}])(?:cd|disc|disk|part|pt)\.?\s*\d+(?:\s*(?:of|\/)\s*\d+)?)\s*$/iu';

    /**
     * The books in an upload's audio files, or null when it is one book.
     *
     * @param  array<int|string, array{name: string, album?: ?string}>  $audio
     *         keyed by whatever identifies the file to the caller (its index in the upload)
     * @return list<array{folder: string, files: list<int|string>}>|null
     *         two or more groups in natural order of their folders, each with its files' keys
     *         in natural order of their names; null: one book
     */
    public static function groups(array $audio): ?array
    {
        if (count($audio) < 2) {
            return null;
        }
        $prefix = static::commonFolder(array_map(fn($f) => (string) $f['name'], $audio));

        $groups = [];
        foreach ($audio as $key => $file) {
            $rest = static::withoutFolder((string) $file['name'], $prefix);
            if (!str_contains($rest, '/')) {
                return null; // beside the book folders: one book
            }
            $folder = strstr($rest, '/', true);
            $groups[$folder][$key] = (string) $file['name'];
        }
        if (count($groups) < 2) {
            return null;
        }

        $out = [];
        $seen = [];
        foreach ($groups as $folder => $names) {
            if (preg_match(self::DISC_FOLDER, trim((string) $folder))) {
                return null; // CD1 / CD2 …: discs of one book
            }
            uasort($names, fn($a, $b) => strnatcasecmp($a, $b));
            $first = $audio[array_key_first($names)];
            $key = static::bookKey($first['album'] ?? null);
            if ($key === '' || isset($seen[$key])) {
                return null; // untagged, or the same album twice
            }
            $seen[$key] = true;
            $out[] = ['folder' => (string) $folder, 'files' => array_keys($names)];
        }
        usort($out, fn($a, $b) => strnatcasecmp($a['folder'], $b['folder']));

        return $out;
    }

    /**
     * The folders every name shares ("Licanius Trilogy", "a/b/c"), '' when
     * none. Only folders: a lone file's own name is never part of it.
     *
     * @param  list<string>  $names
     */
    public static function commonFolder(array $names): string
    {
        $common = null;
        foreach ($names as $name) {
            $folders = explode('/', $name);
            array_pop($folders); // the file itself
            if ($common === null) {
                $common = $folders;
                continue;
            }
            $n = 0;
            while ($n < count($common) && $n < count($folders) && $common[$n] === $folders[$n]) {
                $n++;
            }
            $common = array_slice($common, 0, $n);
        }

        return implode('/', $common ?? []);
    }

    /** $name without the leading folder $prefix ('' leaves it as it is; a name outside it too). */
    public static function withoutFolder(string $name, string $prefix): string
    {
        return $prefix !== '' && str_starts_with($name, $prefix . '/') ? substr($name, strlen($prefix) + 1) : $name;
    }

    /** What tells one book from another: the album tag without a disc note, normalised; '' when it has none. */
    public static function bookKey(?string $album): string
    {
        $tag = is_string($album) ? $album : '';
        do {
            $before = $tag;
            $tag = preg_replace(self::DISC_NOTE, '', $tag) ?? $tag;
        } while ($tag !== $before && $tag !== '');

        return DuplicateSeries::normalize($tag);
    }
}
