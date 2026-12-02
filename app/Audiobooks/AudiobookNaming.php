<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\Books\BookSeries;
use App\Books\TitleNaming;

/**
 * An audiobook named the library's way (App\Books\TitleNaming): the title
 * is the work's own ("Evershore"), the series and its number go to series
 * / series_index ("Skyward Flight", 3), as every list prints them
 * (BookSeries::label()).
 *
 *   - A changed title keeps what the files said in original_title, the
 *     first time only (a later rename never overwrites it), so Audible, the
 *     matcher and requests still find it by the long form.
 *   - No series yet: the title's series and number are taken.
 *   - A series already set (Audible's, the tags'): never overwritten; its
 *     missing number is taken from the title when the title's series agrees
 *     (TitleNaming::seriesAgree()) or the title named only a number.
 *   - Never a number without a series.
 *
 * Runs on arrival (AudiobookImporter, after the Audible lookup and before
 * matching), after "Look up on Audible", in `audiobooks:enrich` and in
 * `library:titles`. Running it again changes nothing.
 */
class AudiobookNaming
{
    /**
     * What apply() would change: column => new value (empty when the
     * audiobook is already named the library's way). Saves nothing.
     *
     * @return array<string, mixed>
     */
    public function plan(Audiobook $audiobook): array
    {
        $title = (string) $audiobook->title;
        $series = trim((string) $audiobook->series);
        $split = TitleNaming::split($title, $series !== '' ? $series : null);

        $changes = [];
        $plain = mb_substr($split['title'], 0, 255);
        if ($plain !== $title && $plain !== '') {
            $changes['title'] = $plain;
            if ($audiobook->original_title === null) {
                $changes['original_title'] = mb_substr($title, 0, 255);
            }
        }

        $index = BookSeries::index($split['series_index']);
        if ($series === '') {
            if ($split['series'] !== null) {
                $changes['series'] = mb_substr($split['series'], 0, 255);
                $changes['series_index'] = $index;
            }
        } elseif ($audiobook->series_index === null && $index !== null
            && ($split['series'] === null || TitleNaming::seriesAgree($split['series'], $series))) {
            $changes['series_index'] = $index;
        }

        return $changes;
    }

    /**
     * Name $audiobook the library's way and save it when anything changed
     * (as AudiobookEnricher::enrich() saves what it fills).
     *
     * @return list<string> the columns changed (title, original_title, series, series_index)
     */
    public function apply(Audiobook $audiobook): array
    {
        $changes = $this->plan($audiobook);
        if ($changes === []) {
            return [];
        }
        $audiobook->forceFill($changes)->save();

        return array_keys($changes);
    }
}
