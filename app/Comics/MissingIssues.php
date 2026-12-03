<?php

namespace App\Comics;

use App\Books\SeriesPage;
use App\Novel;
use App\NovelChapter;
use App\Scraping\MangaFallback;

/**
 * The issues a comic series lacks: every whole issue number between the
 * lowest and the highest issue the series has (downloaded or pending, both
 * count as "has") that has no row at all, as runs ("Issues 7–9"). Decimal
 * and special issues (7.5, an annual) never create or fill a gap, and no
 * gap is worked out above issue MAX_ISSUE (a higher number is a year or a
 * code, as on a book series page). The series page shows each run as one
 * quiet row in the list; the API's series detail lists them.
 */
final class MissingIssues
{
    public const MAX_ISSUE = SeriesPage::MAX_GAP_NUMBER;

    /**
     * The runs of missing whole numbers, ascending. Pure.
     *
     * @param  iterable<int|float|string|null>  $numbers  the series' issue numbers
     * @return list<array{from: int, to: int, count: int}>
     */
    public static function runs(iterable $numbers): array
    {
        $held = [];
        foreach ($numbers as $number) {
            if (!is_numeric($number)) {
                continue;
            }
            $number = (float) $number;
            $whole = (int) round($number);
            if ($whole >= 0 && $whole <= self::MAX_ISSUE && abs($number - $whole) < MangaFallback::NUMBER_EPSILON) {
                $held[$whole] = ['position' => $whole];
            }
        }
        if (count($held) < 2) {
            return [];
        }
        $lowest = min(array_keys($held));

        // SeriesPage::gaps() counts from 1: drop the run below the lowest issue.
        return array_values(array_filter(SeriesPage::gaps(array_values($held)), fn(array $run) => $run['from'] > $lowest));
    }

    /**
     * The runs keyed by the issue number just after each (the row a run's
     * line goes before in the list), so a page of rows places each run
     * once, beside the issue that follows it. Pure.
     *
     * @param  list<array{from: int, to: int, count: int}>  $runs
     * @return array<int, array{from: int, to: int, count: int}>
     */
    public static function byNextIssue(array $runs): array
    {
        $keyed = [];
        foreach ($runs as $run) {
            $keyed[$run['to'] + 1] = $run;
        }

        return $keyed;
    }

    /** The run whose line goes before a row of this number, or null. Pure. */
    public static function before(array $byNextIssue, mixed $number): ?array
    {
        if (!is_numeric($number)) {
            return null;
        }
        $whole = (int) round((float) $number);

        return abs((float) $number - $whole) < MangaFallback::NUMBER_EPSILON ? ($byNextIssue[$whole] ?? null) : null;
    }

    /**
     * A series' missing issues: [] for anything that is not a comic. One
     * query over its issue rows (volumes and one-off titles are not issues,
     * as in ComicImporter::sameNumber()).
     *
     * @return list<array{from: int, to: int, count: int}>
     */
    public static function forNovel(Novel $novel): array
    {
        if (!$novel->isComic()) {
            return [];
        }

        return self::runs(NovelChapter::where('novel_id', $novel->id)
            ->where('blacklist', 0)
            ->where(fn($q) => $q->whereNull('unique_id')->orWhere(fn($s) => $s->where('unique_id', 'not like', 'comic:v:%')->where('unique_id', 'not like', 'comic:t:%')))
            ->pluck('chapter'));
    }

    /** "Issue 7 is not in the library" / "Issues 7–9 · 3 not in the library". */
    public static function text(array $run): string
    {
        return $run['count'] === 1
            ? "Issue {$run['from']} is not in the library"
            : "Issues {$run['from']}–{$run['to']} · " . number_format($run['count']) . ' not in the library';
    }
}
