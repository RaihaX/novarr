<?php

namespace App\Http\Controllers\Api\V1;

use App\Audiobook;
use App\AudiobookBookmark;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use App\Audiobooks\ListeningProgress;
use App\Http\Controllers\AudiobookController as WebAudiobookController;
use App\Http\Controllers\Controller;
use App\Jobs\ScanAudiobooks;
use App\Novel;
use App\Services\Requests\RequestRefused;
use App\Services\Requests\Requests;
use App\Support\CurrentReader;
use App\Support\ReadingClient;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The audiobooks API (see the audiobooks contract, v1): the list, one
 * audiobook with its parts / chapters / the reader's bookmarks, streaming a
 * part (HTTP Range), the reader's progress and bookmarks, and the owner's
 * inbox, match (with its book search and "Ask for the ebook") and "scan now".
 *
 * Every reader sees every audiobook that is not removed (status is only
 * informational); progress and bookmarks are each reader's own.
 */
class AudiobookController extends Controller
{
    public const PER_PAGE = 50;

    public const CONTINUE_LIMIT = 12;

    public function __construct(private ListeningProgress $progress)
    {
    }

    private static function readerId(): int
    {
        return app(CurrentReader::class)->id();
    }

    /**
     * GET /api/v1/audiobooks?page=&search=&status= — by title. search
     * matches the title, author, narrator, series, original_title and the
     * book's name and author.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:200',
            'status' => 'nullable|in:' . Audiobook::STATUS_READY . ',' . Audiobook::STATUS_UNMATCHED,
        ]);
        $page = (int) ($data['page'] ?? 1);
        $search = trim((string) ($data['search'] ?? ''));

        $rows = Audiobook::query()
            ->when($search !== '', function ($q) use ($search) {
                $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
                $q->where(fn($w) => $w->where('title', 'like', $like)
                    ->orWhere('author', 'like', $like)
                    ->orWhere('narrator', 'like', $like)
                    // The series, and the files' title before the library's naming.
                    ->orWhere('series', 'like', $like)
                    ->orWhere('original_title', 'like', $like)
                    ->orWhereHas('novel', fn($n) => $n->where('name', 'like', $like)->orWhere('author', 'like', $like)));
            })
            ->when(isset($data['status']), fn($q) => $q->where('status', $data['status']))
            ->orderBy('title')
            ->orderBy('id')
            ->offset(($page - 1) * self::PER_PAGE)
            ->limit(self::PER_PAGE + 1)
            ->get();

        $items = AudiobookPresenter::load($rows->take(self::PER_PAGE));
        $progress = $this->progress->forMany(static::readerId(), $items->pluck('id')->map(fn($id) => (int) $id)->all());

        return response()->json([
            'audiobooks' => $items->map(fn(Audiobook $a) => AudiobookPresenter::summary($a, $progress[(int) $a->id] ?? null))->values()->all(),
            'page' => $page,
            'has_more' => $rows->count() > self::PER_PAGE,
        ]);
    }

    /** GET /api/v1/audiobooks/continue — started and not finished, newest progress first (12). */
    public function continue(): JsonResponse
    {
        return response()->json(['audiobooks' => static::continueShelf($this->progress, static::readerId())]);
    }

    /** The Continue listening summaries for a reader (the API and Home). */
    public static function continueShelf(ListeningProgress $progress, int $userId, int $limit = self::CONTINUE_LIMIT): array
    {
        $ids = $progress->continueIds($userId, $limit);
        if ($ids === []) {
            return [];
        }
        $audiobooks = AudiobookPresenter::load(Audiobook::whereIn('id', $ids)->get())->keyBy('id');
        $rows = $progress->forMany($userId, $ids);

        $out = [];
        foreach ($ids as $id) {
            if ($audiobook = $audiobooks->get($id)) {
                $out[] = AudiobookPresenter::summary($audiobook, $rows[$id] ?? null);
            }
        }

        return $out;
    }

    /** GET /api/v1/audiobooks/{id} — the detail, with the reader's progress and bookmarks. */
    public function show(int $id): JsonResponse
    {
        $audiobook = AudiobookPresenter::load(static::find($id));
        $userId = static::readerId();

        return response()->json(['audiobook' => AudiobookPresenter::detail(
            $audiobook,
            $this->progress->get($userId, $id),
            static::bookmarks($userId, $id)
        )]);
    }

    /**
     * GET /api/v1/audiobooks/{id}/parts/{index} — the file as it is, with
     * HTTP Range (206), its Content-Type, Accept-Ranges and an ETag.
     * Opened by a bearer token, the web session or the signed URL the
     * detail hands out (RouteAccess::SIGNED_ROUTES).
     */
    public function part(int $id, int $index): BinaryFileResponse
    {
        $audiobook = static::find($id);
        $part = $audiobook->parts->firstWhere('idx', $index);
        abort_if($part === null, 404, 'That part of the audiobook does not exist.');

        $root = realpath(AudiobookLibrary::root());
        $path = realpath($audiobook->directory() . '/' . $part->path);
        // The file must be inside the library (the row's path is never trusted to stay there).
        abort_if($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path), 404,
            'The audio file is missing from the audiobooks library.');

        // The ETag names the file's version (size and time), not its
        // content: hashing a 500 MB part per request would be ruinous.
        $response = new BinaryFileResponse($path, 200, [
            'Content-Type' => $part->mime ?: AudiobookLibrary::mimeFor($path),
        ], false, null, false, true);
        $response->setEtag(substr(sha1($audiobook->id . '|' . $part->idx . '|' . filesize($path) . '|' . filemtime($path)), 0, 32));
        $response->setPrivate();
        $response->setMaxAge(86400);
        $response->headers->set('Accept-Ranges', 'bytes');

        return $response;
    }

    /**
     * PUT /api/v1/audiobooks/{id}/progress — {position_ms, speed, finished?,
     * recorded_at?, played_ms?} → {progress, stale}. An older write than the
     * stored one is ignored (stale: true), adds no listening time, and is
     * answered with what is stored.
     *
     * played_ms (optional integer, 0–86,400,000): the real milliseconds the
     * audio actually played (playing, not paused or buffering) on this
     * device since its last write of this audiobook that the server
     * acknowledged (a 2xx answer). A client that could not send keeps
     * adding to it, so one late write carries the whole stretch. When sent,
     * the listening time credited is played_ms, at most the wall clock
     * since the stored row + 2 s (a day for the first write), whatever the
     * position did (a rewind listened again counts; a seek adds nothing by
     * itself), spread back over the hours before the write. Absent or null:
     * credited from the position's movement, at most 10 min a write
     * (App\Audiobooks\ListeningTime has both rules).
     *
     * Mark as unread: {position_ms: 0, speed: <stored, else 1>, finished: false, played_ms: 0}.
     * Mark as finished: {position_ms: <stored, unchanged; 0 if none>, speed: <stored, else 1>, finished: true, played_ms: 0}.
     * (played_ms 0: no listening time either way; no recorded_at: the server's time.)
     */
    public function saveProgress(Request $request, int $id): JsonResponse
    {
        $audiobook = static::find($id, false);
        $data = $request->validate([
            'position_ms' => 'required|integer|min:0',
            'speed' => 'required|numeric|min:' . ListeningProgress::MIN_SPEED . '|max:' . ListeningProgress::MAX_SPEED,
            'finished' => 'sometimes|nullable|boolean',
            'recorded_at' => 'sometimes|nullable|date',
            'played_ms' => 'sometimes|nullable|integer|min:0|max:' . (\App\Audiobooks\ListeningTime::MAX_PLAYED_SECONDS * 1000),
        ]);

        $result = $this->progress->record(
            static::readerId(),
            $audiobook,
            (int) $data['position_ms'],
            (float) $data['speed'],
            array_key_exists('finished', $data) && $data['finished'] !== null ? (bool) $data['finished'] : null,
            !empty($data['recorded_at']) ? Carbon::parse($data['recorded_at']) : null,
            ReadingClient::from($request),
            isset($data['played_ms']) ? (int) $data['played_ms'] : null,
        );

        return response()->json(['progress' => ListeningProgress::present($result['row']), 'stale' => $result['stale']]);
    }

    /** POST /api/v1/audiobooks/{id}/bookmarks — {position_ms, note?} → 201 {bookmark}. */
    public function storeBookmark(Request $request, int $id): JsonResponse
    {
        $audiobook = static::find($id, false);
        $data = $request->validate([
            'position_ms' => 'required|integer|min:0',
            'note' => 'nullable|string|max:' . AudiobookBookmark::MAX_NOTE,
        ]);
        $userId = static::readerId();
        if (AudiobookBookmark::where('user_id', $userId)->where('audiobook_id', $id)->count() >= AudiobookBookmark::MAX_PER_AUDIOBOOK) {
            return response()->json(['message' => 'You have ' . AudiobookBookmark::MAX_PER_AUDIOBOOK . ' bookmarks in this audiobook already: delete some first.'], 422);
        }
        $note = trim((string) ($data['note'] ?? ''));

        $bookmark = AudiobookBookmark::create([
            'user_id' => $userId,
            'audiobook_id' => $id,
            'position_ms' => min((int) $data['position_ms'], (int) $audiobook->duration_ms),
            'note' => $note !== '' ? $note : null,
        ]);

        return response()->json(['bookmark' => AudiobookPresenter::bookmark($bookmark)], 201);
    }

    /** DELETE /api/v1/audiobooks/{id}/bookmarks/{bookmarkId} → 204 (the reader's own only). */
    public function destroyBookmark(int $id, int $bookmarkId): Response
    {
        $deleted = AudiobookBookmark::whereKey($bookmarkId)
            ->where('audiobook_id', $id)
            ->where('user_id', static::readerId())
            ->delete();
        abort_if($deleted === 0, 404, 'That bookmark does not exist.');

        return response()->noContent();
    }

    /** GET /api/v1/audiobooks/inbox (admin) — what is waiting in the drop-in folder and what failed. */
    public function inbox(AudiobookInbox $inbox): JsonResponse
    {
        $status = $inbox->status();

        return response()->json([
            'pending' => $status['pending'],
            'failed' => array_map(fn($f) => [
                'name' => $f['name'],
                'kind' => $f['kind'],
                'reason' => $f['reason'],
                'failed_at' => $f['failed_at'] ? Presenter::timestamp(Carbon::createFromTimestamp($f['failed_at'])) : null,
            ], $status['failed']),
            'settle_seconds' => $status['settle_seconds'],
            'last_scan' => $status['last_scan'],
            'problem' => $status['problem'],
            'unmatched_count' => Audiobook::where('status', Audiobook::STATUS_UNMATCHED)->count(),
        ]);
    }

    /**
     * POST /api/v1/audiobooks/{id}/match (admin) — {novel_id: int|null}: link
     * to a book, or standalone. Linked to a book, its pending "Ask for the
     * ebook" request is approved with that book
     * (Requests::audiobookMatchedByHand(); ebook_asked then reads false).
     */
    public function match(Request $request, AudiobookMatcher $matcher, Requests $requests, CurrentReader $reader, int $id): JsonResponse
    {
        $audiobook = static::find($id, false);
        $data = $request->validate(['novel_id' => 'present|nullable|integer|min:1']);
        $novelId = isset($data['novel_id']) ? (int) $data['novel_id'] : null;

        if (($error = $matcher->match($audiobook, $novelId)) !== null) {
            return response()->json(['message' => $error], 422);
        }
        if ($novelId !== null) {
            // Never fails the match.
            $requests->audiobookMatchedByHand($audiobook, $reader->user());
        }
        $audiobook = AudiobookPresenter::load($audiobook->fresh());

        return response()->json(['audiobook' => AudiobookPresenter::summary($audiobook, $this->progress->get(static::readerId(), $id))]);
    }

    /**
     * GET /api/v1/audiobooks/{id}/book-matches?q=&author= (admin) — the
     * match page's book search (AudiobookMatcher::searchBooksDetailed()):
     * q blank is its cleaned title; author absent is its own, present but
     * empty is none (the title alone). exact false: only the closest.
     */
    public function bookMatches(Request $request, int $id): JsonResponse
    {
        $audiobook = static::find($id, false);
        $request->validate([
            'q' => 'nullable|string|max:255',
            'author' => 'nullable|string|max:255',
        ]);
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            $q = AudiobookMatcher::cleanTitle((string) $audiobook->title);
        }
        $author = $request->has('author') ? trim((string) $request->query('author', '')) : trim((string) $audiobook->author);
        $search = AudiobookMatcher::searchBooksDetailed($q, 20, $author);
        // Their covers in one query.
        $books = (new \Illuminate\Database\Eloquent\Collection($search['books']->all()))->load('file');
        // Each book's audiobooks (the cached map: no query per row).
        $parts = AudiobookLibrary::novelParts();
        // The ebook asked for it, while that request still waits (as the web page).
        $bound = $audiobook->novel_id === null && $audiobook->book_request_id !== null ? $audiobook->bookRequest : null;

        return response()->json([
            'q' => $q,
            'author' => $author,
            'exact' => (bool) $search['exact'],
            'books' => $books->map(fn(Novel $book) => [
                'id' => (int) $book->id,
                'title' => (string) $book->name,
                'author' => $book->author ?: null,
                'series' => (string) $book->series !== '' ? (string) $book->series : null,
                'series_index' => (string) $book->series !== '' && $book->series_index !== null ? (float) $book->series_index : null,
                'cover_url' => Presenter::url($book->coverUrl('md')),
                // It has an audiobook already, this one apart.
                'has_audiobook' => collect($parts[(int) $book->id] ?? [])->contains(fn($p) => (int) $p['id'] !== (int) $audiobook->id),
            ])->values()->all(),
            'asked_ebook' => $bound !== null && $bound->isPending() ? [
                'request_id' => (int) $bound->id,
                'title' => (string) $bound->title,
                'author' => $bound->author ?: null,
            ] : null,
        ]);
    }

    /**
     * POST /api/v1/audiobooks/{id}/ask-ebook (admin) — {title?, author?} (the
     * audiobook's own when absent): "Ask for the ebook"
     * (Requests::createBookForAudiobook()) → 201 {request, joined, message};
     * refused → 422 {message, code, novel_id (in_library)}.
     */
    public function askEbook(Request $request, Requests $requests, int $id): JsonResponse
    {
        $audiobook = static::find($id, false);
        $data = $request->validate([
            'title' => 'nullable|string|max:255',
            'author' => 'nullable|string|max:255',
        ]);

        try {
            $made = $requests->createBookForAudiobook(app(CurrentReader::class)->user(), $audiobook, $data['title'] ?? null, $data['author'] ?? null);
        } catch (RequestRefused $e) {
            $book = $e->errorCode === 'in_library' && !empty($e->extra['novel_id']) ? Novel::find((int) $e->extra['novel_id']) : null;
            $body = ['message' => $book !== null ? WebAudiobookController::inLibraryMessage((string) $book->name) : $e->getMessage(), 'code' => $e->errorCode];
            if ($book !== null) {
                $body['novel_id'] = (int) $book->id;
            }

            return response()->json($body, 422);
        }
        $made['request']->refresh();

        return response()->json([
            'request' => [
                'id' => (int) $made['request']->id,
                'title' => (string) $made['request']->title,
                'author' => $made['request']->author ?: null,
                'status' => (string) $made['request']->status,
            ],
            'joined' => (bool) $made['joined'],
            'message' => WebAudiobookController::askedEbookMessage((string) $made['request']->title, (bool) $made['joined']),
        ], 201);
    }

    /** POST /api/v1/audiobooks/scan (admin) — queue a scan of the inbox now → 202. */
    public function scan(): JsonResponse
    {
        ScanAudiobooks::dispatch();

        return response()->json(['queued' => true, 'message' => 'A scan of the audiobooks inbox has been queued.'], 202);
    }

    /** The code of the API's 404 for an audiobook that is not (or no longer) in the library. */
    public const MISSING_CODE = 'audiobook_missing';

    /**
     * The audiobook (not removed) or 404; with its parts and chapters unless
     * $full is false. On the API the 404 is {message, code: audiobook_missing}:
     * the apps tell a removed audiobook from a server too old to have the
     * endpoint (an unknown route's 404 has no code). The website's audiobook
     * page (AudiobookController::show()) uses this too and keeps its 404 page.
     */
    public static function find(int $id, bool $full = true): Audiobook
    {
        $query = Audiobook::query()->whereKey($id);
        if ($full) {
            $query->with(['parts', 'chapters', ...AudiobookPresenter::bookRelations()]);
        }
        $audiobook = $query->first();
        if ($audiobook === null) {
            $message = 'That audiobook does not exist.';
            abort_if(request()->is('api/*'), response()->json(['message' => $message, 'code' => self::MISSING_CODE], 404));
            abort(404, $message);
        }

        return $audiobook;
    }

    /** The reader's bookmarks in an audiobook, in position order. */
    public static function bookmarks(int $userId, int $audiobookId)
    {
        return AudiobookBookmark::where('user_id', $userId)->where('audiobook_id', $audiobookId)
            ->orderBy('position_ms')->orderBy('id')->get();
    }
}
