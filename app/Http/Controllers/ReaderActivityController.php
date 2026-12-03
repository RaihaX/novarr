<?php

namespace App\Http\Controllers;

use App\Novel;
use App\Services\ReaderActivity;
use App\Services\ReadingStats;
use App\User;
use Illuminate\Http\Request;

/**
 * The admin's Readers pages (admin-only, so home network only — see
 * App\Http\Middleware\IdentifyReader): who is reading or listening right
 * now, every account's figures by medium, what is popular, the history and
 * one reader's page. Every page takes ?medium= (one of
 * ReaderActivity::MEDIA; anything else means every medium). Thin: the
 * queries live in App\Services\ReaderActivity (and App\Services\ReadingStats
 * for one reader's stats). Works with sign-in on or off (off: usually just
 * the owner).
 */
class ReaderActivityController extends Controller
{
    /** GET /readers — the dashboard, for every medium or one (?medium=). */
    public function index(Request $request, ReaderActivity $activity)
    {
        $medium = ReaderActivity::normaliseMedium($request->query('medium'));
        $accounts = $activity->accounts();

        return view('readers.index', [
            'accounts' => $accounts,
            'names' => $accounts->keyBy('id'),
            'medium' => $medium,
            'overview' => $activity->overview(null, $medium),
            'now' => $activity->readingNow(null, $medium),
            'listening' => $activity->listeningNow(null, $medium),
            'recent' => $activity->recentSessions(null, ReaderActivity::RECENT_SESSIONS, $medium),
        ]);
    }

    /** GET /readers/now — the "Reading now" panel alone, for its 30-second refresh. */
    public function now(Request $request, ReaderActivity $activity)
    {
        // Opened in the address bar: the Readers page, with the same filters.
        if (\App\Support\PanelRequest::isDirectVisit($request)) {
            return redirect()->route('readers.index', $request->query());
        }

        $medium = ReaderActivity::normaliseMedium($request->query('medium'));

        return response()->view('readers._now', [
            'now' => $activity->readingNow(null, $medium),
            'listening' => $activity->listeningNow(null, $medium),
            'medium' => $medium,
            'names' => $activity->accounts()->keyBy('id'),
        ]);
    }

    /**
     * GET /readers/history — every read and listening session, newest
     * first, filtered by account, medium, series, address and (opt-in)
     * bulk marks. Unknown or invalid filter values are ignored, never an
     * error.
     */
    public function history(Request $request, ReaderActivity $activity)
    {
        $accounts = $activity->accounts();
        $names = $accounts->keyBy('id');

        $userId = $request->integer('user') ?: null;
        if ($userId !== null && !$names->has($userId)) {
            $userId = null;
        }
        $medium = ReaderActivity::normaliseMedium($request->query('medium'));
        $novelId = $request->integer('novel') ?: null;
        $novel = $novelId === null ? null : Novel::find($novelId, ['id', 'name']);
        $bulk = $request->boolean('bulk');
        $ip = is_string($request->query('ip')) && filter_var($request->query('ip'), FILTER_VALIDATE_IP) !== false
            ? (string) $request->query('ip') : null;

        $ids = $userId !== null ? [$userId] : $accounts->pluck('id')->map(fn($id) => (int) $id)->all();
        $rows = $activity->historyPage($ids, $novel?->id, $bulk, $ip, $medium);

        return view('readers.history', [
            'accounts' => $accounts,
            'names' => $names,
            'rows' => $rows,
            // Collapsed within this page only: a session that straddles a
            // page boundary shows as two (once per page) — accepted, so the
            // page stays one indexed range read of HISTORY_PER_PAGE rows.
            'sessions' => ReaderActivity::sessionsOf($rows->items()),
            'userId' => $userId,
            'medium' => $medium,
            'novel' => $novel,
            'bulk' => $bulk,
            'ip' => $ip,
        ]);
    }

    /** GET /readers/{id} — one reader: their stats by medium, positions, devices and recent history. */
    public function show($id, ReaderActivity $activity, ReadingStats $stats)
    {
        $user = User::findOrFail($id);
        $ids = [(int) $user->id];

        return view('readers.show', $stats->for((int) $user->id) + [
            'reader' => $user,
            'names' => collect([(int) $user->id => $user]),
            'media' => $activity->overview($ids)['media'],
            'windowDays' => ReaderActivity::WINDOW_DAYS,
            'now' => $activity->readingNow($ids),
            'listening' => $activity->listeningNow($ids),
            'inProgress' => $activity->inProgress((int) $user->id),
            'devices' => $activity->devices($user),
            'recent' => $activity->recentSessions($ids, 20),
            'addresses' => $activity->addresses((int) $user->id),
        ]);
    }
}
