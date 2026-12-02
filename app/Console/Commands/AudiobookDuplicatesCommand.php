<?php

namespace App\Console\Commands;

use App\Audiobook;
use App\Audiobooks\AudiobookDuplicates;
use App\Audiobooks\AudiobookLanguage;
use App\Audiobooks\AudiobookRemoval;
use App\Audiobooks\RemovalRefused;
use Illuminate\Console\Command;

/**
 * Copies of one audiobook held twice (App\Audiobooks\AudiobookDuplicates),
 * as on Manage audiobooks' Duplicate copies.
 *
 *   audiobooks:duplicates                    list the groups: per copy its id,
 *                                            title, language, when it was added,
 *                                            size, where it came from and how
 *                                            many listeners have a place in it
 *   audiobooks:duplicates --remove=13        remove copy #13 (its files deleted,
 *                                            the row soft-deleted) and move its
 *                                            listeners to the group's oldest
 *                                            other copy (AudiobookRemoval); asks
 *                                            first unless --force
 *
 * An id that is in no group is refused (a single audiobook is removed from
 * its page). Not scheduled.
 */
class AudiobookDuplicatesCommand extends Command
{
    protected $signature = 'audiobooks:duplicates
        {--remove= : The id of the copy to remove (the group\'s oldest other copy is kept)}
        {--force : Remove without asking}';

    protected $description = 'List audiobooks held twice (same ASIN, or same book and length, in one language); --remove=<id> removes a copy and keeps the other';

    public function handle(AudiobookDuplicates $duplicates, AudiobookRemoval $removal): int
    {
        if ($this->option('remove') !== null) {
            return $this->remove($duplicates, $removal, (int) $this->option('remove'));
        }

        $groups = $duplicates->groups();
        if ($groups === []) {
            $this->info('No audiobook is in the library twice.');

            return self::SUCCESS;
        }
        $details = AudiobookDuplicates::details(array_merge([], ...$groups));
        foreach ($groups as $group) {
            $first = $group[0];
            $this->line('');
            $this->line("<options=bold>{$first->displayTitle()}</> · " . ($first->displayAuthor() ?? 'Unknown author')
                . ' · ' . AudiobookLanguage::name(AudiobookDuplicates::language($first->language)));
            $this->table(['Id', 'Title', 'Added', 'Size', 'Source', 'Listeners'], array_map(fn(Audiobook $a) => [
                $a->id,
                $a->title,
                $a->added_at?->format('Y-m-d H:i') ?? '?',
                AudiobookRemoval::size((int) $a->size_bytes),
                ($details[$a->id]['source'] ?? '') . ($a->source_name ? " ({$a->source_name})" : ''),
                $details[$a->id]['listeners'] ?? 0,
            ], $group));
        }
        $this->info(count($groups) . ' ' . (count($groups) === 1 ? 'audiobook is' : 'audiobooks are') . ' in the library more than once.'
            . ' Remove a copy with --remove=<id>: the oldest other copy is kept.');

        return self::SUCCESS;
    }

    private function remove(AudiobookDuplicates $duplicates, AudiobookRemoval $removal, int $id): int
    {
        $copy = Audiobook::find($id);
        $keep = $copy !== null ? $duplicates->keeperFor($copy) : null;
        if ($copy === null || $keep === null) {
            $this->error("Audiobook #{$id} is not a duplicate copy" . ($copy === null ? ' (no such audiobook in the library).' : ': it is in no group. Remove a single audiobook from its page.'));

            return self::FAILURE;
        }

        $question = "Remove copy #{$copy->id} “{$copy->title}” (" . AudiobookRemoval::size((int) $copy->size_bytes) . ")?"
            . " Its files are deleted and cannot be brought back; listening positions move to #{$keep->id}.";
        if (!$this->option('force') && !$this->confirm($question)) {
            $this->line('Nothing was removed.');

            return self::SUCCESS;
        }

        try {
            $report = $removal->remove($copy, $keep);
        } catch (RemovalRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(AudiobookRemoval::message($report) . " Kept: #{$keep->id}.");
        $this->line("Progress: {$report['progress_moved']} moved, {$report['progress_merged']} merged; bookmarks: {$report['bookmarks_moved']};"
            . " listening hours: {$report['activity_moved']} moved, {$report['activity_merged']} merged; requests: {$report['requests_moved']}; uploads: {$report['uploads_moved']}.");

        return $report['files_left'] !== null ? self::FAILURE : self::SUCCESS;
    }
}
