<?php

namespace App\Http\Controllers;

use App\Audiobook;
use App\Audiobooks\AudiobookEnricher;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use App\Audiobooks\ListeningProgress;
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
 *   /audiobooks/manage    the owner: the inbox (waiting, failed + Retry),
 *                         the unmatched ones with a book search to match
 *                         them (or leave them standalone; a book that has
 *                         audiobooks takes another as a part of it), the
 *                         collections they are probably a part of
 *                         (AudiobookMatcher::suggestions()), "Scan now", totals,
 *                         the audiobook requests waiting to arrive, and
 *                         (?request=) the download search for one of them
 */
class AudiobookController extends Controller
{
    public const SHELF_PAGE = 60;

    public function __construct(private ListeningProgress $progress)
    {
    }

    /**
     * The shelf (App\Audiobooks\AudiobookShelf): ?q= search, ?filter= chip,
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
        ], $owner);
        $paged = \App\Audiobooks\AudiobookShelf::page($listed, $page, self::SHELF_PAGE);
        $plain = $listed['q'] === '' && $listed['filter'] === 'all';

        return view('audiobooks.index', [
            'audiobooks' => $paged['audiobooks'],
            'progress' => $listed['progress'],
            'continue' => $plain && $page === 1 ? ApiAudiobooks::continueShelf($this->progress, $userId) : [],
            'q' => $listed['q'],
            'filter' => $listed['filter'],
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
            'seriesLabel' => \App\Books\BookSeries::label($audiobook->series, $audiobook->series_index),
        ]);
    }

    public function manage(Request $request, AudiobookInbox $inbox, AudiobookMatcher $matcher)
    {
        $status = $inbox->status();
        $q = trim((string) $request->query('q', ''));
        $for = (int) $request->query('for', 0);

        $unmatched = AudiobookPresenter::load(Audiobook::where('status', Audiobook::STATUS_UNMATCHED)->orderByDesc('added_at')->orderByDesc('id')->get());
        $recent = AudiobookPresenter::load(Audiobook::where('status', Audiobook::STATUS_READY)->orderByDesc('added_at')->orderByDesc('id')->limit(30)->get());

        // The book search for one audiobook (?for=&q=), prefilled with its cleaned title.
        $searchFor = $for > 0 ? Audiobook::find($for) : null;
        if ($searchFor !== null && $q === '') {
            $q = AudiobookMatcher::cleanTitle((string) $searchFor->title);
        }
        $results = $searchFor !== null ? AudiobookMatcher::searchBooks($q) : collect();
        // Each book's audiobooks in listening order (the cached map: no query per row).
        $parts = AudiobookLibrary::novelParts();

        // The collections each unmatched one is probably a part of (the first
        // for the list), and all of them for the one being matched.
        $suggested = [];
        foreach ($unmatched as $a) {
            if (trim((string) $a->series) !== '' && ($first = $matcher->suggestions($a, 1)->first()) !== null) {
                $suggested[(int) $a->id] = $first;
            }
        }
        $searchSuggestions = $searchFor !== null ? $matcher->suggestions($searchFor) : collect();

        // Audiobook requests waiting to arrive; ?request= points the download search at one.
        $waiting = \App\NovelRequest::where('medium', \App\NovelRequest::MEDIUM_AUDIOBOOK)->where('status', \App\NovelRequest::STATUS_PENDING)->orderBy('id')->limit(50)->get();
        $wanted = (int) $request->query('request', 0);
        $requestFor = $wanted > 0 ? \App\NovelRequest::where('medium', \App\NovelRequest::MEDIUM_AUDIOBOOK)->where('status', \App\NovelRequest::STATUS_PENDING)->find($wanted) : null;
        $requestRow = $requestFor !== null ? \App\DownloadWanted::where('kind', \App\DownloadGrab::KIND_AUDIOBOOK)->where('novel_request_id', $requestFor->id)->first() : null;

        return view('audiobooks.manage', [
            'status' => $status,
            'unmatched' => $unmatched,
            'recent' => $recent,
            'searchFor' => $searchFor,
            'q' => $q,
            'results' => $results,
            'parts' => $parts,
            'suggested' => $suggested,
            'searchSuggestions' => $searchSuggestions,
            'totals' => [
                'count' => Audiobook::count(),
                'matched' => Audiobook::whereNotNull('novel_id')->count(),
                'duration_ms' => (int) Audiobook::sum('duration_ms'),
                'size_bytes' => (int) Audiobook::sum('size_bytes'),
            ],
            'root' => AudiobookLibrary::root(),
            'waiting' => $waiting,
            'requestFor' => $requestFor,
            'requestBookId' => $requestRow?->novel_id,
        ]);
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
        $data = $request->validate(['cover' => 'sometimes|boolean']);
        if (AudiobookEnricher::sources() === []) {
            return redirect()->route('audiobooks.manage')->with('error', 'No audiobook catalogue is switched on (NOVARR_AUDIOBOOK_SOURCES).');
        }
        $result = $enricher->enrich($audiobook, ['cover' => !empty($data['cover'])]);
        // Then named the library's way, with the series Audible may have given (AudiobookNaming).
        $before = (string) $audiobook->title;
        $renamed = in_array('title', app(\App\Audiobooks\AudiobookNaming::class)->apply($audiobook), true);
        \App\Console\Commands\EnrichAudiobooksCommand::rematch($matcher, $audiobook, $result);

        if (!$result['asked']) {
            $message = ['error', 'Audible could not be reached. Try again later.'];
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

        return redirect()->route('audiobooks.manage')->with(...$message);
    }

    public function match(Request $request, AudiobookMatcher $matcher, int $id)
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
        });
    }
}
