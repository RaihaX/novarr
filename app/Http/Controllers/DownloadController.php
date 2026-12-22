<?php

namespace App\Http\Controllers;

use App\DownloadBlock;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Downloads\BookDownloads;
use App\Downloads\DownloadFailed;
use App\Downloads\DownloadHistory;
use App\Downloads\DownloadPoller;
use App\Downloads\DownloadProfile;
use App\Downloads\Downloads;
use App\Downloads\DownloadSearch;
use App\Downloads\Grabber;
use App\Downloads\SearchBudget;
use App\Downloads\SettledFailures;
use App\Downloads\WantedList;
use App\Downloads\WantedSearcher;
use App\Novel;
use App\NovelRequest;
use App\Services\AdminAlert;
use App\Services\Requests\ReleaseDates;
use App\Services\Requests\RequestNotifier;
use App\Services\Requests\RequestRefused;
use App\Services\Requests\Requests;
use App\Setting;
use App\Support\CurrentReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Searching Usenet & torrents and downloading (App\Downloads), the owner's
 * side (admin only, so the home network only: App\Support\RouteAccess),
 * except "Ask for the audiobook" (any reader):
 *
 *   /downloads                  Activity, Sonarr style: Queue · History ·
 *                               Wanted · Blocklist · Settings (?tab=)
 *   POST /downloads/search      JSON: a Prowlarr search, ranked (the widget,
 *                               resources/js/download-finder.js)
 *   POST /downloads/grab        JSON: grab a result of that search (by its
 *                               guid; a manual grab overrides the profile)
 *                               Both refuse a target not out yet (Coming
 *                               soon): 409 not_out_yet (notOutYet()).
 *   GET  /downloads/grabs/{id}  JSON: a grab's status (the widget polls it)
 *   POST /downloads/grabs/{id}/fail    Mark failed & search again
 *   POST /downloads/grabs/{id}/dismiss take a failure off "Failed this week"
 *   POST /downloads/failed/dismiss     … all of them (SettledFailures)
 *   POST /downloads/grabs/{id}/import  take a finished download into a
 *                               chosen request (ebook) / book (audiobook)
 *   POST /downloads/poll        check the clients now
 *   POST /downloads/wanted/{id}/search|unmonitor|monitor
 *   DELETE /downloads/blocklist/{id}   remove (and search its item again)
 *   POST /downloads/settings    the automation switches
 *   POST /novels/{id}/audiobook/monitor  the owner's "Want the audiobook"
 *   POST /novels/{id}/audiobook/ask      a reader's "Ask for the audiobook"
 *                               (an audiobook request for that book)
 */
class DownloadController extends Controller
{
    public const TABS = ['attention', 'queue', 'seeding', 'history', 'wanted', 'blocklist', 'settings'];

    /** The nav's "Needs you" count (layouts.app, 60 s): attentionTotal(). */
    public const NAV_ATTENTION_CACHE = 'downloads_nav_attention_count';

    /** The nav's "Books to check" count (layouts.app, 60 s): attentionCounts()['review']. */
    public const NAV_BOOKS_TO_CHECK_CACHE = 'downloads_nav_books_to_check_count';

    public function index(Request $request, WantedList $list, SettledFailures $failures)
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'attention';
        if (Downloads::enabled()) {
            $list->sync();
        }
        // Failures whose book or audiobook has arrived another way leave
        // "Failed this week" before it is shown (never throws).
        $failures->settle();
        $attention = self::attention();
        // The page knows the count fresh: the nav badge on it says the same.
        \Illuminate\Support\Facades\Cache::put(self::NAV_ATTENTION_CACHE, self::attentionCount($attention), 60);
        \Illuminate\Support\Facades\Cache::put(self::NAV_BOOKS_TO_CHECK_CACHE, $attention['review']->count(), 60);
        $seeding = $tab === 'seeding' ? self::seeding() : null;
        // One row per release, filtered and paged (only on its tab: a grouped query).
        $historyFilters = DownloadHistory::filters($request->query());
        $history = $tab === 'history' ? app(DownloadHistory::class)->page($historyFilters) : null;

        return view('downloads.index', [
            'tab' => $tab,
            'attention' => $attention,
            'seeding' => $seeding,
            'enabled' => Downloads::enabled(),
            'clients' => ['nzbget' => Downloads::nzbgetConfigured(), 'transmission' => Downloads::transmissionConfigured()],
            'queue' => DownloadGrab::with(['request', 'novel'])
                ->whereIn('status', [...DownloadGrab::ACTIVE, DownloadGrab::STATUS_COMPLETED])
                ->orderByDesc('id')->get(),
            'recent' => DownloadGrab::with(['request', 'novel'])
                ->whereIn('status', [DownloadGrab::STATUS_IMPORTED, DownloadGrab::STATUS_FAILED])
                ->orderByDesc('updated_at')->orderByDesc('id')->limit(50)->get(),
            'history' => $history,
            'historyFilters' => $historyFilters,
            'wanted' => DownloadWanted::with(['request', 'novel', 'requester'])
                ->orderByDesc('monitored')->orderByDesc('needs_choice')->orderBy('next_search_at')->orderBy('id')->get(),
            'blocklist' => DownloadBlock::orderByDesc('id')->limit(200)->get(),
            'lastPoll' => \Illuminate\Support\Facades\Cache::get(DownloadPoller::LAST_POLL_KEY),
            // Why a completed download may not have been imported: an inbox
            // inboxes:check could not read (cache only, as on Health).
            'inbox_problems' => app(\App\Services\InboxHealth::class)->problems(),
            'budget' => ['used' => SearchBudget::used(), 'cap' => DownloadProfile::searchesPerDay()],
            'importRequests' => self::importRequests(),
            // Once per page, not per row: null for a kind with too many to list.
            'importBooks' => self::importNovels(Novel::books(), fn (Novel $n) => $n->name . ($n->author ? ' — ' . $n->author : '')),
            'importComics' => self::importNovels(Novel::comics(), fn (Novel $n) => \App\Comics\ComicLibrary::label($n)),
            'settings' => [
                'auto_search' => filter_var(DownloadProfile::setting('auto_search'), FILTER_VALIDATE_BOOLEAN),
                'auto_grab' => DownloadProfile::autoGrab(),
                'auto_approve' => DownloadProfile::autoApprove(),
                'min_seeders' => DownloadProfile::minSeeders(),
                'prefer_protocol' => DownloadProfile::preferProtocol(),
                'searches_per_day' => DownloadProfile::searchesPerDay(),
            ],
        ]);
    }

    /**
     * What a finished ebook download can be imported as by hand (import()'s
     * request_id): every book a reader asked for by title that still waits
     * for its ePub, as [id => "Title — Author"], by title. Reader requests,
     * so a short list; two alike carry their number to tell them apart.
     *
     * @return array<int, string>
     */
    public static function importRequests(): array
    {
        $requests = NovelRequest::where('status', NovelRequest::STATUS_PENDING)
            ->where('medium', Novel::MEDIUM_BOOK)
            ->orderBy('title')->orderBy('id')
            ->get(['id', 'medium', 'title', 'author', 'upload_meta', 'status'])
            ->filter(fn (NovelRequest $r) => $r->isWantedBook());
        $label = fn (NovelRequest $r) => $r->title . ($r->author ? ' — ' . $r->author : '');
        $counts = $requests->countBy($label);

        return $requests->mapWithKeys(fn (NovelRequest $r) => [
            $r->id => $label($r) . ($counts[$label($r)] > 1 ? " (#{$r->id})" : ''),
        ])->all();
    }

    /** Above this many books (or comic series) the manual import takes a number instead of a list. */
    public static int $importListMax = 300;

    /**
     * What an audiobook (books) or comic (comic series) download can be
     * imported as by hand (import()'s novel_id), as [id => label] by name,
     * two alike carrying their number; null when there are more than
     * $importListMax (one query, limited to one past it).
     *
     * @return array<int, string>|null
     */
    public static function importNovels($query, \Closure $label): ?array
    {
        $novels = $query->orderBy('name')->orderBy('id')
            ->limit(self::$importListMax + 1)
            ->get(['id', 'name', 'author', 'start_year', 'medium']);
        if ($novels->count() > self::$importListMax) {
            return null;
        }
        $counts = $novels->countBy($label);

        return $novels->mapWithKeys(fn (Novel $n) => [
            $n->id => $label($n) . ($counts[$label($n)] > 1 ? " (#{$n->id})" : ''),
        ])->all();
    }

    public function search(Request $request, DownloadSearch $search): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:' . implode(',', DownloadGrab::KINDS)],
            'q' => ['nullable', 'string', 'max:255'],
            'request_id' => ['nullable', 'integer'],
            'novel_id' => ['nullable', 'integer'],
        ]);
        [$bookRequest, $novel] = $this->target($data);
        if (trim((string) ($data['q'] ?? '')) === '' && $bookRequest === null && $novel === null) {
            return response()->json(['message' => 'Type what to search for.'], 422);
        }
        if ($bookRequest !== null && ReleaseDates::needsFirstLookup($bookRequest)) {
            // Its first search: its release day looked up once, as before
            // "Search now" (never throws), so a title not out yet is refused below.
            app(ReleaseDates::class)->check($bookRequest);
        }
        if (($held = WantedList::heldRequestFor($bookRequest, $novel, $data['kind'])) !== null) {
            return self::notOutYet($held);
        }

        try {
            $found = $search->run($data['kind'], (string) ($data['q'] ?? ''), $bookRequest, $novel);
        } catch (DownloadFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $wanted = DownloadSearch::wanted($bookRequest, $novel);
        // "Find more issues" on a comic series: each result's line from the
        // automatic finder's own rule (ComicIssueFinder::explain()): what it
        // brings, or why it would not be grabbed by itself.
        $comic = $novel !== null && $novel->isComic() && $found['kind'] === DownloadGrab::KIND_COMIC
            ? \App\Downloads\ComicIssueFinder::context($novel) : null;

        return response()->json([
            'search_id' => $found['id'],
            'query' => $found['query'],
            'kind' => $found['kind'],
            'results' => array_map(fn(array $r) => [
                'guid' => $r['guid'],
                'title' => $r['title'],
                'indexer' => $r['indexer'],
                'protocol' => $r['protocol'],
                'size' => $r['size'],
                'age_days' => $r['age_days'],
                'seeders' => $r['seeders'],
                'leechers' => $r['leechers'],
                'format' => $r['format'],
                'score' => $r['score'],
                'why' => $r['why'],
                'info_url' => $r['info_url'],
                'grabbable' => $r['grabbable'],
                'not_grabbable' => $r['not_grabbable'],
                'blocklisted' => $r['blocklisted'],
                // Would the automation grab it alone? (its reason when not)
                'auto' => DownloadProfile::refusal($r, $found['kind'], $wanted) ?? 'ok',
            ] + ($comic !== null ? ['verdict' => self::verdictOf((string) $r['title'], $comic)] : []), $found['results']),
        ]);
    }

    /** {ok, text, warning}: a comic release against the series' context (ComicIssueFinder::explain()). */
    private static function verdictOf(string $title, array $context): array
    {
        $v = \App\Downloads\ComicIssueFinder::explain($title, $context);

        return ['ok' => $v['ok'], 'reason' => $v['reason'], 'text' => $v['text'], 'warning' => $v['warning']];
    }

    public function grab(Request $request, Grabber $grabber, CurrentReader $reader): JsonResponse
    {
        $data = $request->validate([
            'search_id' => ['required', 'string', 'max:64'],
            'guid' => ['required', 'string', 'max:2000'],
        ]);
        $search = DownloadSearch::find($data['search_id']);
        if ($search === null) {
            return response()->json(['message' => 'These results are too old. Search again.'], 410);
        }
        $result = collect($search['results'])->first(fn($r) => (string) $r['guid'] === $data['guid']);
        if ($result === null) {
            return response()->json(['message' => 'That result is not in this search. Search again.'], 404);
        }
        $bookRequest = $search['request_id'] ? NovelRequest::find($search['request_id']) : null;
        $novel = $search['novel_id'] ? Novel::find($search['novel_id']) : null;
        // Its request may have been dated since the search (Release date, the daily lookup).
        if (($held = WantedList::heldRequestFor($bookRequest, $novel, (string) $search['kind'])) !== null) {
            return self::notOutYet($held);
        }

        try {
            $grab = $grabber->grab($result, $search['kind'], $bookRequest, $novel, $reader->user());
        } catch (DownloadFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['grab' => $grab->present()], 201);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['grab' => DownloadGrab::findOrFail($id)->present()]);
    }

    /** Mark failed & search again: blocklisted, its wanted item searched (the client keeps its copy; a torrent seeds on). */
    public function fail(int $id): RedirectResponse
    {
        $grab = DownloadGrab::findOrFail($id);
        if (!in_array($grab->status, [...DownloadGrab::ACTIVE, DownloadGrab::STATUS_COMPLETED], true)) {
            return back()->with('error', 'Only a download still under way or waiting to be imported can be marked failed.');
        }
        $grab->fail('Marked failed by the owner.');

        return back()->with('success', "“{$grab->title}” is marked failed and blocklisted" . (WantedList::forGrab($grab)?->monitored ? '; searching again.' : '.'));
    }

    /**
     * Dismiss: a failure off "Failed this week" (it stays in the History and
     * its release stays blocklisted). A grab that is not failed, or was
     * dismissed already, is left as it is.
     */
    public function dismiss(int $id, SettledFailures $failures): RedirectResponse
    {
        $dismissed = $failures->dismiss(DownloadGrab::findOrFail($id));

        $back = redirect()->route('downloads.index', ['tab' => 'attention']);

        return $dismissed ? $back->with('success', 'Dismissed.') : $back;
    }

    /** Dismiss all: every failure in "Failed this week", not only those shown. */
    public function dismissFailed(SettledFailures $failures): RedirectResponse
    {
        $count = $failures->dismissAll();
        $back = redirect()->route('downloads.index', ['tab' => 'attention']);

        return $count > 0
            ? $back->with('success', "Dismissed {$count} failed " . \Illuminate\Support\Str::plural('download', $count) . '.')
            : $back;
    }

    /** Take a finished download into a chosen wanted request (ebook) or book (audiobook). */
    public function import(int $id, Request $request, BookDownloads $books): RedirectResponse
    {
        $grab = DownloadGrab::findOrFail($id);
        $data = $request->validate(['request_id' => ['nullable', 'integer'], 'novel_id' => ['nullable', 'integer']]);
        if ((string) $grab->completed_path === '' || !in_array($grab->status, [DownloadGrab::STATUS_COMPLETED, DownloadGrab::STATUS_FAILED], true)) {
            return back()->with('error', 'Only a finished download (or one whose import failed) can be imported by hand.');
        }

        if ($grab->kind === DownloadGrab::KIND_EBOOK) {
            $target = !empty($data['request_id']) ? NovelRequest::find((int) $data['request_id']) : null;
            if (!empty($data['request_id']) && ($target === null || !$target->isPending() || !$target->isWantedBook())) {
                return back()->with('error', 'That request is not a wanted book waiting for its ePub.');
            }
            $grab->forceFill(['novel_request_id' => $target?->id, 'status' => DownloadGrab::STATUS_COMPLETED, 'completed_at' => now(), 'error' => null])->save();
            $status = $books->import($grab);
            $grab->refresh();

            return back()->with($status === DownloadGrab::STATUS_FAILED ? 'error' : 'success', Downloads::statusLine($grab));
        }

        if ($grab->kind === DownloadGrab::KIND_COMIC) {
            $series = !empty($data['novel_id']) ? Novel::find((int) $data['novel_id']) : null;
            if (!empty($data['novel_id']) && ($series === null || !$series->isComic())) {
                return back()->with('error', 'That is not a comic series of the library.');
            }
            $target = !empty($data['request_id']) ? NovelRequest::find((int) $data['request_id']) : null;
            if (!empty($data['request_id']) && ($target === null || !$target->isPending() || !$target->isComic())) {
                return back()->with('error', 'That request is not a comic waiting to arrive.');
            }
            $grab->forceFill(['novel_id' => $series?->id, 'novel_request_id' => $target?->id ?? $grab->novel_request_id, 'status' => DownloadGrab::STATUS_COMPLETED, 'completed_at' => now(), 'error' => null])->save();
            \App\Jobs\ScanComics::dispatch();

            return back()->with('success', "“{$grab->title}” is imported by the next comics scan (queued now)" . ($series ? " into “{$series->name}”." : '.'));
        }

        $novel = !empty($data['novel_id']) ? Novel::find((int) $data['novel_id']) : null;
        if (!empty($data['novel_id']) && ($novel === null || !$novel->isBook())) {
            return back()->with('error', 'That is not a book of the library.');
        }
        $grab->forceFill(['novel_id' => $novel?->id, 'status' => DownloadGrab::STATUS_COMPLETED, 'completed_at' => now(), 'error' => null])->save();
        \App\Jobs\ScanAudiobooks::dispatch();

        return back()->with('success', "“{$grab->title}” is imported by the next audiobooks scan (queued now)" . ($novel ? " as the audiobook of “{$novel->name}”." : '.'));
    }

    public function poll(DownloadPoller $poller): RedirectResponse
    {
        $counts = $poller->poll();
        if ($counts['busy']) {
            return back()->with('error', 'A check is already running. Try again in a moment.');
        }
        $message = "Checked {$counts['checked']}: {$counts['completed']} finished, {$counts['imported']} imported, {$counts['failed']} failed.";

        return back()->with($counts['problems'] === [] ? 'success' : 'error', $message . ($counts['problems'] !== [] ? ' ' . implode(' ', $counts['problems']) : ''));
    }

    /**
     * The owner's "Search now". A row whose request is not out yet is held
     * as an automatic search is (WantedSearcher's 'unreleased': nothing is
     * searched, no budget spent, its release day looked up first when it
     * never was): the answer says the day and how to change it, as
     * information (session 'info'), not an error.
     */
    public function wantedSearch(int $id, WantedSearcher $searcher): RedirectResponse
    {
        $result = $searcher->search(DownloadWanted::findOrFail($id), false);

        return back()->with(match ($result['status']) {
            'grabbed', 'needs_choice', 'nothing' => 'success',
            'unreleased' => 'info',
            default => 'error',
        }, $result['message']);
    }

    public function wantedUnmonitor(int $id, WantedList $list): RedirectResponse
    {
        $row = DownloadWanted::findOrFail($id);
        $title = $row->title();
        $list->unmonitor($row);

        return back()->with('success', "“{$title}” is no longer searched for automatically.");
    }

    public function wantedMonitor(int $id, WantedList $list): RedirectResponse
    {
        $row = DownloadWanted::findOrFail($id);
        $list->monitor($row);

        return back()->with('success', "“{$row->title()}” is searched for automatically again.");
    }

    public function blocklistDestroy(int $id, WantedList $list): RedirectResponse
    {
        $block = DownloadBlock::findOrFail($id);
        $block->delete();
        $grab = $block->grab_id ? DownloadGrab::find($block->grab_id) : null;
        $row = $grab !== null ? WantedList::forGrab($grab) : null;
        if ($row !== null && $row->monitored) {
            $list->searchSoon($row);
        }

        return back()->with('success', "“{$block->title}” is off the blocklist" . ($row !== null && $row->monitored ? '; its book is searched again.' : '.'));
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'auto_search' => ['nullable', 'boolean'],
            'auto_grab' => ['nullable', 'boolean'],
            'auto_approve' => ['nullable', 'boolean'],
            'min_seeders' => ['required', 'integer', 'min:0', 'max:1000'],
            'prefer_protocol' => ['required', 'in:usenet,torrent'],
            'searches_per_day' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);
        foreach (['auto_search', 'auto_grab', 'auto_approve'] as $switch) {
            Setting::put('downloads.' . $switch, !empty($data[$switch]) ? '1' : '0');
        }
        foreach (['min_seeders', 'prefer_protocol', 'searches_per_day'] as $key) {
            Setting::put('downloads.' . $key, (string) $data[$key]);
        }

        return redirect()->route('downloads.index', ['tab' => 'settings'])->with('success', 'Download settings saved.');
    }

    /** The owner's "Want the audiobook" switch on a book's page (want=1 on, 0 off). */
    public function audiobookMonitor(int $id, Request $request, WantedList $list): RedirectResponse
    {
        $novel = Novel::findOrFail($id);
        $want = $request->boolean('want', true);
        if (!$want) {
            if (($row = WantedList::audiobookFor($id)) !== null) {
                $list->unmonitor($row);
            }

            return back()->with('success', 'Novarr no longer looks for this book\'s audiobook.');
        }
        try {
            $list->monitorAudiobook($novel);
        } catch (DownloadFailed $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', Downloads::enabled()
            ? 'Novarr looks for this book\'s audiobook now, and again later until it finds one.'
            : 'Wanted. Novarr will look for it once Prowlarr is set up.');
    }

    /**
     * A reader's "Ask for the audiobook" (askForAudiobook()): back with
     * success (asked, or joined the request already made) or the error.
     */
    public function audiobookAsk(int $id, CurrentReader $reader, WantedList $list, AdminAlert $alert): RedirectResponse
    {
        $asked = self::askForAudiobook(Novel::findOrFail($id), $reader, $list, $alert);

        return $asked['error'] !== null
            ? back()->with('error', $asked['error'])
            : back()->with('success', $asked['joined']
                ? 'Someone has asked for this audiobook already: you joined their request, and you will be told when it is here.'
                : 'Asked for. You will find the audiobook on this page once it is here, and you will be told.');
    }

    /**
     * POST /api/v1/novels/{id}/audiobook/ask — the apps' "Ask for the
     * audiobook": the same as the web button. 200 {asked: true, message}
     * (also when the reader joined a request already made: the message says
     * so), 422 {message, code: "cannot_ask"} when it cannot be asked for
     * (not a book, already has one, no audiobook of it exists, already
     * asked for by the reader, too many pending requests…: the message says
     * which).
     */
    public function audiobookAskApi(int $id, CurrentReader $reader, WantedList $list, AdminAlert $alert): \Illuminate\Http\JsonResponse
    {
        $novel = Novel::find($id);
        if ($novel === null) {
            return response()->json(['message' => 'This series is not in the library.'], 404);
        }
        $asked = self::askForAudiobook($novel, $reader, $list, $alert);

        return $asked['error'] !== null
            ? response()->json(['message' => $asked['error'], 'code' => 'cannot_ask'], 422)
            : response()->json(['asked' => true, 'message' => $asked['joined']
                ? 'Someone has asked for this audiobook already: you joined their request. You will be told when it is here.'
                : 'Asked for. The audiobook shows up on this book once it is here.']);
    }

    /**
     * "Ask for the audiobook" on a book's page. A reader (not the admin):
     * an audiobook request for that book (Requests::createAudiobookForBook():
     * bound to the book on the wanted list, joined when someone else asked
     * already, refused as any request is); the owner hears of it through the
     * request's own "new request" notification and the reader is told once
     * the audiobook is here, as for any audiobook request. With requests
     * switched off (novarr.requests.enabled), the book's own want as before:
     * a wanted row with requested_by and an alert to the owner. The admin:
     * the book's own want (as "Want the audiobook").
     *
     * @return array{error: ?string, joined: bool}  error: why it cannot be asked for, else null
     */
    private static function askForAudiobook(Novel $novel, CurrentReader $reader, WantedList $list, AdminAlert $alert): array
    {
        if (Gate::denies('admin') && Requests::audiobookRequestsEnabled()) {
            try {
                $made = app(Requests::class)->createAudiobookForBook($reader->user(), $novel);
            } catch (RequestRefused $e) {
                return ['error' => $e->getMessage(), 'joined' => false];
            }

            return ['error' => null, 'joined' => $made['joined']];
        }

        $before = WantedList::audiobookFor((int) $novel->id);
        try {
            $list->monitorAudiobook($novel, $reader->user());
        } catch (DownloadFailed $e) {
            return ['error' => $e->getMessage(), 'joined' => false];
        }
        if (Gate::denies('admin') && ($before === null || $before->requested_by === null)) {
            $who = RequestNotifier::nameOf($reader->user());
            $alert->send(
                "Audiobook asked for: {$novel->name}",
                "{$who} asked for the audiobook of \u{201C}{$novel->name}\u{201D}." . (Downloads::enabled() ? ' Novarr is looking for it.' : ''),
                RequestNotifier::adminBase() . route('downloads.index', ['tab' => 'wanted'], false),
                [
                    'eyebrow' => 'Audiobooks',
                    'heading' => 'Audiobook asked for',
                    'intro' => "{$who} asked for the audiobook of \u{201C}{$novel->name}\u{201D}." . (Downloads::enabled()
                        ? ' Novarr is looking for it now, and again later until it finds one.'
                        : ' It is on the wanted list; Novarr looks for it once Prowlarr is set up.'),
                    'cover' => \App\Mail\AdminAlertMail::coverOf($novel),
                    'title' => (string) $novel->name,
                    'title_url' => RequestNotifier::adminBase() . route('novels.show', $novel->id, false),
                    'meta' => implode(' · ', array_filter(['Audiobook', (string) $novel->author])),
                    'chip' => 'Wanted',
                    'button' => 'Open Downloads',
                ],
            );
        }

        return ['error' => null, 'joined' => false];
    }

    /**
     * 409 {message, code: "not_out_yet", request_id, release_date}: the
     * owner's search or grab is for a request not out yet (Coming soon:
     * WantedList::heldRequestFor()). Nothing is searched or grabbed before
     * its day; the message says the day and that Release date on the
     * Requests page changes it.
     */
    private static function notOutYet(NovelRequest $request): JsonResponse
    {
        return (new RequestRefused(409, WantedList::notOutYetMessage($request), 'not_out_yet', [
            'request_id' => (int) $request->id,
            'release_date' => $request->release_date?->toDateString(),
        ]))->toResponse();
    }

    /** @return array{0: ?NovelRequest, 1: ?Novel} */
    private function target(array $data): array
    {
        $bookRequest = !empty($data['request_id']) ? NovelRequest::find((int) $data['request_id']) : null;
        $novel = !empty($data['novel_id']) ? Novel::find((int) $data['novel_id']) : null;

        return [$bookRequest, $novel];
    }

    /**
     * What needs the owner (the "Needs you" tab, Sonarr's warnings and
     * manual import): audiobooks a download could not be matched to a book,
     * downloaded or uploaded books waiting for review, searches that found
     * results but none clear enough to take by itself (nothing downloaded
     * yet, and the page says so), failed downloads of
     * the last week, and finished downloads not imported after 30 minutes.
     *
     * @return array<string, \Illuminate\Support\Collection>
     */
    public static function attention(): array
    {
        $grabbedRequests = DownloadGrab::whereNotNull('novel_request_id')->pluck('novel_request_id')->unique()->all();

        return [
            // Audiobooks readers uploaded, checked and waiting (App\Audiobooks\AudiobookUploads).
            'uploads' => \App\AudiobookUpload::with('user')->where('status', \App\AudiobookUpload::STATUS_PENDING)->orderBy('id')->limit(50)->get(),
            // With the ebook request each waits on ("ebook asked for"), in one query.
            'unmatched' => \App\Audiobook::with('bookRequest')->where('status', \App\Audiobook::STATUS_UNMATCHED)->orderByDesc('id')->limit(50)->get(),
            'review' => self::booksToCheck()
                ->orderBy('id')->limit(50)->get()
                ->each(fn($r) => $r->setAttribute('from_download', in_array((int) $r->id, array_map('intval', $grabbedRequests), true))),
            'choice' => DownloadWanted::with(['request.requester', 'novel', 'requester'])->where('monitored', true)->where('needs_choice', true)->orderBy('id')->get(),
            // Not those settled or dismissed (SettledFailures::open(), as attentionTotal()).
            'failed' => SettledFailures::open()->with(['request', 'novel'])->orderByDesc('updated_at')->limit(30)->get(),
            'stuck' => DownloadGrab::with(['request', 'novel'])->where('status', DownloadGrab::STATUS_COMPLETED)
                ->where('updated_at', '<', now()->subMinutes(30))->orderBy('id')->get(),
        ];
    }

    /**
     * attentionCount(attention()) in one query (the nav badge, layouts.app):
     * the same six lists, counted, each capped as attention() caps it.
     */
    public static function attentionTotal(): int
    {
        return array_sum(self::attentionCounts());
    }

    /** attentionTotal() per list, keyed as attention() (review: Manage › Books to check), one query. */
    public static function attentionCounts(): array
    {
        $parts = [
            'uploads' => [\App\AudiobookUpload::where('status', \App\AudiobookUpload::STATUS_PENDING), 50],
            'unmatched' => [\App\Audiobook::where('status', \App\Audiobook::STATUS_UNMATCHED), 50],
            'review' => [self::booksToCheck(), 50],
            'choice' => [DownloadWanted::where('monitored', true)->where('needs_choice', true), null],
            'failed' => [SettledFailures::open(), 30],
            'stuck' => [DownloadGrab::where('status', DownloadGrab::STATUS_COMPLETED)->where('updated_at', '<', now()->subMinutes(30)), null],
        ];
        $row = \Illuminate\Support\Facades\DB::query();
        foreach ($parts as $key => [$query, $cap]) {
            $row->selectSub($query->toBase()->selectRaw('count(*)'), $key);
        }
        $row = (array) $row->first();

        return array_map(fn($key) => $parts[$key][1] === null ? (int) $row[$key] : min((int) $row[$key], $parts[$key][1]), array_combine(array_keys($parts), array_keys($parts)));
    }

    /** Uploaded and downloaded books waiting for the owner's check (Needs you, Manage › Books to check). */
    public static function booksToCheck(): \Illuminate\Database\Eloquent\Builder
    {
        return \App\NovelRequest::where('medium', \App\Novel::MEDIUM_BOOK)
            ->where('status', \App\NovelRequest::STATUS_PENDING)->whereNotNull('upload_path');
    }

    public static function attentionCount(array $attention): int
    {
        return array_sum(array_map(fn($c) => $c->count(), $attention));
    }

    /**
     * Novarr's torrents as Transmission sees them now (the Seeding tab):
     * ratio, uploaded, seeding time, peers, and whether they seed without
     * limit. Null entries for torrents Transmission no longer has.
     *
     * @return array{rows: list<array>, error: ?string}
     */
    public static function seeding(): array
    {
        $grabs = DownloadGrab::with(['request', 'novel'])->where('protocol', DownloadGrab::TORRENT)
            ->whereNotNull('client_ref')->orderByDesc('id')->limit(200)->get();
        $live = [];
        $error = null;
        if ($grabs->isNotEmpty() && Downloads::transmissionConfigured()) {
            try {
                $live = app(\App\Downloads\Transmission::class)->torrents($grabs->pluck('client_ref')->all());
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        $rows = $grabs->map(fn(DownloadGrab $g) => ['grab' => $g, 'torrent' => $live[strtolower((string) $g->client_ref)] ?? null])->all();

        return ['rows' => $rows, 'error' => $error];
    }

    /** Make Novarr's torrents seed without limit (the Seeding tab's button). */
    public function seedForever(\App\Downloads\Transmission $transmission)
    {
        $hashes = DownloadGrab::where('protocol', DownloadGrab::TORRENT)->whereNotNull('client_ref')->pluck('client_ref')->all();
        $transmission->seedForever($hashes);

        return redirect()->route('downloads.index', ['tab' => 'seeding'])->with('success', 'Novarr’s torrents now seed without a ratio or idle limit.');
    }
}
