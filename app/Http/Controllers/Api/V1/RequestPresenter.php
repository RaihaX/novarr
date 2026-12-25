<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\RequestCoverController;
use App\NovelRequest;
use App\NovelRequestFollower;
use App\Services\CatalogueLinks;
use App\Services\Discover;
use App\Services\ReadingLists;
use App\Audiobooks\AudiobookLibrary;
use App\Books\AuthorNames;
use App\Services\Requests\RequestCategories;
use App\Services\Requests\Requests;
use App\User;
use Illuminate\Support\Collection;

/**
 * JSON shapes of the requests API (searches, requests). Covers go through
 * RequestCoverController::url(): signed for the reader reading them.
 */
class RequestPresenter
{
    /** The `search` object of GET /api/v1/requests/searches/{id}. */
    public static function search(array $record, User $viewer, Discover $discover): array
    {
        $done = $record['status'] === 'done';

        return [
            'id' => (string) $record['id'],
            'status' => (string) $record['status'],
            'message' => $record['status'] === 'failed' ? (string) ($record['message'] ?? 'The search failed.') : null,
            'query' => (string) $record['query'],
            'medium' => (string) $record['medium'],
            'results' => $done ? static::results((array) ($record['groups'] ?? []), $viewer, $discover) : null,
            'skipped_sources' => $done ? array_values((array) ($record['skipped_sources'] ?? [])) : [],
        ];
    }

    /**
     * Result groups with the live flags: in_library (Discover / DuplicateSeries
     * matching, one library query; a book result also matches a library book
     * apart from a trailing series note, when the group's author does not
     * contradict the book's) and requested (one requests query), then,
     * for the viewer's categories (greyed-out cards in Browse):
     * in_categories (the viewer's lists holding the series, when it is in
     * the library) and requested_categories (those the viewer chose on the
     * open request for it) — list ids, [] for none; two more queries.
     *
     * A result of medium book also has `audiobook`: {in_library,
     * audiobook_id, requested} — the same flags for its audiobook (an
     * audiobook of the same normalised title, or the matched library book's
     * audiobook, whose author does not contradict the result's:
     * Requests::audiobookInLibrary()'s rule; the open audiobook request of
     * the title, from the same requests query). One more statement per page
     * (Requests::audiobookIndex(), which carries each audiobook's author;
     * the books' audiobook map is cached). Other media have no `audiobook`
     * key.
     */
    public static function results(array $groups, User $viewer, Discover $discover): array
    {
        if ($groups === []) {
            return [];
        }
        $library = $discover->libraryIndex();

        [$requested, $myRequest] = static::openRequests(array_column($groups, 'normalized_title'), $viewer);
        $chosen = RequestCategories::forReader((int) $viewer->id, array_values($myRequest));
        $hasBooks = in_array(\App\Novel::MEDIUM_BOOK, array_column($groups, 'medium'), true);
        $audiobooks = $hasBooks ? static::audiobookLibrary() : null;

        $shown = array_map(function (array $group) use ($library, $discover, $requested, $myRequest, $chosen, $audiobooks) {
            $novelId = null;
            foreach ($group['hits'] as $hit) {
                $novelId = $discover->match(['name' => $hit['title'], 'url' => $hit['url'], 'author' => $group['author'] ?? null], $library, $group['medium']);
                if ($novelId !== null) {
                    break;
                }
            }

            $result = [
                'key' => (string) $group['key'],
                'title' => (string) $group['title'],
                'author' => $group['author'] ?? null,
                'cover_url' => RequestCoverController::url($group['cover_url'] ?? null),
                'description' => $group['description'] ?? null,
                'medium' => (string) $group['medium'],
                'sources' => array_map(fn(array $hit) => [
                    'source' => (string) $hit['source'],
                    'source_name' => (string) $hit['source_name'],
                    'chapters' => isset($hit['chapters']) ? (int) $hit['chapters'] : null,
                    'status' => $hit['status'] ?? null,
                ], $group['hits']),
                'in_library' => $novelId !== null,
                'novel_id' => $novelId !== null ? (int) $novelId : null,
                'requested' => $requested[$group['medium'] . '|' . $group['normalized_title']] ?? null,
            ];
            // A book read from a pasted link (RequestSearch::askLink()) has its
            // series ("Scion", "1"); other results keep their shape.
            if (!empty($group['series'])) {
                $result['series'] = (string) $group['series'];
                $result['series_index'] = $group['series_index'] ?? null;
            }
            $requestId = $myRequest[$group['medium'] . '|' . $group['normalized_title']] ?? null;
            $result['in_categories'] = [];
            $result['requested_categories'] = $requestId !== null ? ($chosen[$requestId] ?? []) : [];
            if ($group['medium'] === \App\Novel::MEDIUM_BOOK) {
                $author = isset($group['author']) ? (string) $group['author'] : null;
                $audiobookId = static::audiobookOf($audiobooks, (string) $group['normalized_title'], $author, $novelId);
                $result['audiobook'] = [
                    'in_library' => $audiobookId !== null,
                    'audiobook_id' => $audiobookId !== null ? (int) $audiobookId : null,
                    'requested' => $requested[NovelRequest::MEDIUM_AUDIOBOOK . '|' . $group['normalized_title']] ?? null,
                ];
            }

            return $result;
        }, $groups);

        // One statement for every in-library result's categories.
        $novelIds = array_values(array_unique(array_filter(array_column($shown, 'novel_id'))));
        $memberOf = ReadingLists::listIdsByNovel((int) $viewer->id, $novelIds);
        foreach ($shown as &$result) {
            if ($result['novel_id'] !== null) {
                $result['in_categories'] = $memberOf[$result['novel_id']] ?? [];
            }
        }
        unset($result);

        return $shown;
    }

    /**
     * The open requests (pending, or approved and not yet available) for
     * these normalised titles, as the result flags read them: `requested`
     * by "medium|normalized title" => {status, by_me} (by_me: the viewer
     * asked for it, or joined it, "Me too"; the viewer's own wins over
     * someone else's), and the viewer's own request id by the same key.
     * Two queries (none for the followers when nothing is open).
     *
     * @param  list<string>  $normalizedTitles
     * @return array{0: array<string, array{status: string, by_me: bool}>, 1: array<string, int>}
     */
    public static function openRequests(array $normalizedTitles, User $viewer): array
    {
        $open = NovelRequest::whereIn('normalized_title', array_values(array_unique($normalizedTitles)))
            ->whereIn('status', NovelRequest::OPEN_STATUSES)
            ->get(['id', 'user_id', 'medium', 'normalized_title', 'status', 'available_at']);
        $followed = $open->isEmpty() ? [] : NovelRequestFollower::whereIn('novel_request_id', $open->pluck('id'))
            ->where('user_id', (int) $viewer->id)->pluck('novel_request_id')->map(fn($id) => (int) $id)->flip()->all();
        $requested = [];
        $myRequest = [];
        foreach ($open as $request) {
            $key = $request->medium . '|' . $request->normalized_title;
            $mine = (int) $request->user_id === (int) $viewer->id || isset($followed[(int) $request->id]);
            if (!isset($requested[$key]) || ($mine && !$requested[$key]['by_me'])) {
                $requested[$key] = ['status' => $request->displayStatus(), 'by_me' => $mine];
            }
            if ($mine && !isset($myRequest[$key])) {
                $myRequest[$key] = (int) $request->id;
            }
        }

        return [$requested, $myRequest];
    }

    /**
     * What audiobookOf() reads, once per page: the library's audiobooks by
     * title (Requests::audiobookIndex()), each one's author, and the books'
     * audiobooks (AudiobookLibrary::novelMap(), cached).
     *
     * @return array{index: array, authors: array<int, ?string>, books: array}
     */
    public static function audiobookLibrary(): array
    {
        $index = Requests::audiobookIndex();
        $authors = [];
        foreach ($index as $entries) {
            foreach ($entries as $entry) {
                $authors[$entry['id']] = $entry['author'];
            }
        }

        return ['index' => $index, 'authors' => $authors, 'books' => AudiobookLibrary::novelMap()];
    }

    /**
     * The library's audiobook of a work, by Requests::audiobookInLibrary()'s
     * rule: one of the same normalised title whose author does not
     * contradict $author (Requests::audiobookFor()), else the audiobook of
     * the library book the work matched ($novelId), when its author does
     * not contradict either. Null when the library has none.
     *
     * @param  array{index: array, authors: array<int, ?string>, books: array}  $library  audiobookLibrary()
     */
    public static function audiobookOf(array $library, string $normalizedTitle, ?string $author, ?int $novelId): ?int
    {
        $audiobookId = Requests::audiobookFor($library['index'], $normalizedTitle, $author);
        if ($audiobookId === null && $novelId !== null && ($bookAudiobook = $library['books'][(int) $novelId]['id'] ?? null) !== null) {
            // The matched book's audiobook: its author from the index (every audiobook is in it).
            $audiobookId = \App\Books\AuthorNames::compatible($author, $library['authors'][(int) $bookAudiobook] ?? null) ? (int) $bookAudiobook : null;
        }

        return $audiobookId;
    }

    /**
     * Discover's Audiobooks kind: Audible products (App\Audiobooks\
     * AudibleCatalogue::item()) with the flags a book result's `audiobook`
     * has on the Requests page, by the same rules (audiobookOf(),
     * openRequests()): in_library and audiobook_id (with its page,
     * audiobook_url), requested ({status, by_me} of the open audiobook
     * request of the title), and book_id (the library's book of the title,
     * as Discover matches a book: the request is tied to it). The cover
     * goes through the request covers' route when it must
     * (RequestCoverController::url()). Three statements for a page.
     *
     * @param  list<array>  $items
     * @return list<array>
     */
    public static function catalogueAudiobooks(array $items, User $viewer, Discover $discover): array
    {
        if ($items === []) {
            return [];
        }
        $titles = array_map(fn(array $item) => Discover::normalizeName((string) $item['title']), $items);
        [$requested] = static::openRequests($titles, $viewer);
        $books = $discover->libraryIndex();
        $audiobooks = static::audiobookLibrary();

        return array_map(function (array $item, string $title) use ($requested, $books, $audiobooks, $discover) {
            $novelId = $discover->match(['name' => $item['title'], 'url' => $item['url'], 'author' => $item['author']], $books, \App\Novel::MEDIUM_BOOK);
            $audiobookId = static::audiobookOf($audiobooks, $title, $item['author'], $novelId !== null ? (int) $novelId : null);

            return [
                'asin' => $item['asin'],
                'title' => $item['title'],
                'subtitle' => $item['subtitle'],
                'author' => $item['author'],
                'narrators' => $item['narrators'],
                'runtime_min' => $item['runtime_min'],
                'year' => $item['year'],
                'release_date' => $item['release_date'],
                'series' => $item['series'],
                'series_index' => $item['series_index'],
                'cover_url' => RequestCoverController::url($item['cover_url']),
                'description' => $item['description'],
                'url' => $item['url'],
                'in_library' => $audiobookId !== null,
                'audiobook_id' => $audiobookId,
                'audiobook_url' => $audiobookId !== null ? route('audiobooks.show', $audiobookId) : null,
                'book_id' => $novelId !== null ? (int) $novelId : null,
                'requested' => $requested[NovelRequest::MEDIUM_AUDIOBOOK . '|' . $title] ?? null,
            ];
        }, $items, $titles);
    }

    /** Requesters' {id, name} for a page of requests, one query. */
    public static function requesters(Collection $requests): array
    {
        $ids = $requests->pluck('user_id')->unique()->values()->all();

        return User::whereIn('id', $ids)->get(['id', 'name', 'username'])
            ->mapWithKeys(fn(User $u) => [(int) $u->id => ['id' => (int) $u->id, 'name' => (string) ($u->name ?: $u->username)]])
            ->all();
    }

    /**
     * Followers of a page of requests, two queries: request id => [{id,
     * name}], oldest first. A follower whose account is gone is left out.
     *
     * @return array<int, array<int, array{id: int, name: string}>>
     */
    public static function followers(Collection $requests): array
    {
        $ids = $requests->pluck('id')->map(fn($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $rows = NovelRequestFollower::whereIn('novel_request_id', $ids)->orderBy('created_at')->orderBy('id')->get(['novel_request_id', 'user_id']);
        $users = $rows->isEmpty() ? collect() : User::whereIn('id', $rows->pluck('user_id')->unique()->values())->get(['id', 'name', 'username'])->keyBy('id');

        $followers = array_fill_keys($ids, []);
        foreach ($rows as $row) {
            $user = $users->get((int) $row->user_id);
            if ($user !== null) {
                $followers[(int) $row->novel_request_id][] = ['id' => (int) $user->id, 'name' => (string) ($user->name ?: $user->username)];
            }
        }

        return $followers;
    }

    /**
     * One request. $admin: the admin view (the request context may decide):
     * the full ranked shortlist and the followers' names; otherwise just the
     * source names and followers null. $requesters / $followers: from
     * requesters() / followers() for a page (read here when not given).
     *
     * Fields added for "Me too" (old clients ignore them): also_wanted_by
     * (how many joined), mine ("requester" | "follower" | null), followers.
     * Then requested_categories: the viewer's chosen categories (list ids,
     * RequestCategories); $categories from RequestCategories::forReader()
     * for a page (read here when not given). Then audiobook_id: an
     * audiobook request's audiobook once it is here (null otherwise, and
     * for every other medium). Then release_date ("YYYY-MM-DD", the day the
     * title comes out: a full date a catalogue gave for a book, audiobook
     * or comic, or the one the owner set for any medium; else null) and
     * unreleased (NovelRequest::isUnreleased(): pending and that day still
     * ahead, "Coming soon": nothing is searched for or downloaded before
     * it). Then release_date_by_owner (bool): the owner set (or cleared)
     * the date by hand, and no lookup changes it. Then library_novel_id
     * (admin; null otherwise): the library's book a pending book request
     * asked for by title already names (Requests::libraryBooksFor()), so
     * the owner can close it with approve {novel_id} instead of finding an
     * ePub; $libraryBooks from that method for a page (read here when not
     * given). Then catalogue_links: [{catalogue, label, url, exact, kind}],
     * the pages of the exact record it was made from; with no catalogue
     * page among them, a search (exact false) is the last one (App\Services\
     * CatalogueLinks; links of kind "source" in the admin view only);
     * $catalogueLinks from CatalogueLinks::forRequests() for a page (read
     * here when not given). Last, author_links: authorLinks().
     *
     * review_url (admin): where the owner deals with it — an uploaded or
     * wanted book's review page; a pending audiobook request's search on
     * the audiobooks page (it is added when its audiobook arrives).
     */
    public static function request(NovelRequest $request, User $viewer, bool $admin, array $requesters = [], ?array $followers = null, ?array $categories = null, ?array $libraryBooks = null, ?array $catalogueLinks = null): array
    {
        $catalogueLinks ??= [(int) $request->id => CatalogueLinks::forRequest($request, $admin)];
        $libraryBooks ??= $admin ? app(Requests::class)->libraryBooksFor([$request]) : [];
        $categories ??= RequestCategories::forReader((int) $viewer->id, [(int) $request->id]);
        $followers ??= static::followers(collect([$request]));
        $joined = $followers[(int) $request->id] ?? [];
        $isRequester = (int) $request->user_id === (int) $viewer->id;
        $isFollower = !$isRequester && in_array((int) $viewer->id, array_column($joined, 'id'), true);
        $pending = $request->isPending();
        $candidates = $request->candidateList();

        return [
            'id' => (int) $request->id,
            'title' => (string) $request->title,
            'author' => $request->author,
            'cover_url' => RequestCoverController::url($request->cover_url),
            'description' => $request->description,
            'medium' => (string) $request->medium,
            'note' => $request->note,
            'link' => $request->link,
            'status' => $request->displayStatus(),
            'decline_reason' => $request->decline_reason,
            'requested_by' => $requesters[(int) $request->user_id] ?? ['id' => (int) $request->user_id, 'name' => null],
            'novel_id' => $request->novel_id !== null ? (int) $request->novel_id : null,
            'created_at' => Presenter::timestamp($request->created_at),
            'decided_at' => Presenter::timestamp($request->decided_at),
            'available_at' => Presenter::timestamp($request->available_at),
            'candidates' => $admin
                ? array_map(fn(array $c, int $i) => static::candidate($c, $i), $candidates, array_keys($candidates))
                : array_values(array_unique(array_map(fn(array $c) => (string) ($c['source_name'] ?? $c['source'] ?? ''), $candidates))),
            'candidates_ranked_at' => $admin ? Presenter::timestamp($request->candidates_ranked_at) : null,
            'can_decide' => $admin && $pending,
            'can_cancel' => $admin || ($isRequester && $pending) || ($isFollower && $request->isOpenForFollowers()),
            'also_wanted_by' => count($joined),
            'mine' => $isRequester ? 'requester' : ($isFollower ? 'follower' : null),
            'followers' => $admin ? $joined : null,
            // An uploaded book is matched on its own page; an audiobook
            // request is looked for on the audiobooks page (admin).
            'review_url' => match (true) {
                $admin && $request->isUpload() => Presenter::url(route('books.review', $request->id, false)),
                $admin && $request->isAudiobook() && $pending => Presenter::url(route('audiobooks.manage', ['request' => $request->id], false)),
                default => null,
            },
            // A book asked for by title: no ePub yet (the owner finds and uploads one).
            'wanted' => $request->isWanted(),
            'requested_categories' => $categories[(int) $request->id] ?? [],
            'audiobook_id' => $request->audiobook_id !== null ? (int) $request->audiobook_id : null,
            'release_date' => $request->release_date?->toDateString(),
            'unreleased' => $request->isUnreleased(),
            'release_date_by_owner' => (bool) $request->release_date_by_owner,
            'library_novel_id' => $admin ? ($libraryBooks[(int) $request->id] ?? null) : null,
            'catalogue_links' => $catalogueLinks[(int) $request->id] ?? [],
            'author_links' => static::authorLinks($request),
        ];
    }

    /**
     * The author's page (/series/authors?author=) of a book or audiobook
     * request: one link per person, as the series page's. A field naming one
     * person keeps its own text. [] for no author, and for the other media:
     * that page knows the authors of books and audiobooks only.
     *
     * @return list<array{name: string, url: string}>
     */
    private static function authorLinks(NovelRequest $request): array
    {
        if (!$request->isUpload() && !$request->isAudiobook()) {
            return [];
        }
        $people = AuthorNames::listed($request->author);

        return array_map(fn(string $person) => [
            'name' => count($people) === 1 ? (string) $request->author : $person,
            'url' => Presenter::url(route('series.authors', ['author' => $person], false)),
        ], $people);
    }

    /** One shortlist entry (admin view); `index` is what approve's `candidate` takes. */
    public static function candidate(array $c, int $index): array
    {
        return [
            'index' => $index,
            'source' => (string) ($c['source'] ?? ''),
            'source_name' => (string) ($c['source_name'] ?? ''),
            'url' => (string) ($c['url'] ?? ''),
            'title' => (string) ($c['title'] ?? ''),
            'chapters' => isset($c['chapters']) ? (int) $c['chapters'] : null,
            'status' => $c['status'] ?? null,
            'languages' => array_values((array) ($c['languages'] ?? [])),
            'chapters_available' => isset($c['chapters_available']) ? (int) $c['chapters_available'] : null,
            'highest_chapter' => $c['highest_chapter'] ?? null,
            'gaps' => isset($c['gaps']) ? (int) $c['gaps'] : null,
            'updated_at' => Presenter::timestamp($c['updated_at'] ?? null),
            'error' => $c['error'] ?? null,
            'reason' => $c['reason'] ?? null,
        ];
    }
}
