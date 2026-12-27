<?php

namespace App\Downloads;

use App\Comics\ComicName;
use App\DownloadEvent;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Novel;
use App\NovelChapter;
use App\Scraping\MangaFallback;
use App\Services\DuplicateSeries;
use App\Support\CurrentReader;
use App\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Comic issues no reader site can deliver, looked for on Usenet / torrents
 * (`php artisan comics:fill-missing`, hourly). When the download arrives,
 * App\Comics\ComicImporter fills the series' own pending issue rows with it
 * (the grab is bound to the series: novel_id, as "Find more issues" binds it).
 *
 * 1. Candidates (candidates()): comic series with at least one issue set
 *    aside by App\Scraping\MangaFallback (pending, unavailable_until in the
 *    future: every other comic site was conclusively tried), with no grab of
 *    the series still downloading or waiting for the comics scan, whose
 *    search is due. The bookkeeping is a download_wanted row of kind comic
 *    bound to the series (novel_id, no request): searches / next_search_at
 *    on the backoff novarr.comics.fill_backoff_hours (WantedList::
 *    nextSearch()); the owner can unmonitor it on Downloads → Wanted. sync()
 *    adds the row for a new candidate and drops it once the series has no
 *    pending issue left. At most fill_series_per_run series a run, never
 *    past today's search cap (SearchBudget).
 *
 * 2. Searching (searchSeries()): Prowlarr searches (DownloadSearch, comics
 *    categories) for the series' name without its run's years
 *    (queries()): the name alone when the start year is unknown; else the
 *    name with each year the missing issues can carry ("Angel 1999", "Angel
 *    2000", "Angel 2001": queryYears(), at most MAX_YEAR_QUERIES), since
 *    an indexer answers at most 100 releases and a common name alone is
 *    flooded by other series. Then, for up to MAX_ISSUE_QUERIES missing
 *    issues no acceptable release covers yet, the name with the issue
 *    number ("Secret Wars 000": issueQueries()). A season in the name is
 *    searched as releases write it, in digits ("Buffy the Vampire Slayer
 *    Season 8 2008", "… Season 8 011"), and once more as a word ("… Season
 *    Eight"): ComicName::seasonForms(). Every search counts
 *    against the daily cap; the results are merged (by guid), ranked for
 *    the name (ReleaseRanking) and only the confident ones are considered
 *    (DownloadProfile::picks(): format, size, seeders, warnings such as "a
 *    different series", blocklist, client set up; usenet / torrent per the
 *    preferred protocol; a name that says no format passes when its indexer
 *    filed it under Books/Comics: filedAsComic()). No result at all, for any query, is not an
 *    answer (Prowlarr answers an empty list when one of its indexers
 *    fails): the backoff does not climb and the series is searched again
 *    in EMPTY_RETRY_HOURS.
 *
 * 3. What may be grabbed (acceptable(), pure): the release's series name
 *    (ComicName) must normalise (DuplicateSeries::normalize(), as
 *    ComicImporter::findSeries() compares) to the series' name or one of
 *    its alternative titles, the run's years left out and a season read
 *    as a word or in digits alike ("Season 8" is "Season Eight"; "Dune House
 *    Atreides" is not "Dune"); it must name issue numbers (an issue or a
 *    pack of them, never a volume / TPB) covering at least one missing
 *    issue; and
 *      - the series' start year known (novels.start_year, else the year in
 *        its name: MangaFallback::comicYear()): a pack's year must be that
 *        year; a single issue's year must be one a monthly run started that
 *        year can carry for that number (yearFits(): #1 the start year
 *        only, #2–#12 that year or the next, …: "Angel 014 (2000)" is of
 *        Angel (1999), "Angel 02 (of 04) (2001)" is another run); a
 *        release without a year only as a single issue of a missing number.
 *        The same issue offered with two different years: that issue is
 *        left alone;
 *      - unknown: every number of the release is one of the series' own
 *        issues, and a pack holds no more issues than the series lists.
 *        Two runs among the acceptable releases (different years):
 *        ambiguous, nothing is grabbed.
 *    Ambiguous with nothing else to grab: needs_choice (the owner's "Find
 *    more issues").
 *
 * 4. Grabbing (plan()): a pack covering every missing issue first (one
 *    grab); else single issues, lowest missing number first, at most
 *    fill_max_grabs a run; else the pack covering the most missing issues.
 *    A refused grab moves on to the next release of the same slot. More
 *    issues on offer than a run grabs: the series is searched again an hour
 *    on (once the grabs have arrived), the backoff starting over. A release
 *    grabbed for the series once is never grabbed for it again.
 *    Off when novarr.comics.fill_from_downloads is false, Prowlarr or every
 *    download client is not set up, or automatic grabs are off
 *    (DownloadProfile::autoGrab()). A dry run searches (it counts against
 *    the daily cap) and says what it would grab; it writes nothing.
 */
class ComicIssueFinder
{
    /** Searches "name year" per run at most (the years the missing issues can carry). */
    public const MAX_YEAR_QUERIES = 4;

    /** Searches "name 003" per run at most (missing issues nothing covers yet). */
    public const MAX_ISSUE_QUERIES = 3;

    /** No result at all for any query (an indexer failing, not an answer): searched again after these hours. */
    public const EMPTY_RETRY_HOURS = 6;

    public function __construct(private DownloadSearch $search, private Grabber $grabber)
    {
    }

    /** @var \Closure(string): void|null */
    private ?\Closure $output = null;

    // ---- Configuration ---------------------------------------------------------

    public static function switchedOn(): bool
    {
        return (bool) config('novarr.comics.fill_from_downloads', true);
    }

    /** The switch, Prowlarr and at least one download client. */
    public static function enabled(): bool
    {
        return self::switchedOn() && Downloads::enabled()
            && (Downloads::nzbgetConfigured() || Downloads::transmissionConfigured());
    }

    /** Why it does nothing, or null when it works. */
    public static function off(): ?string
    {
        if (!self::switchedOn()) {
            return 'Filling comic issues from Usenet / torrents is off (NOVARR_COMICS_FILL_FROM_DOWNLOADS).';
        }
        if (!Downloads::enabled()) {
            return 'Searching downloads is not set up (NOVARR_PROWLARR_URL and NOVARR_PROWLARR_API_KEY).';
        }
        if (!Downloads::nzbgetConfigured() && !Downloads::transmissionConfigured()) {
            return 'No download client is set up (NOVARR_NZBGET_URL, NOVARR_TRANSMISSION_URL).';
        }
        if (!DownloadProfile::autoGrab()) {
            return 'Automatic grabs are off (Downloads → Settings).';
        }

        return null;
    }

    public static function maxGrabs(): int
    {
        return max(1, (int) config('novarr.comics.fill_max_grabs', 3));
    }

    public static function seriesPerRun(): int
    {
        return max(1, (int) config('novarr.comics.fill_series_per_run', 5));
    }

    /** @return list<float> */
    public static function backoffHours(): array
    {
        return array_values((array) config('novarr.comics.fill_backoff_hours', [24, 72, 168])) ?: [168];
    }

    // ---- The wanted row ----------------------------------------------------------

    /** The series' download_wanted row (kind comic, novel_id, no request), or null. */
    public static function rowFor(int $novelId): ?DownloadWanted
    {
        return DownloadWanted::where('kind', DownloadGrab::KIND_COMIC)->where('novel_id', $novelId)->whereNull('novel_request_id')->first();
    }

    /** A grab of the series still in its client, or finished and waiting for the comics scan. */
    public static function busyGrab(int $novelId): ?DownloadGrab
    {
        return DownloadGrab::where('kind', DownloadGrab::KIND_COMIC)
            ->where('novel_id', $novelId)
            ->whereIn('status', [...DownloadGrab::ACTIVE, DownloadGrab::STATUS_COMPLETED])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Comic series with set-aside issues (MangaFallback::setAsideCounts()), by id.
     *
     * @return Collection<int, Novel>
     */
    public static function seriesWithSetAside(?int $novelId = null): Collection
    {
        $ids = array_keys(MangaFallback::setAsideCounts($novelId !== null ? [$novelId] : null));
        if ($ids === []) {
            return collect();
        }

        return Novel::where('medium', Novel::MEDIUM_COMIC)->whereIn('id', $ids)->orderBy('id')->get();
    }

    /** Add the row of each series with set-aside issues; drop the rows of series with no pending issue left (or gone). */
    public function sync(): void
    {
        foreach (self::seriesWithSetAside() as $novel) {
            if (self::rowFor((int) $novel->id) === null) {
                DownloadWanted::create([
                    'kind' => DownloadGrab::KIND_COMIC,
                    'novel_id' => $novel->id,
                    'monitored' => true,
                    'next_search_at' => now(),
                ]);
            }
        }
        $rows = DownloadWanted::where('kind', DownloadGrab::KIND_COMIC)->whereNotNull('novel_id')->whereNull('novel_request_id')->get();
        $pending = self::seriesWithPendingIssues($rows->pluck('novel_id')->map(fn($id) => (int) $id)->all());
        foreach ($rows as $row) {
            if (!in_array((int) $row->novel_id, $pending, true) && self::busyGrab((int) $row->novel_id) === null) {
                $row->delete();
            }
        }
    }

    /**
     * Of these series, the comic series (still in the library) with a
     * pending issue left (not downloaded, not blacklisted): those whose
     * missing issues are still wanted. Two queries, whatever the number.
     *
     * @param  int[]  $novelIds
     * @return list<int>
     */
    public static function seriesWithPendingIssues(array $novelIds): array
    {
        if ($novelIds === []) {
            return [];
        }
        $comics = Novel::whereIn('id', $novelIds)->where('medium', Novel::MEDIUM_COMIC)->pluck('id')->map(fn($id) => (int) $id)->all();
        if ($comics === []) {
            return [];
        }

        return NovelChapter::whereIn('novel_id', $comics)->where('status', 0)->where('blacklist', 0)
            ->distinct()->pluck('novel_id')->map(fn($id) => (int) $id)->values()->all();
    }

    /**
     * The set-aside issues of the series (numbers, lowest first).
     *
     * @return list<float>
     */
    public static function missingNumbers(int $novelId): array
    {
        return MangaFallback::setAsideChapters($novelId)
            ->map(fn($c) => (float) $c->chapter)
            ->filter(fn(float $n) => $n >= 0)
            ->unique()->sort()->values()->all();
    }

    /**
     * Every issue number the series lists (not deleted, not blacklisted).
     *
     * @return list<float>
     */
    public static function ownNumbers(int $novelId): array
    {
        return NovelChapter::where('novel_id', $novelId)->where('blacklist', 0)->pluck('chapter')
            ->map(fn($n) => (float) $n)
            ->filter(fn(float $n) => $n >= 0)
            ->unique()->sort()->values()->all();
    }

    /** The series' name and alternative titles. */
    private static function titles(Novel $novel): array
    {
        return array_values(array_filter(array_merge([(string) $novel->name], (array) ($novel->alternative_titles ?? [])), fn($t) => is_string($t) && trim($t) !== ''));
    }

    /**
     * The keys a release's series name must normalise to: each title as
     * DuplicateSeries::normalize() writes it, with and without the run's
     * years, a season in it both as a word and in digits.
     *
     * @return list<string>
     */
    public static function seriesKeys(Novel $novel): array
    {
        $keys = [];
        foreach (self::titles($novel) as $title) {
            foreach ([$title, MangaFallback::comicTitle($title)] as $form) {
                // "Season Eight" and "Season 8" are one series (ComicName::seasonForms()).
                foreach (ComicName::seasonForms($form) as $written) {
                    $key = DuplicateSeries::normalize($written);
                    if ($key !== '') {
                        $keys[$key] = true;
                    }
                }
            }
        }

        return array_keys($keys);
    }

    // ---- Run ----------------------------------------------------------------------

    /**
     * One run over the due candidates (or $novelId's series).
     *
     * @param  \Closure(string): void|null  $output
     * @return array{series: int, searched: int, grabbed: int, planned: int}
     */
    public function run(?int $novelId = null, bool $dryRun = false, ?\Closure $output = null): array
    {
        $this->output = $output;
        $stats = ['series' => 0, 'searched' => 0, 'grabbed' => 0, 'planned' => 0];
        if (($off = self::off()) !== null) {
            $this->say($off);

            return $stats;
        }
        if (!$dryRun) {
            $this->sync();
        }

        $series = self::seriesWithSetAside($novelId);
        if ($series->isEmpty()) {
            $this->say($novelId !== null ? 'Nothing to look for: the series has no comic issue set aside.' : 'Nothing to look for: no comic issue is set aside.');

            return $stats;
        }

        foreach ($series as $novel) {
            $stats['series']++;
            $row = self::rowFor((int) $novel->id);
            if ($row !== null && !$row->monitored) {
                $this->say("{$novel->name}: not looked for (unmonitored on Downloads → Wanted).");
                continue;
            }
            if (($busy = self::busyGrab((int) $novel->id)) !== null) {
                $this->say("{$novel->name}: a download of it is under way ({$busy->title}: " . Downloads::statusLine($busy) . ').');
                continue;
            }
            if ($row !== null && $row->next_search_at !== null && $row->next_search_at->isFuture()) {
                $this->say("{$novel->name}: searched " . ($row->last_searched_at?->diffForHumans() ?? 'before') . '; next search ' . MangaFallback::dateText($row->next_search_at) . '.');
                continue;
            }
            if ($stats['searched'] >= self::seriesPerRun()) {
                $this->say('Searched ' . self::seriesPerRun() . ' series (novarr.comics.fill_series_per_run); the rest wait for the next run.');
                break;
            }
            if (!SearchBudget::available()) {
                $this->say('Today\'s search limit (' . DownloadProfile::searchesPerDay() . ') is reached; the rest wait for tomorrow.');
                break;
            }

            $result = $this->searchSeries($novel, $row, true, $dryRun);
            if (!in_array($result['status'], ['busy', 'gone', 'capped'], true)) {
                $stats['searched']++;
            }
            $stats['grabbed'] += count($result['grabs'] ?? []);
            $stats['planned'] += count($result['planned'] ?? []);
            $this->say("{$novel->name}: {$result['message']}");
        }

        return $stats;
    }

    /**
     * Search Usenet / torrents for one series' set-aside issues and grab what
     * is acceptable (class doc 2.–4.). $row: the series' wanted row (null in
     * a first dry run). Dry run: no grab, no row written.
     *
     * @return array{status: string, message: string, grabs?: list<DownloadGrab>, planned?: list<string>}
     *   status: grabbed | planned | needs_choice | nothing | error | busy | capped | gone
     */
    public function searchSeries(Novel $novel, ?DownloadWanted $row, bool $automatic = true, bool $dryRun = false): array
    {
        $missing = self::missingNumbers((int) $novel->id);
        if (!$novel->isComic() || $missing === []) {
            if (!$dryRun) {
                $row?->delete();
            }

            return ['status' => 'gone', 'message' => 'No issue of it is set aside any more.'];
        }
        if (($busy = self::busyGrab((int) $novel->id)) !== null) {
            return ['status' => 'busy', 'message' => 'A download of it is under way: ' . Downloads::statusLine($busy) . '.'];
        }
        if ($automatic && !SearchBudget::available()) {
            return ['status' => 'capped', 'message' => 'Today\'s search limit (' . DownloadProfile::searchesPerDay() . ') is reached; it is searched tomorrow.'];
        }

        $year = MangaFallback::comicYear($novel, self::titles($novel));
        $name = MangaFallback::comicTitle((string) $novel->name) ?: (string) $novel->name;
        $keys = self::seriesKeys($novel);
        $own = self::ownNumbers((int) $novel->id);
        $what = self::numbersText($missing);

        // By guid: the same release answers more than one query.
        $found = [];
        $ran = 0;
        $search = function (string $query) use (&$found, &$ran, $novel, $automatic): bool {
            // The first search is the run's (or the caller's) to allow; the others stop at the daily cap.
            if ($ran > 0 && $automatic && !SearchBudget::available()) {
                return false;
            }
            $ran++;
            foreach ($this->search->run(DownloadGrab::KIND_COMIC, $query, null, $novel)['results'] as $result) {
                $found[(string) ($result['guid'] ?? $result['title'] ?? count($found))] ??= $result;
            }

            return true;
        };
        try {
            foreach (self::queries($name, $year, $missing) as $query) {
                if (!$search($query)) {
                    break;
                }
            }
            if ($found !== []) {
                foreach (self::issueQueries($name, self::uncovered(array_values($found), $keys, $year, $missing, $own)) as $query) {
                    if (!$search($query)) {
                        break;
                    }
                }
            }
        } catch (DownloadFailed $e) {
            if (!$dryRun) {
                $row = $row ?? $this->newRow($novel);
                $row->forceFill([
                    'last_error' => mb_substr($e->getMessage(), 0, 1000),
                    'last_searched_at' => now(),
                    // A failed search does not climb the backoff: try again in an hour.
                    'next_search_at' => now()->addHour(),
                ])->save();
            }

            return ['status' => 'error', 'message' => $e->getMessage()];
        }

        if ($found === []) {
            // Not one release of any kind for the name: Prowlarr answers an
            // empty list when an indexer of its fails, so this is no answer.
            $message = "Prowlarr answered no result at all for “{$name}” (one of its indexers may be failing)";
            if (!$dryRun) {
                $row = $row ?? $this->newRow($novel);
                $row->forceFill([
                    'last_error' => $message . '.',
                    'last_searched_at' => now(),
                    'next_search_at' => now()->addHours(self::EMPTY_RETRY_HOURS),
                ])->save();
            }

            return ['status' => 'error', 'message' => $message . (!$dryRun ? '; searched again in ' . self::EMPTY_RETRY_HOURS . ' hours.' : '.')];
        }

        $wanted = ['kind' => DownloadGrab::KIND_COMIC, 'title' => $name, 'author' => null, 'language' => null, 'year' => $year, 'number' => null, 'number_kind' => 'issue'];
        // Never the release already grabbed for the series once: imported without
        // filling the issue, or failed, a second grab of it changes nothing.
        $grabbed = DownloadGrab::where('kind', DownloadGrab::KIND_COMIC)->where('novel_id', $novel->id)->whereNotNull('guid')->pluck('guid')->flip();
        $results = self::rerank(array_values(array_filter($found, fn($r) => !($r['blocklisted'] ?? false) && !$grabbed->has((string) ($r['guid'] ?? '')))), $wanted);
        $plan = self::plan($results, $wanted, $keys, $year, $missing, $own, self::maxGrabs());

        $searches = $row !== null ? $row->searches + 1 : 1;
        if (!$dryRun) {
            $row = $row ?? $this->newRow($novel);
            $row->forceFill([
                'searches' => $searches,
                'last_searched_at' => now(),
                'next_search_at' => WantedList::nextSearch($searches, self::backoffHours()),
                'results_count' => $plan['acceptable'],
                'last_error' => null,
            ]);
        }

        if ($plan['ambiguous']) {
            if (!$dryRun) {
                $first = !$row->needs_choice;
                $row->forceFill(['needs_choice' => true])->save();
                if ($first) {
                    DownloadEvent::log(DownloadEvent::NEEDS_CHOICE, $row->title(), 'More than one run of this name on Usenet / torrents (' . implode(', ', $plan['years']) . '); nothing grabbed by itself.', null, $row);
                }
            }

            return ['status' => 'needs_choice', 'message' => 'More than one run of this name (' . implode(', ', $plan['years']) . '): nothing grabbed; choose with "Find more issues".'];
        }
        $row?->forceFill(['needs_choice' => false]);

        if ($plan['slots'] === []) {
            if (!$dryRun) {
                $row->save();
            }

            return ['status' => 'nothing', 'message' => "Nothing acceptable for {$what} on Usenet or torrents" . (!$dryRun ? '; searched again ' . MangaFallback::dateText($row->next_search_at) . '.' : '.')];
        }

        if ($dryRun) {
            $titles = array_map(fn(array $slot) => $slot[0]['title'], $plan['slots']);

            return ['status' => 'planned', 'message' => "would grab for {$what}: " . implode('; ', array_map(fn($t) => "“{$t}”", $titles)), 'planned' => $titles];
        }
        $row->save();

        $owner = $this->owner();
        $grabs = [];
        $covered = [];
        foreach ($plan['slots'] as $i => $slot) {
            foreach ($slot as $pick) {
                try {
                    $grabs[] = $this->grabber->grab($pick, DownloadGrab::KIND_COMIC, null, $novel, $owner, true, $row);
                    $covered += array_fill_keys(array_map('strval', $plan['covers'][$i] ?? []), true);
                    break;
                } catch (DownloadFailed $e) {
                    Log::info("Comics fill: automatic grab of “{$pick['title']}” refused: " . $e->getMessage());
                    $row->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 1000)])->save();
                }
            }
        }
        if ($grabs === []) {
            return ['status' => 'nothing', 'message' => "Every acceptable release for {$what} was refused by its client" . ($row->last_error ? " ({$row->last_error})" : '') . '.'];
        }
        $row->forceFill(['last_error' => null]);
        if ($plan['coverable'] > count($covered)) {
            // More issues are on offer than a run grabs (fill_max_grabs): the
            // rest an hour on (once these have arrived), the backoff starting over.
            $row->forceFill(['searches' => 0, 'next_search_at' => now()->addHour()]);
        }
        $row->save();
        Log::info("Comics fill: {$novel->name} (ID {$novel->id}): grabbed " . implode(', ', array_map(fn($g) => "“{$g->title}”", $grabs)) . " for {$what}.");

        return ['status' => 'grabbed', 'message' => 'Grabbed ' . implode(', ', array_map(fn($g) => "“{$g->title}”", $grabs)) . " for {$what}.", 'grabs' => $grabs];
    }

    /** "Search now" on Downloads → Wanted, or the search after a failed grab (App\Downloads\WantedSearcher). */
    public function searchRow(DownloadWanted $row, bool $automatic = true): array
    {
        $novel = $row->novel_id ? Novel::find($row->novel_id) : null;
        if ($novel === null || !$novel->isComic()) {
            $row->delete();

            return ['status' => 'gone', 'message' => 'The series is gone.'];
        }
        if (($off = self::off()) !== null) {
            return ['status' => 'error', 'message' => $off];
        }

        return $this->searchSeries($novel, $row, $automatic);
    }

    private function newRow(Novel $novel): DownloadWanted
    {
        return DownloadWanted::create(['kind' => DownloadGrab::KIND_COMIC, 'novel_id' => $novel->id, 'monitored' => true, 'next_search_at' => now()]);
    }

    // ---- Choosing (pure) ---------------------------------------------------------------

    /** Ranked again for the series' own name (Prowlarr ranked them for the Novarr name, years and all). */
    public static function rerank(array $results, array $wanted): array
    {
        $keys = ['score', 'format', 'title_match', 'author_match', 'pack', 'warnings', 'why'];

        return ReleaseRanking::rank(array_map(fn(array $r) => array_diff_key($r, array_flip($keys)), $results), $wanted);
    }

    /**
     * The searches of a run before any issue is asked for by number (class
     * doc 2.): the name alone, or the name with each year the missing issues
     * can carry; then, for a name with a season, its other spelling alone.
     * Pure.
     *
     * @param  list<float>  $missing
     * @return list<string>
     */
    public static function queries(string $name, ?int $year, array $missing): array
    {
        // A season in the name: the years go with the digits ("… Season 8
        // 2008", as releases are named); the name as a word is asked once.
        $forms = ComicName::seasonForms($name);
        $name = $forms[0];
        $queries = $year === null ? [$name] : array_map(fn(int $y) => "{$name} {$y}", self::queryYears($year, $missing));

        return array_merge($queries, array_slice($forms, 1));
    }

    /**
     * The years a monthly run started in $start can carry for the missing
     * issues (yearSpan()), lowest issue first, at most MAX_YEAR_QUERIES. Pure.
     *
     * @param  list<float>  $missing
     * @return list<int>
     */
    public static function queryYears(int $start, array $missing): array
    {
        $years = [];
        sort($missing);
        foreach ($missing as $number) {
            [$from, $to] = self::yearSpan($start, (float) $number);
            foreach (range($from, $to) as $y) {
                $years[$y] = true;
                if (count($years) >= self::MAX_YEAR_QUERIES) {
                    break 2;
                }
            }
        }
        $years = array_keys($years ?: [$start => true]);
        sort($years);

        return $years;
    }

    /**
     * "Secret Wars 000": the name with the number of each missing issue no
     * acceptable release covers yet (whole numbers; at most
     * MAX_ISSUE_QUERIES, lowest first). Pure.
     *
     * @param  list<float>  $uncovered
     * @return list<string>
     */
    public static function issueQueries(string $name, array $uncovered): array
    {
        $whole = array_values(array_filter($uncovered, fn($n) => abs($n - round($n)) < MangaFallback::NUMBER_EPSILON));
        sort($whole);

        $name = ComicName::seasonForms($name)[0]; // "… Season 8 011": as releases are named

        return array_map(fn($n) => sprintf('%s %03d', $name, (int) round($n)), array_slice($whole, 0, self::MAX_ISSUE_QUERIES));
    }

    /**
     * The missing issues no acceptable release among $results covers. Pure.
     *
     * @return list<float>
     */
    public static function uncovered(array $results, array $seriesKeys, ?int $year, array $missing, array $own): array
    {
        $covered = [];
        foreach ($results as $result) {
            foreach (self::acceptable((string) ($result['title'] ?? ''), $seriesKeys, $year, $missing, $own)['covers'] ?? [] as $number) {
                $covered[(string) $number] = true;
            }
        }

        return array_values(array_filter($missing, fn($n) => !isset($covered[(string) $n])));
    }

    /**
     * The years issue $number of a monthly run started in $start can carry:
     * issue 1 (and 0) is of the start year by definition; issue n comes
     * n − 1 months after it, the first one out anywhere from January to
     * December. Pure.
     *
     * @return array{0: int, 1: int}  first and last year
     */
    public static function yearSpan(int $start, float $number): array
    {
        $n = max(1, (int) ceil($number));

        return [$start + intdiv($n - 1, 12), $start + intdiv($n + 10, 12)];
    }

    /** Whether a single issue dated $releaseYear can be issue $number of the run started in $start (yearSpan()). Pure. */
    public static function yearFits(int $start, float $number, int $releaseYear): bool
    {
        [$from, $to] = self::yearSpan($start, $number);

        return $releaseYear >= $from && $releaseYear <= $to;
    }

    /**
     * What a release would bring the series, or null when it may not be
     * grabbed for it (class doc 3.): verdict()'s fill. Pure.
     *
     * @param  list<string>  $seriesKeys  seriesKeys()
     * @param  list<float>  $missing  the set-aside issues
     * @param  list<float>  $own  every issue the series lists
     * @return ?array{numbers: list<float>, covers: list<float>, pack: bool, year: ?int}
     */
    public static function acceptable(string $release, array $seriesKeys, ?int $year, array $missing, array $own): ?array
    {
        return self::verdict($release, $seriesKeys, $year, $missing, $own)['fill'];
    }

    /**
     * acceptable()'s decision and why, in plain words (the one source of
     * truth: acceptable() is its fill). Accepted: what it brings ("Issues
     * 1–3 of this run (1985)"). Refused (reason):
     *
     *   different_series  its series name is another comic's
     *   pack_size         a pack of over 1,000 numbers
     *   volume            a volume, volumes, or a collected edition / one-shot
     *                     with no issue number: this series is grabbed in issues
     *   not_missing       none of its numbers is one the series is missing
     *   pack_year         a pack without the run's start year
     *   year              a single issue whose year the run cannot carry
     *   not_own           start year unknown: a number the series does not list
     *   pack_larger       start year unknown: a pack larger than the series
     *
     * warning (never a refusal): it names an issue past the run's Comic Vine
     * issue count ($runIssues): "#5: this run has 3 issues". Pure.
     *
     * @return array{ok: bool, reason: string, text: string, warning: ?string, series: string, fill: ?array{numbers: list<float>, covers: list<float>, pack: bool, year: ?int}}
     */
    public static function verdict(string $release, array $seriesKeys, ?int $year, array $missing, array $own, ?int $runIssues = null): array
    {
        // A bare format word at the end ("… (Digital) cbz") is not part of the name.
        $release = preg_replace('/\s+(?:cbz|cbr|cb7|cbt|pdf)\s*$/i', '', trim($release)) ?? $release;
        $parsed = ComicName::parse($release);
        $no = fn(string $reason, string $text, ?string $warning = null) => ['ok' => false, 'reason' => $reason, 'text' => $text, 'warning' => $warning, 'series' => $parsed['series'], 'fill' => null];
        $text = fn(float $n) => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');

        $key = DuplicateSeries::normalize($parsed['series']);
        if ($key === '' || !in_array($key, $seriesKeys, true)) {
            return $no('different_series', 'A different comic: “' . ($parsed['series'] !== '' ? $parsed['series'] : $release) . '”' . self::describeRelease($release, $parsed));
        }
        if ($parsed['pack'] !== null) {
            if ($parsed['pack']['kind'] !== 'issue') {
                return $no('volume', 'Volumes ' . $text($parsed['pack']['from']) . '–' . $text($parsed['pack']['to']) . ' (collected editions): this series is in issues');
            }
            if ($parsed['pack']['to'] - $parsed['pack']['from'] > 1000) {
                return $no('pack_size', 'A pack of more than 1,000 issues: not taken');
            }
            $numbers = array_map('floatval', range((int) $parsed['pack']['from'], (int) $parsed['pack']['to']));
            $pack = true;
        } elseif ($parsed['issue'] !== null && $parsed['volume'] === null) {
            $numbers = [(float) $parsed['issue']];
            $pack = false;
        } elseif ($parsed['volume'] !== null) {
            return $no('volume', 'Volume ' . $text($parsed['volume']) . ' (a collected edition): this series is in issues');
        } else {
            return $no('volume', ($parsed['tpb'] || $parsed['omnibus'] ? 'A collected edition' : 'No issue number (a collected edition or a one-shot)') . ': this series is in issues');
        }

        // The soft signal: past the run's issue count on Comic Vine (a warning, never a refusal).
        $warning = null;
        if ($runIssues !== null && $runIssues > 0 && max($numbers) > $runIssues) {
            $warning = '#' . $text(max($numbers)) . ': this run has ' . $runIssues . ' ' . ($runIssues === 1 ? 'issue' : 'issues');
        }

        $in = fn(float $n, array $list) => array_filter($list, fn($m) => abs($m - $n) < MangaFallback::NUMBER_EPSILON) !== [];
        $covers = array_values(array_filter($missing, fn($m) => $in($m, $numbers)));
        $what = $pack ? 'Issues ' . $text($numbers[0]) . '–' . $text(end($numbers)) : self::numbersText($numbers);
        if ($covers === []) {
            return $no('not_missing', "{$what}: no issue this series is missing", $warning);
        }

        if ($year !== null) {
            if ($pack && $parsed['year'] === null) {
                return $no('pack_year', "A pack with no year: this run began in {$year}", $warning);
            }
            if ($pack && (int) $parsed['year'] !== $year) {
                return $no('pack_year', "{$parsed['year']}: this run began in {$year}", $warning);
            }
            if (!$pack && $parsed['year'] !== null && !self::yearFits($year, $numbers[0], (int) $parsed['year'])) {
                return $no('year', "{$parsed['year']}: this run began in {$year}" . ($numbers[0] > 1 ? " (#{$text($numbers[0])} cannot be dated {$parsed['year']})" : ''), $warning);
            }
        } else {
            foreach ($numbers as $n) {
                if (!$in($n, $own)) {
                    return $no('not_own', '#' . $text($n) . ' is not one of this series’ issues (its start year is not known)', $warning);
                }
            }
            if (count($numbers) > count($own)) {
                return $no('pack_larger', 'A pack of ' . count($numbers) . ' issues: this series lists ' . count($own) . ' (its start year is not known)', $warning);
            }
        }

        $of = $year !== null ? " of this run ({$year})" : ($parsed['year'] !== null ? " ({$parsed['year']})" : '');
        $fills = count($covers) < count($numbers) ? ': fills ' . self::numbersText($covers) : '';

        return ['ok' => true, 'reason' => 'ok', 'text' => ($pack ? $what : 'Issue ' . $what) . $of . $fills, 'warning' => $warning, 'series' => $parsed['series'],
            'fill' => ['numbers' => $numbers, 'covers' => $covers, 'pack' => $pack, 'year' => $parsed['year']]];
    }

    /** ", a graphic novel in volumes, 2020": what a release of another comic looks like (verdict()'s words). */
    private static function describeRelease(string $release, array $parsed): string
    {
        $graphic = (bool) preg_match('/\bgraphic\s+novels?\b|\bogn\b/i', $release);
        $volumes = $parsed['volume'] !== null || ($parsed['pack']['kind'] ?? null) === 'volume' || preg_match('/\b(?:volumes|vols?\.?)\s*\d/i', $release);
        $kind = match (true) {
            $graphic && $volumes => 'a graphic novel in volumes',
            $graphic => 'a graphic novel',
            $volumes => 'in volumes',
            $parsed['tpb'] || $parsed['omnibus'] => 'a collected edition',
            $parsed['issue'] !== null => '#' . rtrim(rtrim(number_format((float) $parsed['issue'], 2, '.', ''), '0'), '.'),
            default => null,
        };
        $year = $parsed['year'];
        if ($year === null && preg_match('/\((?:19|20)\d{2}\s*[-–]\s*((?:19|20)\d{2})\)/', $release, $m)) {
            $year = (int) $m[1];
        }
        $parts = array_values(array_filter([$kind, $year !== null ? (string) $year : null]));

        return $parts === [] ? '' : ', ' . implode(', ', $parts);
    }

    /**
     * What a series' "Find more issues" line and the upload name check judge
     * against: its keys, start year (its own or its name's), the issues it
     * lists but has not got (pending, not blacklisted: what the importer
     * fills), every issue it lists, and its run's Comic Vine issue count.
     *
     * @return array{keys: list<string>, year: ?int, missing: list<float>, own: list<float>, run_issues: ?int}
     */
    public static function context(Novel $novel): array
    {
        $missing = NovelChapter::where('novel_id', $novel->id)->where('status', 0)->where('blacklist', 0)->pluck('chapter')
            ->map(fn($n) => (float) $n)->filter(fn(float $n) => $n >= 0)->unique()->sort()->values()->all();

        return [
            'keys' => self::seriesKeys($novel),
            'year' => MangaFallback::comicYear($novel, self::titles($novel)),
            'missing' => $missing,
            'own' => self::ownNumbers((int) $novel->id),
            'run_issues' => $novel->comicvine_issues !== null ? (int) $novel->comicvine_issues : null,
        ];
    }

    /** verdict() for a release name against a series' context(). Pure. */
    public static function explain(string $release, array $context): array
    {
        return self::verdict($release, $context['keys'], $context['year'], $context['missing'], $context['own'], $context['run_issues'] ?? null);
    }

    /**
     * Filed under Books/Comics by its indexer: a release whose name says no
     * format is then taken as a comic archive (scene names never say it:
     * "Angel 002 (1999) (digital) (Son of Ultron-Empire)"), acceptable()
     * having matched the name to the series, the issue and the year. Pure.
     */
    public static function filedAsComic(array $result): bool
    {
        return in_array(Prowlarr::COMICS_CATEGORY, array_map('intval', (array) ($result['categories'] ?? [])), true);
    }

    /**
     * The grabs to make, as slots (each the releases to try in order): a
     * pack covering every missing issue; else a single release per missing
     * issue (at most $maxGrabs); else the pack covering the most. Of the
     * confident results only (DownloadProfile::picks(): its order). Pure but
     * for the blocklist read.
     *
     * @return array{slots: list<list<array>>, covers: list<list<float>>, coverable: int, ambiguous: bool, years: list<int>, acceptable: int}
     *   covers: the missing issues each slot brings; coverable: how many missing issues some acceptable release brings
     */
    public static function plan(array $ranked, array $wanted, array $seriesKeys, ?int $year, array $missing, array $own, int $maxGrabs): array
    {
        $ok = [];
        foreach (DownloadProfile::picks($ranked, DownloadGrab::KIND_COMIC, $wanted, self::filedAsComic(...)) as $result) {
            $what = self::acceptable((string) ($result['title'] ?? ''), $seriesKeys, $year, $missing, $own);
            if ($what !== null) {
                $ok[] = $result + ['_fill' => $what];
            }
        }
        $yearsOf = function (array $releases): array {
            $years = array_values(array_unique(array_filter(array_map(fn($r) => $r['_fill']['year'], $releases), fn($y) => $y !== null)));
            sort($years);

            return $years;
        };
        // Start year unknown: two years among the acceptable releases are two
        // runs. Known: the years were checked per issue (yearFits()).
        $years = $yearsOf($ok);
        $coverable = [];
        foreach ($ok as $r) {
            $coverable += array_fill_keys(array_map('strval', $r['_fill']['covers']), true);
        }
        $out = ['slots' => [], 'covers' => [], 'coverable' => count($coverable), 'ambiguous' => $year === null && count($years) > 1, 'years' => $years, 'acceptable' => count($ok)];
        if ($ok === [] || $out['ambiguous']) {
            return $out;
        }
        $clean = fn(array $r) => array_diff_key($r, ['_fill' => true]);

        $packs = array_values(array_filter($ok, fn($r) => $r['_fill']['pack']));
        $full = array_values(array_filter($packs, fn($r) => count($r['_fill']['covers']) === count($missing)));
        if ($full !== []) {
            $out['slots'][] = array_map($clean, $full);
            $out['covers'][] = $missing;

            return $out;
        }

        $split = [];
        foreach ($missing as $number) {
            if (count($out['slots']) >= max(1, $maxGrabs)) {
                break;
            }
            $singles = array_values(array_filter($ok, fn($r) => !$r['_fill']['pack'] && abs($r['_fill']['numbers'][0] - $number) < MangaFallback::NUMBER_EPSILON));
            if (count($issueYears = $yearsOf($singles)) > 1) {
                // The same issue dated two different years: two runs; left alone.
                $split = array_values(array_unique(array_merge($split, $issueYears)));
                continue;
            }
            if ($singles !== []) {
                $out['slots'][] = array_map($clean, $singles);
                $out['covers'][] = [$number];
            }
        }
        if ($out['slots'] === [] && $packs !== []) {
            // The most missing issues first, then picks()' order (usort is stable).
            usort($packs, fn($a, $b) => count($b['_fill']['covers']) <=> count($a['_fill']['covers']));
            $out['slots'][] = array_map($clean, $packs);
            $out['covers'][] = $packs[0]['_fill']['covers'];
        }
        if ($out['slots'] === [] && $split !== []) {
            sort($split);
            $out['ambiguous'] = true;
            $out['years'] = $split;
        }

        return $out;
    }

    // ---- Views ---------------------------------------------------------------------------

    /**
     * What is being done on Usenet / torrents for each series (the Health
     * page's "Not available on the source" note, after "N issues on no
     * source"): "searching Usenet and torrents", "downloading from NZBGet
     * (40%)", "nothing found on Usenet or torrents (looks again 6 Dec
     * 2026)". Nothing while it is off.
     *
     * @param  int[]  $novelIds  comic series with set-aside issues
     * @return array<int, string>
     */
    public static function healthNotes(array $novelIds): array
    {
        if ($novelIds === [] || self::off() !== null) {
            return [];
        }
        $grabs = DownloadGrab::where('kind', DownloadGrab::KIND_COMIC)
            ->whereIn('novel_id', $novelIds)
            ->whereIn('status', [...DownloadGrab::ACTIVE, DownloadGrab::STATUS_COMPLETED])
            ->orderByDesc('id')
            ->get()
            ->unique('novel_id')
            ->keyBy('novel_id');
        $rows = DownloadWanted::where('kind', DownloadGrab::KIND_COMIC)->whereIn('novel_id', $novelIds)->whereNull('novel_request_id')->get()->keyBy('novel_id');

        $notes = [];
        foreach ($novelIds as $id) {
            $grab = $grabs->get($id);
            $row = $rows->get($id);
            if ($grab !== null) {
                $client = Downloads::clientName($grab->client);
                $notes[$id] = match ($grab->status) {
                    DownloadGrab::STATUS_QUEUED => "queued in {$client}",
                    DownloadGrab::STATUS_DOWNLOADING => "downloading from {$client} (" . (int) $grab->progress . '%)',
                    default => "downloaded from {$client}, waiting for the comics scan",
                };
            } elseif ($row !== null && !$row->monitored) {
                $notes[$id] = 'not looked for on Usenet or torrents (unmonitored)';
            } elseif ($row !== null && $row->needs_choice) {
                $notes[$id] = 'more than one run of this name on Usenet or torrents; choose with Find more issues';
            } elseif ($row !== null && $row->searches > 0 && $row->next_search_at !== null && $row->next_search_at->isFuture()) {
                $date = MangaFallback::dateText(Carbon::instance($row->next_search_at));
                $notes[$id] = (int) $row->results_count === 0
                    ? "nothing found on Usenet or torrents (looks again {$date})"
                    : "the rest looked for on Usenet and torrents on {$date}";
            } else {
                $notes[$id] = 'searching Usenet and torrents';
            }
        }

        return $notes;
    }

    /** "#0", "#1 and 2", "#2, 5 and 7", "#1, 2, 3, 4, 5 and 9 more". */
    public static function numbersText(array $numbers): string
    {
        $text = fn(float $n) => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        $list = array_map($text, array_slice($numbers, 0, 5));
        $more = count($numbers) > 5 ? ' and ' . (count($numbers) - 5) . ' more' : '';
        if (count($list) === 1) {
            return '#' . $list[0];
        }
        $last = array_pop($list);

        return '#' . implode(', ', $list) . ($more === '' ? " and {$last}" : ", {$last}{$more}");
    }

    private function owner(): ?User
    {
        try {
            return User::find(CurrentReader::ownerId());
        } catch (\Throwable) {
            return null;
        }
    }

    private function say(string $line): void
    {
        if ($this->output !== null) {
            ($this->output)($line);
        }
    }
}
