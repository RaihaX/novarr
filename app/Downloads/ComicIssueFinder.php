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
 * 2. Searching (searchSeries()): one Prowlarr search (DownloadSearch, comics
 *    categories) for the series' name without its run's years, plus the
 *    start year when known ("Angel 1999"). The results are ranked for that
 *    name (ReleaseRanking) and only the confident ones are considered
 *    (DownloadProfile::picks(): format, size, seeders, warnings such as "a
 *    different series", blocklist, client set up; usenet / torrent per the
 *    preferred protocol).
 *
 * 3. What may be grabbed (acceptable(), pure): the release's series name
 *    (ComicName) must normalise (DuplicateSeries::normalize(), as
 *    ComicImporter::findSeries() compares) to the series' name or one of
 *    its alternative titles, the run's years left out ("Dune House
 *    Atreides" is not "Dune"); it must name issue numbers (an issue or a
 *    pack of them, never a volume / TPB) covering at least one missing
 *    issue; and
 *      - the series' start year known (novels.start_year, else the year in
 *        its name: MangaFallback::comicYear()): a year in the release must
 *        be that year (MangaFallback::comicYearsAgree(): the same run); a
 *        release without a year only as a single issue of a missing number;
 *      - unknown: every number of the release is one of the series' own
 *        issues, and a pack holds no more issues than the series lists.
 *    Two runs among the acceptable releases (different years): ambiguous,
 *    nothing is grabbed (needs_choice: the owner's "Find more issues").
 *
 * 4. Grabbing (plan()): a pack covering every missing issue first (one
 *    grab); else single issues, lowest missing number first, at most
 *    fill_max_grabs a run; else the pack covering the most missing issues.
 *    A refused grab moves on to the next release of the same slot.
 *    Off when novarr.comics.fill_from_downloads is false, Prowlarr or every
 *    download client is not set up, or automatic grabs are off
 *    (DownloadProfile::autoGrab()). A dry run searches (it counts against
 *    the daily cap) and says what it would grab; it writes nothing.
 */
class ComicIssueFinder
{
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
        foreach ($rows as $row) {
            $novel = Novel::find($row->novel_id);
            $pending = $novel !== null && $novel->isComic()
                && NovelChapter::where('novel_id', $novel->id)->where('status', 0)->where('blacklist', 0)->exists();
            if (!$pending && self::busyGrab((int) $row->novel_id) === null) {
                $row->delete();
            }
        }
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
     * DuplicateSeries::normalize() writes it, with and without the run's years.
     *
     * @return list<string>
     */
    public static function seriesKeys(Novel $novel): array
    {
        $keys = [];
        foreach (self::titles($novel) as $title) {
            foreach ([$title, MangaFallback::comicTitle($title)] as $form) {
                $key = DuplicateSeries::normalize($form);
                if ($key !== '') {
                    $keys[$key] = true;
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
        $query = trim($name . ($year !== null ? " {$year}" : ''));
        try {
            $search = $this->search->run(DownloadGrab::KIND_COMIC, $query, null, $novel);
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

        $wanted = ['kind' => DownloadGrab::KIND_COMIC, 'title' => $name, 'author' => null, 'language' => null, 'year' => $year, 'number' => null, 'number_kind' => 'issue'];
        $results = self::rerank(array_values(array_filter($search['results'], fn($r) => !($r['blocklisted'] ?? false))), $wanted);
        $plan = self::plan($results, $wanted, self::seriesKeys($novel), $year, $missing, self::ownNumbers((int) $novel->id), self::maxGrabs());
        $what = self::numbersText($missing);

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
        foreach ($plan['slots'] as $slot) {
            foreach ($slot as $pick) {
                try {
                    $grabs[] = $this->grabber->grab($pick, DownloadGrab::KIND_COMIC, null, $novel, $owner, true, $row);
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
        $row->forceFill(['last_error' => null])->save();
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
     * What a release would bring the series, or null when it may not be
     * grabbed for it (class doc 3.). Pure.
     *
     * @param  list<string>  $seriesKeys  seriesKeys()
     * @param  list<float>  $missing  the set-aside issues
     * @param  list<float>  $own  every issue the series lists
     * @return ?array{numbers: list<float>, covers: list<float>, pack: bool, year: ?int}
     */
    public static function acceptable(string $release, array $seriesKeys, ?int $year, array $missing, array $own): ?array
    {
        // A bare format word at the end ("… (Digital) cbz") is not part of the name.
        $release = preg_replace('/\s+(?:cbz|cbr|cb7|cbt|pdf)\s*$/i', '', trim($release)) ?? $release;
        $parsed = ComicName::parse($release);
        $key = DuplicateSeries::normalize($parsed['series']);
        if ($key === '' || !in_array($key, $seriesKeys, true)) {
            return null;
        }
        if ($parsed['pack'] !== null) {
            if ($parsed['pack']['kind'] !== 'issue' || $parsed['pack']['to'] - $parsed['pack']['from'] > 1000) {
                return null;
            }
            $numbers = array_map('floatval', range((int) $parsed['pack']['from'], (int) $parsed['pack']['to']));
            $pack = true;
        } elseif ($parsed['issue'] !== null && $parsed['volume'] === null) {
            $numbers = [(float) $parsed['issue']];
            $pack = false;
        } else {
            return null; // a volume, a TPB, no number: not the series' issues
        }

        $in = fn(float $n, array $list) => array_filter($list, fn($m) => abs($m - $n) < MangaFallback::NUMBER_EPSILON) !== [];
        $covers = array_values(array_filter($missing, fn($m) => $in($m, $numbers)));
        if ($covers === []) {
            return null;
        }

        if ($year !== null) {
            if ($parsed['year'] !== null && (int) $parsed['year'] !== $year) {
                return null; // another run of the same name
            }
            if ($parsed['year'] === null && $pack) {
                return null; // no year: only a single missing issue
            }
        } else {
            foreach ($numbers as $n) {
                if (!$in($n, $own)) {
                    return null;
                }
            }
            if (count($numbers) > count($own)) {
                return null;
            }
        }

        return ['numbers' => $numbers, 'covers' => $covers, 'pack' => $pack, 'year' => $parsed['year']];
    }

    /**
     * The grabs to make, as slots (each the releases to try in order): a
     * pack covering every missing issue; else a single release per missing
     * issue (at most $maxGrabs); else the pack covering the most. Of the
     * confident results only (DownloadProfile::picks(): its order). Pure but
     * for the blocklist read.
     *
     * @return array{slots: list<list<array>>, ambiguous: bool, years: list<int>, acceptable: int}
     */
    public static function plan(array $ranked, array $wanted, array $seriesKeys, ?int $year, array $missing, array $own, int $maxGrabs): array
    {
        $ok = [];
        foreach (DownloadProfile::picks($ranked, DownloadGrab::KIND_COMIC, $wanted) as $result) {
            $what = self::acceptable((string) ($result['title'] ?? ''), $seriesKeys, $year, $missing, $own);
            if ($what !== null) {
                $ok[] = $result + ['_fill' => $what];
            }
        }
        $years = array_values(array_unique(array_filter(array_map(fn($r) => $r['_fill']['year'], $ok), fn($y) => $y !== null)));
        sort($years);
        $out = ['slots' => [], 'ambiguous' => count($years) > 1, 'years' => $years, 'acceptable' => count($ok)];
        if ($ok === [] || $out['ambiguous']) {
            return $out;
        }
        $clean = fn(array $r) => array_diff_key($r, ['_fill' => true]);

        $packs = array_values(array_filter($ok, fn($r) => $r['_fill']['pack']));
        $full = array_values(array_filter($packs, fn($r) => count($r['_fill']['covers']) === count($missing)));
        if ($full !== []) {
            $out['slots'][] = array_map($clean, $full);

            return $out;
        }

        foreach ($missing as $number) {
            if (count($out['slots']) >= max(1, $maxGrabs)) {
                break;
            }
            $singles = array_values(array_filter($ok, fn($r) => !$r['_fill']['pack'] && abs($r['_fill']['numbers'][0] - $number) < MangaFallback::NUMBER_EPSILON));
            if ($singles !== []) {
                $out['slots'][] = array_map($clean, $singles);
            }
        }
        if ($out['slots'] === [] && $packs !== []) {
            // The most missing issues first, then picks()' order (usort is stable).
            usort($packs, fn($a, $b) => count($b['_fill']['covers']) <=> count($a['_fill']['covers']));
            $out['slots'][] = array_map($clean, $packs);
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
