<?php

namespace App\Downloads;

use App\DownloadEvent;
use App\DownloadGrab;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Downloads → History: one row per release, not one per event.
 *
 * The events of one grab (grabbed → finished → imported / failed /
 * blocklisted …: every download_events row with its grab_id) are one
 * release; an event that belongs to no grab (a search that needed a choice,
 * an inbox entry tidied away before its grab was known) is a row of its own.
 * A release's state is the one its latest deciding event says (state()), so
 * an import by hand after a failure reads Imported.
 *
 * Grouping, the filters and the paging are one grouped query over
 * download_events (paged by release); the page's timelines and grabs are
 * two more (with the grabs' request and series): never a query per row.
 */
class DownloadHistory
{
    public const PER_PAGE = 25;

    public const IMPORTED = 'imported';
    public const FAILED = 'failed';
    public const BLOCKLISTED = 'blocklisted';
    public const IN_PROGRESS = 'in_progress';
    /** No grab event decides it (a search, a tidy-up): its latest event's own label. */
    public const OTHER = 'other';

    /** The state filter (?state=), in the page's order. */
    public const STATE_FILTERS = [
        self::IMPORTED => 'Imported',
        self::FAILED => 'Failed',
        self::BLOCKLISTED => 'Blocklisted',
        self::IN_PROGRESS => 'In progress',
    ];

    /** The kind filter (?kind=) → download_events.kind. */
    public const KIND_FILTERS = [
        'book' => DownloadGrab::KIND_EBOOK,
        'audiobook' => DownloadGrab::KIND_AUDIOBOOK,
        'comic' => DownloadGrab::KIND_COMIC,
    ];

    public const KIND_FILTER_LABELS = ['book' => 'Books', 'audiobook' => 'Audiobooks', 'comic' => 'Comics'];

    private const IMPORT_EVENTS = [DownloadEvent::IMPORTED, DownloadEvent::AUTO_APPROVED];
    private const FAIL_EVENTS = [DownloadEvent::FAILED, DownloadEvent::BLOCKLISTED];
    private const PROGRESS_EVENTS = [DownloadEvent::GRABBED, DownloadEvent::AUTO_GRABBED, DownloadEvent::COMPLETED];

    /**
     * A release's state from the id of its latest event of each sort (0:
     * none): imported, failed or under way, whichever came last; a failure
     * whose release was blocklisted after its last attempt is Blocklisted
     * (a blocklisting is logged just before its failure). None of them:
     * OTHER.
     */
    public static function state(int $imported, int $failed, int $blocklisted, int $progress): string
    {
        $last = max($imported, $failed, $progress);
        if ($last <= 0) {
            return self::OTHER;
        }
        if ($last === $imported) {
            return self::IMPORTED;
        }
        if ($last === $failed) {
            return $blocklisted > $progress ? self::BLOCKLISTED : self::FAILED;
        }

        return self::IN_PROGRESS;
    }

    /**
     * One page of releases, newest first (by their latest event).
     *
     * $filters: state (a STATE_FILTERS key; Failed includes the blocklisted
     * ones), kind (a KIND_FILTERS key) and q (part of the title); anything
     * else is ignored. Each item: key, title, kind, state, label, grab
     * (?DownloadGrab with request and novel), latest (DownloadEvent) and
     * events (oldest first).
     */
    public function page(array $filters, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $filters = self::filters($filters);
        $key = 'CASE WHEN grab_id IS NULL THEN -id ELSE grab_id END';
        $latest = fn (array $events) => 'COALESCE(MAX(CASE WHEN event IN (' . self::sqlList($events) . ') THEN id END), 0)';
        [$imp, $fail, $block, $prog] = [
            $latest(self::IMPORT_EVENTS), $latest(self::FAIL_EVENTS),
            $latest([DownloadEvent::BLOCKLISTED]), $latest(self::PROGRESS_EVENTS),
        ];

        // The events of one grab all carry its kind and title, so filtering
        // events filters whole releases.
        $query = DB::table('download_events')
            ->selectRaw("{$key} AS gkey, MAX(id) AS last_id, {$imp} AS imp, {$fail} AS fail, {$block} AS block, {$prog} AS prog")
            ->groupByRaw($key)
            ->orderByDesc('last_id');
        if ($filters['kind'] !== null) {
            $query->where('kind', self::KIND_FILTERS[$filters['kind']]);
        }
        if ($filters['q'] !== null) {
            $query->whereRaw("title LIKE ? ESCAPE '!'", ['%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']) . '%']);
        }
        // The same rules as state(), in SQL, so the paging counts releases of that state.
        match ($filters['state']) {
            self::IMPORTED => $query->havingRaw("{$imp} > {$fail} AND {$imp} > {$prog}"),
            self::FAILED => $query->havingRaw("{$fail} > {$imp} AND {$fail} > {$prog}"),
            self::BLOCKLISTED => $query->havingRaw("{$fail} > {$imp} AND {$fail} > {$prog} AND {$block} > {$prog}"),
            self::IN_PROGRESS => $query->havingRaw("{$prog} > {$imp} AND {$prog} > {$fail}"),
            default => null,
        };

        $page = $query->paginate($perPage)->withQueryString();
        $groups = collect($page->items());
        $grabIds = $groups->pluck('gkey')->map(fn ($k) => (int) $k)->filter(fn ($k) => $k > 0)->values();
        $loneIds = $groups->pluck('gkey')->map(fn ($k) => (int) $k)->filter(fn ($k) => $k < 0)->map(fn ($k) => -$k)->values();

        $events = $groups->isEmpty() ? collect() : DownloadEvent::query()
            ->where(fn ($q) => $q->whereIn('grab_id', $grabIds)->orWhereIn('id', $loneIds))
            ->orderBy('id')->get()
            ->groupBy(fn (DownloadEvent $e) => $e->grab_id ?? -$e->id);
        $grabs = $grabIds->isEmpty() ? collect() : DownloadGrab::with(['request', 'novel'])->whereIn('id', $grabIds)->get()->keyBy('id');

        return $page->setCollection($groups->map(function ($g) use ($events, $grabs) {
            $gkey = (int) $g->gkey;
            $timeline = $events->get($gkey, collect())->values();
            $latest = $timeline->last();
            $grab = $gkey > 0 ? $grabs->get($gkey) : null;
            $state = self::state((int) $g->imp, (int) $g->fail, (int) $g->block, (int) $g->prog);

            return (object) [
                'key' => $gkey,
                'title' => $grab?->title ?? $latest?->title ?? '',
                'kind' => $grab?->kind ?? $latest?->kind,
                'state' => $state,
                'label' => self::STATE_FILTERS[$state] ?? $latest?->label() ?? '',
                'grab' => $grab,
                'latest' => $latest,
                'events' => $timeline,
            ];
        }));
    }

    /**
     * The filters as the page understands them: unknown values are All (null).
     *
     * @return array{state: ?string, kind: ?string, q: ?string}
     */
    public static function filters(array $input): array
    {
        $state = $input['state'] ?? null;
        $kind = $input['kind'] ?? null;
        $q = is_string($input['q'] ?? null) ? trim(mb_substr($input['q'], 0, 200)) : '';

        return [
            'state' => is_string($state) && isset(self::STATE_FILTERS[$state]) ? $state : null,
            'kind' => is_string($kind) && isset(self::KIND_FILTERS[$kind]) ? $kind : null,
            'q' => $q !== '' ? $q : null,
        ];
    }

    /** Our own constants as an SQL list ('a', 'b'): never user input. */
    private static function sqlList(array $values): string
    {
        return implode(', ', array_map(fn (string $v) => "'" . str_replace("'", "''", $v) . "'", $values));
    }
}
