<?php

use App\Http\Controllers\HomeController;
use App\Http\Controllers\NovelController;
use App\Http\Controllers\NovelChapterController;
use App\Http\Controllers\CommandController;
use App\Http\Controllers\DiscoverController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TailscaleController;
use App\Http\Controllers\SystemHealthController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\LogController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Who may open each route is App\Support\RouteAccess (public / reader /
| admin, default admin), enforced by App\Http\Middleware\IdentifyReader on
| the whole web group when "Require sign-in" is on. A new route must be
| listed there (tests/Feature/RouteAccessTest fails otherwise).
|
*/

// Read-only JSON/XML endpoints the PWA and ereaders poll: an ETag of the body
// lets a repeat fetch come back 304. Never on chapters.show — a GET there
// marks the chapter read, so it must always reach the controller.
$conditionalGet = 'cache.headers:private;max_age=0;etag';

// Sign in / out (App\Http\Controllers\Auth\LoginController)
Route::get('/login', [\App\Http\Controllers\Auth\LoginController::class, 'show'])->name('login');
Route::post('/login', [\App\Http\Controllers\Auth\LoginController::class, 'store'])->name('login.store');
Route::post('/logout', [\App\Http\Controllers\Auth\LoginController::class, 'destroy'])->name('logout');
// A fresh CSRF token for a tab left open longer than its session (resources/js/api.js)
Route::get('/csrf-token', \App\Http\Controllers\CsrfTokenController::class)->name('csrf.token');
// The second step after the password on the public address, and "Sign in
// with a passkey" (public, throttled per address).
Route::middleware('throttle:novarr-second-step')->group(function () {
    Route::get('/login/second-step', [\App\Http\Controllers\Auth\SecondStepController::class, 'show'])->name('login.second_step');
    Route::post('/login/second-step', [\App\Http\Controllers\Auth\SecondStepController::class, 'verify'])->name('login.second_step.verify');
    Route::post('/login/second-step/email', [\App\Http\Controllers\Auth\SecondStepController::class, 'email'])->name('login.second_step.email');
    Route::post('/login/second-step/passkey', [\App\Http\Controllers\Auth\SecondStepController::class, 'passkeyOptions'])->name('login.second_step.passkey_options');
    Route::post('/login/passkey/options', [\App\Http\Controllers\Auth\PasskeyLoginController::class, 'options'])->name('login.passkey.options');
    Route::post('/login/passkey', [\App\Http\Controllers\Auth\PasskeyLoginController::class, 'verify'])->name('login.passkey.verify');
});

// Accepting an invite (public; App\Http\Controllers\Auth\InviteController)
Route::get('/invite/{token}', [\App\Http\Controllers\Auth\InviteController::class, 'show'])->middleware('throttle:novarr-invite')->name('invite.show');
Route::post('/invite/{token}', [\App\Http\Controllers\Auth\InviteController::class, 'accept'])->middleware('throttle:novarr-invite')->name('invite.accept');

// "Stop these emails" from a reader's daily summary (public; the signed link
// is the credential; App\Http\Controllers\SummaryUnsubscribeController).
Route::get('/summary/stop/{id}', [\App\Http\Controllers\SummaryUnsubscribeController::class, 'show'])->whereNumber('id')->middleware('throttle:novarr-unsubscribe')->name('summary.unsubscribe');
Route::post('/summary/stop/{id}', [\App\Http\Controllers\SummaryUnsubscribeController::class, 'stop'])->whereNumber('id')->middleware('throttle:novarr-unsubscribe')->name('summary.unsubscribe.stop');

// The Android app's APK (public download; App\Support\AndroidApp)
Route::get('/app/android', [\App\Http\Controllers\AndroidAppController::class, 'download'])->middleware('throttle:novarr-download')->name('app.android');
// The legacy channel: the old package's last APK, for apps of that package still installed (public download)
Route::get('/app/android/legacy', [\App\Http\Controllers\AndroidAppController::class, 'legacy'])->middleware('throttle:novarr-download')->name('app.android.legacy');
// Its page: "What's new in 1.17" and the download button (public; the new version email links here)
Route::get('/app/android/whats-new', [\App\Http\Controllers\AndroidAppController::class, 'page'])->middleware('throttle:novarr-download')->name('app.android.whats_new');

// What this server keeps about the people who use it (public; the Android app's store listing links here)
Route::get('/privacy', [\App\Http\Controllers\PrivacyController::class, 'show'])->middleware('throttle:novarr-download')->name('privacy');

// "Stop app update emails" from the new Android version email (public; the
// signed link is the credential; App\Http\Controllers\AppUpdateUnsubscribeController).
Route::get('/app-updates/stop/{id}', [\App\Http\Controllers\AppUpdateUnsubscribeController::class, 'show'])->whereNumber('id')->middleware('throttle:novarr-unsubscribe')->name('app_updates.unsubscribe');
Route::post('/app-updates/stop/{id}', [\App\Http\Controllers\AppUpdateUnsubscribeController::class, 'stop'])->whereNumber('id')->middleware('throttle:novarr-unsubscribe')->name('app_updates.unsubscribe.stop');

// Your account: name, password, signed-in devices, linking a device by code
Route::get('/account', [\App\Http\Controllers\AccountController::class, 'show'])->name('account');
Route::post('/account/profile', [\App\Http\Controllers\AccountController::class, 'updateProfile'])->name('account.profile');
Route::post('/account/password', [\App\Http\Controllers\AccountController::class, 'updatePassword'])->name('account.password');
Route::delete('/account/tokens/{id}', [\App\Http\Controllers\AccountController::class, 'revokeToken'])->whereNumber('id')->name('account.tokens.revoke');
Route::post('/account/link', [\App\Http\Controllers\AccountController::class, 'linkLookup'])->name('account.link');
Route::post('/account/link/confirm', [\App\Http\Controllers\AccountController::class, 'linkConfirm'])->name('account.link.confirm');
Route::post('/account/browsers/sign-out-others', [\App\Http\Controllers\AccountController::class, 'signOutOtherBrowsers'])->name('account.browsers.sign_out_others');
Route::delete('/account/browsers/{id}', [\App\Http\Controllers\AccountController::class, 'signOutBrowser'])->whereNumber('id')->name('account.browsers.sign_out');
Route::post('/account/send-to', [\App\Http\Controllers\AccountController::class, 'sendTo'])->name('account.send_to');
Route::post('/account/summary-email', [\App\Http\Controllers\AccountController::class, 'summaryEmail'])->name('account.summary_email');
Route::post('/account/app-update-emails', [\App\Http\Controllers\AccountController::class, 'appUpdateEmails'])->name('account.app_update_emails');
// Sign-in steps and catalogue passwords (App\Http\Controllers\AccountSecurityController);
// changes need a recent "Confirm it's you" (App\Support\RecentConfirmation).
Route::controller(\App\Http\Controllers\AccountSecurityController::class)->group(function () {
    Route::post('/account/confirm', 'confirm')->middleware('throttle:novarr-second-step')->name('account.confirm');
    Route::post('/account/confirm/email', 'confirmEmail')->middleware('throttle:novarr-second-step')->name('account.confirm.email');
    Route::post('/account/confirm/passkey', 'confirmPasskeyOptions')->middleware('throttle:novarr-second-step')->name('account.confirm.passkey_options');
    Route::post('/account/passkeys/options', 'passkeyOptions')->name('account.passkeys.options');
    Route::post('/account/passkeys', 'storePasskey')->name('account.passkeys.store');
    Route::delete('/account/passkeys/{id}', 'destroyPasskey')->whereNumber('id')->name('account.passkeys.destroy');
    Route::post('/account/authenticator/start', 'startAuthenticator')->name('account.authenticator.start');
    Route::post('/account/authenticator', 'storeAuthenticator')->name('account.authenticator.store');
    Route::delete('/account/authenticator', 'destroyAuthenticator')->name('account.authenticator.destroy');
    Route::post('/account/recovery-codes', 'recoveryCodes')->name('account.recovery_codes');
    Route::post('/account/email-codes', 'emailCodes')->name('account.email_codes');
    Route::post('/account/catalogue-passwords', 'storeCataloguePassword')->name('account.catalogue.store');
    Route::delete('/account/catalogue-passwords/{id}', 'destroyCataloguePassword')->whereNumber('id')->name('account.catalogue.destroy');
});

// Dashboard
Route::get('/', [HomeController::class, 'index'])->name('home');
// The "Home" card's Save (Account, or Settings while sign-in is off)
Route::post('/home/preferences', [HomeController::class, 'updatePreferences'])->name('home.preferences');
Route::get('/continue', [HomeController::class, 'continue'])->name('continue');
Route::get('/activity', [\App\Http\Controllers\ActivityController::class, 'index'])->name('activity.index');
Route::get('/activity/downloads', [\App\Http\Controllers\ActivityController::class, 'downloads'])->name('activity.downloads');
// Readers: what every account reads (admin; App\Services\ReaderActivity)
Route::get('/readers', [\App\Http\Controllers\ReaderActivityController::class, 'index'])->name('readers.index');
Route::get('/readers/now', [\App\Http\Controllers\ReaderActivityController::class, 'now'])->name('readers.now');
Route::get('/readers/history', [\App\Http\Controllers\ReaderActivityController::class, 'history'])->name('readers.history');
Route::get('/readers/{id}', [\App\Http\Controllers\ReaderActivityController::class, 'show'])->whereNumber('id')->name('readers.show');
Route::view('/offline', 'offline')->name('offline');
Route::view('/library', 'library')->name('library');
// "Want to read": the reader's built-in list, every medium, newest first.
Route::get('/want-to-read', [HomeController::class, 'wantToRead'])->name('want_to_read');
// "Favourites": the reader's second built-in list (the heart), every medium, newest first.
Route::get('/favourites', [HomeController::class, 'favourites'])->name('favourites');

// Novels
Route::get('/novels', [NovelController::class, 'index'])->name('novels.index');
Route::get('/novels/create', [NovelController::class, 'create'])->name('novels.create');
Route::get('/novels/discover', [DiscoverController::class, 'index'])->name('novels.discover');
Route::get('/novels/discover/browse', [DiscoverController::class, 'browse'])->name('novels.discover.browse');
// Discover's Audiobooks kind: Audible's lists and "Get audiobook" (owner-only, as the rest of Discover).
Route::get('/novels/discover/audiobooks', [\App\Http\Controllers\DiscoverAudiobooksController::class, 'index'])->name('novels.discover.audiobooks');
Route::post('/novels/discover/audiobooks', [\App\Http\Controllers\DiscoverAudiobooksController::class, 'store'])->name('novels.discover.audiobooks.store');
Route::post('/novels', [NovelController::class, 'store'])->name('novels.store');
Route::post('/novels/bulk', [NovelController::class, 'bulk'])->name('novels.bulk');
Route::get('/novels/{id}', [NovelController::class, 'show'])->name('novels.show');
Route::get('/novels/{id}/edit', [NovelController::class, 'edit'])->name('novels.edit');
Route::put('/novels/{id}', [NovelController::class, 'update'])->name('novels.update');
Route::post('/novels/{id}/toggle-pause', [NovelController::class, 'togglePause'])->name('novels.toggle_pause');
Route::post('/novels/{id}/toggle-frequent', [NovelController::class, 'toggleFrequent'])->name('novels.toggle_frequent');
Route::post('/novels/{id}/toggle-complete', [NovelController::class, 'toggleComplete'])->name('novels.toggle_complete');
Route::post('/novels/{id}/attention/snooze', [\App\Http\Controllers\AttentionController::class, 'snooze'])->name('novels.attention_snooze');
Route::post('/novels/{id}/tags', [NovelController::class, 'syncTags'])->name('novels.sync_tags');
Route::post('/tags', [NovelController::class, 'storeTag'])->name('tags.store');
Route::get('/novels/{id}/jump', [NovelController::class, 'jumpChapter'])->name('novels.jump_chapter');
Route::post('/novels/{id}/remove-duplicates', [NovelController::class, 'removeDuplicates'])->name('novels.remove_duplicates');
// A book moved to Novels by books:webnovel-check, back to Books (App\Books\WebNovelCheck::undo()).
Route::post('/novels/{id}/undo-conversion', [NovelController::class, 'undoConversion'])->whereNumber('id')->name('novels.undo_conversion');
Route::delete('/novels/{id}', [NovelController::class, 'destroy'])->name('novels.destroy');
Route::get('/novels/{id}/epub', [NovelController::class, 'download_epub'])->name('novels.download_epub');
Route::get('/novels/{id}/metadata/candidates', [\App\Http\Controllers\MetadataController::class, 'candidates'])->name('novels.metadata_candidates');
Route::post('/novels/{id}/metadata/choose', [\App\Http\Controllers\MetadataController::class, 'choose'])->name('novels.metadata_choose');
Route::get('/novels/{id}/covers', [\App\Http\Controllers\BookCoverController::class, 'index'])->whereNumber('id')->name('novels.covers');
Route::post('/novels/{id}/covers', [\App\Http\Controllers\BookCoverController::class, 'choose'])->whereNumber('id')->name('novels.covers.choose');
// AI covers (App\Covers\CoverGenerator): queue "Generate a cover", poll its progress.
Route::post('/novels/{id}/covers/generate', [\App\Http\Controllers\GeneratedCoverController::class, 'store'])->whereNumber('id')->name('novels.covers.generate');
Route::get('/novels/{id}/covers/generate', [\App\Http\Controllers\GeneratedCoverController::class, 'status'])->whereNumber('id')->name('novels.covers.generate_status');
Route::get('/novels/{id}/offline-manifest', [NovelController::class, 'offlineManifest'])->middleware($conditionalGet)->name('novels.offline_manifest');
Route::get('/novels/{id}/chapters-json', [NovelController::class, 'chaptersJson'])->middleware($conditionalGet)->name('novels.chapters_json');
Route::get('/novels/{id}/snapshots/{file?}', [\App\Http\Controllers\SnapshotController::class, 'show'])->where('file', '[0-9]+-[a-z_]+-[0-9_]+\.html\.gz')->name('novels.snapshots');

// Chapters
Route::get('/chapters/{id}', [NovelChapterController::class, 'show'])->name('chapters.show');
Route::post('/chapters/{id}/toggle-read', [NovelChapterController::class, 'toggleRead'])->name('chapters.toggle_read');
Route::post('/chapters/{id}/read-through', [NovelChapterController::class, 'readThrough'])->name('chapters.read_through');
Route::post('/chapters/{id}/progress', [NovelChapterController::class, 'progress'])->name('chapters.progress');
// Set (not toggle) one chapter's read state: the web reader's single "Mark
// read" buttons, a real read (not bulk), the same endpoint as the apps'
// /api/v1/chapters/{id}/read but CSRF-exempt like its siblings, so a mark
// replayed from the offline queue is not refused for a rotated token.
Route::post('/chapters/{id}/read', [NovelChapterController::class, 'setRead'])->whereNumber('id')->name('chapters.read');
Route::post('/chapters/bulk-read', [NovelChapterController::class, 'bulkRead'])->name('chapters.bulk_read');

// Manga reader (App\Http\Controllers\MangaController). Page images skip the
// session/cookie middleware: they are static, cacheable and fetched by the
// dozen per chapter.
$sessionless = [
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
];
Route::get('/chapters/{id}/pages.json', [\App\Http\Controllers\MangaController::class, 'pages'])->whereNumber('id')->name('chapters.pages');
Route::get('/chapters/{id}/pages/{page}', [\App\Http\Controllers\MangaController::class, 'page'])
    ->whereNumber(['id', 'page'])
    ->withoutMiddleware($sessionless)
    ->name('chapters.page');
Route::post('/novels/{id}/reading-mode', [\App\Http\Controllers\MangaController::class, 'readingMode'])->whereNumber('id')->name('novels.reading_mode');

// Discover covers from hosts that refuse hotlinking (MangaDex).
Route::get('/discover/cover', [\App\Http\Controllers\DiscoverCoverController::class, 'show'])
    ->withoutMiddleware($sessionless)
    ->name('discover.cover');

// Reader requests: the page (its data comes from /api/v1/requests…).
Route::get('/requests', [\App\Http\Controllers\RequestsPageController::class, 'index'])->name('requests.index');

// Books: any reader uploads an ePub; the owner matches and approves it (App\Books\BookUploads).
Route::get('/books/upload', [\App\Http\Controllers\BookUploadController::class, 'create'])->name('books.upload');
Route::post('/books/upload', [\App\Http\Controllers\BookUploadController::class, 'store'])->middleware('throttle:novarr-book-upload')->name('books.upload.store');
Route::get('/books/calibre', [\App\Http\Controllers\CalibreController::class, 'index'])->name('books.calibre');
Route::post('/books/calibre/import', [\App\Http\Controllers\CalibreController::class, 'import'])->name('books.calibre.import');
Route::get('/books/calibre/cover/{id}', [\App\Http\Controllers\CalibreController::class, 'cover'])->whereNumber('id')->name('books.calibre.cover');
Route::get('/books/review/{id}', [\App\Http\Controllers\BookReviewController::class, 'show'])->whereNumber('id')->name('books.review');
Route::post('/books/review/{id}/search', [\App\Http\Controllers\BookReviewController::class, 'search'])->whereNumber('id')->name('books.review.search');
Route::post('/books/review/{id}/approve', [\App\Http\Controllers\BookReviewController::class, 'approve'])->whereNumber('id')->name('books.review.approve');
Route::post('/books/review/{id}/use-existing', [\App\Http\Controllers\BookReviewController::class, 'useExisting'])->whereNumber('id')->name('books.review.use_existing');
Route::post('/books/review/{id}/upload', [\App\Http\Controllers\BookReviewController::class, 'upload'])->whereNumber('id')->name('books.review.upload');
Route::post('/books/review/{id}/decline', [\App\Http\Controllers\BookReviewController::class, 'decline'])->whereNumber('id')->name('books.review.decline');

// A BOOK series' page (App\Books\SeriesPage) and every series under its
// authors (App\Books\SeriesIndex): every reader; the owner refreshes a
// series from Hardcover (queued), edits its description and adds a missing
// book to the wanted list.
Route::get('/series', [\App\Http\Controllers\SeriesController::class, 'show'])->name('series.show');
Route::get('/series/authors', [\App\Http\Controllers\SeriesController::class, 'authors'])->name('series.authors');
Route::post('/series/refresh', [\App\Http\Controllers\SeriesController::class, 'refresh'])->name('series.refresh');
Route::post('/series/description', [\App\Http\Controllers\SeriesController::class, 'description'])->name('series.description');
Route::post('/series/entries', [\App\Http\Controllers\SeriesController::class, 'entries'])->name('series.entries');
Route::post('/series/want', [\App\Http\Controllers\SeriesController::class, 'want'])->name('series.want');
// An author's page (/series/authors?author=, App\Books\AuthorPage): the owner's
// "Hardcover author" tools, and a series' missing books onto the wanted list.
Route::post('/series/authors/link', [\App\Http\Controllers\SeriesController::class, 'linkAuthor'])->name('series.authors.link');
Route::post('/series/authors/unlink', [\App\Http\Controllers\SeriesController::class, 'unlinkAuthor'])->name('series.authors.unlink');
Route::post('/series/authors/refresh', [\App\Http\Controllers\SeriesController::class, 'refreshAuthor'])->name('series.authors.refresh');
Route::post('/series/authors/confirm', [\App\Http\Controllers\SeriesController::class, 'confirmAuthor'])->name('series.authors.confirm');
Route::post('/series/authors/hide', [\App\Http\Controllers\SeriesController::class, 'hideAuthor'])->name('series.authors.hide');
Route::post('/series/want-all', [\App\Http\Controllers\SeriesController::class, 'wantAll'])->name('series.want_all');

// Audiobooks (App\Audiobooks): every reader's shelf and player (its data and
// saves through /api/v1/audiobooks…); the owner's inbox / matching page.
Route::get('/audiobooks', [\App\Http\Controllers\AudiobookController::class, 'index'])->name('audiobooks.index');
Route::get('/audiobooks/manage', [\App\Http\Controllers\AudiobookController::class, 'manage'])->name('audiobooks.manage');
Route::post('/downloads/seed-forever', [\App\Http\Controllers\DownloadController::class, 'seedForever'])->name('downloads.seed_forever');
Route::post('/audiobooks/manage/scan', [\App\Http\Controllers\AudiobookController::class, 'scan'])->name('audiobooks.manage.scan');
Route::post('/audiobooks/manage/retry', [\App\Http\Controllers\AudiobookController::class, 'retry'])->name('audiobooks.manage.retry');
Route::post('/audiobooks/manage/discard', [\App\Http\Controllers\AudiobookController::class, 'discard'])->name('audiobooks.manage.discard');
Route::post('/audiobooks/manage/{id}/match', [\App\Http\Controllers\AudiobookController::class, 'match'])->whereNumber('id')->name('audiobooks.manage.match');
Route::post('/audiobooks/manage/{id}/ask-ebook', [\App\Http\Controllers\AudiobookController::class, 'askEbook'])->whereNumber('id')->name('audiobooks.manage.ask_ebook');
Route::post('/audiobooks/manage/{id}/lookup', [\App\Http\Controllers\AudiobookController::class, 'lookup'])->whereNumber('id')->name('audiobooks.manage.lookup');
Route::post('/audiobooks/manage/requests/{id}/ready', [\App\Http\Controllers\AudiobookController::class, 'requestReady'])->whereNumber('id')->name('audiobooks.manage.request_ready');
Route::post('/audiobooks/manage/{id}/language', [\App\Http\Controllers\AudiobookController::class, 'language'])->whereNumber('id')->name('audiobooks.manage.language');
Route::post('/audiobooks/manage/{id}/remove', [\App\Http\Controllers\AudiobookController::class, 'remove'])->whereNumber('id')->name('audiobooks.manage.remove');
Route::get('/audiobooks/{id}', [\App\Http\Controllers\AudiobookController::class, 'show'])->whereNumber('id')->name('audiobooks.show');
// Readers upload an audiobook (chunked through /api/v1/audiobook-uploads); the owner reviews it.
Route::get('/audiobooks/upload', [\App\Http\Controllers\AudiobookUploadController::class, 'create'])->name('audiobooks.upload');
Route::get('/audiobooks/uploads/{id}', [\App\Http\Controllers\AudiobookUploadController::class, 'review'])->whereNumber('id')->name('audiobooks.uploads.review');
Route::post('/audiobooks/uploads/{id}/approve', [\App\Http\Controllers\AudiobookUploadController::class, 'approve'])->whereNumber('id')->name('audiobooks.uploads.approve');
Route::post('/audiobooks/uploads/{id}/use-existing', [\App\Http\Controllers\AudiobookUploadController::class, 'useExisting'])->whereNumber('id')->name('audiobooks.uploads.use_existing');
Route::post('/audiobooks/uploads/{id}/decline', [\App\Http\Controllers\AudiobookUploadController::class, 'decline'])->whereNumber('id')->name('audiobooks.uploads.decline');
Route::get('/audiobooks/uploads/{id}/sample/{index}', [\App\Http\Controllers\AudiobookUploadController::class, 'sample'])->whereNumber(['id', 'index'])->name('audiobooks.uploads.sample');

// Comics (App\Comics): the owner's comics inbox page, "Scan now", Retry and
// "Look up details"; the comics themselves are a library (novels.index?medium=comic).
Route::get('/comics/manage', [\App\Http\Controllers\ComicController::class, 'manage'])->name('comics.manage');
Route::post('/comics/manage/scan', [\App\Http\Controllers\ComicController::class, 'scan'])->name('comics.manage.scan');
Route::post('/comics/manage/retry', [\App\Http\Controllers\ComicController::class, 'retry'])->name('comics.manage.retry');
Route::post('/comics/manage/discard', [\App\Http\Controllers\ComicController::class, 'discard'])->name('comics.manage.discard');
Route::post('/comics/{id}/lookup', [\App\Http\Controllers\ComicController::class, 'lookup'])->whereNumber('id')->name('comics.lookup');
// Which Comic Vine run a series is (App\Comics\ComicIdentity): the owner's choice.
Route::post('/comics/{id}/identity', [\App\Http\Controllers\ComicController::class, 'choose'])->whereNumber('id')->name('comics.identity.choose');
Route::post('/comics/{id}/identity/link', [\App\Http\Controllers\ComicController::class, 'chooseLink'])->whereNumber('id')->name('comics.identity.link');
Route::post('/comics/{id}/identity/none', [\App\Http\Controllers\ComicController::class, 'none'])->whereNumber('id')->name('comics.identity.none');
// The owner's own comic files, uploaded in chunks (App\Comics\ComicUploads): bound
// to a series from its page ("Upload issues"), else imported by name.
Route::get('/comics/upload', [\App\Http\Controllers\ComicUploadController::class, 'create'])->name('comics.upload');
Route::post('/comics/uploads', [\App\Http\Controllers\ComicUploadController::class, 'store'])->name('comics.uploads.store');
Route::get('/comics/uploads/{id}', [\App\Http\Controllers\ComicUploadController::class, 'show'])->whereNumber('id')->name('comics.uploads.show');
Route::put('/comics/uploads/{id}/chunks/{n}', [\App\Http\Controllers\ComicUploadController::class, 'chunk'])->whereNumber(['id', 'n'])->name('comics.uploads.chunk');
Route::post('/comics/uploads/{id}/complete', [\App\Http\Controllers\ComicUploadController::class, 'complete'])->whereNumber('id')->name('comics.uploads.complete');
Route::delete('/comics/uploads/{id}', [\App\Http\Controllers\ComicUploadController::class, 'destroy'])->whereNumber('id')->name('comics.uploads.destroy');
Route::post('/comics/{id}/uploads/check', [\App\Http\Controllers\ComicUploadController::class, 'check'])->whereNumber('id')->name('comics.uploads.check');

// Searching Usenet & torrents and downloading (App\Downloads; owner only,
// except a reader's "Ask for the audiobook"): App\Http\Controllers\DownloadController.
Route::controller(\App\Http\Controllers\DownloadController::class)->group(function () {
    Route::get('/downloads', 'index')->name('downloads.index');
    Route::post('/downloads/search', 'search')->name('downloads.search');
    Route::post('/downloads/grab', 'grab')->name('downloads.grab');
    Route::post('/downloads/poll', 'poll')->name('downloads.poll');
    Route::post('/downloads/settings', 'settings')->name('downloads.settings');
    Route::get('/downloads/grabs/{id}', 'show')->whereNumber('id')->name('downloads.grabs.show');
    Route::post('/downloads/grabs/{id}/fail', 'fail')->whereNumber('id')->name('downloads.grabs.fail');
    Route::post('/downloads/grabs/{id}/dismiss', 'dismiss')->whereNumber('id')->name('downloads.grabs.dismiss');
    Route::post('/downloads/failed/dismiss', 'dismissFailed')->name('downloads.failed.dismiss');
    Route::post('/downloads/grabs/{id}/import', 'import')->whereNumber('id')->name('downloads.grabs.import');
    Route::post('/downloads/wanted/{id}/search', 'wantedSearch')->whereNumber('id')->name('downloads.wanted.search');
    Route::post('/downloads/wanted/{id}/unmonitor', 'wantedUnmonitor')->whereNumber('id')->name('downloads.wanted.unmonitor');
    Route::post('/downloads/wanted/{id}/monitor', 'wantedMonitor')->whereNumber('id')->name('downloads.wanted.monitor');
    Route::delete('/downloads/blocklist/{id}', 'blocklistDestroy')->whereNumber('id')->name('downloads.blocklist.destroy');
    Route::post('/novels/{id}/audiobook/monitor', 'audiobookMonitor')->whereNumber('id')->name('novels.audiobook_monitor');
    Route::post('/novels/{id}/audiobook/ask', 'audiobookAsk')->whereNumber('id')->name('novels.audiobook_ask');
});

// Covers in reader-request results: signed URLs only (RequestCoverController).
Route::get('/requests/cover', [\App\Http\Controllers\RequestCoverController::class, 'cover'])
    ->withoutMiddleware($sessionless)
    ->name('requests.cover');

// Commands (status route BEFORE wildcard {command})
Route::get('/commands', [CommandController::class, 'index'])->name('commands.index');
Route::post('/commands/execute', [CommandController::class, 'execute'])->name('commands.execute');
Route::post('/commands/execute-async', [CommandController::class, 'executeAsync'])->name('commands.execute-async');
Route::get('/commands/status/{jobId}', [CommandController::class, 'status'])->name('commands.status');
Route::get('/commands/{command}', [CommandController::class, 'showForm'])->name('commands.form');

// Search
Route::get('/search', [SearchController::class, 'index'])->name('search.index');
Route::get('/palette', [SearchController::class, 'palette'])->middleware($conditionalGet)->name('palette');

// Reading stats + highlights (stored as bookmarks: the page is /highlights,
// its old address redirects; saving and deleting stay on /bookmarks, where
// the reader and the offline queue send them)
Route::get('/stats', [\App\Http\Controllers\StatsController::class, 'index'])->name('stats.index');
Route::get('/highlights', [\App\Http\Controllers\BookmarkController::class, 'index'])->name('bookmarks.index');
Route::get('/bookmarks', [\App\Http\Controllers\BookmarkController::class, 'legacyIndex'])->name('bookmarks.legacy');
Route::post('/bookmarks', [\App\Http\Controllers\BookmarkController::class, 'store'])->name('bookmarks.store');
Route::delete('/bookmarks/{id}', [\App\Http\Controllers\BookmarkController::class, 'destroy'])->name('bookmarks.destroy');

// OPDS catalog for ereader apps
Route::get('/opds', [\App\Http\Controllers\OpdsController::class, 'index'])->middleware($conditionalGet)->name('opds.index');

Route::get('/health', [SystemHealthController::class, 'index'])->name('health.index');
Route::get('/health/job/{uuid}', [SystemHealthController::class, 'failedJob'])->name('health.job');
Route::post('/health/retry/{uuid}', [SystemHealthController::class, 'retry'])->name('health.retry');
Route::post('/health/retry-all', [SystemHealthController::class, 'retryAll'])->name('health.retry_all');
Route::post('/health/forget/{uuid}', [SystemHealthController::class, 'forget'])->name('health.forget');
Route::post('/health/flush', [SystemHealthController::class, 'flush'])->name('health.flush');
Route::get('/health/sources', [\App\Http\Controllers\SourceHealthController::class, 'index'])->name('health.sources');
Route::get('/health/storage', [\App\Http\Controllers\StorageUsageController::class, 'index'])->name('health.storage');
// Deleted series: put back, or removed for good (App\Services\SeriesTrash).
Route::get('/trash', [\App\Http\Controllers\TrashController::class, 'index'])->name('trash.index');
Route::post('/trash/{id}/restore', [\App\Http\Controllers\TrashController::class, 'restore'])->whereNumber('id')->name('trash.restore');
Route::delete('/trash/{id}', [\App\Http\Controllers\TrashController::class, 'destroy'])->whereNumber('id')->name('trash.destroy');

Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
Route::post('/settings/test-email', [SettingsController::class, 'testEmail'])->name('settings.test_email');
Route::post('/settings/test-flaresolverr', [SettingsController::class, 'testFlareSolverr'])->name('settings.test_flaresolverr');
Route::post('/settings/test-notification', [SettingsController::class, 'testNotification'])->name('settings.test_notification');

// Settings → Users: accounts and the "Require sign-in" switch (admin; also
// while sign-in is off, so accounts can be prepared).
Route::get('/settings/users', [\App\Http\Controllers\UserController::class, 'index'])->name('settings.users');
Route::post('/settings/users', [\App\Http\Controllers\UserController::class, 'store'])->name('settings.users.store');
Route::put('/settings/users/{id}', [\App\Http\Controllers\UserController::class, 'update'])->whereNumber('id')->name('settings.users.update');
Route::post('/settings/users/{id}/password', [\App\Http\Controllers\UserController::class, 'password'])->whereNumber('id')->name('settings.users.password');
Route::post('/settings/users/{id}/disable', [\App\Http\Controllers\UserController::class, 'toggleDisabled'])->whereNumber('id')->name('settings.users.disable');
Route::delete('/settings/users/{id}', [\App\Http\Controllers\UserController::class, 'destroy'])->whereNumber('id')->name('settings.users.destroy');
Route::post('/settings/users/{id}/second-step/reset', [\App\Http\Controllers\UserController::class, 'resetSecondStep'])->whereNumber('id')->name('settings.users.second_step.reset');
Route::post('/settings/users/invites', [\App\Http\Controllers\UserInviteController::class, 'store'])->name('settings.users.invites.store');
Route::post('/settings/users/invites/{id}/resend', [\App\Http\Controllers\UserInviteController::class, 'resend'])->whereNumber('id')->name('settings.users.invites.resend');
Route::delete('/settings/users/invites/{id}', [\App\Http\Controllers\UserInviteController::class, 'destroy'])->whereNumber('id')->name('settings.users.invites.destroy');
Route::post('/settings/sign-in', [\App\Http\Controllers\UserController::class, 'auth'])->name('settings.users.auth');
// Settings → Users → Sign-in history (admin; App\AuthEvent)
Route::get('/settings/users/history', [\App\Http\Controllers\AuthHistoryController::class, 'index'])->name('settings.users.history');

// Tailscale panel (status + Serve/Funnel toggles)
Route::get('/settings/tailscale', [TailscaleController::class, 'status'])->name('settings.tailscale_status');
Route::post('/settings/tailscale/serve', [TailscaleController::class, 'serve'])->name('settings.tailscale_serve');
Route::post('/settings/tailscale/funnel', [TailscaleController::class, 'funnel'])->name('settings.tailscale_funnel');

// Email previews: every mail with sample data (admin; App\Mail\MailPreviews). Nothing is sent.
Route::get('/mail-preview', [\App\Http\Controllers\MailPreviewController::class, 'index'])->name('mail_preview.index');
Route::get('/mail-preview/{name}', [\App\Http\Controllers\MailPreviewController::class, 'show'])->where('name', '[a-z0-9-]+')->name('mail_preview.show');

Route::get('/logs', [LogController::class, 'index'])->name('logs.index');
Route::get('/logs/{filename}/tail', [LogController::class, 'tail'])->name('logs.tail');
Route::post('/logs/{filename}/clear', [LogController::class, 'clear'])->name('logs.clear');
Route::get('/logs/{filename}/download', [LogController::class, 'download'])->name('logs.download');
Route::delete('/logs/{filename}', [LogController::class, 'destroy'])->name('logs.destroy');
Route::get('/logs/{filename}', [LogController::class, 'show'])->name('logs.show');
