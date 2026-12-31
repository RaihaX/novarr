<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Words read, summed over a reader's read chapters (ReadState::readChapters())
 * from the stored chapter_texts.word_count. For App\Services\ReaderStats and
 * App\Services\ReadingStats.
 *
 * chapter_texts.content is only named for the chapters that have no count yet
 * (chapters:word-counts has not reached them), found first by their ids: a
 * query that names the column makes the database fetch the text of every row
 * it joins, even where the count makes it unnecessary, and the table is many GB.
 */
final class ReadWords
{
    /** Rough chars per word (incl. space), for a chapter without a stored count. */
    private const AVG_WORD_LEN = 6;

    /** Uncounted chapters measured per query. */
    private const CHUNK = 500;

    private const SUM_SQL = 'COALESCE(SUM(chapter_texts.word_count), 0) as words,
        SUM(CASE WHEN chapter_texts.novel_chapter_id IS NOT NULL AND chapter_texts.word_count IS NULL THEN 1 ELSE 0 END) as uncounted';

    /**
     * One row per group (one in all without $keys): the keys, $aggregates and
     * `words`, a float.
     *
     * @param  Builder  $reads  not joined to chapter_texts yet; left as it is
     * @param  array<string, string>  $keys  alias => SQL to group by
     * @return Collection<int, \stdClass>
     */
    public static function totals(Builder $reads, array $keys = [], string $aggregates = 'COUNT(*) as chapters'): Collection
    {
        $rows = self::grouped((clone $reads)->leftJoin('chapter_texts', 'chapter_texts.novel_chapter_id', '=', 'novel_chapters.id'),
            $keys, $aggregates . ', ' . self::SUM_SQL);

        $extra = [];
        if ((int) $rows->sum('uncounted') > 0) {
            $uncounted = (clone $reads)
                ->join('chapter_texts', 'chapter_texts.novel_chapter_id', '=', 'novel_chapters.id')
                ->whereNull('chapter_texts.word_count');
            foreach ((clone $uncounted)->toBase()->pluck('novel_chapters.id')->chunk(self::CHUNK) as $ids) {
                $measured = self::grouped((clone $uncounted)->whereIn('novel_chapters.id', $ids->values()->all()),
                    $keys, 'SUM(LENGTH(chapter_texts.content) / ' . self::AVG_WORD_LEN . ') as words');
                foreach ($measured as $row) {
                    $key = self::key($row, $keys);
                    $extra[$key] = ($extra[$key] ?? 0.0) + (float) $row->words;
                }
            }
        }

        return $rows->each(function (\stdClass $row) use ($keys, $extra) {
            $row->words = (float) $row->words + ($extra[self::key($row, $keys)] ?? 0.0);
            unset($row->uncounted);
        });
    }

    /** @return Collection<int, \stdClass> */
    private static function grouped(Builder $query, array $keys, string $aggregates): Collection
    {
        $select = '';
        foreach ($keys as $alias => $sql) {
            $select .= "{$sql} as {$alias}, ";
            // An expression by its alias, a column by its full name (novel_id is in several of the tables).
            $query->groupBy(str_contains($sql, '(') ? $alias : $sql);
        }

        return $query->selectRaw($select . $aggregates)->toBase()->get();
    }

    private static function key(\stdClass $row, array $keys): string
    {
        return implode('|', array_map(fn(string $alias) => (string) $row->{$alias}, array_keys($keys)));
    }
}
