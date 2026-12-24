<?php

namespace App\Downloads;

use App\DownloadEvent;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Novel;
use App\NovelRequest;
use App\Services\Requests\ReleaseDates;
use App\Support\CurrentReader;
use App\User;
use Illuminate\Support\Facades\Log;

/**
 * One search for a wanted item (App\DownloadWanted), automatic (the
 * scheduled `downloads:search-wanted`, the job when an item becomes wanted
 * or a grab of it failed) or the owner's "Search now":
 *
 *   1. skipped when it is gone or no longer wanted, while its request is
 *      not out yet (NovelRequest::isUnreleased(): held until the release
 *      day, WantedList::heldUntil(); not counted as a search, no backoff,
 *      no budget; the owner's "Search now" too: there is nothing to find,
 *      and the owner is told the day and that Release date on the Requests
 *      page changes it), while a grab of it is still downloading or waiting
 *      to be imported, and (automatic only) once today's search cap is
 *      reached (App\Downloads\SearchBudget). Before the held check, a
 *      search (automatic or the owner's) of a request whose release day was
 *      never looked up (no date, never checked, not dated by the owner)
 *      looks it up once (App\Services\Requests\ReleaseDates::check(); a
 *      failure is logged and the search goes on);
 *   2. Prowlarr is searched (App\Downloads\DownloadSearch: the results stay
 *      on the server, for the interactive search too);
 *   3. with auto_grab, the first confident result (DownloadProfile::picks():
 *      not blocklisted, exact title and author, an allowed format…) is
 *      grabbed (auto); a client that refuses it moves on to the next one;
 *   4. nothing confident but results: needs_choice (the owner picks on the
 *      item's page; told once, App\Console\Commands\SearchWantedCommand's
 *      digest); nothing at all: wait;
 *   5. the next search follows the backoff (WantedList::nextSearchOf()).
 *
 * @return array{status: string, message: string, grab?: DownloadGrab, search_id?: string}
 *   status: grabbed | needs_choice | nothing | error | busy | capped | gone
 *   | unreleased (not out yet: automatic "Not out yet: searched from <date>.";
 *   the owner's WantedList::notOutYetMessage())
 */
class WantedSearcher
{
    public function __construct(private DownloadSearch $search, private Grabber $grabber)
    {
    }

    public function search(DownloadWanted $row, bool $automatic = true): array
    {
        if ($row->isSeriesIssues()) {
            // A series' missing comic issues: its own rules (what may be grabbed for it).
            return app(ComicIssueFinder::class)->searchRow($row, $automatic);
        }
        // A request's row (a wanted book, a comic, an audiobook request,
        // which may carry its library book too), or a book's audiobook.
        $byRequest = in_array($row->kind, [DownloadGrab::KIND_EBOOK, DownloadGrab::KIND_COMIC], true) || $row->isAudiobookRequest();
        $request = $byRequest ? NovelRequest::find($row->novel_request_id) : null;
        $novel = $row->kind === DownloadGrab::KIND_AUDIOBOOK && $row->novel_id ? Novel::find($row->novel_id) : null;
        if ($byRequest && ($request === null || !$request->isPending() || !$request->isWanted() || Grabber::kindForRequest($request) !== $row->kind)) {
            $request !== null && $request->isAudiobook() ? WantedList::dropRequest($request) : $row->delete();

            return ['status' => 'gone', 'message' => 'It is no longer wanted.'];
        }
        if (!$byRequest && $row->kind === DownloadGrab::KIND_AUDIOBOOK && ($novel === null || WantedList::bookHasAudiobook((int) $novel->id))) {
            $row->delete();

            return ['status' => 'gone', 'message' => 'It is no longer wanted.'];
        }
        if ($request !== null && ReleaseDates::needsFirstLookup($request)) {
            // Its release day was never looked up (made without a date):
            // once, now (before the owner's first "Search now" too: the same
            // first search), so a title not out yet is held below rather
            // than searched. Never throws: a failed lookup is logged, the
            // request marked checked, and the search goes ahead.
            app(ReleaseDates::class)->check($request);
            $row->setRelation('request', $request);
        }
        if (($held = WantedList::heldUntil($row)) !== null) {
            // Not out yet: nothing to find before its day, whoever asks.
            $row->forceFill(['next_search_at' => $held, 'needs_choice' => false])->save();

            return ['status' => 'unreleased', 'message' => $automatic || $request === null
                ? 'Not out yet: searched from ' . $held->format('j M Y') . '.'
                : WantedList::notOutYetMessage($request)];
        }
        if (($busy = $row->busyGrab()) !== null) {
            return ['status' => 'busy', 'message' => 'A download of it is under way: ' . Downloads::statusLine($busy) . '.'];
        }
        if ($automatic && !SearchBudget::available()) {
            return ['status' => 'capped', 'message' => 'Today\'s search limit (' . DownloadProfile::searchesPerDay() . ') is reached; it is searched tomorrow.'];
        }

        if ($automatic && $row->bulk) {
            // One of many added together: within their share of the day, whoever starts the search (the run, or a new lot's job).
            if (!SearchBudget::bulkAvailable()) {
                return ['status' => 'capped', 'message' => 'Books added many at a time have used their share of today\'s searches (' . SearchBudget::bulkPerDay() . '); it is searched tomorrow.'];
            }
            SearchBudget::recordBulk();
        }
        try {
            $search = $this->search->run($row->kind, '', $request, $novel);
        } catch (DownloadFailed $e) {
            $row->forceFill([
                'last_error' => mb_substr($e->getMessage(), 0, 1000),
                'last_searched_at' => now(),
                // A failed search does not climb the backoff: try again in an hour.
                'next_search_at' => now()->addHour(),
            ])->save();

            return ['status' => 'error', 'message' => $e->getMessage()];
        }

        $searches = $row->searches + 1;
        $results = array_values(array_filter($search['results'], fn($r) => !($r['blocklisted'] ?? false)));
        $row->forceFill([
            'searches' => $searches,
            'last_searched_at' => now(),
            'next_search_at' => WantedList::nextSearchOf($row, $searches),
            'results_count' => count($results),
            'last_error' => null,
        ]);

        if (DownloadProfile::autoGrab()) {
            $wanted = DownloadSearch::wanted($request, $novel);
            foreach (DownloadProfile::picks($results, $row->kind, $wanted) as $pick) {
                try {
                    $grab = $this->grabber->grab($pick, $row->kind, $request, $novel, $this->owner(), true, $row);
                } catch (DownloadFailed $e) {
                    Log::info("Downloads: automatic grab of “{$pick['title']}” refused: " . $e->getMessage());
                    $row->last_error = mb_substr($e->getMessage(), 0, 1000);

                    continue;
                }
                $row->forceFill(['needs_choice' => false, 'notified_at' => null])->save();

                return ['status' => 'grabbed', 'message' => "Grabbed “{$grab->title}” ({$pick['why']}).", 'grab' => $grab, 'search_id' => $search['id']];
            }
        }

        if ($results !== []) {
            $first = !$row->needs_choice;
            $row->forceFill(['needs_choice' => true])->save();
            if ($first) {
                DownloadEvent::log(DownloadEvent::NEEDS_CHOICE, $row->title(), count($results) . ' results, none a clear match to grab alone.', null, $row);
            }

            return ['status' => 'needs_choice', 'message' => 'Needs your choice: ' . count($results) . ' ' . (count($results) === 1 ? 'result' : 'results') . '.', 'search_id' => $search['id']];
        }
        $row->forceFill(['needs_choice' => false])->save();

        return ['status' => 'nothing', 'message' => 'Nothing found; searched again ' . $row->next_search_at->diffForHumans() . '.', 'search_id' => $search['id']];
    }

    private function owner(): ?User
    {
        try {
            return User::find(CurrentReader::ownerId());
        } catch (\Throwable) {
            return null;
        }
    }
}
