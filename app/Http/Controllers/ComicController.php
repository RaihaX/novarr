<?php

namespace App\Http\Controllers;

use App\Comics\ComicIdentity;
use App\Comics\ComicInbox;
use App\Comics\ComicLibrary;
use App\Comics\ComicMetadata;
use App\Comics\ComicVine;
use App\Jobs\ScanComics;
use App\Novel;
use App\NovelRequest;
use Illuminate\Http\Request;

/**
 * The owner's Manage comics page (App\Comics): the comics inbox (waiting /
 * not imported + Retry), "Scan now", the comic requests waiting to arrive,
 * the series waiting for "Which comic is this?", the recent series, a
 * Usenet & torrents search for a comic, and for one series "Identify" /
 * "Look up details" (Comic Vine / the catalogues) and the owner's choice of
 * its Comic Vine run (App\Comics\ComicIdentity):
 *
 *   POST /comics/{id}/lookup          identify it (asked again), fill gaps
 *   POST /comics/{id}/identity        {volume_id}: "This one"
 *   POST /comics/{id}/identity/link   {url}: a pasted comicvine.gamespot.com series link
 *   POST /comics/{id}/identity/none   "None of these"
 */
class ComicController extends Controller
{
    public function manage(Request $request, ComicInbox $inbox)
    {
        // ?request= points the download search at a reader's comic request
        // (Downloads → Needs you → Choose; a grab is then bound to it).
        $wanted = (int) $request->query('request', 0);

        return view('comics.manage', [
            'requestFor' => $wanted > 0
                ? NovelRequest::where('medium', Novel::MEDIUM_COMIC)->where('status', NovelRequest::STATUS_PENDING)->find($wanted)
                : null,
            'status' => $inbox->status(),
            'recent' => ComicLibrary::series()->with('file')->orderByDesc('updated_at')->limit(30)->get(),
            'totals' => [
                'series' => ComicLibrary::series()->count(),
                'issues' => \App\NovelChapter::whereIn('novel_id', ComicLibrary::series()->select('id'))->count(),
            ],
            'choose' => ComicIdentity::waiting()->orderBy('name')->limit(50)->get(),
            'waiting' => NovelRequest::where('medium', Novel::MEDIUM_COMIC)->where('status', NovelRequest::STATUS_PENDING)->orderBy('id')->limit(50)->get(),
            'comicVine' => ComicVine::enabled(),
        ]);
    }

    public function scan()
    {
        ScanComics::dispatch();

        return redirect()->route('comics.manage')
            ->with('success', 'Scan queued: settled entries are imported within a minute or two. Refresh this page to see them.');
    }

    public function retry(Request $request, ComicInbox $inbox)
    {
        $name = (string) $request->validate(['name' => 'required|string|max:255'])['name'];
        if (($error = $inbox->retry($name)) !== null) {
            return redirect()->route('comics.manage')->with('error', $error);
        }

        return redirect()->route('comics.manage')->with('success', "“{$name}” is back in the inbox: the next scan tries it again.");
    }

    /** "Delete" on a Not imported entry: gone for good, its reason too. */
    public function discard(Request $request, ComicInbox $inbox)
    {
        $name = (string) $request->validate(['name' => 'required|string|max:255'])['name'];
        if (($error = $inbox->discard($name)) !== null) {
            return redirect()->route('comics.manage')->with('error', $error);
        }

        return redirect()->route('comics.manage')->with('success', "“{$name}” was deleted from the failed folder.");
    }

    /** "Identify" / "Look up details": Comic Vine asked again (the run, then its details), the catalogues, filling only what is missing. */
    public function lookup(ComicMetadata $metadata, int $id)
    {
        $novel = ComicLibrary::series()->findOrFail($id);
        $done = $metadata->fill($novel, null, ComicMetadata::firstPage($novel), false, null, true);
        \App\Http\Helpers\CacheHelper::clearNovelCache((int) $novel->id);
        $novel->refresh();

        $filled = array_diff(array_keys($done), ['identity', 'comicvine']);
        $fields = $filled === [] ? '' : ' Filled: ' . implode(', ', array_map(fn($k) => str_replace('_', ' ', (string) $k), $filled)) . '.';
        $message = match ($done['identity'] ?? null) {
            ComicIdentity::IDENTIFIED => 'Identified on Comic Vine: ' . self::describe($novel) . '.' . $fields,
            'refreshed' => 'Looked up on Comic Vine again.' . ($fields !== '' ? $fields : ' Nothing new.'),
            ComicIdentity::AMBIGUOUS => 'Comic Vine has ' . count((array) $novel->comicvine_candidates) . ' series of this name and nothing here tells them apart: choose which one it is.',
            ComicIdentity::NONE => 'Comic Vine has no series of this name.' . $fields,
            'unanswered' => 'Comic Vine did not answer; try again in a while.',
            default => ($fields !== '' ? trim($fields) : 'Nothing new was found' . (ComicVine::enabled() ? '' : ' (Comic Vine is off: set NOVARR_COMICVINE_API_KEY)') . '.'),
        };

        return redirect()->route('novels.show', $novel->id)->with(($done['identity'] ?? null) === 'unanswered' ? 'error' : 'success', $message);
    }

    /** "This one": the owner's choice among the candidates (authoritative). */
    public function choose(Request $request, ComicMetadata $metadata, ComicVine $comicVine, int $id)
    {
        $novel = ComicLibrary::series()->findOrFail($id);
        $volumeId = (int) $request->validate(['volume_id' => 'required|integer|min:1'])['volume_id'];
        $stored = collect((array) ($novel->comicvine_candidates ?? []))->first(fn($c) => (int) ($c['id'] ?? 0) === $volumeId);
        if ($stored === null) {
            return redirect()->route('novels.show', $novel->id)->with('error', 'That series is not one of the candidates any more. Identify it again, or paste its Comic Vine link.');
        }
        // Its full details (description) when Comic Vine answers; the stored candidate otherwise.
        $volume = $comicVine->volume($volumeId) ?? $stored;
        $metadata->choose($novel, $volume);

        return redirect()->route('novels.show', $novel->id)->with('success', 'It is ' . self::describe($novel->refresh()) . '.');
    }

    /** A pasted Comic Vine series link: that run (the owner's choice). */
    public function chooseLink(Request $request, ComicMetadata $metadata, ComicVine $comicVine, int $id)
    {
        $novel = ComicLibrary::series()->findOrFail($id);
        $url = trim((string) $request->validate(['url' => 'required|string|max:500'], [], ['url' => 'Comic Vine series link'])['url']);
        $volumeId = ComicVine::volumeIdFromUrl($url);
        if ($volumeId === null) {
            return redirect()->route('novels.show', $novel->id)->withInput()
                ->with('error', 'That is not a Comic Vine series link (it looks like https://comicvine.gamespot.com/dune/4050-12345/).');
        }
        if (!ComicVine::enabled()) {
            return redirect()->route('novels.show', $novel->id)->with('error', 'Comic Vine is off: set NOVARR_COMICVINE_API_KEY.');
        }
        $volume = $comicVine->volume($volumeId);
        if ($volume === null) {
            return redirect()->route('novels.show', $novel->id)->withInput()->with('error', 'Comic Vine did not answer for that series; try again in a while.');
        }
        $metadata->choose($novel, $volume);

        return redirect()->route('novels.show', $novel->id)->with('success', 'It is ' . self::describe($novel->refresh()) . '.');
    }

    /** "None of these": recorded, not asked again until it is identified again. */
    public function none(ComicMetadata $metadata, int $id)
    {
        $novel = ComicLibrary::series()->findOrFail($id);
        $metadata->reject($novel);

        return redirect()->route('novels.show', $novel->id)->with('success', 'Noted: none of Comic Vine’s series. It is not asked again unless you choose Identify.');
    }

    /** "Dune (Marvel, 1985, 3 issues)". */
    private static function describe(Novel $novel): string
    {
        $line = ComicIdentity::line($novel);

        return $novel->name . ($line['parts'] !== [] ? ' (' . implode(', ', $line['parts']) . ')' : '');
    }
}
