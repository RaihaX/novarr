<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->describe('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
|
| Laravel 11 registers the schedule here (app/Console/Kernel.php is no
| longer consulted). The Docker scheduler service runs `schedule:run`
| every minute. Times are in the app timezone (Australia/Perth).
|
*/

// withoutOverlapping() defaults to a 24h mutex: a scheduler killed mid-run
// (container restart, OOM) blocked that task for a whole day. Scraping tasks
// get an explicit expiry a bit past their realistic worst-case run instead.
//
// onOneServer() only helps when the cache store is shared between servers and
// supports atomic locks (redis/database/memcached). On a file/array store it
// is skipped — there is only ever one server reading that cache anyway.
$oneServer = function ($event) {
    try {
        $store = cache()->store()->getStore();
        $shared = $store instanceof \Illuminate\Contracts\Cache\LockProvider
            && !$store instanceof \Illuminate\Cache\FileStore
            && !$store instanceof \Illuminate\Cache\ArrayStore;
    } catch (\Throwable $e) {
        $shared = false;
    }

    return $shared ? $event->onOneServer() : $event;
};

// Heartbeat: record that the scheduler ran, for the Health page to detect
// a stalled scheduler/cron.
Schedule::call(fn() => cache()->put('scheduler_last_run', now()->toDateTimeString(), now()->addDay()))
    ->everyMinute()
    ->name('scheduler_heartbeat');

// Keep the dashboard's "Needs Attention" panel pre-computed — it's the one
// remaining expensive piece of a cold dashboard load.
Schedule::call(fn() => cache()->put(
    'dashboard_attention',
    app(\App\Services\NovelHealth::class)->needingAttention(),
    900
))
    ->everyFiveMinutes()
    ->name('warm_dashboard_attention');

// Drain queued jobs (background commands from the web UI) without needing a
// dedicated worker process: the cron-driven scheduler starts a worker every
// minute and it exits as soon as the queue is empty. withoutOverlapping
// prevents pile-up while a long command (e.g. a full chapter scrape) runs;
// the mutex expires just past the worker's 60-minute job timeout.
//
// The long-running tasks run in the background so one of them can't hold up
// the other tasks due in the same minute (schedule:run runs foreground tasks
// one after another).
Schedule::command('queue:work --queue=commands,default --stop-when-empty --timeout=3600')
    ->everyMinute()
    ->name('drain_queue')
    ->withoutOverlapping(65)
    ->runInBackground();

// The long jobs' own queue, when they have one (NOVARR_QUEUE_LONG,
// App\Support\LongQueue): drained by a run of its own, so a long job here
// never keeps the drain above from the short ones, and none waits for ever
// on a server without a worker for that queue.
if (\App\Support\LongQueue::isSeparate()) {
    Schedule::command('queue:work --queue=' . \App\Support\LongQueue::name() . ' --stop-when-empty --timeout=3600')
        ->everyMinute()
        ->name('drain_long_queue')
        ->withoutOverlapping(65)
        ->runInBackground();
}

// Refresh the table of contents for all active (non-complete) novels once a day.
$dailyToc = Schedule::command('novel:toc')
    ->dailyAt('01:00')
    ->name('daily_toc_check')
    ->withoutOverlapping(90)
    ->runInBackground();
$oneServer($dailyToc);

// Novels flagged "check hourly" (frequent_toc) get their TOC re-checked every
// hour so actively-updating series surface new chapters quickly. The 01:00
// full sweep already covers that hour. The two have different mutexes, so
// the hourly run also skips while the daily one still holds its mutex (a
// long daily run can outlast the 00:30–01:30 window).
$oneServer(Schedule::command('novel:toc --frequent-only')
    ->hourly()
    ->unlessBetween('00:30', '01:30')
    ->skip(fn() => $dailyToc->mutex->exists($dailyToc))
    ->name('frequent_toc_check')
    ->withoutOverlapping(90)
    ->runInBackground());

// Download any pending chapters found by the TOC check. This is the
// dispatcher: it starts one detached `novel:chapter --lane=…` process per
// source with due chapters (one download per source at a time, sources in
// parallel — App\Services\DownloadLanes) and returns within seconds, so
// its mutex is short and it runs often enough to pick up a freed source
// soon. Each lane process guards itself with its lane lock.
$oneServer(Schedule::command('novel:chapter')
    ->everyFiveMinutes()
    ->name('download_new_chapters')
    ->withoutOverlapping(10)
    ->runInBackground());

// Verify novels against NovelUpdates and mark fully-downloaded completed series.
Schedule::command('novel:verify-completion')
    ->dailyAt('06:00')
    ->name('verify_novel_completion')
    ->withoutOverlapping(120);

// Email a summary of the last 24 hours of downloads and completions.
// Send time is configurable from Settings (falls back to 08:00).
Schedule::command('novel:email-summary')
    ->dailyAt(setting('summary_time', '08:00'))
    ->name('email_chapter_summary')
    ->withoutOverlapping(30);

// Hourly: tell the notification webhook when a source has stopped
// downloading (once per new set of stalled sources). Without a webhook
// configured this only keeps the remembered set current.
$oneServer(Schedule::command('novel:email-summary --stalled-only')
    ->hourlyAt(20)
    ->name('stalled_sources_check')
    ->withoutOverlapping(15));

// Backups (config/backup.php): database dump + storage/app, zipped to the
// BACKUP_DISK disk. Clean first so the run never counts against a full disk.
// The package sends no notifications itself; a failed run is logged (the
// command also report()s the exception) and told to the owner (webhook and
// email, App\Services\AdminAlert).
$backupFailed = fn (string $task) => function () use ($task) {
    \Illuminate\Support\Facades\Log::error("Scheduled {$task} failed; see the log above for the cause.");
    try {
        app(\App\Services\AdminAlert::class)->send('Novarr backup failed', "Scheduled {$task} failed. Check storage/logs on the server.", null, [
            'eyebrow' => 'Backups',
            'tone' => 'danger',
        ]);
    } catch (\Throwable $e) {
        // A backup can fail because the database is down, which the alert needs too.
        report($e);
    }
};

$oneServer(Schedule::command('backup:clean')
    ->dailyAt('03:30')
    ->name('backup_clean')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->onFailure($backupFailed('backup:clean')));

$oneServer(Schedule::command('backup:run')
    ->dailyAt('03:45')
    ->name('backup_run')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->onFailure($backupFailed('backup:run')));

// Failed jobs older than two weeks are history, not something to act on:
// dropped so the Health page's Failed jobs list only shows what is recent.
$oneServer(Schedule::command('queue:prune-failed --hours=336')
    ->dailyAt('04:05')
    ->name('prune_failed_jobs')
    ->withoutOverlapping(30));

// Queue health: tell the owner (webhook + email, once per incident) when a
// job has waited too long. A scheduler that stopped cannot report itself:
// that is what the probe /api/health/background is for.
$oneServer(Schedule::command('queue:health-check --alert --max-age=' . \App\Services\BackgroundHealth::queueMaxAge())
    ->everyTenMinutes()
    ->name('queue_health_check')
    ->withoutOverlapping(10));

// Reader requests: an approved request becomes "available" once its series
// has a downloaded chapter, and the requester is told (once). Also prunes
// old notification-feed items.
$oneServer(Schedule::command('requests:availability')
    ->everyTenMinutes()
    ->name('request_availability')
    ->withoutOverlapping(10));

// Reader requests: the release day of pending book, audiobook and comic
// requests ("Coming soon"), looked up on the catalogues (App\Services\
// Requests\ReleaseDates); a wanted row is held until that day, and a date
// still ahead is checked again weekly. A day the owner set is left alone.
$oneServer(Schedule::command('requests:release-dates')
    ->dailyAt('05:20')
    ->name('request_release_dates')
    ->withoutOverlapping(30));

// Reader requests: page 1 of each Discover shelf list (the Requests page's
// popular / new & popular / top-rated manga) is refreshed before its cache
// runs out, so no reader waits for a cold page.
$oneServer(Schedule::command('requests:browse-warm')
    ->everyThreeHours()
    ->name('request_browse_warm')
    ->withoutOverlapping(30));

// Self-heal cover thumbnails (covers/sm, covers/md): generates any that are
// missing, e.g. after a restore or a cover written by an older release.
Schedule::command('covers:thumbs')
    ->dailyAt('04:15')
    ->name('cover_thumbnails')
    ->withoutOverlapping(30)
    ->runInBackground();

// Source health (App\Services\SourceHealth): hourly, tell the admin (webhook
// + owner email) when a source turns Failing — once per transition, not
// again within 24 hours. Daily, drop counters older than 90 days.
$oneServer(Schedule::command('sources:health-check')
    ->hourlyAt(25)
    ->name('source_health_check')
    ->withoutOverlapping(15));

$oneServer(Schedule::command('sources:health-check --prune')
    ->dailyAt('04:25')
    ->name('source_health_prune')
    ->withoutOverlapping(15));

// Storage usage (Health → Storage): walk the manga pages, covers, ePubs,
// backups and logs and size the database, once a day after the backup and
// cover jobs. Tells the admin when free space first drops under
// novarr.storage.low_free_percent or critical_free_percent, then weekly.
$oneServer(Schedule::command('storage:measure')
    ->dailyAt('05:10')
    ->name('storage_measure')
    ->withoutOverlapping(180)
    ->runInBackground());

// The Trash: remove series deleted more than novarr.trash_purge_days days ago
// for good. Off by default (0 = deleted series stay until the owner removes them).
$oneServer(Schedule::command('novel:purge-deleted')
    ->dailyAt('04:50')
    ->when(fn() => (int) config('novarr.trash_purge_days', 0) > 0)
    ->name('purge_deleted_series')
    ->withoutOverlapping(240)
    ->runInBackground());

// Sign-in history (Settings → Users → Sign-in history): drop entries older
// than novarr.auth_log_days (default 180; 0 keeps everything), and clear the
// addresses recorded with reads (Readers pages) after the same time.
$oneServer(Schedule::command('novarr:prune-auth-log')
    ->dailyAt('04:35')
    ->name('prune_auth_log')
    ->withoutOverlapping(30));

// Manga fallback (App\Scraping\MangaFallback): hourly at :35 (clear of the
// :00 TOC check and the :20 / :25 checks), download chapters a series' own
// source keeps failing on from the same series on another installed source.
// The command takes its own lock and stops starting work after
// novarr.manga.fallback_max_minutes (default 20), so it ends before :00.
$oneServer(Schedule::command('manga:fill-missing')
    ->hourlyAt(35)
    ->when(fn() => (bool) config('novarr.manga.fallback_enabled', true))
    ->name('manga_fill_missing')
    ->withoutOverlapping(40)
    ->runInBackground());

// Re-homing (App\Scraping\SeriesRehome): hourly at :15 (before the :35
// fallback, clear of the :00 TOC check and the :20 / :25 checks), a manga or
// comic whose chapter list keeps coming back empty (the site moved the
// series) is looked up again and moved to the address that carries its
// chapters. A series nothing was found for waits
// novarr.manga.rehome_search_days. The command takes its own lock and stops
// starting work after SeriesRehome::MAX_MINUTES (15).
$oneServer(Schedule::command('manga:rehome')
    ->hourlyAt(15)
    ->when(fn() => (bool) config('novarr.manga.rehome_enabled', true))
    ->name('manga_rehome')
    ->withoutOverlapping(30)
    ->runInBackground());

// Books added to the owner's Calibre-Web since the last run (App\Books\CalibreImport);
// off until NOVARR_CALIBRE_WEB_URL is set, or with NOVARR_CALIBRE_WEB_SYNC=false.
$oneServer(Schedule::command('books:calibre-import')
    ->hourlyAt(50)
    ->when(fn() => \App\Books\CalibreWeb::enabled() && (bool) config('novarr.calibre_web.sync', true))
    ->name('books_calibre_import')
    ->withoutOverlapping(120)
    ->runInBackground());

// The other way (App\Books\CalibrePush): books added in Novarr that Calibre does not
// have yet, and sends that failed. A new or edited book is sent at once; this is the retry.
$oneServer(Schedule::command('books:calibre-push')
    ->hourlyAt(55)
    ->when(fn() => \App\Books\CalibrePush::enabled())
    ->name('books_calibre_push')
    ->withoutOverlapping(60)
    ->runInBackground());

// Books that are web novels (App\Books\WebNovelCheck): nightly, up to 200
// books never checked are looked up on NovelUpdates, one every few seconds;
// a translated or self-published web novel listed there moves to Novels
// with its NovelUpdates metadata. 03:20: after the TOC check (01:00), before
// the backups (03:30). A failed lookup is retried the next night.
$oneServer(Schedule::command('books:webnovel-check --limit=200')
    ->dailyAt('03:20')
    ->name('books_webnovel_check')
    ->withoutOverlapping(120)
    ->runInBackground());

// AI covers (App\Covers\CoverGenerator): nightly, up to 30 series without a
// real cover (none, a text card, a blank page; books once books:covers found
// nothing) get one painted on the homelab GPU. The GPU is shared with Frigate:
// one painting at a time, a busy painter is waited for, the run stops after a
// few failures in a row. 02:10: a quiet hour, before the TOC check (01:00 is
// short) and long before books:covers. Only when the painter is set up.
$oneServer(Schedule::command('covers:generate --limit=30')
    ->dailyAt('02:10')
    ->when(fn() => \App\Covers\CoverGenerator::enabled())
    ->name('covers_generate')
    ->withoutOverlapping(240)
    ->runInBackground());

// Covers of the Books library (App\Books\BookCovers): nightly, up to 300
// books not checked yet get a catalogue cover when theirs is missing, tiny
// or a generated text card, or a much larger one of the same book. Never a
// cover the owner chose. 04:15: after the web-novel check, before the series.
$oneServer(Schedule::command('books:covers --limit=300')
    ->dailyAt('04:15')
    ->name('books_covers')
    ->withoutOverlapping(120)
    ->runInBackground());

// The download inboxes' tidy-up (App\Downloads\InboxTidy): imported downloads' leftovers
// once no torrent in Transmission uses them, unreadable audiobook files after 30 days,
// files put into the books inbox by hand after novarr.books.inbox_keep_days.
$oneServer(Schedule::command('downloads:tidy')
    ->dailyAt('05:40')
    ->name('downloads_tidy')
    ->withoutOverlapping(30)
    ->runInBackground());

// Series of the Books library (App\Books\BookSeries): nightly, Calibre-Web's
// series for the books imported from it (when Calibre-Web is set up), then
// the guesses from titles for the rest (App\Books\SeriesInference). A new
// book is grouped with its author's books as it arrives; this catches the rest.
$oneServer(Schedule::command('books:series' . (\App\Books\CalibreWeb::enabled() ? ' --calibre' : '') . (\App\Books\Hardcover::enabled() ? ' --hardcover' : ''))
    ->dailyAt('04:45')
    ->name('books_series')
    ->withoutOverlapping(60)
    ->runInBackground());

// What Hardcover knows of each book series (App\Books\SeriesCatalogue: the
// series page's description, book count and reading order): nightly, a row
// per series the books and audiobooks name, then up to 200 series never
// asked or asked over 30 days ago, oldest first (one a second at most:
// Hardcover::throttle(), so a few minutes). 200 a night fills a library of
// a thousand series within a week; once filled, the 30-day refresh needs
// far fewer. 05:10: after books:series has named the series.
$oneServer(Schedule::command('books:series-info --limit=200')
    ->dailyAt('05:10')
    ->name('books_series_info')
    ->withoutOverlapping(60)
    ->runInBackground());

// The Requests page's Hardcover charts of the book shelves and genres
// (App\Books\HardcoverCharts: Trending now, New & popular): nightly, the
// month's trending books and every shelf and genre's two charts are fetched
// afresh (about thirty Hardcover calls, a second apart), so readers rarely
// meet a cold chart. The lists are kept 26 hours, past the next run. 05:30:
// after books:series-info (05:10) has had the Hardcover rate to itself.
// Only with Hardcover set up and switched on.
$oneServer(Schedule::command('books:charts')
    ->dailyAt('05:30')
    ->when(fn() => \App\Books\HardcoverCharts::enabled())
    ->name('books_charts')
    ->withoutOverlapping(30)
    ->runInBackground());

// The series Hardcover lists for each of the library's authors, owned or not
// (App\Books\AuthorCatalogue): nightly, a row per author of the books and
// audiobooks, then up to 100 authors never asked or asked over 30 days ago,
// oldest first (about two Hardcover calls an author, a second apart). 100 a
// night fills a library of a thousand authors in about ten nights; once
// filled, the 30-day refresh needs far fewer. 05:45: after books:charts.
// Only with Hardcover set up and switched on.
$oneServer(Schedule::command('books:author-catalogue --limit=100')
    ->dailyAt('05:45')
    ->when(fn() => \App\Books\AuthorCatalogue::enabled())
    ->name('books_author_catalogue')
    ->withoutOverlapping(60)
    ->runInBackground());

// Whether Open Library has a page for each book's ISBN (App\Books\
// OpenLibraryIsbn), for the book's Details link: nightly, up to 200 books
// never checked, or not found there over 90 days ago, one request a second.
// Usually only the day's new books; a new library is done within days.
// 05:50: after the other book jobs. Stops when Open Library is not answering.
$oneServer(Schedule::command('books:check-isbn --limit=200')
    ->dailyAt('05:50')
    ->name('books_check_isbn')
    ->withoutOverlapping(60)
    ->runInBackground());

// Audiobooks dropped into the inbox folder (App\Audiobooks\AudiobookInbox):
// every 10 minutes, the entries whose files have settled (not changed for
// novarr.audiobooks.settle_seconds) are probed, moved into the library and
// matched to their book. The command also takes its own lock ("Scan now"
// from the Audiobooks page queues the same command).
$oneServer(Schedule::command('audiobooks:scan')
    ->everyTenMinutes()
    ->name('audiobooks_scan')
    ->withoutOverlapping(60)
    ->runInBackground());

// Audiobooks Audible has not identified (no ASIN) are looked up again
// (App\Audiobooks\AudiobookEnricher): weekly, since one lookup on arrival is
// all an audiobook gets otherwise, and Audible may not have answered, or
// not have had the book yet. A handful of catalogue calls per audiobook.
$oneServer(Schedule::command('audiobooks:enrich --missing')
    ->weeklyOn(1, '04:40')
    ->when(fn() => \App\Audiobooks\AudiobookEnricher::enabled('audible'))
    ->name('audiobooks_enrich_missing')
    ->withoutOverlapping(120)
    ->runInBackground());

// Comics dropped into (or downloaded to) the comics inbox (App\Comics\ComicInbox):
// every 10 minutes, settled entries are unpacked onto the manga disk and
// matched to their series ("Scan now" on the Manage comics page runs it too).
$oneServer(Schedule::command('comics:scan')
    ->everyTenMinutes()
    ->name('comics_scan')
    ->withoutOverlapping(60)
    ->runInBackground());

// Which Comic Vine run each comic series is (App\Comics\ComicIdentity):
// daily, the series never checked, 20 a run (one Comic Vine search each,
// well under its hourly limit). A series added is identified a few minutes
// after the add (App\Jobs\IdentifyComic); this catches the rest (Comic Vine
// down then, series from before). Off without NOVARR_COMICVINE_API_KEY.
$oneServer(Schedule::command('comics:identify --limit=20')
    ->dailyAt('04:40')
    ->when(fn() => \App\Comics\ComicVine::enabled())
    ->name('comics_identify')
    ->withoutOverlapping(60)
    ->runInBackground());

// Whether the comics, audiobooks and books inboxes can be read
// (App\Services\InboxHealth): every five minutes, the result for Health and
// Downloads, and the owner told once when one cannot be read (a stale
// network share makes the scans above see an empty folder) and when it is back.
$oneServer(Schedule::command('inboxes:check')
    ->everyFiveMinutes()
    ->name('inboxes_check')
    ->withoutOverlapping(60)
    ->runInBackground());

// Comic issues no reader site has (set aside by manga:fill-missing at :35),
// looked for on Usenet / torrents (App\Downloads\ComicIssueFinder): hourly at
// :45, grabs bound to the series; comics:scan fills the issue rows when the
// download arrives. The command takes its own lock; off with
// NOVARR_COMICS_FILL_FROM_DOWNLOADS=false or without Prowlarr / a client.
$oneServer(Schedule::command('comics:fill-missing')
    ->hourlyAt(45)
    ->when(fn() => \App\Downloads\ComicIssueFinder::enabled())
    ->name('comics_fill_missing')
    ->withoutOverlapping(30)
    ->runInBackground());

// Searching Usenet & torrents (App\Downloads). downloads:poll follows the
// grabbed downloads in NZBGet / Transmission and takes in finished ebooks
// (it asks no client when nothing is downloading); downloads:search-wanted
// searches the wanted list on its backoff, within the daily cap.
$oneServer(Schedule::command('downloads:poll')
    ->everyTwoMinutes()
    ->name('downloads_poll')
    ->withoutOverlapping(10)
    ->runInBackground());
$oneServer(Schedule::command('downloads:search-wanted')
    ->everyFifteenMinutes()
    ->name('downloads_search_wanted')
    ->withoutOverlapping(30)
    ->runInBackground());
