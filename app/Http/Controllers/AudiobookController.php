<?php

namespace App\Http\Controllers;

use App\Audiobook;
use App\Audiobooks\AudiobookDuplicates;
use App\Audiobooks\AudiobookEnricher;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use App\Audiobooks\AudiobookRemoval;
use App\Audiobooks\ListeningProgress;
use App\Audiobooks\RemovalRefused;
use App\Http\Controllers\Api\V1\AudiobookController as ApiAudiobooks;
use App\Http\Controllers\Api\V1\AudiobookPresenter;
use App\Jobs\ScanAudiobooks;
use App\Support\CurrentReader;
use Illuminate\Http\Request;

/**
 * The audiobooks' web pages:
 *
 *   /audiobooks           every reader: the shelf (Continue listening, then
 *                         every audiobook: books' and standalone ones)
 *   /audiobooks/{id}      every reader: the player (resources/js/audiobook-
 *                         player.js); it saves through /api/v1/audiobooks…
 *   /audiobooks/manage    the owner: "Scan now" and totals, then three tabs:
 *                         Inbox (waiting, failed + Retry, and Duplicate
 *                         copies with "Remove this copy"), Asked for (the
 *                         audiobook requests waiting, "mark ready" for one the
 *                         library has) and Find a download (?request= for
 *                         one of them); ?for= is only the match panel of one
 *                         audiobook (a book search to match it, or leave it
 *                         standalone; a book that has audiobooks takes
 *                         another as a part of it; the collections it is
 *                         probably a part of, AudiobookMatcher::suggestions();
 *                         "Ask for the ebook" when the library has no book
 *                         for it, askEbook())
 */
class AudiobookController extends Controller
{
    public const SHELF_PAGE = 60;

    public function __construct(private ListeningProgress $progress)
    {
    }

    /**
     * The shelf (App\Audiobooks\AudiobookShelf): ?q= search, ?filter= chip,
     * the Filters sheet's ?genre[]=, ?fiction=, ?narrator= and ?length=,
     * ?sort= and ?view=grid|table (both remembered in the session when
     * given explicitly), ?page=.
     */
    public function index(Request $request, \App\Audiobooks\AudiobookShelf $shelf)
    {
        $userId = app(CurrentReader::class)->id();
        $owner = \Illuminate\Support\Facades\Gate::allows('admin');
        $page = max(1, (int) $request->query('page', 1));
        // A query parameter as a string (an array in the URL reads as none).
        $param = fn(string $key) => is_string($v = $request->query($key)) ? $v : '';

        // Sort and view: an explicit query wins and is remembered, else the remembered one.
        $sort = $param('sort');
        if (!array_key_exists($sort, \App\Audiobooks\AudiobookShelf::SORTS)) {
            $sort = (string) session('audiobooks_sort', \App\Audiobooks\AudiobookShelf::DEFAULT_SORT);
            $sort = array_key_exists($sort, \App\Audiobooks\AudiobookShelf::SORTS) ? $sort : \App\Audiobooks\AudiobookShelf::DEFAULT_SORT;
        }
        session(['audiobooks_sort' => $sort]);
        $view = $param('view');
        if (!in_array($view, ['grid', 'table'], true)) {
            $view = session('audiobooks_view') === 'table' ? 'table' : 'grid';
        }
        session(['audiobooks_view' => $view]);

        $listed = $shelf->list($userId, [
            'q' => $param('q'),
            'filter' => $param('filter'),
            'sort' => $sort,
            'genre' => $request->query('genre'),
            'fiction' => $param('fiction'),
            'narrator' => $param('narrator'),
            'length' => $param('length'),
        ], $owner);
        // A series of two or more is one tile / row, except while searching or filtering.
        $paged = \App\Audiobooks\AudiobookShelf::page($listed, $page, self::SHELF_PAGE, \App\Audiobooks\AudiobookShelf::entries($listed));
        $plain = $listed['q'] === '' && $listed['filter'] === 'all' && $listed['filters'] === [];

        return view('audiobooks.index', [
            'audiobooks' => $paged['audiobooks'],
            'progress' => $listed['progress'],
            'continue' => $plain && $page === 1 ? ApiAudiobooks::continueShelf($this->progress, $userId) : [],
            'q' => $listed['q'],
            'filter' => $listed['filter'],
            // The Filters sheet: the choices in effect, and what it offers.
            'filters' => $listed['filters'],
            'offers' => $listed['offers'],
            'sort' => $listed['sort'],
            'view' => $view,
            'counts' => $listed['counts'],
            'page' => $page,
            'has_more' => $paged['has_more'],
            'shown' => $paged['total'],
            'total' => $listed['library'],
            'nobook' => $listed['nobook'],
            'unmatched' => $listed['unmatched'],
            'parts' => AudiobookLibrary::novelParts(),
            'isOwner' => $owner,
        ]);
    }

    public function show(int $id)
    {
        $audiobook = ApiAudiobooks::find($id);
        $userId = app(CurrentReader::class)->id();
        $detail = AudiobookPresenter::detail($audiobook, $this->progress->get($userId, $id), ApiAudiobooks::bookmarks($userId, $id));
        // The book it is an audiobook of (a deleted book reads as none), and how many it has.
        $book = $detail['novel_id'] !== null ? $audiobook->novel : null;

        return view('audiobooks.show', [
            'audiobook' => $audiobook,
            'detail' => $detail,
            'book' => $book,
            'bookParts' => $book !== null ? count(AudiobookLibrary::novelParts()[(int) $book->id] ?? []) : 0,
            'seriesLabel' => \App\Books\BookSeries::label(...array_values($audiobook->effectiveSeries())),
            'seriesName' => $audiobook->effectiveSeries()['series'],
            // The owner's Remove: a duplicate copy is removed from Manage's Duplicate copies instead.
            'duplicateGroup' => \Illuminate\Support\Facades\Gate::allows('admin') ? app(AudiobookDuplicates::class)->groupOf($audiobook) : null,
        ]);
    }

    /** The tabs of Manage audiobooks, in order; the first is the default (no ?tab=). */
    public const MANAGE_TABS = ['inbox', 'asked', 'find'];

    /**
     * Manage audiobooks. Tabs (as the Requests page: ?tab=, the first the
     * default): Inbox (waiting and failed entries; the seeding ones folded
     * away), Asked for (pending audiobook requests, each with the library's
     * audiobook it already is, Requests::libraryAudiobooksFor()) and, with
     * downloads on, Find a download (?request= points it at a request and
     * opens it). ?for= shows only the match panel for one audiobook.
     */
    public function manage(Request $request, AudiobookInbox $inbox, AudiobookMatcher $matcher, \App\Services\Requests\Requests $requests)
    {
        $status = $inbox->status();
        $q = trim((string) $request->query('q', ''));
        $for = (int) $request->query('for', 0);

        // The book search for one audiobook (?for=&q=), prefilled with its cleaned title: alone on the page.
        $searchFor = $for > 0 ? Audiobook::find($for) : null;
        $page = [
            'status' => $status,
            'searchFor' => $searchFor,
            'totals' => [
                'count' => Audiobook::count(),
                'matched' => Audiobook::whereNotNull('novel_id')->count(),
                'duration_ms' => (int) Audiobook::sum('duration_ms'),
                'size_bytes' => (int) Audiobook::sum('size_bytes'),
            ],
            'root' => AudiobookLibrary::root(),
        ];
        if ($searchFor !== null) {
            if ($q === '') {
                $q = AudiobookMatcher::cleanTitle((string) $searchFor->title);
            }
            // The Author box: what the owner left in it (also empty: the title alone), else the audiobook's own.
            $author = $request->has('author') ? trim((string) $request->query('author', '')) : trim((string) $searchFor->author);
            // Full matches, else the closest (exact false: the page says so).
            $search = AudiobookMatcher::searchBooksDetailed($q, 20, $author);
            // The ebook asked for it ("Ask for the ebook"), while that request still waits.
            $bound = $searchFor->novel_id === null && $searchFor->book_request_id !== null ? $searchFor->bookRequest : null;

            return view('audiobooks.manage', $page + [
                'q' => $q,
                'qAuthor' => $author,
                'results' => $search['books'],
                'closest' => !$search['exact'] && $search['books']->isNotEmpty(),
                'askedEbook' => $bound !== null && $bound->isPending() ? $bound : null,
                // Each book's audiobooks in listening order (the cached map: no query per row).
                'parts' => AudiobookLibrary::novelParts(),
                // The collections it is probably a part of (AudiobookMatcher::suggestions()).
                'searchSuggestions' => $matcher->suggestions($searchFor),
            ]);
        }

        // Audiobook requests waiting to arrive, and the library's audiobook each already is.
        $waiting = \App\NovelRequest::where('medium', \App\NovelRequest::MEDIUM_AUDIOBOOK)->where('status', \App\NovelRequest::STATUS_PENDING)->orderBy('id')->limit(50)->get();
        // ?request= points the download search at one.
        $wanted = (int) $request->query('request', 0);
        $requestFor = $wanted > 0 ? \App\NovelRequest::where('medium', \App\NovelRequest::MEDIUM_AUDIOBOOK)->where('status', \App\NovelRequest::STATUS_PENDING)->find($wanted) : null;
        $requestRow = $requestFor !== null ? \App\DownloadWanted::where('kind', \App\DownloadGrab::KIND_AUDIOBOOK)->where('novel_request_id', $requestFor->id)->first() : null;

        // The inbox: what waits (with what happens next), what failed, and the
        // torrents still seeding after their import (folded away: nothing to do).
        $nextScanIn = self::nextScanIn($status['last_scan']);
        $pending = [];
        $seeding = [];
        foreach ($status['pending'] as $entry) {
            if ($entry['state'] === \App\Downloads\AudiobookGrabs::SEEDING) {
                $seeding[] = $entry;
                continue;
            }
            $entry['next'] = AudiobookInbox::nextStep($entry['state'], (int) $entry['stable_seconds'], (int) $status['settle_seconds'], $nextScanIn);
            $pending[] = $entry;
        }

        $downloads = \App\Downloads\Downloads::enabled();
        // Copies of one audiobook held twice (AudiobookDuplicates), with where each came from.
        $duplicates = app(AudiobookDuplicates::class)->groups();

        return view('audiobooks.manage', $page + [
            'tab' => self::manageTab($request->query('tab'), $requestFor !== null || $wanted > 0, $downloads),
            'downloads' => $downloads,
            'pending' => $pending,
            'seeding' => $seeding,
            'waiting' => $waiting,
            'inLibrary' => $requests->libraryAudiobooksFor($waiting),
            'requestFor' => $requestFor,
            'requestBookId' => $requestRow?->novel_id,
            // The audiobooks waiting for the owner to say which book they are (the shelf's "No book").
            'unmatchedCount' => Audiobook::where('status', Audiobook::STATUS_UNMATCHED)->count(),
            'duplicates' => $duplicates,
            'duplicateDetails' => AudiobookDuplicates::details(array_merge([], ...$duplicates)),
        ]);
    }

    /**
     * The tab painted: ?tab= when it is one of MANAGE_TABS (find only with
     * downloads on); a ?request= (a row's "Choose") opens find; else inbox.
     */
    public static function manageTab(mixed $asked, bool $forRequest, bool $downloads): string
    {
        if ($forRequest && $downloads) {
            return 'find';
        }
        if (is_string($asked) && in_array($asked, self::MANAGE_TABS, true) && ($asked !== 'find' || $downloads)) {
            return $asked;
        }

        return 'inbox';
    }

    /**
     * Seconds until the next scheduled scan (AudiobookInbox::secondsToNextScan()),
     * or null when the schedule does not seem to run: no scan yet, or none
     * for three periods (then "the next scan" has no time to promise).
     */
    private static function nextScanIn(?array $lastScan): ?int
    {
        $at = $lastScan['at'] ?? null;
        if (!is_string($at) || $at === '') {
            return null;
        }
        try {
            $last = \Carbon\Carbon::parse($at);
        } catch (\Throwable) {
            return null;
        }
        if ($last->lt(now()->subMinutes(AudiobookInbox::SCAN_EVERY_MINUTES * 3))) {
            return null;
        }

        return AudiobookInbox::secondsToNextScan();
    }

    /**
     * "It's in the library: mark ready" (the Asked for tab): the request is
     * approved with that audiobook and its readers are told at once, as when
     * it arrives (Requests::approve() with audiobook_id, audiobookArrived()).
     */
    public function requestReady(Request $request, \App\Services\Requests\Requests $requests, CurrentReader $reader, int $id)
    {
        $data = $request->validate(['audiobook_id' => 'required|integer|min:1']);
        $back = redirect()->route('audiobooks.manage', ['tab' => 'asked']);
        $wanted = \App\NovelRequest::where('medium', \App\NovelRequest::MEDIUM_AUDIOBOOK)->find($id);
        if ($wanted === null) {
            return $back->with('error', 'That request is no longer there.');
        }

        try {
            $requests->approve($wanted, $reader->user(), ['audiobook_id' => (int) $data['audiobook_id']]);
        } catch (\App\Services\Requests\RequestRefused $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('success', "“{$wanted->title}” is ready: its readers have been told.");
    }

    public function scan()
    {
        ScanAudiobooks::dispatch();

        return redirect()->route('audiobooks.manage')
            ->with('success', 'Scan queued: settled entries are imported within a minute or two. Refresh this page to see them.');
    }

    public function retry(Request $request, AudiobookInbox $inbox)
    {
        $name = (string) $request->validate(['name' => 'required|string|max:255'])['name'];
        if (($error = $inbox->retry($name)) !== null) {
            return redirect()->route('audiobooks.manage')->with('error', $error);
        }

        return redirect()->route('audiobooks.manage')->with('success', "“{$name}” is back in the inbox: the next scan tries it again.");
    }

    /** "Delete" on a Not imported entry: gone for good, its reason too. */
    public function discard(Request $request, AudiobookInbox $inbox)
    {
        $name = (string) $request->validate(['name' => 'required|string|max:255'])['name'];
        if (($error = $inbox->discard($name)) !== null) {
            return redirect()->route('audiobooks.manage')->with('error', $error);
        }

        return redirect()->route('audiobooks.manage')->with('success', "“{$name}” was deleted from the failed folder.");
    }

    /**
     * "Look up on Audible": fill what the files leave out (AudiobookEnricher);
     * cover=1 takes Audible's cover even when it has one. Then it is named
     * the library's way (AudiobookNaming; the flash says when renamed). An
     * unmatched one Audible finds is matched again with Audible's title and
     * author too.
     */
    public function lookup(Request $request, AudiobookEnricher $enricher, AudiobookMatcher $matcher, int $id)
    {
        $audiobook = Audiobook::findOrFail($id);
        $data = $request->validate(['cover' => 'sometimes|boolean', 'return' => 'nullable|string|max:20']);
        // From the match panel (return=match, or shelf when it was opened from the shelf): back to it.
        $back = fn() => match ($data['return'] ?? null) {
            'match' => redirect()->to(route('audiobooks.manage', ['for' => $id]) . '#matchPanel'),
            'shelf' => redirect()->to(route('audiobooks.manage', ['for' => $id, 'return' => 'shelf']) . '#matchPanel'),
            default => redirect()->route('audiobooks.manage'),
        };
        if (AudiobookEnricher::sources() === []) {
            return $back()->with('error', 'No audiobook catalogue is switched on (NOVARR_AUDIOBOOK_SOURCES).');
        }
        $result = $enricher->enrich($audiobook, ['cover' => !empty($data['cover'])]);
        // Then named the library's way, with the series Audible may have given (AudiobookNaming).
        $before = (string) $audiobook->title;
        $renamed = in_array('title', app(\App\Audiobooks\AudiobookNaming::class)->apply($audiobook), true);
        \App\Console\Commands\EnrichAudiobooksCommand::rematch($matcher, $audiobook, $result);

        if (!$result['asked']) {
            $message = ['error', 'Audible could not be reached. Try again later.'];
        } elseif (!$result['matched'] && $result['how'] !== null) {
            // The book known, the files another recording (AudiobookEnricher's work fill).
            $message = ['success', "“{$before}” is another recording of a book Audible knows: "
                . ($result['changed'] === [] ? 'nothing was missing.' : implode(', ', $result['changed']) . ' filled in.')];
        } elseif (!$result['matched']) {
            $message = ['error', "“{$before}” was not found on Audible (title, author and length compared)."
                . (in_array('cover', $result['changed'], true) ? ' It has a cover from Apple Books now.' : '')];
        } else {
            $message = ['success', "“{$before}” is {$result['asin']} on Audible: "
                . ($result['changed'] === [] ? 'nothing was missing.' : implode(', ', array_diff($result['changed'], ['asin'])) . ' filled in.')];
        }
        if ($renamed) {
            $message[1] = rtrim($message[1], '.') . "; renamed to “{$audiobook->title}”.";
        }

        return $back()->with(...$message);
    }

    /**
     * The owner sets an audiobook's language (its page): one of
     * AudiobookLanguage::CHOICES, or "" for unknown. Stored as the owner's
     * (detection never changes it again); a foreign one re-opens what it
     * was wanted for, one in the library's language answers requests again
     * (App\Audiobooks\ForeignAudiobooks::setByOwner()).
     */
    public function language(Request $request, \App\Audiobooks\ForeignAudiobooks $foreign, int $id)
    {
        $audiobook = Audiobook::findOrFail($id);
        $data = $request->validate(['language' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Audiobooks\AudiobookLanguage::CHOICES)]]);
        $foreign->setByOwner($audiobook, $data['language'] ?? null);
        $name = \App\Audiobooks\AudiobookLanguage::name($audiobook->language);

        // audiobookManaged: the page opens its Manage section, where the language is.
        return redirect()->route('audiobooks.show', $id)->with('audiobookManaged', true)->with('success', match (true) {
            $name === null => "“{$audiobook->title}” is in an unknown language: it counts as the library's.",
            \App\Audiobooks\AudiobookLanguage::isForeign($audiobook) => "“{$audiobook->title}” is " . \App\Audiobooks\ForeignAudiobooks::note($audiobook) . '.',
            default => "“{$audiobook->title}” is in {$name}.",
        });
    }

    /**
     * Remove an audiobook from the library (App\Audiobooks\AudiobookRemoval):
     * keep= names the copy kept when it is a duplicate (Manage's Duplicate
     * copies: the listeners' places move to it; back to Manage), none for
     * the audiobook page's "Remove from the library" (back to the shelf).
     * The row is soft-deleted and its files deleted; the flash says what
     * happened.
     */
    public function remove(Request $request, AudiobookRemoval $removal, int $id)
    {
        $data = $request->validate(['keep' => 'nullable|integer|min:1']);
        $keepId = isset($data['keep']) ? (int) $data['keep'] : null;
        $back = $keepId !== null
            ? redirect()->to(route('audiobooks.manage') . '#duplicates')
            : redirect()->route('audiobooks.index');
        $audiobook = Audiobook::find($id);
        if ($audiobook === null) {
            return $back->with('error', 'That audiobook is no longer in the library.');
        }
        $keep = $keepId !== null ? Audiobook::find($keepId) : null;
        if ($keepId !== null && $keep === null) {
            return $back->with('error', 'The copy to keep is no longer in the library: nothing was removed.');
        }

        try {
            $report = $removal->remove($audiobook, $keep);
        } catch (RemovalRefused $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with($report['files_left'] !== null ? 'error' : 'success', AudiobookRemoval::message($report));
    }

    /**
     * "Ask for the ebook" on the match page of an audiobook without a book
     * (Requests::createBookForAudiobook()): a wanted-book request with the
     * title and author the owner left in the form, the audiobook waiting on
     * it (matched to its book when it arrives). Back to the match page.
     * When the library has that book already nothing is asked: the search
     * shows that book (q), for "It's this one".
     */
    public function askEbook(Request $request, \App\Services\Requests\Requests $requests, CurrentReader $reader, int $id)
    {
        $audiobook = Audiobook::findOrFail($id);
        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'author' => 'nullable|string|max:255',
            'return' => 'nullable|string|max:20',
        ]);
        // return=shelf: the match page was opened from the shelf, so it keeps that.
        $toShelf = ($data['return'] ?? null) === 'shelf';
        $back = fn(array $query = []) => $toShelf
            ? redirect()->to(route('audiobooks.manage', ['for' => $id, 'return' => 'shelf'] + $query) . '#matchPanel')
            : redirect()->route('audiobooks.manage', ['for' => $id] + $query);

        try {
            $made = $requests->createBookForAudiobook($reader->user(), $audiobook, $data['title'] ?? null, $data['author'] ?? null);
        } catch (\App\Services\Requests\RequestRefused $e) {
            $book = $e->errorCode === 'in_library' && !empty($e->extra['novel_id']) ? \App\Novel::find((int) $e->extra['novel_id']) : null;
            if ($book !== null) {
                // Its own title and author in the two boxes, so the search shows that book.
                return $back(['q' => (string) $book->name, 'author' => (string) $book->author])
                    ->with('error', self::inLibraryMessage((string) $book->name));
            }

            return $back()->with('error', $e->getMessage());
        }

        return $back()->with('success', self::askedEbookMessage((string) $made['request']->title, $made['joined']));
    }

    /** What "Ask for the ebook" says once asked (the web and the API). */
    public static function askedEbookMessage(string $title, bool $joined): string
    {
        return $joined
            ? "“{$title}” was already asked for. The audiobook is matched to it when it arrives."
            : "Asked for the ebook of “{$title}”. The audiobook is matched to it when it arrives.";
    }

    /** What "Ask for the ebook" says when the library has that book (the web and the API). */
    public static function inLibraryMessage(string $name): string
    {
        return "The library has “{$name}” already: if it is this audiobook's book, choose “It’s this one”.";
    }

    public function match(Request $request, AudiobookMatcher $matcher, \App\Services\Requests\Requests $requests, CurrentReader $reader, int $id)
    {
        $audiobook = Audiobook::findOrFail($id);
        $data = $request->validate([
            'novel_id' => 'nullable|integer|min:1',
            'standalone' => 'sometimes|boolean',
            'return' => 'nullable|string|max:20',
        ]);
        // return=shelf: opened from the shelf (/audiobooks), so go back there.
        $toShelf = ($data['return'] ?? null) === 'shelf';
        $back = fn() => $toShelf
            ? redirect()->to(route('audiobooks.manage', ['for' => $id, 'return' => 'shelf']) . '#matchPanel')
            : redirect()->route('audiobooks.manage', ['for' => $id]);
        $novelId = !empty($data['standalone']) ? null : (isset($data['novel_id']) ? (int) $data['novel_id'] : null);
        if ($novelId === null && empty($data['standalone'])) {
            return $back()->with('error', 'Choose a book, or leave it standalone.');
        }

        if (($error = $matcher->match($audiobook, $novelId)) !== null) {
            return $back()->with('error', $error);
        }
        // Linked to a book: its pending "Ask for the ebook" request is closed with it (never fails the match).
        $closed = $novelId !== null ? $requests->audiobookMatchedByHand($audiobook, $reader->user()) : null;
        $audiobook->refresh()->load('novel');
        $count = $novelId === null ? 0 : count(AudiobookLibrary::novelParts()[$novelId] ?? []);

        // Back to the shelf: its "No book" chip while any audiobook still has no book.
        $done = $toShelf
            ? redirect()->route('audiobooks.index', Audiobook::whereNull('novel_id')->exists() ? ['filter' => 'nobook'] : [])
            : redirect()->route('audiobooks.manage');

        return $done->with('success', match (true) {
            $novelId === null => "“{$audiobook->title}” is a standalone audiobook.",
            $count > 1 => "“{$audiobook->title}” is now one of the {$count} audiobooks of “{$audiobook->novel?->name}”.",
            default => "“{$audiobook->title}” is now the audiobook of “{$audiobook->novel?->name}”.",
        } . ($closed !== null ? ' The request for its ebook is closed.' : ''));
    }
}
