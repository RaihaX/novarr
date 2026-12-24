<?php

namespace App\Http\Controllers\Api\V1;

use App\Books\AuthorCatalogue;
use App\Books\AuthorPage;
use App\Books\AuthorWorks;
use App\Http\Controllers\Controller;
use App\Services\Requests\OwnerAdd;
use App\Services\Requests\RequestRefused;
use App\Support\CurrentReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * An author's page for the apps, as the website shows it
 * (App\Books\AuthorPage, the same builder), and the owner's "Add all" of a
 * series on it.
 */
class AuthorCatalogueController extends Controller
{
    /**
     * GET /api/v1/authors/catalogue?author=<name> — the first person of the
     * field the library has works of:
     *
     *   {author: {name, key}, also: [name],
     *    catalogue: {state: off | looking | none | hidden | found, name, url, checked_at, linked_by_owner},
     *    can_add, add_all_spacing_minutes,
     *    library: [{key, name, held, listed, known, works, theirs, description, completed, cover_url, hardcover_name}],
     *    more: [{hardcover_id, name, url, description, books_count, completed, years: [from, to] | null, cover_url, held, missing, to_add,
     *            entries: [{position, title, authors, year, cover_url, in_library, novel_id, wanted}]}],
     *    minor: [as more: series hardly anyone on Hardcover has]}
     *
     * also: the other people the field names that the library has works of
     * ("Ada Wren, Bo Lark" → ["Bo Lark"]), each with a page of their own;
     * [] for one person.
     * to_add: what the owner's Add all would add (the missing ones with no
     * open request; for a reader the same as missing).
     * wanted (the owner; null for a reader): true on the wanted list, false
     * an upload waiting for review, null no open request. 404 {message,
     * code: unknown_author}; 422 without an author. An author never looked
     * up is queued for it (never asked here).
     */
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['author' => 'required|string|max:255']);
        $owner = Gate::allows('admin');
        $keys = AuthorPage::keysFor($data['author']);
        $page = $keys !== [] ? AuthorPage::build($keys[0], $owner) : null;
        if ($page === null) {
            return static::unknownAuthor();
        }
        AuthorCatalogue::queueFirstLookup($page['name']);
        $authors = AuthorWorks::index();

        return response()->json([
            'author' => ['name' => $page['name'], 'key' => $page['key']],
            // The field's other people (a co-written book's): the apps link each to their own page.
            'also' => array_values(array_map(fn(string $key) => (string) $authors[$key]['name'], array_slice($keys, 1))),
            'catalogue' => ['checked_at' => $page['catalogue']['checked_at']?->toIso8601String()] + $page['catalogue'],
            'can_add' => $owner && (bool) config('novarr.requests.enabled', true),
            'add_all_spacing_minutes' => max(0, (int) config('novarr.downloads.add_many_spacing_minutes', 30)),
            'library' => array_map(fn(array $card) => [
                'key' => $card['key'],
                'name' => $card['name'],
                'held' => $card['held'],
                'listed' => $card['listed'],
                'known' => $card['known'],
                'works' => $card['works'],
                'theirs' => $card['theirs'],
                'description' => $card['description'],
                'completed' => $card['completed'],
                'cover_url' => Presenter::url($card['novel']?->coverUrl('md')),
                'hardcover_name' => $card['hardcover_name'],
            ], $page['library']),
            'more' => array_map([static::class, 'series'], $page['more']),
            'minor' => array_map([static::class, 'series'], $page['minor']),
        ]);
    }

    /**
     * POST /api/v1/wanted/series {author, hardcover_id} — the owner: the
     * missing books of that series of the author's page onto the wanted
     * list, searched one after another → 200 {added, already, refused:
     * [{title, message, code}], message, last_search_at}; added 0 when none
     * is left to add. 403 for a reader, 404 requests_disabled,
     * unknown_author, unknown_series, 422 too_many.
     */
    public function want(Request $request, OwnerAdd $add): JsonResponse
    {
        if ($off = RequestController::disabled()) {
            return $off;
        }
        $data = $request->validate(['author' => 'required|string|max:255', 'hardcover_id' => 'required|integer']);
        $page = static::page($data['author'], true);
        if ($page === null) {
            return static::unknownAuthor();
        }
        $card = AuthorPage::card($page, (int) $data['hardcover_id']);
        if ($card === null) {
            return response()->json(['message' => 'That series is not among the ones the library lacks of this author.', 'code' => 'unknown_series'], 404);
        }

        try {
            return response()->json($add->allOf(app(CurrentReader::class)->user(), $card, $page['name']));
        } catch (RequestRefused $refused) {
            return $refused->toResponse();
        }
    }

    /** The page of the first person of the field the library has, or null. */
    private static function page(string $author, bool $forOwner): ?array
    {
        $key = AuthorPage::keysFor($author)[0] ?? null;

        return $key !== null ? AuthorPage::build($key, $forOwner) : null;
    }

    private static function unknownAuthor(): JsonResponse
    {
        return response()->json(['message' => 'The library has no book or audiobook by that author.', 'code' => 'unknown_author'], 404);
    }

    /** A Hardcover series the library lacks. */
    private static function series(array $card): array
    {
        return [
            'hardcover_id' => $card['hardcover_id'],
            'name' => $card['name'],
            'url' => $card['url'],
            'description' => $card['description'],
            'books_count' => $card['books_count'],
            'completed' => $card['completed'],
            'years' => $card['years'],
            'cover_url' => $card['cover_url'],
            'held' => $card['held'],
            'missing' => $card['missing'],
            'to_add' => $card['to_add'],
            'entries' => array_map(fn(array $e) => [
                'position' => $e['position'],
                'title' => $e['title'],
                'authors' => $e['authors'],
                'year' => $e['year'],
                'cover_url' => $e['cover_url'],
                'in_library' => $e['in_library'],
                'novel_id' => $e['novel_id'],
                'wanted' => $e['wanted'],
            ], $card['entries']),
        ];
    }
}
