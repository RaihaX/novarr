<?php

namespace App\Support;

/**
 * The Library's filters as its "Filters" control counts them: the status
 * chip (?filter=, "all" is none), the category (?list=), the tag (?tag=) and
 * the origin (?origin=). Search, sort, view and the Books series view are
 * not filters here: search and the view toggle sit beside the control and a
 * series has its own bar. The one place this is decided: the control's
 * count and the removable chips under the toolbar both come from it. Pure.
 */
final class LibraryFilters
{
    /** The filter keys, in the order the chips show them. */
    public const KEYS = ['filter', 'list', 'tag', 'origin'];

    /**
     * The keys of the filters that narrow the list, in KEYS order.
     *
     * @param array<string, mixed> $state the query values (filter, list, tag, origin)
     * @return list<string>
     */
    public static function active(array $state): array
    {
        $on = [];
        foreach (self::KEYS as $key) {
            $value = $state[$key] ?? null;
            if ($value === null || $value === '' || ($key === 'filter' && $value === 'all')) {
                continue;
            }
            $on[] = $key;
        }

        return $on;
    }

    /** How many filters narrow the list ("Filters · 2"; 0 shows plain "Filters"). */
    public static function count(array $state): int
    {
        return count(self::active($state));
    }
}
