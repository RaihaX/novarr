<?php

namespace App\Http\Controllers;

use App\Http\Helpers\LibraryMedium;
use App\Jobs\PurgeDeletedSeries;
use App\Novel;
use App\Services\SeriesTrash;
use App\Services\StorageUsage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

/**
 * System → Trash (admin; so home network only, like every admin page):
 * deleted series, last deleted first, each put back or removed for good
 * (App\Services\SeriesTrash). Sizes are the last `storage:measure` run's;
 * nothing is measured on page load.
 */
class TrashController extends Controller
{
    public const PER_PAGE = 25;

    public function index(SeriesTrash $trash)
    {
        $novels = Novel::onlyTrashed()->with('file')
            ->orderByDesc('deleted_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return view('trash.index', [
            'novels' => $novels,
            'chapters' => $trash->chapterCounts($novels->getCollection()),
            'sizes' => StorageUsage::seriesBytes($novels->modelKeys()),
            'purgeDays' => (int) config('novarr.trash_purge_days', 0),
        ]);
    }

    public function restore(int $id, SeriesTrash $trash): RedirectResponse
    {
        $outcome = $trash->restore($id);
        $name = $outcome['novel']?->name;

        if ($outcome['result'] === SeriesTrash::RESTORED) {
            $unit = LibraryMedium::unit($outcome['novel']->medium, $outcome['chapters']);
            $message = "“{$name}” is back in the library with " . number_format($outcome['chapters']) . " {$unit}.";
            if ($outcome['namesake'] !== null) {
                $message .= ' The library also has another series with that title.';
            }

            return back(fallback: route('trash.index'))->with('success', $message);
        }

        return back(fallback: route('trash.index'))->with('error', match ($outcome['result']) {
            SeriesTrash::CLASH => "“{$name}” was not restored: the library already has it again, from the same source, as “{$outcome['other']->name}”. Delete that one first to restore this one.",
            SeriesTrash::REMOVING => "“{$name}” is being removed for good and cannot be restored.",
            default => 'That series is not in the Trash any more.',
        });
    }

    public function destroy(int $id, SeriesTrash $trash): RedirectResponse
    {
        $name = Novel::onlyTrashed()->whereKey($id)->value('name');
        if ($name === null) {
            return back(fallback: route('trash.index'))->with('error', 'That series is not in the Trash any more.');
        }
        if (!$trash->requestPurge($id)) {
            return back(fallback: route('trash.index'))->with('info', "“{$name}” is already being removed.");
        }

        try {
            PurgeDeletedSeries::dispatch($id);
        } catch (\Throwable $e) {
            // Not queued, or (the sync queue) it ran here and failed.
            Log::error("Removing deleted series {$id} failed: " . $e->getMessage());
            $trash->purgeFailed($id);

            return back(fallback: route('trash.index'))->with('error', "“{$name}” could not be removed. Try again.");
        }

        return back(fallback: route('trash.index'))->with('success', "“{$name}” is being removed for good.");
    }
}
