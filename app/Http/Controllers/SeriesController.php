<?php

namespace App\Http\Controllers;

use App\Audiobooks\ListeningProgress;
use App\Books\Hardcover;
use App\Books\SeriesCatalogue;
use App\Books\SeriesPage;
use App\BookSeriesInfo;
use App\Support\CurrentReader;
use Illuminate\Http\Request;

/**
 * The series page of a BOOK series (/series?name=, every reader): what the
 * catalogue knows of it, and its reading order with the library's books
 * and audiobooks side by side and the missing ones to request
 * (App\Books\SeriesPage, the builder GET /api/v1/series uses too).
 *
 * The owner also refreshes it from Hardcover (queued) and edits its
 * description (kept by later refreshes; emptied, the next refresh fills it).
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
