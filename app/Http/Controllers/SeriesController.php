<?php

namespace App\Http\Controllers;

use App\Audiobooks\ListeningProgress;
use App\BookAuthorCatalogue;
use App\Books\AuthorCatalogue;
use App\Books\AuthorNames;
use App\Books\AuthorPage;
use App\Books\AuthorWorks;
use App\Books\Hardcover;
use App\Books\SeriesCatalogue;
use App\Books\SeriesIndex;
use App\Books\SeriesList;
use App\Books\SeriesPage;
use App\BookSeriesInfo;
use App\Services\CatalogueLinks;
use App\Services\Requests\OwnerAdd;
use App\Services\Requests\RequestRefused;
use App\Support\CurrentReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The series page of a BOOK series (/series?name=, every reader): what the
 * catalogue knows of it, and its reading order with the library's books
 * and audiobooks side by side and the missing ones to request
 * (App\Books\SeriesPage, the builder GET /api/v1/series uses too).
 *
 * And every series of the library under its authors (/series/authors, every
 * reader; App\Books\SeriesIndex), as a table or a grid of authors, or one author's page (?author=,
 * App\Books\AuthorPage): the library's series of theirs and those Hardcover
 * lists that it lacks. There the owner says which Hardcover author it is,
 * asks again, hides Hardcover's list, or adds a series' missing books.
 *
 * The owner also refreshes it from Hardcover (queued), edits its
 * description (kept by later refreshes; emptied, the next refresh fills it)
 * and gives it a book list (App\Books\SeriesList: for a series no catalogue
 * lists; kept by later refreshes; emptied, the next refresh takes
 * Hardcover's). The owner's "Add" on a missing book puts it straight on the
 * wanted list (Requests::addWanted()), with no request to review.
 */
class SeriesController extends Controller
{
    public function show(Request $request, ListeningProgress $progress)
    {
        $name = is_string($request->query('name')) ? trim($request->query('name')) : '';
        $series = $name !== '' ? SeriesPage::build($name) : null;
        abort_if($series === null, 404);
        // First visit before the catalogue was asked: queued, never asked here.
        SeriesPage::queueFirstRefresh($series['info'], $series['name']);

        $audiobookIds = [];
        foreach ($series['entries'] as $entry) {
            foreach ($entry['audiobooks'] as $a) {
                $audiobookIds[] = (int) $a->id;
            }
        }

        return view('series.show', [
            'series' => $series,
            // The reader's reading index (the Library's, cached) and listening rows.
            'reading' => NovelController::libraryReading()['reading'],
            'listening' => $progress->forMany(app(CurrentReader::class)->id(), $audiobookIds),
            'hardcover' => Hardcover::enabled(),
            // The owner's missing rows: Add (while requests are on), and which of them have an open request already.
            'canAdd' => Gate::allows('admin') && (bool) config('novarr.requests.enabled', true),
            'wantedTitles' => Gate::allows('admin') ? OwnerAdd::open() : [],
            // Without a Hardcover page of its own (the "From Hardcover" line links that): a search there.
            'catalogueLinks' => $series['url'] ? [] : CatalogueLinks::forSeries($series['name'], $series['author'] ?? null, $series['info'] ?? null),
        ]);
    }

    /**
     * Every series by author. ?author= (a name as a book or the series page
     * writes it) shows that author's page, or each one's in turn of a field
     * naming several; a name nobody in the library has shows every author,
     * with a word about it.
     */
    public function authors(Request $request)
    {
        $author = $request->query('author');
        $author = is_string($author) && mb_check_encoding($author, 'UTF-8') ? trim($author) : '';
        $author = $author !== '' && mb_strlen($author) <= 255 ? $author : null;

        $owner = Gate::allows('admin');
        $pages = $author === null ? [] : array_values(array_filter(array_map(
            fn(string $key) => AuthorPage::build($key, $owner),
            AuthorPage::keysFor($author),
        )));
        if ($pages !== []) {
            foreach ($pages as $page) {
                // First visit before Hardcover was asked: queued, never asked here.
                AuthorCatalogue::queueFirstLookup($page['name']);
            }

            return view('series.author', [
                'pages' => $pages,
                'author' => $author,
                'canAdd' => $owner && (bool) config('novarr.requests.enabled', true),
            ]);
        }

        // Explicit ?view= wins, otherwise the last choice of this page (its own: not the Books library's).
        $view = $request->query('view');
        if (!in_array($view, ['grid', 'table'], true)) {
            $view = session('series_authors_view', 'table');
        }
        session(['series_authors_view' => $view]);

        $sort = $request->query('sort');
        $sort = in_array($sort, SeriesIndex::SORTS, true) ? $sort : 'author';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        $index = SeriesIndex::byAuthor();

        return view('series.authors', [
            'authors' => $index['authors'],
            'view' => $view,
            'sort' => $sort,
            'dir' => $dir,
            'rows' => $view === 'table' ? SeriesIndex::rows($index['authors'], $sort, $dir) : [],
            // A card's cover: the first book of the author's first series, all read at once.
            'covers' => $view === 'grid' ? AuthorPage::firstBooks(array_values(array_unique(array_map(fn(array $a) => $a['series'][0]['key'], $index['authors'])))) : [],
            // "Unknown author" is a heading, not an author.
            'totalAuthors' => count(array_filter($index['authors'], fn(array $a) => $a['key'] !== '')),
            'totalSeries' => $index['series'],
            'author' => $author,
            'notFound' => $author !== null,
        ]);
    }

    /** The owner: this is the author's page on Hardcover (its address). The list is fetched in the background. */
    public function linkAuthor(Request $request, AuthorCatalogue $catalogue)
    {
        $data = $request->validate(['address' => 'required|string|max:500']);
        $row = $this->authorRow($request);
        $linked = $catalogue->linkBySlug($row, trim($data['address']));
        if ($linked !== true) {
            return $this->toAuthor($row)->with('error', $linked === null
                ? 'Hardcover could not be asked. Try again later.'
                : "That is not an author's page on Hardcover.");
        }
        // Held apart from a refresh, and from another address, of the last minute: this author's list is not fetched yet.
        AuthorCatalogue::queueRefresh($row->name, 60, 'link:' . sha1((string) $row->hardcover_slug));

        return $this->toAuthor($row)->with('success', "Linked to " . ($row->hardcover_name ?: $row->name) . " on Hardcover: the list is being fetched, reload in a minute.");
    }

    /** The owner: which Hardcover author it is, is worked out again. */
    public function unlinkAuthor(Request $request, AuthorCatalogue $catalogue)
    {
        $row = $this->authorRow($request);
        $catalogue->unlink($row);
        AuthorCatalogue::queueRefresh($row->name, 60, 'unlink');

        return $this->toAuthor($row)->with('success', 'Back to automatic: the author is being looked up again.');
    }

    /** The owner: ask Hardcover again about the author (queued). */
    public function refreshAuthor(Request $request)
    {
        $row = $this->authorRow($request);
        if (!AuthorCatalogue::enabled()) {
            return $this->toAuthor($row)->with('error', Hardcover::enabled()
                ? "Hardcover's lists of authors' series are switched off (NOVARR_BOOKS_AUTHOR_CATALOGUE)."
                : 'Hardcover is not set up (NOVARR_HARDCOVER_TOKEN).');
        }
        $queued = AuthorCatalogue::queueRefresh($row->name);

        return $this->toAuthor($row)
            ->with('success', $queued ? "“{$row->name}” is being refreshed from Hardcover: reload in a minute." : "“{$row->name}” is already being refreshed.");
    }

    /** The owner: the author picked by name alone is the right one. */
    public function confirmAuthor(Request $request, AuthorCatalogue $catalogue)
    {
        $row = $this->authorRow($request);
        $confirmed = $catalogue->confirm($row);

        return $this->toAuthor($row)->with($confirmed ? 'success' : 'error', $confirmed
            ? ($row->hardcover_name ?: $row->name) . ' on Hardcover is kept as this author.'
            : 'No Hardcover author has been picked for this author yet.');
    }

    /** The owner: Hardcover's list of the author off the page, or back on it. */
    public function hideAuthor(Request $request)
    {
        $row = $this->authorRow($request);
        $hide = $row->hidden_by_owner_at === null;
        $row->forceFill(['hidden_by_owner_at' => $hide ? now() : null])->save();

        return $this->toAuthor($row)
            ->with('success', $hide ? "Hardcover's list is hidden for {$row->name}." : "Hardcover's list is shown again for {$row->name}.");
    }

    /**
     * The owner's "Add all" on a Hardcover series of an author's page: its
     * missing books on the wanted list, searched one after another
     * (OwnerAdd::allOf()). Which books is worked out here, never posted.
     */
    public function wantAll(Request $request, OwnerAdd $add)
    {
        abort_unless(config('novarr.requests.enabled', true), 404);
        $data = $request->validate(['author' => 'required|string|max:255', 'hardcover_id' => 'required|integer']);
        $page = AuthorPage::build(AuthorNames::listingKey($data['author']), true);
        $card = $page !== null ? AuthorPage::card($page, (int) $data['hardcover_id']) : null;
        abort_if($card === null, 404);

        $back = redirect()->route('series.authors', ['author' => $page['name']]);
        if (($refusal = AuthorPage::addAllRefusal($page)) !== null) {
            return $back->with('error', $refusal);
        }
        try {
            $made = $add->allOf(app(CurrentReader::class)->user(), $card, $page['name']);
        } catch (RequestRefused $refused) {
            return $back->with('error', $refused->getMessage());
        }

        return $back->with($made['added'] === 0 && $made['refused'] !== [] ? 'error' : 'success', $made['message']);
    }

    /** The owner: ask Hardcover again (queued), back to the page with a word. */
    public function refresh(Request $request)
    {
        $info = $this->info($request);
        if (!Hardcover::enabled()) {
            return back()->with('error', 'Hardcover is not set up (NOVARR_HARDCOVER_TOKEN).');
        }
        $queued = SeriesPage::queueRefresh($info->name);

        return redirect()->route('series.show', ['name' => $info->name])
            ->with('success', $queued ? "“{$info->name}” is being refreshed from Hardcover: reload in a minute." : "“{$info->name}” is already being refreshed.");
    }

    /** The owner's description: saved and kept by refreshes; empty clears it for the next refresh. */
    public function description(Request $request)
    {
        $data = $request->validate(['description' => 'nullable|string|max:10000']);
        $info = $this->info($request);
        $text = trim(str_replace("\r\n", "\n", (string) ($data['description'] ?? '')));
        $info->forceFill($text === ''
            ? ['description' => null, 'description_edited_at' => null]
            : ['description' => $text, 'description_edited_at' => now()])->save();

        return redirect()->route('series.show', ['name' => $info->name])
            ->with('success', $text === '' ? 'Description cleared: the next refresh fills it from Hardcover.' : 'Description saved.');
    }

    /**
     * The owner's book list (SeriesList::parse()): stored as the entries,
     * with the book count (whole numbers from 1), kept by refreshes. No work
     * is moved into the series by it. Empty (or nothing read): cleared, and
     * the next refresh takes Hardcover's.
     */
    public function entries(Request $request)
    {
        $data = $request->validate(['entries' => 'nullable|string|max:60000']);
        $info = $this->info($request);
        $parsed = SeriesList::parse((string) ($data['entries'] ?? ''));

        if ($parsed === []) {
            $values = ['entries' => null, 'entries_edited_at' => null];
            if ($info->hasOwnersList()) {
                $values['books_count'] = null;
            }
            $info->forceFill($values)->save();

            return redirect()->route('series.show', ['name' => $info->name])
                ->with('success', Hardcover::enabled() ? 'Book list cleared: the next refresh takes Hardcover\'s.' : 'Book list cleared.');
        }

        // The series' author on every entry (the row's, else the one the page names), as the catalogue's entries carry theirs.
        $author = trim((string) $info->author);
        if ($author === '') {
            $author = trim((string) (SeriesPage::build((string) $info->name)['author'] ?? ''));
        }
        $entries = array_map(fn(array $e) => [
            'position' => $e['position'],
            'title' => $e['title'],
            'authors' => $author !== '' ? [$author] : [],
            'year' => null,
            'cover_url' => null,
        ], $parsed);
        $books = count(array_filter($entries, fn(array $e) => $e['position'] !== null && $e['position'] >= 1
            && abs($e['position'] - round($e['position'])) < 0.005));

        // entries_edited_at alone says the list is the owner's: the row's source (where its other details came from) is not touched.
        $info->forceFill(['entries' => $entries, 'entries_edited_at' => now(), 'books_count' => $books > 0 ? $books : null])->save();
        $count = count($entries);

        return redirect()->route('series.show', ['name' => $info->name])
            ->with('success', 'Book list saved: ' . number_format($count) . ' ' . ($count === 1 ? 'book' : 'books') . '.');
    }

    /**
     * The owner's "Add" on a missing book: straight on the wanted list
     * (OwnerAdd::one()). JSON for the page script (series-want.js):
     * {state: added | already, message, label, request_id}, a refusal as
     * {message, code, ...}; otherwise back to the page with a word. A 404
     * while requests are switched off (novarr.requests.enabled), as the
     * Requests page is.
     */
    public function want(Request $request, OwnerAdd $add)
    {
        abort_unless(config('novarr.requests.enabled', true), 404);
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'author' => 'nullable|string|max:255',
            'cover_url' => 'nullable|string|max:2000',
        ]);

        try {
            $made = $add->one(app(CurrentReader::class)->user(), $data['title'], $data['author'] ?? null, $data['cover_url'] ?? null);
        } catch (RequestRefused $refused) {
            return $request->expectsJson() ? $refused->toResponse() : back()->with('error', $refused->getMessage());
        }

        return $request->expectsJson() ? response()->json($made) : back()->with('success', $made['message']);
    }

    /** The posted series' row (made when the library has the series but no row yet); 404 otherwise. */
    private function info(Request $request): BookSeriesInfo
    {
        $name = is_string($request->input('name')) ? trim($request->input('name')) : '';
        $info = BookSeriesInfo::findByName($name);
        if ($info === null) {
            $series = $name !== '' ? SeriesPage::build($name) : null;
            abort_if($series === null, 404);
            SeriesCatalogue::sync();
            $info = BookSeriesInfo::findByName($name);
            abort_if($info === null, 404);
        }

        return $info;
    }

    /** The posted author's row (made when the library has the author but no row yet); 404 without such an author. */
    private function authorRow(Request $request): BookAuthorCatalogue
    {
        $name = $request->validate(['author' => 'required|string|max:255'])['author'];
        abort_if(AuthorWorks::of($name) === null, 404);
        // Made when the author has none yet: this one row, not the whole table brought in line.
        $row = AuthorCatalogue::rowFor($name);
        abort_if($row === null, 404);

        return $row;
    }

    private function toAuthor(BookAuthorCatalogue $row): RedirectResponse
    {
        return redirect()->route('series.authors', ['author' => $row->name]);
    }
}
