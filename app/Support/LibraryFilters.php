<?php

namespace App\Support;

/**
 * The Library's and the Audiobooks page's filters as their "Filters" control
 * counts them: the status chip (?filter=, "all" is none), the category
 * (?list=), the genres (?genre[]=, several), fiction or non-fiction
 * (?fiction=), the series status (?status=), in a series or standalone
 * (?in_series=), the publisher (?publisher=), an audiobook's narrator
 * (?narrator=) and length (?length=), the tag (?tag=) and the origin
 * (?origin=). Search, sort, view and the Books series view are not filters
 * here: search and the view toggle sit beside the control and a series has
 * its own bar. The one place this is decided: the control's count and the
 * removable chips under the toolbar both come from it. Pure.
 */
final class LibraryFilters
{
    /** The filter keys, in the order the chips show them. */
    public const KEYS = ['filter', 'list', 'genre', 'fiction', 'status', 'in_series', 'publisher', 'narrator', 'length', 'tag', 'origin'];

    /**
     * The keys of the filters that narrow the list, in KEYS order.
     *
     * @param array<string, mixed> $state the query values by key (KEYS); genre is a list
     * @return list<string>
     */
    public static function active(array $state): array
    {
        $on = [];
        foreach (self::KEYS as $key) {
            $value = $state[$key] ?? null;
            if ($value === null || $value === '' || $value === [] || ($key === 'filter' && $value === 'all')) {
                continue;
            }
            $on[] = $key;
        }

        return $on;
    }

    /**
     * How many choices narrow the list ("Filters · 2"; 0 shows plain
     * "Filters"): each chosen genre counts, as each has its own chip.
     */
    public static function count(array $state): int
    {
        return array_sum(array_map(fn(string $key) => is_array($state[$key]) ? count($state[$key]) : 1, self::active($state)));
    }
}
