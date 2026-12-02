<?php

namespace App\Console\Commands;

use App\Comics\ComicIdentity;
use App\Comics\ComicLibrary;
use App\Comics\ComicMetadata;
use App\Comics\ComicVine;
use App\Http\Helpers\CacheHelper;
use App\Novel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Identify comic series against Comic Vine (App\Comics\ComicIdentity): which
 * run each one is, filling its publisher, start year, issue count and the
 * details' gaps; ambiguous ones wait for the owner's choice ("Which comic is
 * this?" on Manage comics and the series page).
 *
 *   comics:identify              series never checked, a small batch (--limit)
 *   comics:identify --id=4994    that series (checked or not)
 *   comics:identify --force      ask again for series already checked (the
 *                                owner's own choice is kept; an identified
 *                                series is refreshed from its run)
 *   comics:identify --dry-run    say what it would decide and why; change nothing
 *
 * Daily (routes/console.php), in batches: one Comic Vine search a series,
 * under the ~150 calls an hour ComicVine allows itself. Comic Vine not
 * answering stops the run; the rest wait for the next one.
 */
class ComicsIdentify extends Command
{
    protected $signature = 'comics:identify
        {--id= : Only this series}
        {--force : Ask again for series already checked (an owner\'s choice is kept)}
        {--dry-run : Say what it would decide and why; change nothing}
        {--limit=20 : Series per run}';

    protected $description = 'Identify comic series against Comic Vine (which run each one is)';

    private const LOCK = 'comics_identify';

    public function handle(ComicIdentity $identity, ComicMetadata $metadata): int
    {
        if (!ComicVine::enabled()) {
            $this->warn('Comic Vine is off: set NOVARR_COMICVINE_API_KEY.');

            return self::SUCCESS;
        }
        $id = $this->option('id') !== null ? (int) $this->option('id') : null;
        $force = (bool) $this->option('force');
        $dry = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));

        $query = ComicLibrary::series()->orderBy('id');
        if ($id !== null) {
            $query->whereKey($id);
        } elseif ($force) {
            $query->where(fn($q) => $q->whereNull('comicvine_status')->orWhere('comicvine_status', '!=', ComicIdentity::CHOSEN));
        } else {
            $query->whereNull('comicvine_checked_at');
        }
        $series = $query->limit($limit)->get();
        if ($series->isEmpty()) {
            $this->info($id !== null ? 'No comic series has that id.' : 'Every comic series has been checked.');

            return self::SUCCESS;
        }

        $lock = Cache::lock(self::LOCK, 1800);
        if (!$dry && !$lock->get()) {
            $this->warn('Another comics:identify run is going on.');

            return self::SUCCESS;
        }
        $counts = ['identified' => 0, 'ambiguous' => 0, 'none' => 0, 'refreshed' => 0, 'unanswered' => 0];
        try {
            foreach ($series as $novel) {
                $label = "{$novel->name} (#{$novel->id})";
                if ($dry) {
                    $decision = $identity->decide($novel);
                    if ($decision === null) {
                        $this->warn("{$label}: Comic Vine did not answer; the rest wait for the next run.");
                        $counts['unanswered']++;
                        break;
                    }
                    $counts[$decision['status'] === ComicIdentity::IDENTIFIED ? 'identified' : ($decision['status'] === ComicIdentity::AMBIGUOUS ? 'ambiguous' : 'none')]++;
                    $this->report($label, $decision);

                    continue;
                }

                $done = $metadata->fill($novel, null, ComicMetadata::firstPage($novel), false, null, $force || $id !== null);
                CacheHelper::clearNovelCache((int) $novel->id);
                $what = $done['identity'] ?? null;
                if ($what === 'unanswered') {
                    $this->warn("{$label}: Comic Vine did not answer; the rest wait for the next run.");
                    $counts['unanswered']++;
                    break;
                }
                if ($what === null) {
                    $this->line("{$label}: not asked (" . ComicIdentity::state($novel) . ').');

                    continue;
                }
                $counts[$what] = ($counts[$what] ?? 0) + 1;
                $novel->refresh();
                $this->report($label, ['status' => $what === 'refreshed' ? 'refreshed' : $what, 'volume' => null, 'candidates' => (array) ($novel->comicvine_candidates ?? [])], $novel);
            }
        } finally {
            if (!$dry) {
                $lock->release();
            }
        }

        $this->info(($dry ? 'Dry run: ' : '') . "{$counts['identified']} identified, {$counts['ambiguous']} for you to choose, {$counts['none']} not on Comic Vine"
            . ($counts['refreshed'] ? ", {$counts['refreshed']} refreshed" : '') . ($counts['unanswered'] ? ' (Comic Vine stopped answering)' : '') . '.');

        return self::SUCCESS;
    }

    /** One series' decision and why: each candidate with its evidence. */
    private function report(string $label, array $decision, ?Novel $novel = null): void
    {
        $candidates = $decision['candidates'];
        $chosen = $decision['volume']['id'] ?? ($novel?->comicvine_id ? (int) $novel->comicvine_id : null);
        $headline = match ($decision['status']) {
            ComicIdentity::IDENTIFIED, 'refreshed' => 'identified as ' . $this->describe(collect($candidates)->firstWhere('id', $chosen) ?? ($decision['volume'] ?? ['name' => '?'])),
            ComicIdentity::AMBIGUOUS => count($candidates) . ' runs of the name and nothing tells them apart: for you to choose',
            default => 'no series of that name on Comic Vine',
        };
        $this->line("{$label}: {$headline}");
        foreach ($candidates as $c) {
            $why = array_map(fn($e) => ($e['verdict'] === ComicIdentity::AGREES ? '+ ' : '− ') . $e['text'], (array) ($c['evidence'] ?? []));
            $this->line('    ' . ((int) $c['id'] === (int) $chosen ? '→ ' : '  ') . $this->describe($c) . ($why !== [] ? ': ' . implode('; ', $why) : ': nothing to go by'));
        }
    }

    private function describe(array $c): string
    {
        $facts = array_filter([$c['publisher'] ?? null, $c['start_year'] ?? null, isset($c['issues']) ? $c['issues'] . ' issues' : null]);

        return ($c['name'] ?? '?') . ($facts !== [] ? ' (' . implode(', ', $facts) . ')' : '') . (isset($c['id']) ? " [{$c['id']}]" : '');
    }
}
