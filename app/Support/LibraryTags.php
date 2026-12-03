<?php

namespace App\Support;

use App\Tag;
use Illuminate\Support\Collection;

/**
 * The tags the Library's tag filter offers. Only tags used by at least one
 * series of the library shown (no book tags on the comics list), and never a
 * junk tag left by an import: one that starts with "_" (Calibre's internal
 * "_Nb_Fixed") or carries a JSON bracket or quote ('["Science Fiction"').
 * Junk tags stay in the database and on their series; this is only what the
 * picker lists.
 */
final class LibraryTags
{
    /** Whether a tag name is import debris the picker should not offer. Pure. */
    public static function isJunk(string $name): bool
    {
        $name = trim($name);

        return $name === '' || str_starts_with($name, '_') || strpbrk($name, '[]"') !== false;
    }

    /**
     * The tags of one library (medium), by name, junk left out.
     *
     * @return Collection<int, Tag>
     */
    public static function forMedium(string $medium): Collection
    {
        return Tag::query()
            ->whereHas('novels', fn($q) => $q->where('medium', $medium))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->reject(fn(Tag $tag) => self::isJunk((string) $tag->name))
            ->values();
    }
}
