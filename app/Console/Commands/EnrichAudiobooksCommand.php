<?php

namespace App\Console\Commands;

use App\Audiobook;
use App\Audiobooks\AudiobookEnricher;
use App\Audiobooks\AudiobookMatcher;
use App\Audiobooks\AudiobookNaming;
use Illuminate\Console\Command;

/**
 * Audible / Apple Books metadata for audiobooks already in the library
 * (App\Audiobooks\AudiobookEnricher):
 *
 *   audiobooks:enrich            the ones never looked up (enriched_at null)
 *   audiobooks:enrich --all      every audiobook again
 *   audiobooks:enrich --missing  the ones Audible has not identified (no
 *                                ASIN), looked up or not: weekly, so one
 *                                Audible did not find on arrival is found
 *                                once it can be
 *   audiobooks:enrich --id=12    one (repeatable)
 *
 * Each is then named the library's way (App\Audiobooks\AudiobookNaming:
 * the plain title, the series and number in their own fields). An
 * unmatched one that Audible finds is matched again with Audible's title
 * and author too. One whose recording no store has, but whose book Audible
 * knows, gets the book's series and description only (the work fill: its
 * line ends "(another recording)").
 */
class EnrichAudiobooksCommand extends Command
{
    protected $signature = 'audiobooks:enrich
        {--id=* : Only these audiobooks}
        {--all : Look up every audiobook again, not only the ones never looked up}
        {--missing : Look up the ones without an ASIN again (Audible has not identified them)}
        {--limit=200 : At most this many}';

    protected $description = 'Fill audiobooks\' ASIN, narrator, description, series, cover and chapter names from Audible (and Apple Books)';

    public function handle(AudiobookEnricher $enricher, AudiobookMatcher $matcher, AudiobookNaming $naming): int
    {
        if (AudiobookEnricher::sources() === []) {
            $this->warn('No audiobook catalogue is switched on (NOVARR_AUDIOBOOK_SOURCES).');

            return self::SUCCESS;
        }
        $ids = array_values(array_filter(array_map('intval', (array) $this->option('id'))));
        $query = Audiobook::query()->orderBy('id');
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        } elseif ($this->option('missing') && !$this->option('all')) {
            $query->where(fn($q) => $q->whereNull('asin')->orWhere('asin', ''));
        } elseif (!$this->option('all')) {
            $query->whereNull('enriched_at');
        }
        $audiobooks = $query->limit(max(1, (int) $this->option('limit')))->get();

        $counts = ['seen' => 0, 'matched' => 0, 'work' => 0, 'changed' => 0, 'failed' => 0];
        foreach ($audiobooks as $audiobook) {
            $counts['seen']++;
            $original = (string) $audiobook->title;
            $result = $enricher->enrich($audiobook);
            // Audible's title for one found by a repaired title (AudiobookEnricher).
            if (in_array('title', $result['changed'], true)) {
                $this->line("#{$audiobook->id} renamed: {$original} → {$audiobook->title}");
            }
            $before = (string) $audiobook->title;
            $named = $naming->apply($audiobook);
            if ($named !== []) {
                $result['changed'] = array_values(array_unique([...$result['changed'], ...$named]));
                if (in_array('title', $named, true)) {
                    $this->line("#{$audiobook->id} renamed: {$before} → {$audiobook->title}");
                }
            }
            if (!$result['asked']) {
                $counts['failed']++;
            }
            if ($result['matched']) {
                $counts['matched']++;
            }
            // The book known, the files another recording (AudiobookEnricher's work fill).
            $work = !$result['matched'] && $result['how'] !== null;
            if ($work) {
                $counts['work']++;
            }
            if ($result['changed'] !== []) {
                $counts['changed']++;
                $this->line("#{$audiobook->id} {$audiobook->title}: " . implode(', ', $result['changed']) . ($work ? ' (another recording)' : ''));
            }
            static::rematch($matcher, $audiobook, $result);
        }
        $this->info("{$counts['seen']} looked up, {$counts['matched']} found on Audible"
            . ($counts['work'] > 0 ? ", {$counts['work']} in another recording" : '')
            . ", {$counts['changed']} changed, {$counts['failed']} could not be asked.");

        return self::SUCCESS;
    }

    /** An unmatched audiobook Audible found: matched again with Audible's title and author too. */
    public static function rematch(AudiobookMatcher $matcher, Audiobook $audiobook, array $result): void
    {
        if ($audiobook->status !== Audiobook::STATUS_UNMATCHED || $result['product'] === null) {
            return;
        }
        $matcher->autoMatch($audiobook->fresh(), [
            'catalogue_title' => $result['product']['title'],
            'catalogue_author' => implode(', ', $result['product']['authors']) ?: null,
        ]);
    }
}
