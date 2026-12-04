<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Novel;
use App\Services\Discover;
use App\Services\Requests\RequestBrowse;
use App\Support\CurrentReader;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Requests page's Discover shelf (App\Services\Requests\RequestBrowse):
 * a reader route, allowed on the public address, throttled per reader
 * (novarr-request-browse).
 *
 *   GET /api/v1/requests/browse?medium=book|novel|manga (default manga)&list=&page=
 *       → 200 {medium, lists: [{id, name}], list, source_name, page,
 *              has_more, results: [...request-search results...],
 *              audiobook_requests} (audiobook_requests: readers can ask for
 *              audiobooks here; a book result's `audiobook` says its state)
 *         (lists [] and list null when the shelf has nothing to show);
 *         `list` omitted = the first list; a series already in the
 *         library is left out, so a page can hold fewer results than the
 *         source's page (even none, with has_more still true). A result
 *         is requested with POST /api/v1/requests {list, page, key, note?}.
 *       Books also take &genre= (App\Books\BookGenres: "fiction",
 *         "nonfiction" or "fiction:fantasy"…): the lists are then Most read,
 *         Reading now, Top rated and Recent (ids popular, trending, top, new)
 *         of that shelf or genre; with a Hardcover token Trending now
 *         (trending), New & popular (new), Most read and Top rated, in that
 *         order (`list` omitted = Trending now). An unknown genre is ignored. A book answer
 *         ends with genre (the one shown, or null) and genres: {shelves:
 *         [{id, name, all_name, genres: [{id, name}]}], lists: [{id, name}]}
 *         (the lists a shelf or genre offers). A result off a genre page is
 *         requested with POST /api/v1/requests {list, page, key, genre}.
 *       → 422 a list the shelf doesn't offer
 *       → 502 {code: browse_unavailable} the source could not be reached
 *       → 503 {code: browse_busy} + Retry-After: another reader is loading the page
 */
class RequestBrowseController extends Controller
{
    public const UNAVAILABLE = "Couldn't load this list right now. Try again later.";

    public const BUSY = 'This list is being loaded. Try again in a moment.';

    public function index(Request $request, RequestBrowse $browse, Discover $discover): JsonResponse
    {
        if ($off = RequestController::disabled()) {
            return $off;
        }
        $data = $request->validate([
            'medium' => ['nullable', Rule::in(RequestBrowse::MEDIA)],
            'list' => 'nullable|string|max:32',
            'page' => 'nullable|integer|min:1|max:' . RequestBrowse::MAX_PAGE,
        ]);
        $medium = (string) ($data['medium'] ?? Novel::MEDIUM_MANGA);
        $page = (int) ($data['page'] ?? 1);
        // Not validated: anything that isn't a known shelf or genre (even a
        // non-string) is no genre, so an older or confused client still
        // gets a page.
        $genre = $browse->genreFor($medium, $request->query('genre'));

        $lists = $browse->lists($medium, $genre);
        if ($lists === []) {
            return response()->json([
                'medium' => $medium,
                'lists' => [],
                'list' => null,
                'source_name' => null,
                'page' => 1,
                'has_more' => false,
                'results' => [],
                'audiobook_requests' => \App\Services\Requests\Requests::audiobookRequestsEnabled(),
            ]);
        }
        $ids = array_column($lists, 'id');
        $request->validate(['list' => ['nullable', Rule::in($ids)]]);
        $list = (string) ($data['list'] ?? $ids[0]);

        try {
            $result = $browse->page($medium, $list, $page, $genre);
        } catch (LockTimeoutException) {
            return response()->json(['message' => self::BUSY, 'code' => 'browse_busy'], 503, ['Retry-After' => '5']);
        }
        if ($result === null) {
            return response()->json(['message' => self::UNAVAILABLE, 'code' => 'browse_unavailable'], 502);
        }

        // The shelf is for finding something new: what the library already
        // has is dropped here, per request, because the cached page is
        // shared and the library changes between its refreshes.
        $results = array_values(array_filter(
            RequestPresenter::results($result['groups'], app(CurrentReader::class)->user(), $discover),
            static fn (array $shown): bool => !$shown['in_library'],
        ));

        $answer = [
            'medium' => $medium,
            'lists' => $lists,
            'list' => $list,
            'source_name' => $result['source_name'] !== '' ? $result['source_name'] : null,
            'page' => $page,
            'has_more' => (bool) $result['has_more'],
            'results' => $results,
            'audiobook_requests' => \App\Services\Requests\Requests::audiobookRequestsEnabled(),
        ];
        // Books also say how they can be browsed (added at the end, so the
        // keys every client already reads are unchanged).
        if (($genres = $browse->genres($medium)) !== null) {
            $answer['genre'] = $genre;
            $answer['genres'] = $genres;
        }

        return response()->json($answer);
    }
}
