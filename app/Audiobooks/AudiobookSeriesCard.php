<?php

namespace App\Audiobooks;

use App\Audiobook;

/**
 * One tile of the audiobook shelf (or one row of its table) standing for a
 * BOOK series' audiobooks (AudiobookShelf::entries()), as SeriesCard does
 * for the Books library: named after the series, shown with its first
 * audiobook's cover on a stack, with how many audiobooks, their total
 * length and how many the reader finished, opening the series page.
 */
final class AudiobookSeriesCard
{
    /**
     * @param  list<int>  $ids  the series' audiobooks on the shelf, in series order
     * @param  Audiobook  $cover  the first of them (novel.file loaded)
     */
    public function __construct(
        public readonly string $name,
        public readonly array $ids,
        public readonly Audiobook $cover,
        public readonly int $durationMs,
        public readonly int $finished,
    ) {
    }

    public function count(): int
    {
        return count($this->ids);
    }

    /** Every audiobook of it finished. */
    public function isFinished(): bool
    {
        return $this->finished >= $this->count();
    }

    /** The series page. */
    public function url(): string
    {
        return route('series.show', ['name' => $this->name]);
    }
}
