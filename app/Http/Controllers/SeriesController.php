<?php

namespace App\Http\Controllers;

use App\Audiobooks\ListeningProgress;
use App\Books\Hardcover;
use App\Books\SeriesCatalogue;
use App\Books\SeriesIndex;
use App\Books\SeriesList;
use App\Books\SeriesPage;
use App\BookSeriesInfo;
use App\Services\CatalogueLinks;
use App\Support\CurrentReader;
use Illuminate\Http\Request;

/**
 * The series page of a BOOK series (/series?name=, every reader): what the
 * catalogue knows of it, and its reading order with the library's books
 * and audiobooks side by side and the missing ones to request
 * (App\Books\SeriesPage, the builder GET /api/v1/series uses too).
 *
 * And every series of the library under its authors (/series/authors, every
 * reader; App\Books\SeriesIndex), or one author's (?author=).
 *
 * The owner also refreshes it from Hardcover (queued), edits its
 * description (kept by later refreshes; emptied, the next refresh fills it)
 * and gives it a book list (App\Books\SeriesList: for a series no catalogue
 * lists; kept by later refreshes; emptied, the next refresh takes
 * Hardcover's).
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
            // Without a Hardcover page of its own (the "From Hardcover" line links that): a search there.
            'catalogueLinks' => $series['url'] ? [] : CatalogueLinks::forSeries($series['name'], $series['author'] ?? null, $series['info'] ?? null),
        ]);
    }

    /**
     * Every series by author. ?author= (a name as a book or the series page
     * writes it) shows that author's heading only, or each one's of a field
     * naming several; a name nobody in the library has shows every author,
     * with a word about it.
     */
    public function authors(Request $request)
    {
        $author = $request->query('author');
        $author = is_string($author) && mb_check_encoding($author, 'UTF-8') ? trim($author) : '';
        $author = $author !== '' && mb_strlen($author) <= 255 ? $author : null;

        $index = SeriesIndex::byAuthor();
        $matching = $author !== null ? SeriesIndex::authorsMatching($index['authors'], $author) : [];

        return view('series.authors', [
            'authors' => $matching !== [] ? $matching : $index['authors'],
            // "Unknown author" is a heading, not an author.
            'totalAuthors' => count(array_filter($index['authors'], fn(array $a) => $a['key'] !== '')),
            'totalSeries' => $index['series'],
            'author' => $author,
            'filtered' => $matching !== [],
            'notFound' => $author !== null && $matching === [],
        ]);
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
}
