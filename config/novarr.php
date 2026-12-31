<?php

/*
|--------------------------------------------------------------------------
| Novarr integration endpoints
|--------------------------------------------------------------------------
|
| env() must only be read inside config files — once `config:cache` is in
| play, .env is no longer loaded at runtime and env() calls elsewhere
| silently return null. Runtime code reads these via config('novarr.*'),
| usually as the fallback behind the DB-backed setting() store.
|
*/

// "1,3,6" -> [1, 3, 6] for the id-list settings below. Unset -> the
// default; set but empty -> [] (the behaviour is switched off). Anything
// that is not a list of whole numbers (a typo, "true") keeps the default
// rather than silently switching the behaviour off or matching id 0.
$idList = static function (string $env, array $default): array {
    $value = env($env);
    if ($value === null || !is_string($value)) {
        return $default;
    }

    $tokens = array_values(array_filter(array_map('trim', explode(',', $value)), fn($id) => $id !== ''));
    foreach ($tokens as $token) {
        if (!ctype_digit($token) || (int) $token < 1) {
            return $default;
        }
    }

    return array_map('intval', $tokens);
};

return [
    /*
    |--------------------------------------------------------------------------
    | Source registry
    |--------------------------------------------------------------------------
    |
    | Ordered map of source key => adapter class (App\Sources\Source). The
    | first adapter whose matches() / matchesUrl() accepts a novel or URL
    | wins, so order matters: NovelArrowSource accepts everything and must
    | stay LAST as the catch-all. The key is the source's id on the Discover
    | page (?source=…). Add a site by writing an adapter and listing it here.
    |
    */
    'sources' => [
        // Manga (medium 'manga'): claims only mangadex.org URLs. Listed
        // first so no group-id logic of the novel adapters ever sees one.
        'mangadex' => \App\Sources\MangaDexSource::class,
        // Manga through the user's own Suwayomi-Server (config `suwayomi`
        // below). Claims nothing and lists nothing until NOVARR_SUWAYOMI_URL
        // is set; on Discover it is one entry per Suwayomi source.
        'suwayomi' => \App\Sources\SuwayomiSource::class,
        // Books uploaded as ePubs (medium 'book'): claims only its own
        // book:// URLs (and rows of medium 'book'), so it never takes a web
        // address from another source; before the novel adapters so none of
        // their group-id logic ever sees a book.
        'book' => \App\Sources\BookSource::class,
        // Comics (App\Comics): claims only comic:// URLs (and rows of medium
        // 'comic'); never scraped, its metadata from Comic Vine / ComicInfo.
        'comic' => \App\Sources\ComicSource::class,
        'empirenovel' => \App\Sources\EmpireNovelSource::class,
        'novelfull' => \App\Sources\NovelFullSource::class,
        'novelfire' => \App\Sources\NovelFireSource::class,
        'royalroad' => \App\Sources\RoyalRoadSource::class,
        'novelarrow' => \App\Sources\NovelArrowSource::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Books (ePub uploads, App\Books)
    |--------------------------------------------------------------------------
    |
    | max_upload_mb      largest ePub accepted (PHP's upload_max_filesize and
    |                    post_max_size, and nginx's client_max_body_size, must
    |                    allow it too).
    | max_text_mb        the most text an ePub may unpack to (all its reading
    | max_documents      documents together), and how many documents it may
    |                    have: a small file made to unpack to gigabytes is
    |                    refused instead of filling the memory.
    | lookup             fill what an ePub leaves out (description, genres,
    |                    cover) from Google Books and Open Library. Off: only
    |                    the ePub's own metadata is used.
    | google_books_key   optional Google Books API key (the API answers without
    |                    one, with a lower daily quota).
    | timeout            seconds per lookup request.
    |
    */
    'books' => [
        // Where uploaded originals are kept: back this folder up, it is the only copy.
        // A relative path is taken from the app's folder.
        'path' => ($booksPath = trim((string) env('NOVARR_BOOKS_PATH', ''))) === ''
            ? storage_path('app/books')
            : (str_starts_with($booksPath, '/') ? $booksPath : base_path($booksPath)),
        // Originals of books imported from Calibre-Web: they can be fetched
        // again from Calibre, so they may live outside the backups (a big
        // second disk). Empty = with the uploads, in `path`.
        'calibre_path' => ($calibrePath = trim((string) env('NOVARR_BOOKS_CALIBRE_PATH', ''))) === ''
            ? null
            : (str_starts_with($calibrePath, '/') ? $calibrePath : base_path($calibrePath)),
        'max_upload_mb' => (int) env('NOVARR_BOOKS_MAX_UPLOAD_MB', 50),
        'max_text_mb' => (int) env('NOVARR_BOOKS_MAX_TEXT_MB', 128) ?: 128,
        'max_documents' => (int) env('NOVARR_BOOKS_MAX_DOCUMENTS', 10000) ?: 10000,
        // Uploaded books one reader may have waiting for the owner's approval
        // (title requests have their own limit, requests.max_pending_per_reader).
        'max_pending_uploads' => (int) env('NOVARR_BOOKS_MAX_PENDING_UPLOADS', 50),
        // ePubs accepted in one upload.
        'max_files_per_upload' => (int) env('NOVARR_BOOKS_MAX_FILES_PER_UPLOAD', 20),
        // Total size of one upload batch (below nginx client_max_body_size and PHP post_max_size).
        'max_batch_mb' => (int) env('NOVARR_BOOKS_MAX_BATCH_MB', 48),
        'lookup' => (bool) env('NOVARR_BOOKS_LOOKUP', true),
        // books:webnovel-check (App\Books\WebNovelCheck): seconds between two
        // books' NovelUpdates lookups (it is behind Cloudflare and rate
        // limited), and how many failed lookups in a row end the run early.
        'webnovel_check_delay' => (float) env('NOVARR_BOOKS_WEBNOVEL_CHECK_DELAY', 3),
        'webnovel_check_max_failures' => (int) env('NOVARR_BOOKS_WEBNOVEL_CHECK_MAX_FAILURES', 5),
        // …and after NovelUpdates, a Royal Road search by title (exact title
        // and the same author only). Off: NovelUpdates and the ePub only.
        'webnovel_check_royalroad' => (bool) env('NOVARR_BOOKS_WEBNOVEL_CHECK_ROYALROAD', true),
        // Web-fiction hosts (App\Books\WebFictionEvidence): a book whose own
        // ePub names one of these as its source (dc:source, a URL
        // identifier, a FanFicFare uid, the publisher) is web fiction and
        // moves to Novels without a lookup. Subdomains count
        // (forums.spacebattles.com is spacebattles.com). The hosts of
        // Novarr's own novel sources (`sources` above) are added to the
        // list. More can be added with NOVARR_BOOKS_WEB_FICTION_HOSTS
        // (comma-separated).
        'web_fiction_hosts' => array_values(array_filter(array_merge([
            // Original (English) web fiction and fan fiction
            'royalroad.com', 'scribblehub.com', 'storiesonline.net',
            'spacebattles.com', 'sufficientvelocity.com', 'questionablequesting.com',
            'archiveofourown.org', 'fanfiction.net', 'fictionpress.com', 'ficwad.com',
            'wattpad.com', 'tapas.io', 'inkitt.com',
            // Translated web novels (also in web_fiction_translated_hosts)
            'webnovel.com', 'wuxiaworld.com', 'novelupdates.com', 'creativenovels.com',
            'lightnovelpub.com', 'lightnovelworld.com', 'novelbin.com', 'readnovelfull.com',
            'freewebnovel.com', 'novelfull.com', 'novelfire.net',
            // Adult story sites: uncomment to move their downloads too.
            // 'literotica.com', 'asstr.org', 'adult-fanfiction.org',
        ], array_map('trim', explode(',', (string) env('NOVARR_BOOKS_WEB_FICTION_HOSTS', '')))))),
        // Of those, the hosts whose stories are translations (Chinese, Korean,
        // Japanese web novels): converted with origin "translated" instead of
        // English original web fiction.
        'web_fiction_translated_hosts' => [
            'webnovel.com', 'wuxiaworld.com', 'novelupdates.com', 'creativenovels.com',
            'lightnovelpub.com', 'lightnovelworld.com', 'novelbin.com', 'readnovelfull.com',
            'freewebnovel.com', 'novelfull.com', 'novelfire.net', 'empirenovel.com',
            'novelarrow.com', 'novelping.com',
        ],
        'google_books_key' => (string) env('NOVARR_GOOGLE_BOOKS_KEY', ''),
        'timeout' => (int) env('NOVARR_BOOKS_LOOKUP_TIMEOUT', 15),
        // The catalogues asked (App\Books\BookLookup), any of google,
        // openlibrary, hardcover, itunes (comma separated). Hardcover is
        // asked only with a token. Each one down is skipped, never an error.
        'sources' => array_values(array_filter(array_map('trim', explode(',', strtolower((string) env('NOVARR_BOOK_SOURCES', 'google,openlibrary,hardcover,itunes')))))),
        // Hardcover's API token (hardcover.app → Settings → API; with or
        // without its "Bearer " prefix). Empty = Hardcover off.
        'hardcover_token' => (string) env('NOVARR_HARDCOVER_TOKEN', ''),
        // Milliseconds between two Hardcover calls (it allows 60 a minute).
        'hardcover_interval_ms' => (int) env('NOVARR_HARDCOVER_INTERVAL_MS', 1000),
        // Books asked of Hardcover for a series per `books:series --hardcover` run.
        'hardcover_series_limit' => (int) env('NOVARR_HARDCOVER_SERIES_LIMIT', 150),
        // The series Hardcover lists for each of the library's authors, owned
        // or not (App\Books\AuthorCatalogue, `books:author-catalogue`,
        // nightly). Needs the token; false = never asked.
        'author_catalogue' => (bool) env('NOVARR_BOOKS_AUTHOR_CATALOGUE', true),
        // Apple Books' store searched (iTunes Search API country code).
        'itunes_country' => (string) env('NOVARR_ITUNES_COUNTRY', 'us'),
        // Hardcover, Apple Books, Audible and Audnexus: seconds per request,
        // and hours an answer is kept (App\Books\CatalogueHttp).
        'catalogue_timeout' => (int) env('NOVARR_CATALOGUE_TIMEOUT', 8),
        'catalogue_cache_hours' => (float) env('NOVARR_CATALOGUE_CACHE_HOURS', 24),
        // "Send to Kindle" for Novarr: readers email ePubs to this address
        // (App\Books\BookInbox). Cloudflare Email Routing hands the email to
        // the Worker in cloudflare/books-inbox, which posts it to
        // /api/v1/books/inbox with this secret (at least 32 characters).
        'inbox' => [
            'address' => (string) env('NOVARR_BOOKS_INBOX_ADDRESS', ''),
            'secret' => (string) env('NOVARR_BOOKS_INBOX_SECRET', ''),
            // true = only take an email whose From address passed
            // Cloudflare's DMARC check (App\Books\MailAuthentication).
            'require_auth' => (bool) env('NOVARR_BOOKS_INBOX_REQUIRE_AUTH', false),
        ],
        // The books download inbox (App\Downloads): where NZBGet's
        // Novarr-Books category and Transmission's books folder finish their
        // downloads, as Novarr sees it (production: /mnt/books-inbox, the
        // clients' /downloads/Novarr-Books). `downloads:poll` takes the ePub
        // out of a finished download into the review queue. (Not `inbox`
        // above: that is the books email address.)
        'download_inbox' => ($booksInbox = trim((string) env('NOVARR_BOOKS_INBOX', ''))) === ''
            ? storage_path('app/books-inbox')
            : (str_starts_with($booksInbox, '/') ? $booksInbox : base_path($booksInbox)),
        // Days a file put into that folder by hand is kept, counted from when
        // it arrived, before the nightly downloads:tidy deletes it. 0 = never.
        'inbox_keep_days' => (int) env('NOVARR_BOOKS_INBOX_KEEP_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Audiobooks (App\Audiobooks)
    |--------------------------------------------------------------------------
    |
    | inbox           the drop-in folder: an .m4b/.m4a/.mp3/… file is one
    |                 audiobook, a folder of them is one audiobook whose files
    |                 (natural order, CD1/CD2 sub-folders flattened) are its
    |                 parts. `audiobooks:scan` (every 10 minutes) moves what
    |                 it imports out of here; what it cannot read goes to
    |                 {inbox}/_failed with a .reason.txt (never deleted).
    | path            the library: {path}/{audiobook id}/part-001.m4b …
    |                 (the big disk: /mnt/manga/novarr-audiobooks in production).
    | ffprobe/ffmpeg  the binaries (on PATH by default). Without ffprobe
    |                 nothing is imported: the scan says so and leaves the
    |                 inbox as it is.
    | settle_seconds  an entry is imported once its files' sizes and times
    |                 have not changed for this long (a copy may still be
    |                 running); 0 = at once.
    | Relative paths are taken from the app's folder.
    |
    */
    'audiobooks' => [
        'inbox' => ($abInbox = trim((string) env('NOVARR_AUDIOBOOKS_INBOX', ''))) === ''
            ? storage_path('app/audiobooks-inbox')
            : (str_starts_with($abInbox, '/') ? $abInbox : base_path($abInbox)),
        'path' => ($abPath = trim((string) env('NOVARR_AUDIOBOOKS_PATH', ''))) === ''
            ? storage_path('app/audiobooks')
            : (str_starts_with($abPath, '/') ? $abPath : base_path($abPath)),
        'ffprobe' => (string) env('NOVARR_FFPROBE', 'ffprobe') ?: 'ffprobe',
        'ffmpeg' => (string) env('NOVARR_FFMPEG', 'ffmpeg') ?: 'ffmpeg',
        'settle_seconds' => (int) env('NOVARR_AUDIOBOOKS_SETTLE_SECONDS', 120),
        // Seconds one ffprobe / ffmpeg call may take (a long m4b on a slow disk).
        'probe_timeout' => (int) env('NOVARR_AUDIOBOOKS_PROBE_TIMEOUT', 120),
        // Metadata from the catalogues (App\Audiobooks\AudiobookEnricher), on
        // import, "Look up on Audible" and `audiobooks:enrich`: any of
        // audible (the Audible catalogue + Audnexus: ASIN, narrator,
        // description, series, cover, chapters) and itunes (Apple Books: a
        // fallback cover). Empty = off.
        'sources' => array_values(array_filter(array_map('trim', explode(',', strtolower((string) env('NOVARR_AUDIOBOOK_SOURCES', 'audible,itunes')))))),
        // Audible's store: us, ca, uk, au, de, fr, it, es, in, jp.
        'audible_region' => (string) env('NOVARR_AUDIBLE_REGION', 'us'),
        // The other Audible stores asked (in this order) when the home store
        // knows the book but not the files' recording: another narrator or
        // edition sold only there ("Cytonic" read by Sophie Aldred is in the
        // UK and AU stores). Comma list of the regions above; empty = off.
        'audible_fallback_regions' => array_values(array_filter(array_map('trim', explode(',', strtolower((string) env('NOVARR_AUDIBLE_FALLBACK_REGIONS', 'uk,au')))))),
        // An audiobook can be requested or wanted only when one exists: when
        // one of the Audible stores above lists it (App\Audiobooks\
        // AudiobookExistence). Allowed when Audible cannot be asked, or is
        // not one of the sources. false = any title can be asked for.
        'require_existing' => (bool) env('NOVARR_AUDIOBOOK_REQUIRE_EXISTING', true),
        // Readers upload audiobooks (App\Audiobooks\AudiobookUploads): chunked
        // and resumable, into {path}/_uploads/{upload id}/ (the big drive),
        // then the owner approves them. Every limit is enforced by the server.
        //   enabled                 the upload page, the API and the buttons
        //   max_file_mb / max_total_mb / max_files   per file, per upload
        //   max_pending_per_reader  a reader's uploads not yet decided
        //   chunk_mb                one chunk (one PUT); fits nginx's 50 MB
        //                           and the tunnel's 100 MB request limits
        //   min_free_gb             free space left on the drive after it
        //   inline_mb               uploads up to this size are checked
        //                           (SHA-256 + ffprobe) during /complete;
        //                           larger ones by a queued job (202)
        //   abandoned_hours         an upload with no chunk for this long is
        //                           deleted by the nightly downloads:tidy
        'uploads' => [
            'enabled' => (bool) env('NOVARR_AUDIOBOOK_UPLOADS', true),
            'max_file_mb' => (int) env('NOVARR_AUDIOBOOK_UPLOAD_MAX_FILE_MB', 3072),
            'max_total_mb' => (int) env('NOVARR_AUDIOBOOK_UPLOAD_MAX_TOTAL_MB', 10240),
            'max_files' => (int) env('NOVARR_AUDIOBOOK_UPLOAD_MAX_FILES', 200),
            'max_pending_per_reader' => (int) env('NOVARR_AUDIOBOOK_UPLOAD_MAX_PENDING', 5),
            'chunk_mb' => (int) env('NOVARR_AUDIOBOOK_UPLOAD_CHUNK_MB', 8),
            'min_free_gb' => (float) env('NOVARR_AUDIOBOOK_UPLOAD_MIN_FREE_GB', 5),
            'inline_mb' => (int) env('NOVARR_AUDIOBOOK_UPLOAD_INLINE_MB', 256),
            'abandoned_hours' => (int) env('NOVARR_AUDIOBOOK_UPLOAD_ABANDONED_HOURS', 48),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Comics & graphic novels (App\Comics, medium 'comic')
    |--------------------------------------------------------------------------
    |
    | inbox           the drop-in folder (also where NZBGet's Novarr-Comics
    |                 category and Transmission's comics download-dir finish):
    |                 a .cbz/.cbr/.cb7/.cbt/.pdf file is one issue or volume,
    |                 a folder of them is one each, a folder of images is one
    |                 issue. `comics:scan` (every 10 minutes) extracts the
    |                 pages onto the manga disk (the library copy) and deletes
    |                 the entry (a torrent's stays, seeding); what it cannot
    |                 read goes to {inbox}/_failed with a .reason.txt.
    | settle_seconds  imported once unchanged for this long (a copy may still
    |                 be running); 0 = at once.
    | unrar / unar / sevenzip / pdftoppm   the binaries for CBR (unrar, then
    |                 unar, then 7z), CB7 (7z, then unar) and PDF (pdftoppm,
    |                 at pdf_dpi). CBZ and CBT need none. Many newer (RAR5)
    |                 files open with unrar only.
    | max_page_mb     a page image larger than this is refused.
    | upload_max_mb   the owner's "Upload issues" / "Upload a comic": the
    |                 largest one file may be (sent in chunks into the inbox).
    | comicvine       metadata (App\Comics\ComicVine): an API key from
    |                 comicvine.gamespot.com/api (free account). Without one,
    |                 the file's ComicInfo.xml, the book catalogues and the
    |                 first page as the cover are used.
    | fill_from_downloads  issues of a comic series that no reader site can
    |                 deliver (set aside by `manga:fill-missing`) are looked
    |                 for on Usenet / torrents, hourly (`comics:fill-missing`,
    |                 App\Downloads\ComicIssueFinder), and the download fills
    |                 the series' own issue rows. Only a release of the same
    |                 run is grabbed (same name; a year the issue can carry
    |                 in a run of the series' start year or, unknown, only
    |                 the series' own issue numbers). Does nothing
    |                 without Prowlarr and a download client, or with
    |                 automatic grabs off.
    | fill_max_grabs  single-issue grabs per series per run (one pack
    |                 covering every missing issue is preferred; with more
    |                 on offer the series is searched again an hour on).
    | fill_series_per_run  series searched per run (each search counts
    |                 against downloads.searches_per_day).
    | fill_backoff_hours  a series is searched again after these hours
    |                 (24 h, 3 days, then weekly: the last one repeats).
    |
    */
    'comics' => [
        'fill_from_downloads' => (bool) env('NOVARR_COMICS_FILL_FROM_DOWNLOADS', true),
        'fill_max_grabs' => (int) env('NOVARR_COMICS_FILL_MAX_GRABS', 3),
        'fill_series_per_run' => (int) env('NOVARR_COMICS_FILL_SERIES_PER_RUN', 5),
        'fill_backoff_hours' => array_values(array_filter(array_map('floatval', explode(',', (string) env('NOVARR_COMICS_FILL_BACKOFF_HOURS', '24,72,168'))), fn($h) => $h > 0)) ?: [24, 72, 168],
        'inbox' => ($comicsInbox = trim((string) env('NOVARR_COMICS_INBOX', ''))) === ''
            ? storage_path('app/comics-inbox')
            : (str_starts_with($comicsInbox, '/') ? $comicsInbox : base_path($comicsInbox)),
        'settle_seconds' => (int) env('NOVARR_COMICS_SETTLE_SECONDS', 120),
        'unrar' => (string) env('NOVARR_UNRAR', 'unrar') ?: 'unrar',
        'unar' => (string) env('NOVARR_UNAR', 'unar') ?: 'unar',
        'sevenzip' => (string) env('NOVARR_7Z', '7z') ?: '7z',
        'pdftoppm' => (string) env('NOVARR_PDFTOPPM', 'pdftoppm') ?: 'pdftoppm',
        'pdf_dpi' => (int) env('NOVARR_COMICS_PDF_DPI', 150),
        'extract_timeout' => (int) env('NOVARR_COMICS_EXTRACT_TIMEOUT', 600),
        'max_page_mb' => (int) env('NOVARR_COMICS_MAX_PAGE_MB', 60),
        // The owner's own comic files uploaded from the web (App\Comics\ComicUploads): the largest one file may be.
        'upload_max_mb' => (int) env('NOVARR_COMICS_UPLOAD_MAX_MB', 2048),
        'comicvine' => [
            'api_key' => trim((string) env('NOVARR_COMICVINE_API_KEY', '')),
            'url' => rtrim((string) env('NOVARR_COMICVINE_URL', 'https://comicvine.gamespot.com/api'), '/'),
            'timeout' => (int) env('NOVARR_COMICVINE_TIMEOUT', 20),
            // Comic Vine allows ~200 requests an hour per resource: Novarr keeps under it.
            'per_hour' => (int) env('NOVARR_COMICVINE_PER_HOUR', 150),
            'cache_hours' => (int) env('NOVARR_COMICVINE_CACHE_HOURS', 24),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Searching and downloading books and audiobooks (App\Downloads)
    |--------------------------------------------------------------------------
    |
    | prowlarr      searched across ALL its indexers (usenet and torrent) for
    |               the owner's "Search Usenet & torrents" (ebooks: categories
    |               7000, 7020; audiobooks: 3000, 3030). The feature is off
    |               unless both url and api_key are set.
    | nzbget        usenet results are sent here (JSON-RPC `append` with the
    |               result's download URL) in the category per kind; the
    |               categories must exist in NZBGet and complete into the
    |               books inbox (books.download_inbox) and the audiobooks
    |               inbox (audiobooks.inbox). Empty url = usenet results
    |               cannot be grabbed.
    | transmission  torrent results are sent here (`torrent-add`) with the
    |               download-dir per kind: the client's own path of the same
    |               two inboxes. Torrents are never removed (they keep
    |               seeding); Novarr copies what it imports from them.
    |               Empty url = torrent results cannot be grabbed.
    | A url is the client's address (http://host:6789, http://host:9091);
    | the RPC path (/jsonrpc, /transmission/rpc) is added when missing.
    | Secrets come from the environment only.
    |
    */
    'prowlarr' => [
        'url' => rtrim(trim((string) env('NOVARR_PROWLARR_URL', '')), '/'),
        'api_key' => trim((string) env('NOVARR_PROWLARR_API_KEY', '')),
        // Seconds one search may take (every indexer is asked; slow ones hold it up).
        'timeout' => (int) env('NOVARR_PROWLARR_TIMEOUT', 60),
    ],
    'nzbget' => [
        'url' => rtrim(trim((string) env('NOVARR_NZBGET_URL', '')), '/'),
        'username' => (string) env('NOVARR_NZBGET_USERNAME', ''),
        'password' => (string) env('NOVARR_NZBGET_PASSWORD', ''),
        'category_books' => (string) env('NOVARR_NZBGET_CATEGORY_BOOKS', 'Novarr-Books') ?: 'Novarr-Books',
        'category_audiobooks' => (string) env('NOVARR_NZBGET_CATEGORY_AUDIOBOOKS', 'Novarr-Audiobooks') ?: 'Novarr-Audiobooks',
        'category_comics' => (string) env('NOVARR_NZBGET_CATEGORY_COMICS', 'Novarr-Comics') ?: 'Novarr-Comics',
        'timeout' => (int) env('NOVARR_NZBGET_TIMEOUT', 20),
    ],
    'transmission' => [
        'url' => rtrim(trim((string) env('NOVARR_TRANSMISSION_URL', '')), '/'),
        'username' => (string) env('NOVARR_TRANSMISSION_USERNAME', ''),
        'password' => (string) env('NOVARR_TRANSMISSION_PASSWORD', ''),
        'dir_books' => (string) env('NOVARR_TRANSMISSION_DIR_BOOKS', '/downloads/Novarr-Books') ?: '/downloads/Novarr-Books',
        // Novarr's torrents seed with no ratio / idle limit (Transmission's global limits stay for the rest).
        'seed_forever' => (bool) env('NOVARR_TRANSMISSION_SEED_FOREVER', true),
        'dir_audiobooks' => (string) env('NOVARR_TRANSMISSION_DIR_AUDIOBOOKS', '/downloads/Audiobooks') ?: '/downloads/Audiobooks',
        'dir_comics' => (string) env('NOVARR_TRANSMISSION_DIR_COMICS', '/downloads/Comics') ?: '/downloads/Comics',
        'timeout' => (int) env('NOVARR_TRANSMISSION_TIMEOUT', 20),
    ],

    /*
    | Automation, Sonarr/Radarr style (App\Downloads\WantedList,
    | WantedSearcher, DownloadProfile, FailedDownloads). The owner's
    | Downloads page → Settings overrides the switches, seeders, protocol and
    | daily cap (app_settings "downloads.*").
    |
    | auto_search       search the wanted list by itself: a new item at once
    |                   (a queued job), then after backoff_hours (1 h, 6 h,
    |                   24 h, then every 3 days: the last one repeats),
    |                   `downloads:search-wanted` every 15 minutes, at most
    |                   searches_per_run a run and searches_per_day in all
    |                   (NZBgeek / NZBFinder have daily API limits; manual
    |                   searches count too, but are never refused).
    | add_many_spacing_minutes  books the owner adds many at a time (a whole
    |                   series) get their first search one every this many
    |                   minutes, so they leave searches for the readers'
    |                   requests (0 = all at once).
    | add_many_backoff_hours  such a book, not found, is searched again after
    |                   these hours instead of backoff_hours (a day, three
    |                   days, then every week: the last one repeats).
    | add_many_share    the share of searches_per_day (0 to 1) such books may
    |                   use by themselves; the rest is left for all others,
    |                   which are always searched first (0 = only "Search
    |                   now" searches them, 1 = no limit of their own).
    | auto_grab         grab the best result when it is a confident match
    |                   (DownloadProfile::confident()); otherwise it waits for
    |                   the owner ("Needs your choice", emailed once).
    | auto_approve      a downloaded ePub whose own title and author are the
    |                   wanted book's is added to the library at once with the
    |                   request's catalogue details; else it waits in review.
    | min_score         the ranking score a result needs to be grabbed alone.
    | formats           allowed for automatic grabs, best first (pdf never);
    |                   allow_unknown_format: a release name that names no
    |                   format (common for mp3 audiobooks).
    | prefer_protocol   usenet first, torrent when no usenet result passes
    |                   (or torrent first).
    | min_seeders       a torrent needs this many to be grabbed alone.
    | max_age_days      usenet posts older than this are not grabbed alone (0 = any age).
    | must_not_contain  words that rule a release out of automatic grabs.
    | stall_hours       a download whose progress does not move for this long
    |                   while the client is downloading it (time queued or
    |                   paused does not count) is failed, blocklisted and
    |                   replaced (0 = never).
    |
    */
    'downloads' => [
        'auto_search' => (bool) env('NOVARR_DOWNLOADS_AUTO_SEARCH', true),
        'auto_grab' => (bool) env('NOVARR_DOWNLOADS_AUTO_GRAB', true),
        'auto_approve' => (bool) env('NOVARR_DOWNLOADS_AUTO_APPROVE', true),
        'searches_per_day' => (int) env('NOVARR_DOWNLOADS_SEARCHES_PER_DAY', 60),
        'searches_per_run' => (int) env('NOVARR_DOWNLOADS_SEARCHES_PER_RUN', 10),
        'add_many_spacing_minutes' => (int) env('NOVARR_DOWNLOADS_ADD_MANY_SPACING_MINUTES', 30),
        'add_many_backoff_hours' => array_values(array_filter(array_map('floatval', explode(',', (string) env('NOVARR_DOWNLOADS_ADD_MANY_BACKOFF_HOURS', '24,72,168'))), fn($h) => $h > 0)) ?: [24, 72, 168],
        'add_many_share' => min(1.0, max(0.0, (float) env('NOVARR_DOWNLOADS_ADD_MANY_SHARE', 0.5))),
        'backoff_hours' => array_values(array_filter(array_map('floatval', explode(',', (string) env('NOVARR_DOWNLOADS_BACKOFF_HOURS', '1,6,24,72'))), fn($h) => $h > 0)) ?: [1, 6, 24, 72],
        'min_score' => (float) env('NOVARR_DOWNLOADS_MIN_SCORE', 80),
        'formats' => [
            'ebook' => ['epub', 'azw3', 'mobi'],
            'audiobook' => ['m4b', 'm4a', 'mp3'],
            'comic' => ['cbz', 'cbr', 'cb7', 'pdf'],
        ],
        'allow_unknown_format' => ['ebook' => false, 'audiobook' => true, 'comic' => false],
        'prefer_protocol' => env('NOVARR_DOWNLOADS_PREFER_PROTOCOL', 'usenet') === 'torrent' ? 'torrent' : 'usenet',
        'min_seeders' => (int) env('NOVARR_DOWNLOADS_MIN_SEEDERS', 2),
        'max_age_days' => (int) env('NOVARR_DOWNLOADS_MAX_AGE_DAYS', 0),
        'language' => (string) env('NOVARR_DOWNLOADS_LANGUAGE', 'en') ?: 'en',
        'must_not_contain' => ['sample', 'summary', 'excerpt', 'workbook', 'cliffsnotes', 'sparknotes'],
        'stall_hours' => (float) env('NOVARR_DOWNLOADS_STALL_HOURS', 6),
    ],

    /*
    |--------------------------------------------------------------------------
    | Calibre-Web (App\Books\CalibreWeb, App\Books\CalibreImport)
    |--------------------------------------------------------------------------
    |
    | The owner's Calibre-Web, read through its OPDS feed with a read-only
    | account (download permission). Empty url = off.
    | languages  Calibre language codes listed and imported (a book with no
    |            language is included); empty = every language.
    | sync       import books added to Calibre from now on, hourly
    |            (`books:calibre-import`); the first run only marks where
    |            "from now on" starts. `--all` imports the whole library.
    |
    */
    'calibre_web' => [
        'url' => rtrim(trim((string) env('NOVARR_CALIBRE_WEB_URL', '')), '/'),
        'username' => (string) env('NOVARR_CALIBRE_WEB_USERNAME', ''),
        'password' => (string) env('NOVARR_CALIBRE_WEB_PASSWORD', ''),
        'languages' => array_values(array_filter(array_map(
            fn($l) => strtolower(trim($l)),
            explode(',', (string) env('NOVARR_CALIBRE_WEB_LANGUAGES', 'eng'))
        ), fn($l) => $l !== '')),
        'sync' => (bool) env('NOVARR_CALIBRE_WEB_SYNC', true),
        // The other way (App\Books\CalibrePush): books added or edited in Novarr are
        // sent to Calibre. Needs uploads on in Calibre-Web, and the account above
        // with Upload and Edit rights.
        'push' => (bool) env('NOVARR_CALIBRE_WEB_PUSH', true),
        'timeout' => (int) env('NOVARR_CALIBRE_WEB_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | NovelFire (novelfire.net)
    |--------------------------------------------------------------------------
    |
    | The site answers 429 after a burst of about ten requests. A chapter
    | list is 100 rows a page, so a long book is a walk of 30+ pages:
    | request_delay_ms is the pause between two pages, rate_limit_wait_ms
    | the wait before a rate-limited page is asked for again (up to
    | NovelFireSource::RATE_LIMIT_WAITS times).
    |
    */
    'novelfire' => [
        'request_delay_ms' => (int) env('NOVARR_NOVELFIRE_REQUEST_DELAY_MS', 1500),
        'rate_limit_wait_ms' => (int) env('NOVARR_NOVELFIRE_RATE_LIMIT_WAIT_MS', 20000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Install-specific database ids
    |--------------------------------------------------------------------------
    |
    | Rows in the original install's database that older code singled out by
    | id. The defaults match the original install; other installs can
    | override them (comma-separated ids in the env var; empty = none). Read
    | through App\Sources\InstallIds.
    |
    */
    // Groups whose novels' alternative_url replaces the chapter URL: the
    // chapter is fetched from {alternative_url}{chapter number}
    // (chapterSourceUrl()).
    'alternative_url_group_ids' => $idList('NOVARR_ALTERNATIVE_URL_GROUP_IDS', [1, 3, 6]),
    // Novels whose alternative_url chapter number keeps its decimal part,
    // written with a dash ("12.5" -> "12-5") instead of being floored.
    'dotted_chapter_url_novel_ids' => $idList('NOVARR_DOTTED_CHAPTER_URL_NOVEL_IDS', [72]),
    // Groups whose NovelPing novels take their TOC from the chapter-list
    // JSON API (NovelArrowSource::tableOfContents()); other groups (and a
    // failed API call) use the novel page's embedded list.
    'novelarrow_api_group_ids' => $idList('NOVARR_NOVELARROW_API_GROUP_IDS', [1]),
    // Webnovel.com groups: TOC entries get a unique_id taken from the
    // webnovel chapter URL (the segment after the book id) — NovelScraper.
    'webnovel_unique_id_group_ids' => $idList('NOVARR_WEBNOVEL_UNIQUE_ID_GROUP_IDS', [6]),

    /*
    |--------------------------------------------------------------------------
    | Sign-in (reader accounts)
    |--------------------------------------------------------------------------
    |
    | NOVARR_AUTH=on|off forces "Require sign-in" on or off and locks the
    | Settings → Users toggle. Unset (null) → the app setting `auth_required`
    | decides (default off). Read through App\Support\AuthMode. Anything that
    | is not on/off (a typo) counts as unset rather than guessing.
    |
    */
    'auth' => (static function () {
        $value = env('NOVARR_AUTH');
        if (is_bool($value)) {
            return $value ? 'on' : 'off';
        }
        $value = is_string($value) ? strtolower(trim($value)) : null;

        return in_array($value, ['on', 'off'], true) ? $value : null;
    })(),

    /*
    |--------------------------------------------------------------------------
    | Public address (internet, e.g. through a Cloudflare Tunnel)
    |--------------------------------------------------------------------------
    |
    | NOVARR_PUBLIC_HOSTS: comma-separated hostnames Novarr is published on to
    | the internet (read.example.com). Requests on these hosts get no admin
    | features, need sign-in, and are HTTPS-only (App\Support\PublicAddress,
    | App\Http\Middleware\HardenPublicAddress). Empty (the default) = off:
    | nothing changes. Entries are lowercased; a scheme, port or path typed by
    | mistake is dropped ("https://Read.example.com:443/" → read.example.com).
    |
    | NOVARR_PUBLIC_URL: the address invite and app-download links use.
    | Default https:// + the first public host; null when no host is set.
    |
    */
    'public_hosts' => $publicHosts = array_values(array_unique(array_filter(array_map(
        static function (string $host): string {
            $host = strtolower(trim($host));
            $host = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
            $host = (string) preg_replace('#[/?\#].*$#', '', $host);

            return (string) preg_replace('#:\d+$#', '', $host);
        },
        explode(',', (string) env('NOVARR_PUBLIC_HOSTS', ''))
    ), fn(string $host) => $host !== ''))),
    // LAN addresses of the tunnel connector(s): requests coming straight
    // from them count as public whatever hostname they carry.
    'public_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('NOVARR_PUBLIC_PROXIES', ''))))),
    'public_url' => (static function () use ($publicHosts) {
        $url = trim((string) env('NOVARR_PUBLIC_URL', ''));
        if ($url !== '') {
            return rtrim($url, '/');
        }

        return $publicHosts === [] ? null : 'https://' . $publicHosts[0];
    })(),

    /*
    |--------------------------------------------------------------------------
    | Sign-in hardening
    |--------------------------------------------------------------------------
    |
    | auth_log_days: days of sign-in history kept (App\AuthEvent, pruned
    | daily by novarr:prune-auth-log), and of the addresses recorded with
    | reads (chapter_reads.ip / reading_positions.ip, cleared after it).
    | NOVARR_AUTH_LOG_DAYS, default 180; 0 = keep forever.
    | password_breach_check: refuse new passwords found in a data leak.
    |
    */
    // Unset or empty = 180 (an empty line copied from .env.example must
    // not mean "forever").
    'auth_log_days' => is_numeric($days = env('NOVARR_AUTH_LOG_DAYS')) ? max(0, (int) $days) : 180,
    // New passwords are checked against Have I Been Pwned's range API
    // (App\Services\BreachedPasswords; only 5 characters of the SHA-1 are
    // sent). NOVARR_PASSWORD_BREACH_CHECK=off turns it off; default on.
    'password_breach_check' => (static function () {
        $value = env('NOVARR_PASSWORD_BREACH_CHECK');
        if (is_bool($value)) {
            return $value;
        }
        $value = is_string($value) ? strtolower(trim($value)) : '';
        return !in_array($value, ['off', 'false', '0', 'no'], true);
    })(),

    /*
    |--------------------------------------------------------------------------
    | Privacy page
    |--------------------------------------------------------------------------
    |
    | /privacy (App\Http\Controllers\PrivacyController): what this server
    | keeps about the people who use it, public (the Android app's store
    | listing links to it). The person who runs the server holds the data,
    | so the page names them and how to reach them:
    |
    | operator  who runs this server, e.g. a name (NOVARR_PRIVACY_OPERATOR).
    |           Empty = "the person who runs this Novarr server".
    | contact   an email address (shown as a mailto: link) or an http(s)
    |           URL (shown as a link) (NOVARR_PRIVACY_CONTACT). Empty = the
    |           page tells readers to ask the person who invited them.
    |
    */
    'privacy' => [
        'operator' => (static fn($v) => is_string($v) && trim($v) !== '' ? trim($v) : null)(env('NOVARR_PRIVACY_OPERATOR')),
        'contact' => (static fn($v) => is_string($v) && trim($v) !== '' ? trim($v) : null)(env('NOVARR_PRIVACY_CONTACT')),
    ],

    // Proxies whose X-Forwarded-* headers count: "*" (whoever connects
    // directly) or comma-separated IPs/CIDRs. Applied by
    // App\Providers\AppServiceProvider::bootTrustedProxies().
    'trusted_proxies' => env('TRUSTED_PROXIES', '*'),

    'flaresolverr_url' => env('FLARESOLVERR_URL', 'http://192.168.1.41:8191/v1'),
    // Verify TLS certificates on every scraper request (App\Scraping\Fetcher).
    // Only turn off for a source with a broken certificate chain.
    'tls_verify' => (bool) env('NOVARR_TLS_VERIFY', true),
    'notification_webhook_url' => env('NOTIFICATION_WEBHOOK_URL'),

    // Canonical host for the NovelArrowSource adapter. The site rebranded
    // novelarrow.com → novelping.com (the old host 302-redirects); both are
    // recognised, but every outgoing URL (API, chapter pages, covers on
    // images.{host}) is built on this one. Bare host, no scheme.
    'novelarrow_host' => env('NOVARR_NOVELARROW_HOST', 'novelping.com'),

    /*
    |--------------------------------------------------------------------------
    | Chapter watermarks
    |--------------------------------------------------------------------------
    |
    | Site watermark lines injected into chapter text; see
    | isChapterWatermark() / cleanChapterParagraphText(). Patterns have no
    | delimiters and match case-insensitively. Only paragraphs under 200
    | characters are dropped whole; on longer ones only a matching final
    | sentence is cut. Keep patterns specific — a loose one deletes story text.
    |
    | sites   — site names. Matched against the FOLDED line (lowercased, leet
    |           undone 0→o 1→l 3→e 4→a 5→s @→a, whitespace and dots removed)
    |           and only as the WHOLE line followed by a TLD, so "N0velB1n.c0m"
    |           matches but "a novel full of wonders" does not. Write names in
    |           folded form (1 becomes l: novelbin → novelb[il]n).
    | phrases — matched against the lowercased raw text (single spaces), and
    |           only when the text also contains a literal domain token
    |           ("site.com", "n0velb1n.c0m"), so "Find them on the planet."
    |           and "Visit the telecom tower" survive.
    | lines   — whole-line phrases on the folded text that need no domain.
    |
    | Bare domain lines ("novelfull.me") are always dropped (in code).
    |
    */
    'watermarks' => [
        'sites' => [
            'novelb[il]n',
            'lightnovelpub',
            'lightnovelworld',
            'novelfull',
            'novelarrow',
            'novelping',
            'freewebnovel',
        ],
        'phrases' => [
            '^(you can )?read (the )?latest\\b',
            '^(you can )?find\\b.*\\b(at|on)\\b',
            '^visit\\b',
            '\\bsource of this (content|chapter)\\b',
            '^(this )?((chapter|content) )?(is )?(first )?updated by\\b',
        ],
        'lines' => [
            '^pleasesupporttheauthor$',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Failure snapshots
    |--------------------------------------------------------------------------
    |
    | When a chapter page fetches but yields no/too little text, or a table
    | of contents comes back empty, the fetched HTML is gzipped to
    | {path}/{novel_id}/{chapter_id}-{reason}-{Ymd_His}.html.gz so the markup
    | can be inspected later (Novel page → Snapshots). keep_per_novel newest
    | files are kept per novel; anything older than `days` is pruned.
    |
    */
    'snapshots' => [
        'enabled' => env('NOVARR_SNAPSHOTS_ENABLED', true),
        'keep_per_novel' => (int) env('NOVARR_SNAPSHOTS_KEEP', 5),
        'days' => (int) env('NOVARR_SNAPSHOTS_DAYS', 14),
        'path' => storage_path('app/snapshots'),
    ],

    /*
    | The KOReader plugin folder the server offers for "update over Wi-Fi"
    | (GET /api/v1/koreader/plugin). Missing folder = the endpoints answer
    | 404 and the plugin says this server doesn't offer updates.
    */
    'koreader_plugin_path' => env('NOVARR_KOREADER_PLUGIN_PATH', base_path('koreader/novarr.koplugin')),

    /*
    | The Android app readers can install (GET /app/android, public). Put the
    | APK here out of band; an optional sidecar <path>.json next to it may
    | hold {"package": "…", "version": "1.0", "build": 1}. Missing file = no download offered
    | (App\Support\AndroidApp).
    */
    'android_apk_path' => env('NOVARR_ANDROID_APK', storage_path('app/apps/novarr.apk')),

    /*
    | The legacy channel: the last APK of the old package (studio.visns.novarr,
    | the "bridge" build) for apps of that package still installed, which can
    | only install an APK of their own package. Served at /app/android/legacy
    | and under `android` in GET /api/v1/meta, with its own <path>.json
    | sidecar. Missing file = no legacy channel (App\Support\AndroidApp).
    */
    'android_legacy_apk_path' => env('NOVARR_ANDROID_LEGACY_APK', storage_path('app/apps/novarr-legacy.apk')),

    /*
    | Random politeness delay (milliseconds, [min, max]) before each chapter
    | fetch in chapterGenerator(). Tests set it to [0, 0].
    */
    'chapter_fetch_delay_ms' => [500, 1500],

    /*
    | Minutes a host's Cloudflare clearance (cf_clearance cookie + the user
    | agent it was issued to, from a FlareSolverr solve) is reused for plain
    | requests (App\Scraping\Fetcher::page()), shared between processes via
    | the application cache. 0 disables the store: every chapter page goes
    | through FlareSolverr as before. Only works while FlareSolverr and
    | Novarr reach the sites from the same public IP.
    */
    'clearance_minutes' => (int) env('NOVARR_CLEARANCE_MINUTES', 25),

    /*
    |--------------------------------------------------------------------------
    | MangaDex (App\Sources\MangaDexSource)
    |--------------------------------------------------------------------------
    |
    | Public API at api.mangadex.org (no account). `languages`: translated
    | languages the chapter list is built from (NOVARR_MANGADEX_LANGUAGES,
    | comma list, default "en"). MangaDex requires an honest User-Agent on
    | every request (no browser spoofing): `user_agent`.
    |
    */
    'mangadex' => [
        'languages' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('NOVARR_MANGADEX_LANGUAGES', 'en'))
        ), fn($l) => $l !== '')) ?: ['en'],
        'user_agent' => env('NOVARR_MANGADEX_USER_AGENT', 'Novarr/1.0'),
        'api' => 'https://api.mangadex.org',
        'uploads' => 'https://uploads.mangadex.org',
        // MangaDex@Home nodes: report every image fetched from a node that
        // is not on mangadex.org (their documented requirement).
        'report_url' => 'https://api.mangadex.network/report',
        // Pause between two API requests of one operation (TOC pages). The
        // documented global limit is ~5 requests/second per IP.
        'request_delay_ms' => (int) env('NOVARR_MANGADEX_REQUEST_DELAY_MS', 250),
    ],

    /*
    |--------------------------------------------------------------------------
    | Suwayomi-Server (App\Sources\SuwayomiSource)
    |--------------------------------------------------------------------------
    |
    | Manga fetched through the user's own Suwayomi-Server over its local
    | GraphQL API (no account). `url`: the server's base URL, e.g.
    | http://192.168.1.37:4567 (NOVARR_SUWAYOMI_URL; empty = the source is
    | off: it claims no URL, lists nothing on Discover and never makes a
    | request). `languages`: the Suwayomi source languages offered on
    | Discover (NOVARR_SUWAYOMI_LANGUAGES, comma list, default "en").
    | `exclude_sources`: Suwayomi source names left off Discover, case-
    | insensitive (NOVARR_SUWAYOMI_EXCLUDE_SOURCES; default MangaDex — Novarr
    | has its own MangaDex source — and the local source). `timeout`: seconds
    | a GraphQL call may take; a chapter list makes Suwayomi fetch from the
    | site and can take a minute (NOVARR_SUWAYOMI_TIMEOUT, default 90).
    | `comic_sources`: Suwayomi source names (case-insensitive) whose series
    | are comics, not manga (NOVARR_SUWAYOMI_COMIC_SOURCES): on Discover and
    | in the request search they are Comics sources, a series added from one
    | is a comic (medium 'comic', read left to right, downloaded issue by
    | issue like manga), and a comic request is looked up on them
    | (App\Comics\SuwayomiComicFinder). Listed in preference order.
    | `comic_auto_add`: a comic request with one clear match on those sources
    | is added and downloaded without waiting for the owner, as the Usenet /
    | torrent automation already grabs comics (NOVARR_SUWAYOMI_COMIC_AUTO_ADD,
    | default true); otherwise the matches wait as the request's candidates.
    |
    */
    'suwayomi' => [
        'url' => rtrim(trim((string) env('NOVARR_SUWAYOMI_URL', '')), '/'),
        'languages' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('NOVARR_SUWAYOMI_LANGUAGES', 'en'))
        ), fn($l) => $l !== '')) ?: ['en'],
        'exclude_sources' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('NOVARR_SUWAYOMI_EXCLUDE_SOURCES', 'MangaDex,Local source'))
        ), fn($n) => $n !== '')),
        'timeout' => (int) env('NOVARR_SUWAYOMI_TIMEOUT', 90),
        'comic_sources' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('NOVARR_SUWAYOMI_COMIC_SOURCES', 'ReadComicsOnline.lol,Read Comics Online,ZipComic,XOXO Comics,ComicHubFree,Digital Comic Museum'))
        ), fn($n) => $n !== '')),
        'comic_auto_add' => (bool) env('NOVARR_SUWAYOMI_COMIC_AUTO_ADD', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Manga page downloads (App\Scraping\PageDownloader)
    |--------------------------------------------------------------------------
    |
    | max_page_bytes — largest page image kept (bytes); a bigger one fails
    |                  the chapter's download.
    | page_delay_ms  — pause between two page image requests. Tests set 0.
    |
    | Fallback sources (App\Scraping\MangaFallback, `manga:fill-missing`,
    | hourly): a manga chapter its own source keeps failing on is downloaded
    | from the same series on another installed source (exact title match).
    | fallback_enabled            — the hourly job (the command still runs by hand).
    | fallback_after_attempts     — failed attempts before a chapter qualifies.
    | fallback_search_days        — re-search the other sources this often per series.
    | fallback_max_sources        — sources searched per series per run.
    | fallback_chapters_per_run   — chapters filled per series per run.
    | fallback_max_minutes        — total run time of one run.
    |
    | Re-homing (App\Scraping\SeriesRehome, `manga:rehome`, hourly): a manga or
    | comic whose table of contents came back empty several runs in a row (its
    | address died: the site moved the series) is looked up again, on its own
    | source first (a new address on the same site), then on the other
    | installed sources, and moved to the match that carries its chapters.
    | Downloaded chapters stay downloaded. Never a text novel or a book.
    | rehome_enabled              — the hourly job (the command still runs by hand).
    | rehome_after_toc_failures   — empty TOC runs in a row before a series qualifies.
    | rehome_search_days          — a series nothing was found for is looked up again this often.
    |
    */
    'manga' => [
        'max_page_bytes' => (int) env('NOVARR_MANGA_MAX_PAGE_BYTES', 30 * 1024 * 1024),
        'page_delay_ms' => (int) env('NOVARR_MANGA_PAGE_DELAY_MS', 200),
        'fallback_enabled' => (bool) env('NOVARR_MANGA_FALLBACK_ENABLED', true),
        'fallback_after_attempts' => (int) env('NOVARR_MANGA_FALLBACK_AFTER_ATTEMPTS', 3),
        'fallback_search_days' => (int) env('NOVARR_MANGA_FALLBACK_SEARCH_DAYS', 7),
        'fallback_max_sources' => (int) env('NOVARR_MANGA_FALLBACK_MAX_SOURCES', 8),
        'fallback_chapters_per_run' => (int) env('NOVARR_MANGA_FALLBACK_CHAPTERS_PER_RUN', 30),
        'fallback_max_minutes' => (int) env('NOVARR_MANGA_FALLBACK_MAX_MINUTES', 20),
        'rehome_enabled' => (bool) env('NOVARR_MANGA_REHOME_ENABLED', true),
        'rehome_after_toc_failures' => (int) env('NOVARR_MANGA_REHOME_AFTER_TOC_FAILURES', 2),
        'rehome_search_days' => (int) env('NOVARR_MANGA_REHOME_SEARCH_DAYS', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Comic archives (GET /api/v1/chapters/{id}/cbz, App\Support\CbzCache)
    |--------------------------------------------------------------------------
    |
    | A chapter's pages as a CBZ for the KOReader plugin, built in the web
    | request and kept in storage/app/cbz-cache (7 days unused at most).
    |
    | builds_at_once      archives built at the same time, all readers together.
    | build_wait_seconds  how long a request waits for its turn before it is
    |                     answered 503 (the plugin gives up after 20 seconds
    |                     without an answer, the build itself included).
    | builds_per_minute   per reader; archives already built are not counted.
    | cache_max_mb        the folder's size cap: above it the archives unused
    |                     for longest go first. 0 = no cap.
    | min_free_mb         nothing is built with less free disk space than
    |                     this. 0 = not checked.
    | max_megapixels      a page with more pixels goes in as it is, neither
    |                     scaled nor greyed (decoding takes 4 bytes a pixel).
    |
    */
    'cbz' => [
        'builds_at_once' => (int) env('NOVARR_CBZ_BUILDS_AT_ONCE', 2),
        'build_wait_seconds' => (int) env('NOVARR_CBZ_BUILD_WAIT_SECONDS', 10),
        'builds_per_minute' => (int) env('NOVARR_CBZ_BUILDS_PER_MINUTE', 60),
        'cache_max_mb' => (int) env('NOVARR_CBZ_CACHE_MAX_MB', 2048),
        'min_free_mb' => (int) env('NOVARR_CBZ_MIN_FREE_MB', 512),
        'max_megapixels' => (float) env('NOVARR_CBZ_MAX_MEGAPIXELS', 60),
    ],

    /*
    | Hosts whose Discover covers are served through Novarr
    | (discover.cover) because the host refuses hotlinked images.
    */
    'discover_cover_proxy_hosts' => ['uploads.mangadex.org'],

    /*
    |--------------------------------------------------------------------------
    | Reader requests (App\Services\Requests\*)
    |--------------------------------------------------------------------------
    |
    | Readers search every source of a medium and ask the owner to add a
    | series; the owner approves (the series is added as Discover adds it)
    | or declines.
    |
    | enabled                  — the feature (also reported by /api/v1/meta).
    | max_concurrent_searches  — request searches running at once, across
    |                            ALL accounts; one more is refused (429).
    | searches_per_window /    — per-account rate limit on starting a
    | search_window_minutes      search (default 12 per 10 minutes).
    | search_budget_seconds    — overall time a search may take; sources not
    |                            answered by then are skipped (timeout).
    | search_parallelism       — sources asked at the same time by one search,
    |                            each batch in its own PHP process
    |                            (App\Services\Requests\ProcessSearchRunner).
    |                            1 = all sources one after another in the
    |                            web process.
    | search_host_parallelism  — calls one host gets at the same time: the
    |                            sources on one host (every Suwayomi entry)
    |                            are spread over this many batches. 1 = one
    |                            after another.
    | search_cache_minutes     — a finished search's results are reused for
    |                            the same medium + query (by anyone) this
    |                            long; a search that skipped a source only 2
    |                            minutes. 0 = never reused.
    | max_sources_per_search   — sources asked per search (source_order
    |                            first, then Discover order).
    | max_pending_per_reader   — a reader's pending requests (the admin is
    |                            not limited).
    | max_candidates           — sources kept on a request (one per source).
    | rank_budget_seconds      — overall time evaluating a manga shortlist.
    | rank_tie_chapters /      — a shortlist's top tier: candidates within
    | rank_tie_percent           max(rank_tie_chapters, rank_tie_percent % of
    |                            the best count) chapters of the best count
    |                            are ordered by most recently updated, so a
    |                            stale source does not win on a handful of
    |                            chapters.
    | source_order             — preferred sources, best first: a source key
    |                            ("mangadex"), a Discover entry ("suwayomi:123")
    |                            or a base key covering all its entries
    |                            ("suwayomi"). Unlisted sources follow in
    |                            Discover order.
    | page_url                 — the web Requests page linked from the
    |                            owner's email (default APP_URL/requests).
    | browse                   — the Requests page's Discover shelf (manga
    |                            charts readers request from; RequestBrowse).
    | browse_cache_minutes     — how long one page of a chart is kept.
    |
    */
    'requests' => [
        'enabled' => (bool) env('NOVARR_REQUESTS', true),
        'max_concurrent_searches' => (int) env('NOVARR_REQUESTS_MAX_CONCURRENT_SEARCHES', 3),
        'searches_per_window' => (int) env('NOVARR_REQUESTS_SEARCHES_PER_WINDOW', 12),
        'search_window_minutes' => (int) env('NOVARR_REQUESTS_SEARCH_WINDOW_MINUTES', 10),
        'search_budget_seconds' => (int) env('NOVARR_REQUESTS_SEARCH_BUDGET_SECONDS', 90),
        'search_parallelism' => (int) env('NOVARR_REQUESTS_SEARCH_PARALLELISM', 5),
        'search_host_parallelism' => (int) env('NOVARR_REQUESTS_SEARCH_HOST_PARALLELISM', 4),
        // One source running longer than this is given up and its lane goes
        // on without it (ProcessSearchRunner); 0 = no per-source limit.
        'source_timeout_seconds' => (float) env('NOVARR_REQUESTS_SOURCE_TIMEOUT_SECONDS', 20),
        'search_cache_minutes' => (int) env('NOVARR_REQUESTS_SEARCH_CACHE_MINUTES', 10),
        'max_sources_per_search' => (int) env('NOVARR_REQUESTS_MAX_SOURCES_PER_SEARCH', 15),
        'max_pending_per_reader' => (int) env('NOVARR_REQUESTS_MAX_PENDING_PER_READER', 5),
        'max_candidates' => (int) env('NOVARR_REQUESTS_MAX_CANDIDATES', 8),
        'rank_budget_seconds' => (int) env('NOVARR_REQUESTS_RANK_BUDGET_SECONDS', 300),
        'rank_tie_chapters' => (int) env('NOVARR_REQUESTS_RANK_TIE_CHAPTERS', 3),
        'rank_tie_percent' => (float) env('NOVARR_REQUESTS_RANK_TIE_PERCENT', 2),
        'source_order' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('NOVARR_REQUESTS_SOURCE_ORDER', 'mangadex'))
        ), fn($k) => $k !== '')),
        // Sources source_order does not place, by display name (case-insensitive;
        // "MANGA Plus" also matches "MANGA Plus by SHUEISHA"); the rest follow
        // in Discover order. RequestSearch::searchOrder().
        'source_name_preference' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('NOVARR_REQUESTS_SOURCE_NAME_PREFERENCE', 'MangaDex,MANGA Plus,Asura Scans,Flame Comics,MangaFire,Weeb Central,Webtoons,TCB Scans,Toonily,MangaPark,Mangakakalot,MangaPill,Kagane,MangaKatana,Manga Demon,Atsumaru,Mangago,MangaHub,MangaFox'))
        ), fn($n) => $n !== '')),
        // Mirrors of one site: only the best-placed installed member is
        // searched. Env: families split by ";", members by "|".
        'source_families' => array_values(array_filter(array_map(
            fn($family) => array_values(array_filter(array_map('trim', explode('|', $family)), fn($n) => $n !== '')),
            explode(';', (string) env('NOVARR_REQUESTS_SOURCE_FAMILIES', 'Mangakakalot|Manganato|Mangabat;MangaFox|Mangahere|Mangatown'))
        ), fn($family) => count($family) > 1)),
        'page_url' => env('NOVARR_REQUESTS_URL'),
        'browse' => (bool) env('NOVARR_REQUESTS_BROWSE', true),
        'browse_cache_minutes' => (int) env('NOVARR_REQUESTS_BROWSE_CACHE_MINUTES', 360),
        // A wanted book, audiobook or comic request with no release day that
        // was never looked up is looked up once just before its first
        // automatic search, so a title not out yet is held ("Coming soon")
        // rather than searched at once (App\Services\Requests\ReleaseDates).
        'release_lookup_before_search' => (bool) env('NOVARR_REQUESTS_RELEASE_LOOKUP_BEFORE_SEARCH', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Settings-page defaults
    |--------------------------------------------------------------------------
    |
    | Fallbacks for the DB-backed settings (Settings page / setting()) that
    | have no other config home. A blank field on the Settings page falls
    | back to these. Snapshot retention defaults live under `snapshots`.
    |
    */
    'defaults' => [
        'scrape_min_delay' => 30,
        'scrape_max_delay' => 90,
        // Adaptive per-host pace (App\Scraping\HostPace): speeds a host up
        // after clean requests down to scrape_fastest_delay, backs off by
        // itself on a rate limit. Off = the plain random min..max delay.
        'scrape_adaptive' => true,
        'scrape_fastest_delay' => 15,
        'min_chapter_words' => 250,
        // 0 = no per-novel cap.
        'max_chapters_per_novel_per_run' => 25,
        // How long one download-lane run keeps starting chapters (at most
        // 140); what is left waits for the lane's next run.
        'max_run_minutes' => 100,
        // Download lanes (one source each) downloading at the same time.
        'max_parallel_lanes' => 6,
        // Mirrors App\Scraping\NovelUpdatesMatcher::THRESHOLD.
        'novelupdates_match_threshold' => 0.85,
    ],

    /*
    |--------------------------------------------------------------------------
    | Source health (App\Services\SourceHealth, Health → Sources)
    |--------------------------------------------------------------------------
    |
    | Each source's chapter downloads, chapter-list walks and searches are
    | counted per hour. A kind of call is judged over the last 24 hours once
    | it has min_attempts: Failing below failing_below of them ok, Degraded
    | below degraded_below. Rate-limited failures alone never make a source
    | Failing (that is the scraper's pace, not a broken site): it is at worst
    | Degraded. A source turning Failing is told to the admin once
    | (sources:health-check, hourly), not again for alert_repeat_hours.
    |
    */
    'source_health' => [
        'min_attempts' => (int) env('NOVARR_SOURCE_HEALTH_MIN_ATTEMPTS', 20),
        'failing_below' => (float) env('NOVARR_SOURCE_HEALTH_FAILING_BELOW', 0.5),
        'degraded_below' => (float) env('NOVARR_SOURCE_HEALTH_DEGRADED_BELOW', 0.85),
        'retention_days' => (int) env('NOVARR_SOURCE_HEALTH_RETENTION_DAYS', 90),
        'alert_repeat_hours' => (int) env('NOVARR_SOURCE_HEALTH_ALERT_REPEAT_HOURS', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Trash (App\Services\SeriesTrash, System → Trash)
    |--------------------------------------------------------------------------
    |
    | trash_purge_days: deleted series are removed for good (files, chapters,
    | reading history) this many days after they were deleted, daily by
    | novel:purge-deleted. NOVARR_TRASH_PURGE_DAYS, default 0 = never: they
    | stay in the Trash until the owner removes them.
    |
    */
    'trash_purge_days' => max(0, (int) env('NOVARR_TRASH_PURGE_DAYS', 0)),

    /*
    |--------------------------------------------------------------------------
    | Storage usage (App\Services\StorageUsage, Health → Storage)
    |--------------------------------------------------------------------------
    |
    | storage:measure (daily) records where the disk goes. low_free_percent:
    | a volume with less free space than this (percent of its size) shows a
    | warning, and the admin is told when a measurement first finds it (not
    | again within 24 hours) and weekly while it stays low. The Unraid
    | Download share (the download inboxes' NFS mount) is one of those
    | volumes.
    |
    | critical_free_percent  a volume that drops under this is told at once,
    |                     whatever was told before (0 = off).
    |
    | share_walk_seconds  how long the download inboxes' walk may take (NFS
    |                     can be slow); past it the figure is marked partial.
    | share_external      whether the download inboxes are on the Unraid share
    |                     (kept out of Novarr's disk totals): unset = told by
    |                     the device (a device none of Novarr's folders is on).
    |
    */
    'storage' => [
        'low_free_percent' => (float) env('NOVARR_STORAGE_LOW_FREE_PERCENT', 10),
        'critical_free_percent' => (float) env('NOVARR_STORAGE_CRITICAL_FREE_PERCENT', 3),
        'share_walk_seconds' => (float) env('NOVARR_STORAGE_SHARE_WALK_SECONDS', 120),
        'share_external' => env('NOVARR_STORAGE_SHARE_EXTERNAL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queues (App\Support\LongQueue)
    |--------------------------------------------------------------------------
    |
    | long  a queue of their own for the long jobs (a series' download, the
    |       inbox scans, a painted cover…), so the short ones never wait behind
    |       them. Unset (or not a plain name): they share `commands` and
    |       `default` with the rest. Give it a worker of its own (readme,
    |       "Scheduler & queue"); the scheduler drains it every minute too.
    |
    */
    'queues' => [
        'long' => preg_match('/^[A-Za-z0-9_-]+$/D', $long = trim((string) env('NOVARR_QUEUE_LONG', ''))) ? $long : null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Background health (App\Services\BackgroundHealth)
    |--------------------------------------------------------------------------
    |
    | GET /api/health/background answers 503 when one of these is exceeded:
    | point an uptime monitor outside this machine at it.
    |
    | scheduler_max_age_minutes  since the scheduler last ran (it runs every minute).
    | queue_max_age_minutes      a job's wait; also when queue:health-check tells the
    |                            owner. Above the 60 minutes one job may run.
    | backup_max_age_hours       of the newest nightly backup on a local disk; no
    |                            backup at all counts as too old (0 = not checked).
    |
    */
    'health' => [
        'scheduler_max_age_minutes' => (int) env('NOVARR_HEALTH_SCHEDULER_MAX_AGE_MINUTES', 5),
        'queue_max_age_minutes' => (int) env('NOVARR_HEALTH_QUEUE_MAX_AGE_MINUTES', 90),
        'backup_max_age_hours' => (float) env('NOVARR_HEALTH_BACKUP_MAX_AGE_HOURS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | AI covers (App\Covers, `covers:generate`, "Generate a cover")
    |--------------------------------------------------------------------------
    |
    | A series without a real cover (none, a generated text card, a blank page
    | with a little text) gets one painted on the homelab GPU: a local LLM
    | (Ollama) reads the description and the first chapters and writes a
    | short visual brief (App\Covers\CoverBrief), Stable Diffusion XL paints
    | the artwork from it (App\Covers\CoverPainter, the "cover painter"
    | service), and the title and author are set on it here
    | (App\Covers\CoverComposer). Off until both URLs are set.
    |
    | ollama_url        Ollama's address (http://host:11434).
    | brief_model       the model that writes the brief (qwen3:8b; gemma3:12b works too).
    | brief_timeout     seconds for the brief (a cold model load is slow).
    | brief_words       words of the opening chapters the model reads.
    | painter_url       the cover painter's address (POST /generate, GET /health).
    | paint_timeout     seconds for one painting.
    | width, height,    what the painter is asked for (SDXL's 832×1216
    | steps, guidance   portrait bucket, 30 steps, CFG 6.5).
    | busy_retries      how many times a busy painter (503: the GPU is in use)
    |                   is asked again, busy_wait seconds apart (doubling).
    | max_failures      paintings failed in a row that end a `covers:generate` run.
    | new_series_days   a series younger than this is left to its source's own
    |                   cover first (the nightly run; "Generate a cover" does not wait).
    |
    */
    'covers' => [
        'ai' => [
            'ollama_url' => rtrim((string) env('NOVARR_COVERS_AI_OLLAMA_URL', ''), '/'),
            'brief_model' => (string) env('NOVARR_COVERS_AI_BRIEF_MODEL', 'qwen3:8b'),
            'brief_timeout' => (int) env('NOVARR_COVERS_AI_BRIEF_TIMEOUT', 120),
            'brief_words' => (int) env('NOVARR_COVERS_AI_BRIEF_WORDS', 3000),
            'painter_url' => rtrim((string) env('NOVARR_COVERS_AI_PAINTER_URL', ''), '/'),
            'paint_timeout' => (int) env('NOVARR_COVERS_AI_PAINT_TIMEOUT', 180),
            'width' => (int) env('NOVARR_COVERS_AI_WIDTH', 832),
            'height' => (int) env('NOVARR_COVERS_AI_HEIGHT', 1216),
            'steps' => (int) env('NOVARR_COVERS_AI_STEPS', 30),
            'guidance' => (float) env('NOVARR_COVERS_AI_GUIDANCE', 6.5),
            'busy_retries' => (int) env('NOVARR_COVERS_AI_BUSY_RETRIES', 6),
            'busy_wait' => (int) env('NOVARR_COVERS_AI_BUSY_WAIT', 20),
            'max_failures' => (int) env('NOVARR_COVERS_AI_MAX_FAILURES', 3),
            'new_series_days' => (int) env('NOVARR_COVERS_AI_NEW_SERIES_DAYS', 2),
        ],
    ],
];
