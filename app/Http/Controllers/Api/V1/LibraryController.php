<?php

namespace App\Http\Controllers\Api\V1;

use App\Comics\MissingIssues;
use App\Console\Commands\ChapterScraper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NovelController;
use App\Novel;
use App\NovelChapter;
use App\Scraping\SourceUnavailable;
use App\Services\CatalogueLinks;
use App\Services\ReadState;
use App\Support\CurrentReader;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Read endpoints of the native app's API (v1): server identity, the whole
 * library, Home, one novel and its chapter list. Thin: the figures come from
 * the same queries and caches as the web pages.
 */
class LibraryController extends Controller
{
    /** GET /api/v1/meta — lets the app verify a server URL. */
    public function meta(\Illuminate\Http\Request $request): JsonResponse
    {
        return response()->json([
            'app' => 'novarr',
            'api_version' => 1,
            'server_version' => static::serverVersion(),
            // The same value on every address of this install, so a client
            // can tell "same server, new address" from a different server.
            // Derived from the app key, never the key itself.
            'instance' => substr(hash('sha256', 'novarr-instance|' . (string) config('app.key')), 0, 16),
            // The published Android APKs (null when there is none), so the
            // sideloaded app can tell a newer build exists. `android` is the
            // legacy channel (apps of the old package read it), `android_app`
            // the current app's (App\Support\AndroidApp).
            'android' => \App\Support\AndroidApp::metaAndroid($request),
            'android_app' => \App\Support\AndroidApp::metaAndroidApp($request),
            // Auth contract: clients show sign-in only when required.
            'auth' => [
                // The public address only serves signed-in accounts: there it
                // is always required, and only available while sign-in is on
                // (off: "This server is not accepting sign-ins at this address.").
                'required' => \App\Support\AuthMode::required() || \App\Support\PublicAddress::current(),
                'available' => \App\Support\AuthMode::required() || !\App\Support\PublicAddress::current(),
                // A sign-in code follows the password here (App\Services\SecondStep).
                'second_step' => \App\Services\SecondStep::requiredFor($request),
                'methods' => ['password', 'pairing'],
            ],
            // Reader requests (search, request, notifications feed) are offered.
            'requests' => (bool) config('novarr.requests.enabled', true),
            // Reading lists (GET /api/v1/lists …) are offered.
            'lists' => true,
            // `category_prompt` on GET /api/v1/home, and PATCH /api/v1/home/preferences, are offered.
            'home_prefs' => true,
            // GET /api/v1/updates (new chapters to read) is offered.
            'updates' => true,
            // Books (medium "book"): ?medium=book and ?medium=text (novels and
            // books) are accepted on /novels and /home. A client checks this
            // before asking for them: an older server answers 422.
            'books' => true,
            // Audiobooks (GET /api/v1/audiobooks …, `audiobook` on novel payloads) are offered.
            'audiobooks' => true,
            // Sending books: the app's "Share to Novarr" limits, and the books email address.
            'book_uploads' => [
                'max_mb' => \App\Http\Controllers\BookUploadController::maxMb(),
                'max_files' => BookUploadController::maxFiles(),
                'email' => \App\Books\BookInbox::enabled() ? \App\Books\BookInbox::address() : null,
            ],
            // GET /api/v1/chapters/{id}/cbz (a manga chapter as a CBZ, Api\V1\MangaCbzController) is offered.
            'manga_cbz' => true,
            // Comics & graphic novels (medium "comic", page chapters like manga):
            // ?medium=comic on the listings, requests of medium "comic".
            'comics' => true,
            // GET /api/v1/search (full-text search in chapters) is offered.
            'search' => true,
            // The built-in "Favourites" list (GET /api/v1/favourites, PUT / DELETE
            // /api/v1/novels/{id}/favourite, `favourite` on novel summaries) is offered.
            'favourites' => true,
            // GET /api/v1/series/authors (book series under their authors) and
            // GET /api/v1/authors/catalogue (an author's page) are offered.
            'series_authors' => true,
            // That page also lists the series Hardcover has for an author and the
            // library lacks (false: Hardcover is not set up, or switched off).
            'author_catalogue' => \App\Books\AuthorCatalogue::enabled(),
            // The summaries carry what the Library's filters read (`genres`,
            // `fiction`, `publisher`). Informational: a client offers a filter
            // when the data it loaded can answer it.
            'library_filters' => true,
        ]);
    }

    /**
     * GET /api/v1/novels — every novel, last read first, then name (the
     * Library's default "read" sort). A fixed number of statements whatever
     * the library size.
     */
    public function novels(\Illuminate\Http\Request $request): JsonResponse
    {
        $medium = Presenter::medium($request);
        $context = Presenter::context();
        $novels = Presenter::loadNovels()->filter(fn(Novel $n) => Presenter::inMedium($n->medium, $medium));
        $ordered = NovelController::sortLibraryIds($novels->values(), $context['aggregates'], 'read');

        return response()->json([
            'novels' => array_map(fn(int $id) => Presenter::summary($novels->get($id), $context), $ordered),
        ]);
    }

    /**
     * GET /api/v1/home — the web Home's Continue and New chapters, plus
     * totals, the "Want to read" shelf and `category_prompt`: whether the
     * reader wants the "Create your first category" suggestion (true unless
     * they hid it; a client shows it only while they have no category).
     */
    public function home(\Illuminate\Http\Request $request, HomeController $home): JsonResponse
    {
        $medium = Presenter::medium($request);
        $continue = $home->continueShelf();
        $groups = $home->newChapterGroups($continue);

        // Manga only on request (?medium=manga|all): the shelves are the web
        // Home's, so they are filtered here.
        $candidateIds = array_values(array_unique(array_merge(
            array_map(fn($item) => (int) $item['novel']->id, $continue),
            array_map(fn($g) => (int) $g['novel_id'], $groups)
        )));
        $media = $candidateIds === [] ? collect() : Novel::withTrashed()->whereIn('id', $candidateIds)->pluck('medium', 'id');
        $keep = fn(int $id) => Presenter::inMedium($media->get($id), $medium);
        $continue = array_values(array_filter($continue, fn($item) => $keep((int) $item['novel']->id)));
        $groups = array_values(array_filter($groups, fn($g) => $keep((int) $g['novel_id'])));
        // The web page lists the novels you are reading first, then the rest.
        $groups = array_merge(
            array_values(array_filter($groups, fn($g) => $g['reading'])),
            array_values(array_filter($groups, fn($g) => !$g['reading']))
        );

        $context = Presenter::context();
        $ids = array_merge(
            array_map(fn($item) => (int) $item['novel']->id, $continue),
            array_map(fn($g) => (int) $g['novel_id'], $groups)
        );
        $novels = Presenter::loadNovels(array_values(array_unique($ids)));

        // The groups carry chapter ids only: their refs in one query.
        $firstIds = array_values(array_filter(array_map(fn($g) => $g['read_from_id'] ?? null, $groups)));
        $firsts = $firstIds === [] ? collect() : NovelChapter::whereIn('id', $firstIds)
            ->get(['id', 'chapter', 'book', 'label'])
            ->keyBy('id');

        $out = ['continue' => [], 'new_chapters' => []];
        foreach ($continue as $item) {
            if ($novel = $novels->get($item['novel']->id)) {
                $out['continue'][] = [
                    'novel' => Presenter::summary($novel, $context),
                    'chapter' => Presenter::chapterRef($item['next']),
                ];
            }
        }
        foreach ($groups as $g) {
            if ($novel = $novels->get($g['novel_id'])) {
                $first = isset($g['read_from_id']) ? $firsts->get($g['read_from_id']) : null;
                // Nothing to read yet (every new chapter still queued) or
                // nothing left to read (caught up): not news for a reader.
                // The web Home keeps such rows: its table is the owner's
                // download status.
                if ((int) $g['downloaded'] === 0 || $first === null) {
                    continue;
                }
                $out['new_chapters'][] = [
                    'novel' => Presenter::summary($novel, $context),
                    'count' => (int) $g['downloaded'],
                    'first_chapter' => $first ? Presenter::chapterRef($first) : null,
                ];
            }
        }

        $out['stats'] = [
            'novels' => $medium === 'all'
                ? count($context['reading'])
                : Novel::whereIn('id', array_keys($context['reading']))->whereIn('medium', Presenter::mediaFor($medium))->count(),
            'chapters_downloaded' => (int) $context['totals']['downloaded'],
            'chapters_queued' => (int) $context['totals']['queued'],
        ];

        // The reader's "Want to read" shelf (newest first, this medium), and
        // how many it holds in all (the shelf's "See all").
        $wanted = Presenter::wantToReadShelf(app(ReadState::class)->userId(), $medium, \App\Http\Controllers\HomeController::WANT_TO_READ_SHELF, $context);
        $out['want_to_read'] = $wanted['items'];
        $out['want_to_read_count'] = $wanted['count'];
        $out['category_prompt'] = app(CurrentReader::class)->user()->showsCategoryPrompt();

        return response()->json($out);
    }

    /**
     * PATCH /api/v1/home/preferences {category_prompt} — {category_prompt}:
     * show or hide the "Create your first category" suggestion, for this
     * account everywhere (422 when missing or not a boolean). The "Want to
     * read" and "Favourites" shelves are their lists' hidden_on_home
     * (PATCH /api/v1/lists/{list}).
     */
    public function updateHomePreferences(\Illuminate\Http\Request $request, CurrentReader $reader): JsonResponse
    {
        $request->validate(['category_prompt' => 'required|boolean']);
        $user = $reader->user();
        $user->setCategoryPrompt($request->boolean('category_prompt'));

        return response()->json(['category_prompt' => $user->showsCategoryPrompt()]);
    }

    /**
     * GET /api/v1/novels/{id} — a summary plus synopsis, source and parked
     * chapters; last, catalogue_links [{catalogue, label, url, exact, kind}]:
     * its pages on the catalogues; with no catalogue page, a search (exact
     * false) is the last one (App\Services\CatalogueLinks). Where chapters
     * are fetched from is the owner's to see, as on the web: source_url is
     * null for a reader, source_unavailable.message says "the source"
     * instead of its host, and links of kind "source" are left out.
     */
    public function show($id): JsonResponse
    {
        // translator_url and the comicvine_* ones used below are among the links' columns.
        $novel = Presenter::loadNovels([(int) $id], [
            'description', 'source_fail_streak', 'source_recheck_at', 'start_year', 'comicvine_issues',
            ...array_diff(CatalogueLinks::NOVEL_COLUMNS, Presenter::SUMMARY_COLUMNS),
        ])
            ->get((int) $id);
        abort_if($novel === null, 404);

        $isAdmin = Gate::allows('admin');
        $synopsis = NovelController::cleanSynopsis($novel->description, $novel->name);

        $unavailable = null;
        if ((int) $novel->source_fail_streak > 0) {
            $parked = SourceUnavailable::parkedCounts([(int) $novel->id])[(int) $novel->id] ?? null;
            if ($parked && $parked['count'] > 0) {
                $unavailable = [
                    'count' => $parked['count'],
                    'message' => ChapterScraper::sourceUnavailableMessage(
                        $parked['count'],
                        $isAdmin ? (parse_url((string) $novel->translator_url, PHP_URL_HOST) ?: null) : null,
                        Carbon::parse($novel->source_recheck_at ?? now())
                    ),
                ];
            }
        }

        $body = Presenter::summary($novel, Presenter::context()) + [
            'description' => $synopsis === null ? null : static::plainText($synopsis),
            'source_url' => $isAdmin ? ($novel->translator_url ?: null) : null,
            'source_unavailable' => $unavailable,
            // Whole issue numbers a comic has no row for, as runs ({from, to, count}); [] otherwise.
            'missing_issues' => MissingIssues::forNovel($novel),
        ];
        if ($novel->isComic()) {
            // A comic's run (App\Comics\ComicIdentity), with the summary's
            // `publisher`: only for comics, so other media keep their shape.
            $body += [
                'start_year' => $novel->start_year ? (int) $novel->start_year : null,
                // The run's issue count on Comic Vine (null: not identified).
                'issue_count' => $novel->comicvine_issues !== null ? (int) $novel->comicvine_issues : null,
                'comicvine_url' => \App\Comics\ComicIdentity::url($novel),
            ];
        }
        $body['catalogue_links'] = CatalogueLinks::forNovel($novel, $isAdmin);

        return response()->json(['novel' => $body]);
    }

    /** GET /api/v1/novels/{id}/chapters — the whole list in reading order, blacklisted excluded. */
    public function chapters($id): JsonResponse
    {
        abort_unless(Novel::whereKey($id)->exists(), 404);

        $chapters = NovelChapter::where('novel_id', $id)
            ->where('blacklist', 0)
            ->ordered()
            ->select(Presenter::chapterColumns())
            ->get();
        app(ReadState::class)->load($chapters, null, (int) $id);

        return response()->json(['chapters' => $chapters->map(fn(NovelChapter $c) => Presenter::chapterSummary($c))]);
    }

    /** Synopsis HTML as plain text: paragraphs separated by a blank line. */
    private static function plainText(string $html): string
    {
        $html = preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = preg_replace('#</(p|div|li|h[1-6]|blockquote)\s*>#i', "\n\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(fn($l) => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)), explode("\n", $text));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /**
     * config('app.version') when set, else the checked-out commit's short
     * sha read from .git (no process spawned), else null (a Docker image
     * ships without .git).
     */
    private static function serverVersion(): ?string
    {
        if ($version = config('app.version')) {
            return (string) $version;
        }

        $git = base_path('.git');
        $head = @file_get_contents($git . '/HEAD');
        if (!is_string($head)) {
            return null;
        }
        $head = trim($head);
        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            $sha = @file_get_contents($git . '/' . $ref);
            if (!is_string($sha) && is_string($packed = @file_get_contents($git . '/packed-refs'))) {
                $sha = preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/m', $packed, $m) ? $m[1] : null;
            }
            $head = is_string($sha) ? trim($sha) : '';
        }

        return preg_match('/^[0-9a-f]{7,}$/', $head) ? substr($head, 0, 7) : null;
    }
}
