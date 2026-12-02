<?php

namespace App\Http\Controllers;

use App\Audiobooks\AudibleCatalogue;
use App\Audiobooks\AudiobookLanguage;
use App\Http\Controllers\Api\V1\RequestPresenter;
use App\Services\Discover;
use App\Services\Requests\RequestRefused;
use App\Services\Requests\Requests;
use App\Support\CurrentReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Discover's Audiobooks kind (the owner's, like the rest of Discover; its
 * page is resources/views/novels/discover.blade.php, its script
 * resources/js/discover-audiobooks.js): Audible's catalogue in the
 * library's audiobook language (App\Audiobooks\AudibleCatalogue), and
 * "Get audiobook", which asks for one as the Requests page asks for a
 * book's audiobook (Requests::createAudiobookFromCatalogue()).
 *
 * Both answer 404 when the kind is not offered (AudibleCatalogue::enabled()).
 */
class DiscoverAudiobooksController extends Controller
{
    /** What a failed call to Audible says (the page shows it with Retry). */
    public const UNREACHABLE = 'Could not reach Audible. Try again shortly.';

    /**
     * GET /novels/discover/audiobooks?list=bestsellers|new&category=&q=&page=
     * — one page of a list (or of a search, q: at least two characters),
     * every item with the library's marks (RequestPresenter::
     * catalogueAudiobooks(): in_library + audiobook_url, requested, book_id).
     * 200 {success: true, list, lists [{id, name}], categories [{id, name}]
     * (null when Audible's genres could not be had), items, page, has_more,
     * left_out (podcasts and other languages dropped from the page)};
     * 502 {success: false, message} when Audible could not be asked.
     */
    public function index(Request $request, AudibleCatalogue $catalogue, Discover $discover): JsonResponse
    {
        abort_unless(AudibleCatalogue::enabled(), 404);
        $data = $request->validate([
            'list' => ['nullable', Rule::in(array_keys(AudibleCatalogue::LISTS))],
            'category' => ['nullable', 'regex:/^\d{1,20}$/'],
            'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1|max:' . AudibleCatalogue::MAX_PAGE,
        ]);
        $list = (string) ($data['list'] ?? 'bestsellers');
        $q = trim((string) ($data['q'] ?? ''));
        $page = (int) ($data['page'] ?? 1);

        $result = $catalogue->page($list, $data['category'] ?? null, $q, $page);
        if ($result === null) {
            return response()->json(['success' => false, 'message' => self::UNREACHABLE], 502);
        }

        return response()->json([
            'success' => true,
            'list' => mb_strlen($q) >= 2 ? 'search' : $list,
            'lists' => array_map(fn(string $id) => ['id' => $id, 'name' => AudibleCatalogue::LIST_NAMES[$id]], array_keys(AudibleCatalogue::LISTS)),
            'categories' => $catalogue->categories(),
            'items' => RequestPresenter::catalogueAudiobooks($result['items'], app(CurrentReader::class)->user(), $discover),
            'page' => $page,
            'has_more' => $result['has_more'],
            'left_out' => $result['left_out'],
        ]);
    }

    /**
     * POST /novels/discover/audiobooks {asin} — "Get audiobook": the product
     * is read from Audible by its ASIN (nothing else from the page is used)
     * and asked for (Requests::createAudiobookFromCatalogue()). 201 {request
     * {id, status}, joined: false, book_id, message} (200 when it joined a
     * reader's request for it); a refusal as the requests API answers it
     * ({message, code, …}: 409 in_library {audiobook_id}, 409
     * already_requested, 429, 503); 422 not_available (not an audiobook in
     * the library's language); 502 when Audible could not be asked.
     */
    public function store(Request $request, AudibleCatalogue $catalogue, Requests $requests): JsonResponse
    {
        abort_unless(AudibleCatalogue::enabled(), 404);
        $data = $request->validate(['asin' => ['required', 'string', 'regex:/^[A-Z0-9]{10}$/']]);

        $item = $catalogue->product($data['asin']);
        if ($item === null) {
            return response()->json(['message' => self::UNREACHABLE, 'code' => 'unreachable'], 502);
        }
        if ($item['language'] !== null && $item['language'] !== AudiobookLanguage::wanted()) {
            return response()->json(['message' => 'This audiobook is not in the library\'s language.', 'code' => 'not_available'], 422);
        }

        try {
            $made = $requests->createAudiobookFromCatalogue(app(CurrentReader::class)->user(), $item);
        } catch (RequestRefused $refused) {
            $response = $refused->toResponse();
            $audiobookId = $refused->extra['audiobook_id'] ?? null;
            if ($audiobookId !== null) {
                // The card links to it.
                $response->setData($response->getData(true) + ['audiobook_url' => route('audiobooks.show', $audiobookId)]);
            }

            return $response;
        }

        $asked = $made['request'];
        $title = (string) $asked->title;

        return response()->json([
            'request' => ['id' => (int) $asked->id, 'status' => $asked->displayStatus()],
            'joined' => $made['joined'],
            'book_id' => $made['book_id'],
            'message' => $made['joined']
                ? "Someone had already asked for \u{201C}{$title}\u{201D}: you joined their request."
                : ($asked->isUnreleased()
                    ? "Asked for \u{201C}{$title}\u{201D}. It is not out yet: it is looked for from its release day."
                    : "Asked for \u{201C}{$title}\u{201D}. It is on the wanted list and is added when it arrives."),
        ], $made['joined'] ? 200 : 201);
    }
}
