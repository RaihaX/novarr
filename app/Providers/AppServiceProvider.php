<?php

namespace App\Providers;

use App\Support\AuthMode;
use App\Support\CurrentReader;
use App\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Paginator::useBootstrapFive();

        // The device id/name cookies are written by the reader's JS, so they
        // are plain text: decrypting them would blank them.
        \Illuminate\Cookie\Middleware\EncryptCookies::except(\App\Services\ReadingPositions::COOKIES);

        // Turbo compares the tracked <head> assets on every visit and does a
        // full page load when they change, so a tab left open across a deploy
        // picks up the new bundles instead of mixing two builds (e.g. two
        // copies of the reader module). Turbo only tracks <head> elements;
        // the attribute is inert on the reader tag @vite emits in the body.
        Vite::useScriptTagAttributes(['data-turbo-track' => 'reload']);
        Vite::useStyleTagAttributes(['data-turbo-track' => 'reload']);

        $this->bootTrustedProxies();
        $this->bootGuard();
        $this->bootAccess();

        // Wording for the owner vs the readers (CurrentReader::isOwner()).
        \Illuminate\Support\Facades\Blade::if('owner', fn() => app(CurrentReader::class)->isOwner());

        // A field's error attributes (App\Support\FieldErrors): @invalid('field', 'inputId'[, 'helpId'[, 'bag']]).
        \Illuminate\Support\Facades\Blade::directive('invalid', fn (string $args) => "<?php echo \\App\\Support\\FieldErrors::attributes(\$errors ?? null, {$args}); ?>");
    }

    /**
     * X-Forwarded-* are honoured only from these proxies (TRUSTED_PROXIES,
     * comma-separated IPs/CIDRs; "*", unset or empty = whoever connects
     * directly). Behind a Cloudflare Tunnel set it to the cloudflared
     * connector's address so $request->ip() is the visitor (X-Forwarded-For)
     * and nobody else can forge it. CF-Connecting-IP is never read.
     *
     * Here and not in bootstrap/app.php: its middleware callback runs before
     * .env is loaded (and with config:cache .env is never loaded), so env()
     * there always gave the default.
     */
    private function bootTrustedProxies(): void
    {
        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) config('novarr.trusted_proxies'))), fn($proxy) => $proxy !== ''));
        TrustProxies::at($proxies === [] || $proxies === ['*'] ? '*' : $proxies);
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);
    }

    /**
     * The `web` guard's driver: Laravel's session guard with per-browser
     * remember-me (App\Auth\BrowserGuard), built the way the framework
     * builds its own session guard.
     */
    private function bootGuard(): void
    {
        \Illuminate\Support\Facades\Auth::extend('novarr', function ($app, string $name, array $config) {
            $auth = $app['auth'];
            $guard = new \App\Auth\BrowserGuard(
                $name,
                $auth->createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['config']->get('app.key'),
            );
            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));
            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }

            return $guard;
        });
    }

    /**
     * Roles and rate limits of reader accounts (App\Support\AuthMode,
     * App\Support\RouteAccess, App\Http\Middleware\IdentifyReader).
     */
    private function bootAccess(): void
    {
        // The shell (layouts.app and the partials it includes) needs to know
        // who is signed in: the account menu, the offline queue's owner tag.
        // Computed per render, never shared at boot (Octane).
        \Illuminate\Support\Facades\View::composer('layouts.app', function (\Illuminate\View\View $view) {
            $reader = app(CurrentReader::class);
            $authOn = AuthMode::required();
            try {
                // Whose read state the page shows (null: nobody signed in).
                $readerId = $reader->isGuest() ? null : $reader->id();
                $ownerId = CurrentReader::ownerId();
            } catch (\Illuminate\Database\QueryException | \RuntimeException $e) {
                // No database / no owner yet (a page rendered without one).
                $readerId = $ownerId = null;
            }
            // Reader requests: a nav entry for everyone while the feature is
            // on; the admin (at home) also gets the pending count, one cached
            // query (App\Services\Requests\Requests::pendingCount()).
            $requestsOn = (bool) config('novarr.requests.enabled', true) && !($authOn && $reader->isGuest());
            $requestsPending = null;
            if ($requestsOn && Gate::allows('admin')) {
                try {
                    $requestsPending = \App\Services\Requests\Requests::pendingCount();
                } catch (\Illuminate\Database\QueryException $e) {
                    $requestsPending = null; // not migrated yet: no badge
                }
            }
            // The admin's "Needs you" count on Manage › Downloads: the same
            // lists as the Downloads page's first tab, cached for a minute.
            // Manage › Books to check: the part of it that is books to check.
            $downloadsAttention = $booksToCheck = null;
            if (Gate::allows('admin')) {
                try {
                    $downloadsAttention = \Illuminate\Support\Facades\Cache::get(\App\Http\Controllers\DownloadController::NAV_ATTENTION_CACHE);
                    $booksToCheck = \Illuminate\Support\Facades\Cache::get(\App\Http\Controllers\DownloadController::NAV_BOOKS_TO_CHECK_CACHE);
                    if ($downloadsAttention === null || $booksToCheck === null) {
                        // Both from the one query; a count still cached stays.
                        $counts = \App\Http\Controllers\DownloadController::attentionCounts();
                        $downloadsAttention ??= \Illuminate\Support\Facades\Cache::remember(\App\Http\Controllers\DownloadController::NAV_ATTENTION_CACHE, 60, fn() => array_sum($counts));
                        $booksToCheck ??= \Illuminate\Support\Facades\Cache::remember(\App\Http\Controllers\DownloadController::NAV_BOOKS_TO_CHECK_CACHE, 60, fn() => $counts['review']);
                    }
                    $downloadsAttention = (int) $downloadsAttention;
                    $booksToCheck = (int) $booksToCheck;
                } catch (\Illuminate\Database\QueryException $e) {
                    $downloadsAttention = $booksToCheck = null; // not migrated yet: no badge
                }
            }
            $view->with([
                'requestsOn' => $requestsOn,
                'requestsPending' => $requestsPending,
                'downloadsAttention' => $downloadsAttention,
                'booksToCheck' => $booksToCheck,
                'authOn' => $authOn,
                // The signed-in account (sign-in on), else null.
                'navUser' => $authOn && !$reader->isGuest() ? $reader->user() : null,
                'readerId' => $readerId,
                'readerIsOwner' => $readerId !== null && $readerId === $ownerId,
            ]);
        });

        // The one admin check (routes, controllers, Blade @can('admin')).
        // Sign-in off: everyone is the owner, so everyone is the admin.
        // Never on the public address (App\Support\PublicAddress): admin
        // features are home-network only, even for the admin.
        Gate::define('admin', function (?User $user = null) {
            if (\App\Support\PublicAddress::current()) {
                return false;
            }
            if (!AuthMode::required()) {
                return true;
            }

            return $user !== null && $user->isAdmin() && !$user->isDisabled();
        });

        // Rate limits (the limiter's cache store: file in production).
        // Device pairing: starting one is public, so per IP.
        RateLimiter::for('novarr-pairing-create', fn(Request $request) => Limit::perHour(10)->by('pair-create|' . $request->ip())
            ->response(fn() => response()->json(['message' => 'Too many link codes asked for. Try again later.', 'code' => 'throttled'], 429)));
        // Polling by secret: generous (every 3 s), per IP.
        RateLimiter::for('novarr-pairing-poll', fn(Request $request) => Limit::perMinute(60)->by('pair-poll|' . $request->ip()));
        // The second step and passkey sign-in (public), per IP: about load;
        // guessing is stopped by the challenge's 5 tries, the account's lock
        // and the public address's per-IP cap (App\Services\Credentials).
        RateLimiter::for('novarr-second-step', fn(Request $request) => Limit::perMinute(30)->by('second-step|' . $request->ip())
            ->response(fn(Request $request, array $headers) => \App\Http\Middleware\IdentifyReader::wantsJson($request)
                ? \App\Services\Credentials::tooManyJson((int) ($headers['Retry-After'] ?? 60))
                : response()->view('auth.forbidden', ['message' => \App\Services\Credentials::tooManyMessage((int) ($headers['Retry-After'] ?? 60)), 'title' => 'Too many attempts'], 429, $headers)));
        // Invite links (public): opening and accepting, per IP. A token is 64
        // hex characters, so this is about load, not guessing.
        RateLimiter::for('novarr-invite', fn(Request $request) => Limit::perMinute(30)->by('invite|' . $request->ip()));
        // "Stop these emails" (public, signed link), per IP: about load.
        RateLimiter::for('novarr-unsubscribe', fn(Request $request) => Limit::perMinute(30)->by('unsubscribe|' . $request->ip()));
        // Book uploads (each is up to NOVARR_BOOKS_MAX_UPLOAD_MB and is read in full): per account, else per address.
        RateLimiter::for('novarr-book-upload', fn(Request $request) => Limit::perHour(30)->by('book-upload|' . (app(\App\Support\CurrentReader::class)->isGuest() ? $request->ip() : app(\App\Support\CurrentReader::class)->user()->id)));
        // Starting an audiobook upload (each may be GBs, checked against the drive's free space): per account.
        // The chunk PUTs are not limited here (a 2 GB file is 256 of them); only their owner can send them.
        RateLimiter::for('novarr-audiobook-upload', fn(Request $request) => Limit::perHour(30)->by('audiobook-upload|' . (app(\App\Support\CurrentReader::class)->isGuest() ? $request->ip() : app(\App\Support\CurrentReader::class)->id()))
            ->response(fn() => response()->json(['message' => 'Too many uploads started. Wait a while and try again.', 'code' => 'throttled'], 429)));
        // Public file downloads (the Android app), per IP.
        RateLimiter::for('novarr-download', fn(Request $request) => Limit::perMinute(10)->by('download|' . $request->ip()));
        // Readers' "check for new chapters" / "build ePub": the admin is not limited.
        RateLimiter::for('novarr-reader-actions', function (Request $request) {
            $reader = app(CurrentReader::class);
            if (Gate::allows('admin')) {
                return Limit::none();
            }

            return Limit::perMinute(6)->by('reader-actions|' . ($reader->isGuest() ? $request->ip() : $reader->id()))
                ->response(fn() => response()->json(['message' => 'Too many requests. Wait a minute and try again.', 'code' => 'throttled'], 429));
        });

        // The Requests page's Discover shelf (GET /api/v1/requests/browse):
        // cheap when cached, but a cold page asks the source ~40 times.
        RateLimiter::for('novarr-request-browse', function (Request $request) {
            $reader = app(CurrentReader::class);
            if (Gate::allows('admin')) {
                return Limit::none();
            }

            return Limit::perMinute(30)->by('request-browse|' . ($reader->isGuest() ? $request->ip() : $reader->id()))
                ->response(fn() => response()->json(['message' => 'Too many requests. Wait a minute and try again.', 'code' => 'throttled'], 429));
        });

        // The apps' search in chapters (GET /api/v1/search): a scan of one
        // series' text, or a full-text query over the library, per call.
        RateLimiter::for('novarr-search', function (Request $request) {
            $reader = app(CurrentReader::class);
            if (Gate::allows('admin')) {
                return Limit::none();
            }

            return Limit::perMinute(30)->by('search|' . ($reader->isGuest() ? $request->ip() : $reader->id()))
                ->response(fn() => response()->json(['message' => 'Too many requests. Wait a minute and try again.', 'code' => 'throttled'], 429));
        });
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // One Fetcher per process so its HTTP clients (and their keep-alive
        // connections) are reused across chapter fetches. Tests swap it with
        // app()->instance().
        $this->app->singleton(\App\Scraping\Fetcher::class);

        // Whose read state this request / job uses: rebuilt per request
        // under Octane and per job in queue workers (scoped, never a singleton).
        $this->app->scoped(\App\Support\CurrentReader::class);

        // Audiobooks read their files through ffprobe / ffmpeg (tests bind a fake).
        $this->app->bind(\App\Audiobooks\AudioProbe::class, \App\Audiobooks\FfmpegProbe::class);
        // Comics are unpacked with ZipArchive / PharData / unrar / unar / 7z / pdftoppm (tests bind a fake).
        $this->app->bind(\App\Comics\PageExtractor::class, \App\Comics\ShellPageExtractor::class);
        // RAR / 7z (comics, packed ebook downloads) are unpacked with unrar / unar / 7z (tests bind a fake).
        $this->app->bind(\App\Support\ArchiveTool::class, \App\Support\ShellArchiveTool::class);

        // How a reader-request search asks its sources: lanes in parallel
        // PHP processes, or (parallelism 1, or no way to start a process)
        // one after another in this process. Tests bind the inline runner.
        $this->app->bind(\App\Services\Requests\SearchRunner::class, function () {
            $parallelism = \App\Services\Requests\RequestSearch::parallelism();
            $php = $parallelism > 1 ? \App\Services\Requests\ProcessSearchRunner::phpBinary() : null;

            return $php !== null
                ? new \App\Services\Requests\ProcessSearchRunner($parallelism, $php)
                : new \App\Services\Requests\InlineSearchRunner();
        });
    }
}
