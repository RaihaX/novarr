# Novarr

A self-hosted **manager, downloader, and reader** for web novels, manga, books, comics and audiobooks — think "Sonarr for web novels." Novarr discovers series from supported sites, scrapes their tables of contents and chapters on a schedule, stores them locally, finds books, audiobooks and comics on Usenet and torrents through Prowlarr, and gives you a fast reading (and listening) experience — light or dark, with a command palette, a now-reading home, a cover-grid library, continuous reading, cross-device position sync, highlights, read-aloud, reading stats, full-text search, ePub export, Send-to-Kindle, an OPDS catalog, and offline reading as an installable PWA. A JSON API serves three companion readers that live in this repository: a native **Android app** (with an audiobook player and Android Auto), a native **iPhone/iPad app** and a **KOReader plugin** for Kindles and other e-readers.

Built with **Laravel 12** (PHP 8.3+), Bootstrap 5 (trimmed to what's used), Hotwire Turbo, and Vite, wearing a bespoke **design system** (see [Design & branding](#design--branding)) — dark canonical with a full light companion, Geist for the UI, Literata for reading, one hairline, no shadows.

---

## Quick install (one command)

On any Docker host (a Proxmox VM/LXC, a NAS, a mini-PC) — pulls a prebuilt image, no build, no config:

```bash
curl -O https://raw.githubusercontent.com/RaihaX/novarr/master/docker-compose.oneclick.yml
docker compose -f docker-compose.oneclick.yml up -d
```

This is fully self-contained — it runs migrations and generates an app key automatically, and the stack already includes **everything Novarr needs**:

- **Novarr app** (Octane, serves the UI + static assets)
- **MySQL** and **Redis**
- **FlareSolverr** — bundled and pre-wired (`FLARESOLVERR_URL=http://flaresolverr:8191/v1`). Scraping Cloudflare-protected sites works out of the box; **you do not need to install or configure FlareSolverr separately.**
- **Scheduler** (runs the TOC/chapter/verify/email tasks and drains the queue)

Open **http://&lt;host&gt;/** and start adding novels.

- **PWA / install-to-home-screen needs HTTPS** — put a reverse proxy (Nginx Proxy Manager, Caddy, Traefik) or **Tailscale Serve** in front, then set `APP_URL` to that origin in the compose file.
- The prebuilt image is published for **linux/amd64 and linux/arm64** (x86 hosts, Apple Silicon, ARM boards). MySQL & Redis ports are not exposed; the internal default passwords are safe to leave as-is.
- Email (summary / Send-to-Kindle) is off by default (`MAIL_MAILER: log`) — set `MAIL_MAILER`, `RESEND_KEY`, and `MAIL_FROM_ADDRESS` to enable it.

**Or clone and build it yourself** — the same stack, built from the source in the checkout (also works on Apple Silicon and ARM boards):

```bash
git clone https://github.com/RaihaX/novarr.git && cd novarr
docker compose up -d --build
```

No `.env` and nothing to install besides Docker. Use `NOVARR_PORT=8080 docker compose up -d --build` if port 80 is taken.

> Running on bare metal instead? See [Installation](#installation) and [Deployment](#deployment).

---

## Table of contents

- [Quick install (one command)](#quick-install-one-command)
- [Features](#features)
  - [Books (ePub uploads)](#books-epub-uploads) · [Audiobooks](#audiobooks) · [Comics & graphic novels](#comics--graphic-novels) · [Automated downloads (Usenet & torrents)](#automated-downloads-usenet--torrents) · [Requests](#requests) · [Categories, Want to read and Favourites](#categories-want-to-read-and-favourites) · [Reading](#reading) · [Apps & API](#apps--api) · [Operations](#operations)
- [Accounts and sign-in](#accounts-and-sign-in)
- [How it works](#how-it-works)
- [Supported sources](#supported-sources)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Scheduler & queue](#scheduler--queue)
- [Artisan commands](#artisan-commands)
- [OPDS catalog](#opds-catalog)
- [Apps and JSON API](#apps-and-json-api)
- [Offline reading (PWA)](#offline-reading-pwa)
- [Tailscale](#tailscale)
- [Deployment](#deployment)
  - [Publishing on the internet with a Cloudflare Tunnel](#publishing-on-the-internet-with-a-cloudflare-tunnel)
- [Backup and restore](#backup-and-restore)
  - [Offsite (Hetzner, restic)](#offsite-hetzner-restic)
- [Design & branding](#design--branding)
- [Project structure](#project-structure)
- [Development](#development)

---

## Features

### Shell
- **Light and dark** — the whole app follows your system theme, with a sun/moon toggle (system → light → dark) applied before first paint. The reader keeps its own dark / sepia / light setting.
- **Phone tab bar** — Home · Library · Discover · Search · More in the thumb zone; More opens Downloads, Highlights, Stats, Settings and the theme toggle, with the Manage and System pages in two groups you can fold away (the choice is remembered) and Sign out set apart at the foot. On a phone the four-bar mark at the top left opens the same sheet; the NOVARR wordmark beside it goes Home.
- **Command palette** — ⌘K / Ctrl-K / `/`: jump to a series (matches grouped by kind: Books, Web Novels, Manga, Comics) or a chapter ("ascending 142"), run a scrape or metadata command, open any page, switch theme, or search chapter text.
- **Home** — a status strip (scheduler, chapters queued — the count of pending chapters, with running jobs noted when there are any — attention, chapters today), your current book as a hero with Resume, a Continue row, and new chapters grouped by novel with aligned queued / downloaded / "Read from" columns. The ops tables live on **Activity**.

### Library & discovery
- **Cover grid** — the Library is a poster grid (seven across on desktop, three on phones) with an amber reading-progress edge on every cover and status flags only for exceptions; filter chips (Reading, New chapters, Not started, Needs attention, Offline, Finished, Translated, Original), sort, and a table view for bulk work. Discover uses the same cards, with title, author row and synopsis held to fixed heights so a row of cards lines up.
- **Translated or original** — every novel is marked as a *translated* web novel (with its source language) or an *original* English web serial. The answer comes from the matched NovelUpdates page (its type and language fields) when there is one; otherwise it is inferred from the source, the novel's NovelUpdates match, genres and author name, and left *unknown* rather than guessed when the signals are weak. A quiet chip shows it on covers, the novel header, palette results and the daily email, and the edit page's **Origin** select overrides it permanently (manual choices survive every refresh). `novel:origin` backfills an existing library.
- **Discover, five kinds** (the owner's) — one page with a switch: **Web Novels · Books · Audiobooks · Manga · Comics** (`/novels/discover?kind=novel|book|audiobook|manga|comic`, plain links, so each kind can be bookmarked; the kind last shown opens next time, and the libraries' `?medium=novel|manga|book|comic` links open the matching kind). *Web Novels* browses the novel sources (below). *Books* is the Requests page's search and chart shelf for books (title, author, ISBN or a pasted Goodreads / Amazon / Hardcover / Google Books / Open Library link; Open Library and Hardcover charts), with the same cards, "In the library" / "Requested" marks and Book / Audiobook actions, plus **Upload a book**. *Audiobooks* browses Audible's catalogue in the library's language (`NOVARR_DOWNLOADS_LANGUAGE`, store `NOVARR_AUDIBLE_REGION`): **Bestsellers** and **New releases** by genre, paged, and a title / author search; each card shows the narrator, length and year (or the day a pre-order comes out), and **Get audiobook** makes the same audiobook request the Requests page makes (tied to the library's book of that title when there is one), so it goes on the wanted list and arrives like any other. Podcasts and other languages are left out, lists are kept three hours, and the kind is offered only with requests on and `audible` in `NOVARR_AUDIOBOOK_SOURCES`. *Manga* browses the manga sources (below), as Web Novels does. *Comics* is the Requests page's comic catalogue search and shelf, with **Comics inbox**; like Books it is offered only with requests on (an old `?kind=comic&medium=manga` bookmark opens Manga). Readers ask for things on the Requests page instead.
- **Add novels from 3 sources** with a Sonarr-style discover/search flow, or paste a URL directly. Discover cards carry the cover, author, and a **synopsis** — three clamped lines with a More/Less toggle — so you can tell what a novel is about before adding it. (Synopses come from NovelPing's (formerly novelarrow) list API; the other two sources' search endpoints don't return one.) The Popular / Completed lists leave out novels already in your library (matched by slug on either host, else by name) and say how many were hidden; search results show everything, with library ones marked "In library".
- **Automatic metadata** — title, author, description, genres, chapter count, cover and origin (translated / original), pulled from the source and enriched/fallback-resolved via **NovelUpdates** (including alias resolution for series listed under a different title).
- **Catalogue links** — every series, book, comic and audiobook page, and every request, links to that title’s own catalogue page (its “IMDb”), opened in a new tab: a web novel’s **NovelUpdates** page (when the match is trusted), a comic’s **Comic Vine** volume, an audiobook’s **Audible** product in the store its ASIN came from, a book’s **Open Library** edition by the ISBN of its file (stored with the book when it is added; `books:backfill-isbn` fills in the books added before that; `books:check-isbn` asks Open Library each night which ones it has, and a book whose ISBN it does not know gets the search below instead of a “not found” page), a book series’ **Hardcover** page. The owner also gets the series’ page on the site it is read from (MangaDex, the novel sites), after the catalogue’s; readers do not. Where Novarr holds no catalogue page for the title (a book whose file names no ISBN or one Open Library does not have, a manga read through Suwayomi or MangaDex, a web novel with no trusted NovelUpdates match, a comic not identified yet, an audiobook without an ASIN), the link is a search on the fitting catalogue and says so: **Search NovelUpdates**, **Search MangaUpdates**, **Search Comic Vine**, **Search Audible**, and for a book **Search Hardcover** (with a Hardcover token), else **Search Open Library** or **Search Google Books**, whichever of `NOVARR_BOOK_SOURCES` is on. An address on your own network (a Suwayomi page) is never linked. `App\Support\CatalogueLink` is the one place that builds these addresses from a medium, a catalogue and an id; `App\Services\CatalogueLinks` decides which ones an item gets. The Android and iOS apps show the same links as a **Details** line on the same screens (the API's `catalogue_links`), opened in the phone's browser.
- **AI covers** — a series without a real cover (none, a Calibre / FanFicFare / FicHub title card, a blank title page) gets one painted on your own GPU: a local LLM (Ollama, `qwen3:8b` by default) reads the description and the opening chapters and writes a short visual brief (genre, setting, mood, palette, one key scene, art style: manhwa / anime / donghua for translated series), Stable Diffusion XL (the *cover painter* service) paints it, and Novarr sets the title and author on it in a medium-aware layout (Playfair Display for books, Cinzel capitals for web novels, Geist for manga; all SIL OFL, in `resources/fonts`). Nightly (`covers:generate`, 30 a night, one at a time, waiting while the GPU is busy) and from the series page (**Generate a cover** / **Regenerate cover**, about a minute). Books wait for the online cover search first; a real cover found later always replaces an AI one, and a cover you chose is never touched. A cover Calibre generated for a book that had none is told by the note Calibre leaves in the file ("Generated cover: calibre …"), whatever the picture looks like. A series found to have a real cover is not looked at again; after the placeholder rules change, `covers:generate --recheck` looks at those again and puts the ones with a placeholder back in the queue (`--dry-run` lists them first). AI covers stay in Novarr: they are not pushed to Calibre. Off until `NOVARR_COVERS_AI_PAINTER_URL` (and `NOVARR_COVERS_AI_OLLAMA_URL` for briefs from the text) are set.
- **No duplicate series** — adding a series that is already in the library is refused, even when it comes from a different source: titles are compared with punctuation, case and tags such as "(Novel)" or "[Official]" ignored. Discover marks results you already have, and the add form, the command runner, `novel:create` and the API all apply the same check (each has an explicit override).
- **Tags** (genre/custom) with a multi-select picker, plus tag filtering on the library. The Library's filters (status, category, genre, tag, origin; the series status for web novels, manga and comics; fiction or non-fiction and in a series / standalone for books; the publisher for comics) and its sort sit behind one **Filters** control that shows how many are on ("Filters · 2"); on a phone it opens a sheet and the chosen filters show as removable chips, so the covers start on the first screen. The library switch (Web Novels · Manga · Books · Comics) stays on the page. Genres are a short list worked out from the tags ("Sci-Fi", "Scifi" and "Science Fiction" are one; `App\Support\LibraryGenres`), and a series must have every genre chosen. Whether a book is fiction is worked out from its tags too, and can be corrected on its edit page. A filter shows only when the library can answer it. The Audiobooks page has the same control with genre, fiction or non-fiction, narrator and length. The tag list offers only tags used in the library being shown and leaves out junk names (starting with `_`, or holding `[`, `]` or `"`). Between phone and desktop width (576–991 px, a tablet) pages use the full width.
- **Settings** is one page in named sections (Email & Kindle, Scraping, Failure snapshots, Requests, Notifications, Sources when adding, Apps, Tailscale) with a list of them at the side (a strip on a phone or tablet) that marks the one in view. One Save for the form: a bar with **Save settings** and **Discard** appears at the bottom of the window as soon as a field differs from what was loaded.
- **One look for the same thing** — Want to read and Favourite confirm with a toast and a label that says the state ("On Want to read"); list pages share one empty state (`<x-empty>`), page tabs one style (`.nv-tabs`), and server-rendered forms one error style (`<x-form-errors>` with a count and a link to the first error, `<x-field-error>` under the field, `@invalid`). On the Downloads pages and the inboxes **Choose** opens the results to pick from and **Search now** takes the best match by itself; outcomes read "Imported: in the library", "Finished: waiting for your review".
- **Bulk actions** — pause, mark complete, delete across many novels at once (desktop and mobile).
- **Per-novel tools** — remove duplicate chapters (real copies only: the same page, or the same number and title; split chapters such as "Chapter 12 (1)" / "(2)" and unnumbered notes stay, and readers' marks, positions and highlights move to the copy that is kept), normalize chapter labels/numbers, jump to a chapter, search within the novel, pause/resume automatic downloads, and an **"hourly checks"** priority toggle for actively-updating series.

### Downloading & scraping
- **Scheduled TOC refresh + chapter downloads** run unattended (see [Scheduler](#scheduler--queue)).
- **Cloudflare bypass** via [FlareSolverr](https://github.com/FlareSolverr/FlareSolverr), with `cf_clearance` cookie reuse so most fetches fall back to fast plain HTTP.
- **Polite rate-limiting** with configurable min/max delays between chapter fetches. Downloads run in **lanes**, one per source (host; each Suwayomi source is its own): every 5 minutes the `novel:chapter` dispatcher starts one `novel:chapter --lane=…` process for each source with chapters due (up to 6 lanes at once), so a slow or blocked site never holds up the others, and each source still gets one download at a time. A lane processes novels oldest-download-first, downloads at most `max_chapters_per_novel_per_run` (25) chapters per novel per run, rotates chapters that failed to the back of the queue, stops starting new work after `max_run_minutes` (100), and opens a per-novel circuit breaker (plus a 15-minute per-host cooldown) after three consecutive Cloudflare or fetch failures.
- **Resilience** — per-novel consecutive-failure tracking with a webhook alert after repeated failures; content cleaning strips ads (Taboola/Outbrain), leftover `<style>`/`<script>`, and spam lines.
- **Failure diagnostics** — every all-failed scrape run records *why* it failed (invalid chapter URL, Cloudflare challenge, page unfetchable, page loads but has no chapter text, stub-length content), and that cause is shown verbatim on the dashboard, in the daily email, and in the webhook alert instead of a generic "the source may have changed."
- **Fewer false alarms** — freshly-added novels whose chapters are still queued behind the download backlog get a 7-day grace period before being flagged, and a novel with nothing left pending is never reported as failing.
- **Junk-proof TOC parsing** — discovered chapter entries are validated (a CSS fragment scraped as a "chapter link" is skipped with a logged warning, not stored as a phantom chapter that fails forever).
- **Short chapters handled sensibly** — the anti-stub word-count gate (configurable via `min_chapter_words`, default 250) is bypassed for chapters whose label marks them as special (prologue, epilogue, side story, extra, "Chapter 0", …) or as a closing/author note (afterwords, author's note, postscript, thanks, acknowledgements, …), which are accepted from 50 words — so a genuinely short prologue downloads instead of being retried forever. Numbered chapters whose body is only an author/translator message (apology, hiatus notice, thanks) are detected from the content, stored, and shown as an "Author's note" in the reader instead of being retried as stubs. The detector distinguishes real paywall/login boilerplate (which still rejects the page) from a translator merely *mentioning* registering or logging in, and a "Translator:" / "Author:" speaker line wins over site chrome.
- **Per-chapter retry backoff** — every pending chapter records its attempts, last failure reason and next attempt time. Failures back off 10 min → 20 → 40 … up to 3 days (site-wide Cloudflare/fetch failures get a flat 30 min); success resets. After 8 attempts a chapter is **needs review**: still retried every 3 days, shown with a badge in the chapter list, and no longer counted against the novel's health. The novel page's Download button ignores the schedule.
- **NovelUpdates identity scoring** — candidate series are scored against the local title, the series' associated names and the author; a match is persisted only at ≥ 0.85 (`novels.novelupdates_match_score`), sequels are penalised, and the edit page lists the top candidates with a "Use this" button (`novel:metadata --novelupdates-url=` from the CLI). **Completion is refused while a novel's match is unscored or weak**, so existing libraries are re-scored on their next metadata refresh.
- **Structured chapter numbering** — chapters carry `number` (decimals kept), `part`, `title` and a computed `sort_key`; every list, prev/next, ePub and digest orders by it, so parts, decimals, volumes and end matter sort correctly.
- **Table-of-contents health** — every TOC run records its time and count. An empty, partial or shrinking TOC (more than 5% fewer entries) flags the novel in **Needs attention** after two bad runs; a source advertising far more chapters than it lists is called out; a shrink that holds for three runs is accepted as the new baseline. Pending chapters the source stops listing for 3 days are parked as `source_missing` (retried every 3 days) and no longer count as a stall.
- **Tunables in Settings** — minimum chapter words, chapters per novel per run, run-time bound (10–140 minutes), NovelUpdates match threshold, and failure-snapshot retention, each shown with its default and effective value.
- **Auto-complete** — daily verification against NovelUpdates marks a series complete once every chapter is downloaded, then generates the ePub and (optionally) sends it to Kindle, with webhook notifications at each step.
- **On-demand single chapter** — a pending chapter's page offers "Download this chapter now."
- **Content extraction v2** — chapter text is found by each source's own container selectors first, then a readability-style scorer (text length × (1 − link density), penalising comment/nav/footer/sidebar/share blocks), so a reskinned site degrades gracefully instead of yielding nothing. Headings, "report chapter" notices, reader nav and watermark tails (`.me`) are dropped; inline emphasis is kept. Chapters split over several pages (`-2` / `?page=2`) are stitched together for sources that declare it.
- **Failure snapshots** — when a chapter page loads but yields no or too little text, or a table of contents comes back empty, the fetched HTML is gzipped to `storage/app/snapshots/{novel}/` (newest 5 per novel, 14 days; `NOVARR_SNAPSHOTS_ENABLED` / `_KEEP` / `_DAYS`). Browse and open them at `/novels/{id}/snapshots`.

### Books (ePub uploads)
- **A third library, Books**, beside Web Novels and Manga, for books you have as ePub files (from Calibre, a publisher or a store without DRM).
- **Any reader can upload** an ePub (Requests → *Upload a book*, or *+ Upload a book* in the Books library). It is checked at once: a file that is not a readable ePub, a bad copy whose pages mostly repeat one error message, a file already in the library or one already waiting is refused there and then. Nothing reaches the library before the owner approves it.
- **The owner is emailed** a link to the book's **review page** (the owner's own upload goes straight there). The page shows what the file says about itself (title, author, ISBN, language, publisher, series, chapter list, size) and an excerpt of how it begins, so a "dump" ePub with a junk title or no metadata can be told for what it is. Beside it are catalogue matches from **Google Books and Open Library** (English editions first), with a search by title, author or ISBN to find the right book. Choosing a match fills in the title, author, description, genres and cover, all editable; the cover can be the match's, the file's own or none. **Add to the library** imports it (a different book with the same title needs *add anyway*); **Decline** (with a reason) removes the file. The reader is told either way.
- **Read like everything else**: the book is cut into chapters along its own table of contents (EPUB 3 nav or EPUB 2 NCX; a contents entry pointing into the middle of a file starts a chapter there; title, copyright and contents pages are dropped; a near-empty part page joins the chapter after it). The web reader, reading position across devices, highlights, stats, full-text search, the apps and the KOReader plugin all work on it. Text only: pictures inside a book are left out.
- **From your Calibre library** — with Calibre-Web connected (plain Calibre-Web or Calibre-Web-Automated: Novarr reads its OPDS feed with a read-only account), the owner's **Import from Calibre** page (Books → *Import from Calibre*) lists Calibre's newest books or a search, English ePubs (and books with no language) only, and imports one with a click: Calibre's title, authors, description, tags and cover are used as they are, so there is no review. Books added to Calibre later are imported every hour (`books:calibre-import`; its first run only marks the starting point), and `php artisan books:calibre-import --all` imports the whole library (books already in are skipped, also ones you deleted). Their original ePubs can live outside the backups (`NOVARR_BOOKS_CALIBRE_PATH`), since Calibre keeps them.
- **Several at once**: one upload takes up to 20 ePubs (48 MB a batch; `NOVARR_BOOKS_MAX_FILES_PER_UPLOAD`, `NOVARR_BOOKS_MAX_BATCH_MB`), a reader may have 50 uploads waiting (`NOVARR_BOOKS_MAX_PENDING_UPLOADS`, apart from title requests), and the review page moves on to the next waiting book after each decision.
- **Books by email** — readers email ePubs to a books address (`NOVARR_BOOKS_INBOX_ADDRESS`). Cloudflare Email Routing hands the message to the Email Worker in `cloudflare/books-inbox/` (deployed with its `deploy.sh`; bindings `NOVARR_INBOX_URL` and the secret `NOVARR_INBOX_SECRET`), which posts it to `POST /api/v1/books/inbox` with a shared secret that must equal `NOVARR_BOOKS_INBOX_SECRET` (at least 32 characters; the inbox is off until both are set). Only a sender whose address belongs to an active account is taken; anyone else's email bounces with the reason, and automatic mail (auto-replies, lists, bounces) is dropped without an answer. ePubs attached to the email, also inside forwarded emails (three levels deep), go into the same approval queue as an upload, the subject becomes the note to the owner, and the sender gets one reply listing what arrived and what was refused. A From address can be forged, so `NOVARR_BOOKS_INBOX_REQUIRE_AUTH=true` takes only mail whose From address passed Cloudflare's DMARC check; the rest bounces, and the envelope sender no longer counts. It is off by default. To switch it on: (1) while it is off, let the readers send books as usual, then look in `storage/logs` for "would be refused with NOVARR_BOOKS_INBOX_REQUIRE_AUTH on" (it names the reader's id and the DMARC result); no such line after a book arrived means that mail passed; (2) a reader with such a line uses a mail domain without DMARC, or a forwarder that breaks it, and must send from another mailbox (set as their account's email) or upload on the website; (3) set the variable in `.env` and run `php artisan config:cache`. The Worker needs no change: the check's result is in the raw email it already posts. The Android app's **Share to Novarr** sends ePubs the same way (`POST /api/v1/books/uploads`).
- **Send to my Kindle / email, for every reader** — each reader saves their own address on the Account page (*Send to Kindle or email*; the owner falls back to the Kindle email in Settings), and **Send to my Kindle / email** on any book or web novel builds the ePub when it is missing or older than the newest chapter and mails it in the background (20 sends an hour per reader; 50 MB for a Kindle, 28 MB through Resend). The Account page says which sender address to approve in Amazon (Content & Devices → Preferences → Personal Document Settings → Approved Personal Document E-mail List): without it Amazon drops the book silently. Not for manga.
- **Two-way Calibre sync** — books added in Novarr (approved uploads, requested and downloaded books, emailed ePubs) are uploaded to Calibre-Web with their title, authors, description, tags, series and cover, and editing a book in Novarr (or a better cover from `books:covers`) updates it in Calibre too, including books that came from Calibre (found by their Calibre uuid). The edit posts Calibre-Web's own form back with only Novarr's fields changed, so languages, identifiers, ratings and custom columns stay. Needs uploads switched on in Calibre-Web and the Novarr account given Upload and Edit rights (`NOVARR_CALIBRE_WEB_PUSH=false` turns it off). A failed send is retried hourly (`books:calibre-push`); deletes are not synced, and painting an AI cover sends nothing to Calibre.
- **Books already in the library** — an upload of the same file, or of a book with the same title and author (authors compared by their name words, so "Zahn, Timothy" is Timothy Zahn), is refused at once with a link to the book. On the review page a match that is already in the library shows first, with **It's this one: mark the request ready** (the reader can read it now, the upload is dropped) or *add it anyway*. The page of a book asked for by title says the same when the library already has it (the same title and author, or the title apart from a trailing series note: "Return of the Thief (Queen's Thief Book 6)" is "Return of the Thief"), so a request made under a catalogue's longer title is closed in one click instead of being searched for. The owner's Requests list says so on the row too: **Already in the library**, a link to the book, and **It's in the library: mark ready**, which approves the request with that book (`POST /api/v1/requests/{id}/approve {novel_id}`, the row's `library_novel_id`) and tells its readers at once; *Upload the ePub* stays beside it for a different book or edition, and *Decline* for a request that wanted something else (its audiobook, say).
- **More catalogues and better covers** — besides Google Books and Open Library, matches come from **Hardcover** (with `NOVARR_HARDCOVER_TOKEN`: series and position, ratings, and the Requests page's Trending now and New & popular charts of each book genre; series markers such as "Book 1" are dropped from its subtitles) and **Apple Books** (large covers); `NOVARR_BOOK_SOURCES` picks them. Nightly, `books:covers` gives up to 300 books a catalogue cover when theirs is missing, under 300 px tall, a generated text card or a blank title page, or a much larger cover of the same book (same ISBN, or the same title and an author in common; 1.5× the area over a catalogue cover, 2× over one of unknown origin). A cover you chose is never replaced.
- **Series** — stored from Calibre, the ePub and Hardcover, or inferred from titles by the same author ("Vol. 3", "Book Two", a shared prefix before a colon); a series is one stacked card in the Books grid and one row in its table, and a book shows "Book 2 of …" with previous / next. `books:series` (nightly) fills in the rest. A series you set by hand always wins.
- **Series pages** (`/series?name=`, `GET /api/v1/series`) — a book's own page links to its series ("Book 4 of Skyward", with the previous and next book), also when only a stored catalogue list places it. a book series' author (a link to every series of theirs in the library), description, how many books it has and whether it is complete (from Hardcover), and its whole reading order: the library's book and audiobook side by side (with where you are in each), and the books the library lacks, muted, with **Request** (the Requests page's search, run at once). The owner has **Add** there instead, which puts the book straight on the wanted list (a request of the owner's own, made at once and searched like any wanted book, with nothing to review), and **Search**, which opens that catalogue search. Novellas (2.1 …) are listed; translations, box sets, one book sold in parts ("Dune: Part 1 of 2" at 1.1, "The Way of Kings, Part 1") and an edition between two books that hardly anyone on Hardcover has (under one reader for every 400 of the series' most read book) are not, unless the library has that very edition. A book whose title starts with its series' name ("Star Trek: Voyager - 012 - Bless the Beasts") is matched to Hardcover's entry by its own title ("Bless the Beasts"). A Hardcover series is a library series' only when one of its books is by that series' author (spelling aside: initials, accents, co-authors); among several series of one name it is the one most of the books are by. Two series of one name by different authors (Aer-Ki Jyr's and B.V. Larson's "Star Force") stay apart, each page with its own author and list, and a page never shows another author's list. When your library numbers a series differently from Hardcover and holds numbered books Hardcover does not list (Dune in story order, 1 to 17, where Hardcover numbers Frank Herbert's six), the page keeps your numbers: each book is at its own number, and a book of Hardcover's list the library lacks comes first, without a number. A number no book has, in the library or in Hardcover's list (from 1 to the highest number on the page), is a gap: each run is one quiet row, "Books 11–26 · 16 books not in the library", with **Look for them** (the Requests page's search for the series), and the header counts the series as "X of Y in your library · N not in your library" (Y is every book on the page, each missing number included); two entries for the same book at the same number are shown as one row; gaps are not worked out past number 500 (a year or a code, not a count). The owner refreshes a series from Hardcover and edits its description (kept by later refreshes). For a series no catalogue lists, the owner pastes its book list (**Edit the book list**: one book per line with its number, `27. Title` or `Title (SF27)`), and the missing books show with their titles; later refreshes keep it, and emptying it takes Hardcover's list again. `books:series-info` (nightly) keeps a row per series and asks Hardcover about 200 a night (a name Hardcover spells in another case is found through its series search), each again after 30 days; a page opened before its series was asked queues the look-up. On the Audiobooks page a series of two or more audiobooks is one stacked tile (or table row) too; an audiobook's series is its book's, else its own. Grouping is off while searching or filtering.
- **Series by author** (`/series/authors`, `GET /api/v1/series/authors`) — every book series in the library under its authors, each with how much of it you have: "3 of 9" when the series has a book list or gaps in its numbers, else "3 books". The counts are the series page's own. It opens from **Series by author** on the Books library, from "Series" above the title of a series page, and from the author's name there, which opens the author's page. Authors are in alphabetical order by their name as written, first name first; spellings of one author that differ only in capitals, accents or the dots of initials ("B.V. Larson", "B. V. Larson") are one author, named by the spelling most of the library's books use. A book with several authors counts for each of them, so a series is under every author who wrote or co-wrote one of its books in the library, with "1 by this author" when only some of its books there are theirs. Series of the same name by different authors stay apart, each under its own authors, and a series whose books name no author is under "Unknown author", last. The page has a **Table** view (one row per author and series, sortable by author, series, how many you have, and the total) and a **Grid** view (a card per author with a cover), switched and remembered like the Books library's. A find box narrows the page to the authors and series you type, and a letter bar jumps to a letter.
- **Authors' series from Hardcover** — for every author of the library's books and audiobooks, Novarr stores the series Hardcover lists for them, each with its books in reading order, also the series the library has nothing of. Series that are only translations or other editions, and second copies of the same list, are left out; so are the empty records Hardcover keeps (a series with no books). It is filled in nightly, 100 authors a night, and each author is asked again after 30 days; opening an author's page queues their first look-up. It needs `NOVARR_HARDCOVER_TOKEN`; `NOVARR_BOOKS_AUTHOR_CATALOGUE=false` turns it off. Two records of one name on Hardcover that share no book are one series here, the smaller one's books listed after the bigger one's.
- **An author's page** (`/series/authors?author=`, `GET /api/v1/authors/catalogue`) — the library's series of an author as cards, each with its cover, description and how much of it you have ("3 of 9"). Under them, **More on Hardcover**: the series Hardcover lists for them that the library lacks or has only a part of, each with its years, whether it is complete, and its books, marked in the library or not; the ones hardly anyone on Hardcover has (under a hundredth of the readers of the author's most read series: mostly translations) are folded away at the end. A book is in the library by its title among that author's works, strictly: the same words, with or without the series' name in front or a subtitle, never a title that merely resembles it ("Dungeon Life 3" is not "Dungeon Life 2"), so a book with another name on Hardcover shows as missing rather than a missing one as held. What is left of a title without its series counts only when it names a work: "Lightbringer: Book 2" is never "Galactic Empire: Book 2", nor is one "A LitRPG Adventure" or "Box Set 1-3" another's. A book named by its series and number alone is that book however the number is written ("Dungeon Life: Volume 1", "Dungeon Life 1", "Dungeon Life, Book 1"), and a subtitle that makes another work stays part of the title ("Dune: The Graphic Novel" is not "Dune"). Three things Hardcover's lists really do are allowed for: a series named after a second colon ("Star Force: Evasion: Wayward Trilogy 2" is your "Star Force: Wayward Trilogy (Evasion)"), a box set under another wording ("Origin Series 1-4" is your "Origin Series Box Set (1-4)", by its range and its name), and a work you hold in numbered parts that Hardcover lists once per part under the one title (the first such entry is your part 1, the second your part 2). A box set you do not have is not listed at all: its books are, one by one, so **Add all** never asks for a set. Nor is a split edition, which sells one book in parts ("Crescent City (Split Volumes)", with "House of Earth and Blood (Split Volume), Part 1 of 2"), when the whole book is in your library or in another series of the author's; it stays when the library has one of its parts, or when the whole book is listed nowhere. A book you hold only inside a set of that series ("Dungeon Life Omnibus (1-3)" for books 1 to 3) is not counted as in the library, but its row says which set holds it, and **Add all** leaves it out; the owner can still add the single book. A Hardcover series that is one of yours is not listed twice: the one your series is linked to, one of the same name, or one whose every listed book you already have. One with a book you lack keeps its card ("24 of 56"), so that book can be found and added. On a missing book a reader has **Request**; the owner has **Add** and **Search**, as on a series page, and **Add all** on a series, which puts its missing books that are not asked for yet on the wanted list (a request by another author for the same title is another book) and searches them one after another. Books added many at a time cost what the question before it says: their first searches come one every `NOVARR_DOWNLOADS_ADD_MANY_SPACING_MINUTES` (never closer than their share of the day allows: 30 a day is one every 48 minutes), one that is not found is searched again after a day, then three days, then every week (`NOVARR_DOWNLOADS_ADD_MANY_BACKOFF_HOURS`) instead of after an hour, together they use at most half of the day's automatic searches (`NOVARR_DOWNLOADS_ADD_MANY_SHARE`), and every other wanted item, a reader's request first of all, is searched before them. **Search now** on such a book always works. Which Hardcover author is yours is decided by your own books: a record that lists one of your series or titles of that author wins, then the very name, then the most books (records of one person that differ only by a middle name or initial are read together). A pick made by the name alone, with none of your books found on it, may be another writer of that name: the page says so, and **Add all** stays off until the owner presses **This is the right author** or links the right one. When Hardcover's author is the wrong one, or none was found, the owner opens **Hardcover author** and pastes the address of the right page there, goes back to the automatic choice, asks Hardcover again (**Refresh from Hardcover** always gets today's answer, never a saved one), or hides its list. A link the owner makes while a look-up is running is never overwritten by it. An author with books but no series has a page too. An author not looked up yet says so while the look-up runs, and one Hardcover lists no series for shows the library's series with a line about it. A book counts as the library's whatever Hardcover calls its author: the author's Hardcover record is that author, so "Cixin Liu" there is the library's "Liu Cixin", and so is a pen name the owner linked. Adding a book under Hardcover's spelling of an author is refused when the library has it under its own.
- **One way of naming titles** — books and audiobooks keep the work's own title ("Evershore", "Return of the Thief"); the series and the number in it live in their own fields and every list prints them the same way ("Skyward Flight #3", "Queen's Thief #6"). A series note written into a title ("Evershore: Skyward Flight: Novella 3", "Return of the Thief (Queen's Thief Book 6)", "Mistborn 1: The Final Empire" when the series is known, "Project Hail Mary: A Novel") comes off it on every audiobook import, after **Look up on Audible** and `audiobooks:enrich`, and on every book import from Calibre or a download; the uploaded-book review page starts from the plain title and keeps what you type. The old title is kept (an audiobook's `original_title`, a book's alternative titles), so searches, requests, Audible and the matching to a book still find it by it. An audiobook with no series whose title names one the library already has, without a number ("Dawnshard : The Stormlight Archive"), joins that series spelled the library's way, so the Audiobooks shelf groups it with the rest; its number is the one the series' reading order has for that title (#3.5). This is done only when the library backs it up: the reading order lists the title, or the author is one of the series' authors ("Star Wars: Lost Stars" is not a part of another author's series named The Lost Stars). Release names are read the same way ("Onyx Storm (Empyrean 03) by Rebecca Yarros 2025 m4b", "HP 02 Harry Potter and the Chamber of Secrets"). An audiobook without a book in the library also takes the library's spelling of its series, so one series is one tile: Audible's "The Expanse" or "Harry Potter (Narrated by Stephen Fry)" becomes the books' "Expanse" and "Harry Potter". Only the same name by the same author is joined: "The Riyria Chronicles" and "The Riyria Revelations" stay apart. A series from Audible, the ePub, Calibre or you wins over the title's; a title's series is stored as *taken from the book's title*, which `books:series` never clears. Years ("(2019)") and the halves of one recording ("(1 of 2)") stay in the title. `library:titles` names what is already in the library (a dry run that lists each change; `--apply` writes, `--kind=audiobooks|books`).
- **Books that are really web novels move to Web Novels** — `books:webnovel-check` (nightly, 200 books a run, a pause between lookups, stops after 5 failures in a row) moves a book when its own ePub says it came from a web-fiction site (a source URL, a FanFicFare / FicHub id, the publisher: Royal Road, Scribble Hub, AO3, Wattpad, Webnovel, Wuxiaworld and the like; more with `NOVARR_BOOKS_WEB_FICTION_HOSTS`), when **NovelUpdates** lists it as a Web Novel with a confident title match and the same author, or when **Royal Road** has the exact title by the same author (`NOVARR_BOOKS_WEBNOVEL_CHECK_ROYALROAD`). A NovelUpdates match brings its metadata and origin with it; the chapters are kept. **Undo** on the series page (or `--undo=<id>`) puts it back in Books for good.
- **Offline**: a book has *Download for offline* like a novel (every chapter saved in the browser), and the Android, iPhone and KOReader apps download it for offline reading as they do a novel's chapters.
- **The original file is kept** (`storage/app/books/{id}.epub`) and is what *Download ePub*, Send to Kindle and the OPDS catalogue hand out; nothing is regenerated. A book arrives complete, so it is never scraped, never counted as new chapters (Home, Activity, the daily email, the apps' updates) and never flagged for attention.

### Audiobooks
- **A drop-in inbox** — put an `.m4b`, `.m4a`, `.mp4` (sound only: a video is refused), `.mp3`, `.aac`, `.ogg`, `.opus` or `.flac` file, or a folder of them, into the audiobooks inbox (`NOVARR_AUDIOBOOKS_INBOX`). A file is one audiobook; a folder is one audiobook whose files are its parts in natural order ("CD1/…" before "CD2/…", "2.mp3" before "10.mp3"). Every 10 minutes `audiobooks:scan` imports the entries that have not changed for 2 minutes (`NOVARR_AUDIOBOOKS_SETTLE_SECONDS`; files still named `.part`, `.tmp`, `.!qb`… keep it waiting): each file is probed with ffprobe (tags, length, embedded chapters, cover; without chapters one per file), and the files are moved into the library (`NOVARR_AUDIOBOOKS_PATH/{id}/part-001.m4b …`). A grabbed torrent's files are **copied** instead, so the torrent keeps seeding. An entry that cannot be read goes to `_failed/` with a `.reason.txt` beside it (nothing is deleted by itself; on Audiobook inbox **Retry** puts it back in the inbox and **Delete** removes one that is not needed, such as a folder dropped twice, for good after asking). Needs `ffprobe` / `ffmpeg` (the Docker image has them).
- **Matched to its book** — an audiobook is linked to the library book with the same title whose author agrees (from the album / artist tags, a folder named "Author - Title", or the last part of a folder named "Skyward 01 - Skyward" with the tags' author; only the last part, as the first is as often the series, which can be another book's title), and the book page then offers **Listen**. Anything uncertain waits as *unmatched* on **Audiobook inbox** (under Manage) and on Downloads → Needs you, where the owner links it to a book or keeps it standalone. A book can have several audiobooks, its parts: a collection in one ePub ("Skyward Flight: the Collection") with an audiobook for each story ("Sunreach", "ReDawn", "Evershore"). Novarr never links a second one by itself (a same-title import for a book that has one waits, as it is probably another edition); the owner does, with **Add as another part** in the book search, and an audiobook whose series names a library book ("Skyward Flight") is shown as *Looks like part of "Skyward Flight: the Collection"* with **Add it to that book**. The book page then lists every part in listening order (by number in the series), each with its own title, length and progress, and the owner's *Find another part of the audiobook* grabs one more for it. The apps get them as `audiobooks` (`[{id, duration_ms, title, series_index}]`) on a novel, after `audiobook` (the first).
- **The book search when matching** — the match page's search (and the one on an uploaded audiobook's review) goes word by word through each book's title, author and series, so "The Way of Shadows Brent Weeks" finds the book by its title and author together, in either order. Case, accents and apostrophes do not count ("Shadows Edge" finds "Shadow's Edge"), the start of a word is enough ("shad" finds "shadows"), and a word of five letters or more may be one letter off ("radience"). When no book has every word, the closest are listed under *No book matches every word of "…". Closest:*: books with at least half the words (leaving out "the", "a", "an", "of", "and", "by"), one of them in the title. Best first: the title itself (or the title and its author), then titles starting with the words, then titles holding them all, then the rest. The match page has a second box, **Author**, filled in from the audiobook: a match must then also be by that author (a shared name as the library compares authors, or every word typed found in the book's author), and the closest are stricter, so another author's book that merely shares a word is not listed — only a book with every word of the title under another or no author (the library's author may be off), and that author's books with half the title's words. Empty it to search by the title alone.
- **Ask for the ebook** — when the library does not have an audiobook's book, its match page offers **Ask for the ebook**, with the title and author filled in from the audiobook (change them if they are off). It makes a normal wanted-book request (*For the audiobook already in the library*), so the ePub is searched for and downloaded like any other; someone's earlier request for that book is joined instead. While it waits the page says *Ebook asked for*, and the unmatched lists (Downloads → Needs you, the shelf's *No book*) say *ebook asked for*. When the book is added for that request (downloaded, uploaded, or the review page's *It's this one*), the audiobook is matched to it, unless the book already has an audiobook: then it waits for the owner as before. A declined or cancelled request offers the button again. If the library has the book already, nothing is asked: the search shows that book for **It's this one**. Separately, every new book in the library is checked against the audiobooks still *unmatched* (never the ones left standalone), and those whose title and author now match it are linked.
- **Audible and Audnexus details** — after each import, from **Look up on Audible** on the manage page, and with `audiobooks:enrich`, Novarr finds the book in Audible's catalogue (`NOVARR_AUDIBLE_REGION`; the length must agree within 3%) and Audnexus, and fills only what the files leave out: ASIN, narrator, series and number, description, year, cover. When the tagged title finds nothing it tries the stored title, the title without a track number ("02 Farilane", "Skyward 01"), the linked book's name and the inbox file name; a publisher or placeholder as the author ("GraphicAudio", "Various Artists") is not searched, and then the length must agree within 1%; a publisher with the author in its brackets ("GraphicAudio [Michael J.Sullivan]") is that author, and an inbox name like "The Legends Of The First Empire [04] Age Of Legend" is also tried as "Age Of Legend". A title that only shares its words with Audible's ("The Rise and Fall, Book 1 - Nolyn" is "Nolyn") counts when the author agrees and the length is within 1%. A book found that way takes Audible's title (the old one stays as the original title; a title that is Audible's in short, "Star Wars: Lost Stars", stays), and a placeholder author or one with a bracketed note ("Michael J. Sullivan (Rise and Fall)") becomes Audible's. When the home store has the book but only in another recording ("Cytonic" 13.25 h there, the files 14.48 h), the other stores are asked for it by the same title (`NOVARR_AUDIBLE_FALLBACK_REGIONS`, the UK and Australian stores by default; the length must agree within 1% there), and the store it was found in is remembered with its ASIN. When no store has the recording ("The Death of Dulgath" 12.57 h, every store 13.15 h), only the book's series and number and its description are filled (and the title and author repaired as above); the ASIN, narrator, year, cover and chapters belong to a recording and are left alone, and `audiobooks:enrich` says "(another recording)". German titles lose their "(ungekürzt)" when searched. Placeholder chapters ("Part 1", "Track 03") are replaced by Audible's chapter names when the length agrees within 2%; real embedded chapters are kept. Apple Books gives a large cover when there is still none (`NOVARR_AUDIOBOOK_SOURCES`). An audiobook Audible did not identify is looked up again every Monday (`audiobooks:enrich --missing`).
- **A web player** (`/audiobooks/{id}`) — the parts play as one book on one timeline: previous / next chapter, back and forward 15 or 30 seconds, speeds 0.75× to 3×, a sleep timer (15–60 minutes or end of chapter), the chapter list, bookmarks with a note, lock-screen and media-key controls (Media Session), and keys (space / k, ← → or j / l, Shift for 30 s). The position is saved every 15 seconds while playing, on pause and on leaving, and shared with the Android app (the newest write wins). **Mark as unread** forgets where you are (back to the start, no longer in progress: gone from Continue listening and Stats' *Listening now*; past five minutes in it asks first) and **Mark as finished** keeps your place and counts the book as finished; neither adds listening time, Stats follows at once, and a place another device saved before the mark does not bring the old position back (the apps send the same `PUT …/progress`). The page is laid out for listening: the header, the player (its slider is the whole book), the chapters or parts and your bookmarks, then your own marks ("Mark as finished", and "Mark as unread" once you have started), and last, for the owner, a closed **Manage this audiobook** section with the language, the matched book and Remove.
- **Duplicate copies** — the same audiobook can arrive twice (a download and your own files: different files, so the importer lets both in). **Audiobook inbox → Inbox → Duplicate copies** lists them (the same ASIN, or the same book and length within 1%, in one language; a German and an English edition are never duplicates) with each copy's date, source, size, parts, length and listeners; **Remove this copy** deletes its files and moves its listeners' positions (the further one), bookmarks and listening time to the copy kept (the oldest other one), and `audiobooks:duplicates` does the same from the shell. An audiobook's page has **Remove from the library** for the owner (its files deleted; the listeners' history stays in their stats). A removed audiobook's files dropped into the inbox again are refused. When a book has audiobooks in more than one language, each shows its language ("German", "English").
- **Readers upload audiobooks** (*Upload an audiobook* on the Audiobooks page, or *Upload the audiobook* on a book's page) — files of up to 3 GB each, 10 GB and 200 files an upload, sent in 8 MB chunks that resume after a dropped connection; at most 5 uploads waiting per reader, and the drive must keep 5 GB free (`NOVARR_AUDIOBOOK_UPLOAD_*`). The server checks each file (size, SHA-256, ffprobe) and suggests the book; the owner is emailed and reviews it (a sample player, the tags, length, chapters and cover), then **Approves** it (linked to a book, or standalone; for a book that has an audiobook: replacing it, or as another part), closes it as an audiobook already in the library, or **Declines** it with a reason. The reader is emailed either way. On the review page *Which book is it?* is a search box with one list under it: the suggested book first, then the chosen one, then the books found, each with its cover, author, place in its series and whether it has an audiobook already; the chosen book is marked, and a new search keeps it. The search covers the library's own ebooks, not a catalogue: when the library does not have the book, add the audiobook standalone and use **Ask for the ebook** on its match page. Files that are those of an audiobook **removed** from the library (for example one replaced on the wrong book) are put back when the owner approves the upload: a new audiobook on the chosen book, with the removed one's listeners, bookmarks and listening time moved to it. Only an approved upload does this; the same files left in the inbox are still refused as removed. A folder of several books' folders (a series folder holding one folder per book) becomes one upload per book, told apart by their folders and their album tags, each reviewed on its own (the review names the others sent with it); the discs of one book (CD1, CD2 folders, or albums noted "(Disc 1)") stay one upload. Uploads left without a chunk for 48 hours are removed by the nightly tidy-up.
- **Ask for the audiobook** — on a book without one, a reader asks for it: an audiobook request for that book (on the wanted list bound to it, in the reader's My requests, joined with Me too by the next reader who asks; the owner is told once, and the readers when it is ready to listen), and the owner can mark a book's audiobook as wanted for the [download automation](#automated-downloads-usenet--torrents). A title that is not in the library at all can be asked for as an audiobook on the [Requests](#requests) page; Audiobook inbox lists those requests with a Usenet & torrents search for each.
- **Listening counts** — listening time is recorded per reader, day and hour (pauses and seeks don't inflate it) and appears in [Stats](#reading) beside reading; players report how long the audio actually played (`played_ms`), so hours listened offline and sent in one late write, or a passage rewound and heard again, count in full (clamped by the time that really passed), spread back over the hours they cover; the Storage page shows the audiobook library and the uploads waiting, with hours of listening.

### Comics & graphic novels
- **A fourth library, Comics** (medium `comic`), beside Web Novels, Manga and Books: each series holds its issues or volumes, read in the page reader left to right (right to left only when the file's ComicInfo says `Manga=YesAndRightToLeft`).
- **A drop-in inbox** (`NOVARR_COMICS_INBOX`, also where the download clients finish comics) — a `.cbz`, `.cbr`, `.cb7`, `.cbt` or `.pdf` file is one issue or volume, a folder of them is one each, a folder of images is one issue. `comics:scan` (every 10 minutes, after the same 2-minute settle) recognises the format by its first bytes and unpacks the pages onto the manga disk: ZIP and TAR need nothing, RAR and 7z need `unar` or `7z` (install `unrar` too: many newer RAR5 files open with nothing else), PDF needs `pdftoppm` (at 150 dpi; `NOVARR_UNRAR`, `NOVARR_UNAR`, `NOVARR_7Z`, `NOVARR_PDFTOPPM`, `NOVARR_COMICS_PDF_DPI`). The entry is then deleted, except a torrent's, which is only read and keeps seeding; what cannot be read goes to `_failed/` with the reason. **Comics inbox** (under Manage) shows the inbox with Scan now, Retry and Delete (a failed entry that is not needed, for good after asking), the comic requests waiting and a Usenet & torrents search. **Choose** on a waiting request points that search at the request (`?request=`): its title is filled in, and a download taken there is bound to the request, which is approved when the comic arrives.
- **Called what they are** — a comic has issues, not chapters: its page, the reader ("End of issue", "Next issue"), Home, search and the emails say so, and "Check this series hourly" replaces "novel". A whole issue number between the lowest and the highest issue a series has, with no row at all, shows on its page as one quiet row in its place ("Issue 7 is not in the library", or "Issues 7–9 · 3 not in the library"); decimals and annuals neither make nor fill a gap, and nothing is worked out above issue 500. The apps show the same rows from the API's `missing_issues`.
- **Collections** — related comic series ("Buffy the Vampire Slayer Season 8", "Season 9", …) can share one tile, on the website and in the Android and iPhone / iPad apps. The owner sets **Collection** and **Order in collection** on each comic's edit page (nothing guesses them; clear the name to take a comic out). Two or more comics with the same collection are one card in the Comics grid and one row in the table ("7 series"), with the cover of the first in order; it opens the collection, its comics in that order, each under its short title there ("Season 8"; the apps do the same) and with the new issues of all of them on the card ("3 NEW"). On the website a comic without an order number comes before the numbered ones; in the apps it comes after them. A search lists the comics themselves (also by the collection's name), and a comic's page links to its collection. The API gives a comic's collection as `series` and `series_index`, as it does a book's series; collections never appear among the book series.
- **Uploading your own files** (owner) — **Upload issues** on a comic series' page sends `.cbz`, `.cbr`, `.cb7`, `.cbt` or `.pdf` files into that series (they fill its pending issues by number, as a grab from *Find more issues* does); **Upload a comic** on Comics inbox and on Discover's Comics kind sends files not bound to a series (each joins the series of its name or starts one). Files go up in chunks (the audiobook upload's transport: per-file progress, Cancel and errors, a dropped connection retried), up to `NOVARR_COMICS_UPLOAD_MAX_MB` each (2 GB), are checked by their first bytes as well as their extension, land in the comics inbox and are scanned at once. Before a series upload each name is checked against the series: "Fills Issue #1", a name that looks wrong (another comic, a volume of an issue series, an issue it has, several issues in one file) needs **Upload anyway** ticked, and a name that says nothing becomes the series' next issue (unless a ComicInfo.xml inside says which). Each file's line then follows it: waiting for the scan, imported as Issue #n, or not imported and why. Readers cannot upload comics.
- **Names and ComicInfo.xml** — series, issue number (`#12`, `012`; "2099" stays part of a title), volume (`v01`, `Vol. 3`, `Tome 2`), year, packs ("Vol 1-9") come from the file name; a `ComicInfo.xml` inside adds series, number, volume, title, writer, artist, publisher, year, summary, genres and the reading direction. Issues or volumes the series already has downloaded (the same number) are skipped. An issue the series lists but never got (a comic site's issue that failed) is filled instead: its pages are stored for that issue, which is marked downloaded and keeps its label, and the series page counts it under "issues filled from other sources" (Usenet, Torrent or Comics inbox).
- **Comic Vine** — with `NOVARR_COMICVINE_API_KEY` (a free key from comicvine.gamespot.com/api) a series is **identified**: which Comic Vine run it is (its id, publisher, start year and the run's issue count), then its description, author and cover. Comic Vine's series of the same name are the candidates; each is checked against what the library knows: the start year (its own, the name's "Angel (1999)", or the year and number of the issue just imported), the issue count (a run with fewer issues than the highest the library lists is ruled out; the same count agrees), the publisher (the series' own, or one of its tags naming a candidate's publisher) and the writer (agrees, never rules out). It is identified only when exactly one candidate is not contradicted and at least one thing agrees, or Comic Vine has a single candidate nothing contradicts; otherwise the candidates are kept and the owner chooses (**Which comic is this?** on Comics inbox, with a count, and the picker on the series page: each candidate's cover, publisher, year, issues, people and why it fits or not, with **This one**, **None of these** and a pasted Comic Vine link); no candidate at all is "not on Comic Vine under this name". An automatic identification only fills gaps; the owner's choice (**This one**, a link, or **Change** later) sets publisher, start year and issue count. Every comic series added is identified a few minutes later (a queued job: Comic Vine down or over its limit leaves it to try later, and it never fails the add), the importer's series during their import, and `comics:identify` (daily at 04:40, 20 series a run) works through the series never asked; `comics:identify --id=<id>` asks again for one, `--force` goes over every series not chosen by hand, `--dry-run` says what it would decide and why. The series page shows the run under its title, "Marvel · 1985 · 3 issues · Comic Vine ↗" ("3 issues (the library lists 2)" when they differ), or "Not identified yet" with **Identify**. Calls are kept under the hourly limit (150 an hour, answers kept 24 hours). Without a key, ComicInfo.xml, the book catalogues' graphic novels, the request's details and the first page are used.
- **From Suwayomi's comic sources** — with [Suwayomi](#suwayomi-manga) set up, the Suwayomi sources named in `NOVARR_SUWAYOMI_COMIC_SOURCES` (default `ReadComicsOnline.lol,Read Comics Online,ZipComic,XOXO Comics,ComicHubFree,Digital Comic Museum`, in preference order; install their extensions in Suwayomi) are comic sources: their series are comics (read left to right) downloaded issue by issue like manga, and they answer the comic request search. A new comic request is looked up on them (`App\Comics\SuwayomiComicFinder`): a title match, its run told apart by the years in the site's title ("Batman (2016-)") against the request's year or Comic Vine's start year, is added and starts downloading at once, approved on the owner's behalf (`NOVARR_SUWAYOMI_COMIC_AUTO_ADD=false` leaves it to the owner); several runs and no year to choose by, or no match, leave the request pending with the matches as its candidates, and the Usenet / torrent wanted list keeps looking. Before a match is added its first issue's first page is downloaded: a site that lists issues whose images are gone (XOXO Comics and ComicHubFree do for some series) is passed over for the next one. An issue that fails anyway is filled from another comic source by the [manga gap filler](#suwayomi-manga) (`manga:fill-missing`), which handles comics too: the same series on another comic site, its run told apart by the years in the title. `php artisan comics:find-requests [id]` looks up the requests already waiting.
- **Issues no comic site has, from Usenet & torrents** — an issue the gap filler set aside (no comic site could deliver it) is looked for with the [download automation](#automated-downloads-usenet--torrents) (`comics:fill-missing`, hourly; `NOVARR_COMICS_FILL_FROM_DOWNLOADS=false` turns it off, and it does nothing without Prowlarr and a download client, or with automatic grabs off). Only a release of the same run is grabbed: its series name must be the series' own (so "Dune House Atreides" is not "Dune"; a season in the name is the same as a word or in digits, so a release named "… Season 8" is of the series "… Season Eight", and the series is searched under both); when the series' start year is known (its own, or the year in its name, "Angel (1999)") a pack's year must be that year, a single issue's year must be one a monthly run started that year can carry for its number (#1 the start year only, #2 to #12 that year or the next, and so on: "Angel 014 (2000)" is of Angel (1999), "Angel 02 (of 04) (2001)" is another run), and a release without a year is taken only as a single missing issue; when it is not known, the release's issue numbers must be the series' own and a pack no larger than the series. A series is searched by its name with each year its missing issues can carry ("Angel 1999", "Angel 2000", "Angel 2001"; the name alone when the year is not known), then by number for up to three missing issues nothing covered ("Secret Wars 000"); every search counts against the daily cap. A release name that says no file format, as scene comic releases do ("Angel 002 (1999) (digital) (Son of Ultron-Empire)"), passes here when its indexer filed it under Books/Comics. One pack covering every missing issue is preferred, else single issues, a few a run (`NOVARR_COMICS_FILL_MAX_GRABS`; with more on offer the series is searched again an hour on, once those have arrived), and a release grabbed for the series once is never grabbed for it again; two runs passing (different years with the start year unknown, or the same issue dated two years) grabs nothing and leaves it to **Find more issues**. **Find more issues** on a series page shows under each result the same rule in words: what it brings ("Issue #1 of this run (1985)", "Issues 1–3 of this run (1985): fills #1, #3") or why it would not be taken by itself ("A different comic: “Dune - The Graphic Novel”, a graphic novel in volumes", "2021: this run began in 1985"); such a result can still be grabbed (**Grab anyway**). An issue past the run's Comic Vine count adds a warning ("#5: this run has 3 issues"), never a refusal. A series is searched again after 24 hours, 3 days, then weekly (`NOVARR_COMICS_FILL_BACKOFF_HOURS`), at most `NOVARR_COMICS_FILL_SERIES_PER_RUN` series a run, within the daily search cap; no result at all for a name is not an answer (Prowlarr answers an empty list when one of its indexers fails), so the series is searched again 6 hours on without climbing that ladder; it shows on Downloads → Wanted as "… (missing issues)". When the download arrives, `comics:scan` fills the series' own pending issues (below), and Health → *Not available on the source* says what is happening ("3 issues on no source · downloading from NZBGet (40%)"). `php artisan comics:fill-missing --novel=<id> --dry-run` searches and says what it would grab.
- **Requests and downloads** — readers request a comic from a Comic Vine (or catalogue) search or a pasted link (the owner's email for it opens Comics inbox, where it arrives); when it arrives the waiting requests are marked ready and the readers told. Pending comic requests are on the wanted list of the [download automation](#automated-downloads-usenet--torrents), which only grabs a release whose name starts with the series and is the wanted issue or volume: weekly bundles ("0-Day", "Week of", Hitlist) and foreign editions (Tome, Tomo, Deel, Band…) are never grabbed automatically.

### Automated downloads (Usenet & torrents)
- **Search every indexer at once** — with [Prowlarr](https://prowlarr.com/) set up (`NOVARR_PROWLARR_URL`, `NOVARR_PROWLARR_API_KEY`), **Search Usenet & torrents** on a wanted book, a book page (for its audiobook), Audiobook inbox and Comics inbox asks all of Prowlarr's indexers, Usenet and torrent alike (ebooks in categories 7000 / 7020, audiobooks 3000 / 3030, comics 7030), and lists the results as cards (release, indexer, size, age or seeders, and why it ranks where it does) with **Grab**. Owner only.
- **NZBGet and Transmission** — a Usenet result is sent to NZBGet in the kind's category (`Novarr-Books`, `Novarr-Audiobooks`, `Novarr-Comics`), a torrent to Transmission with the kind's download folder; both must finish into the books, audiobooks and comics inboxes. `downloads:poll` (every 2 minutes, and only when something is downloading) follows progress and takes in what finished: the ePub of a book download goes into the review queue (or straight into the library, below), audiobooks and comics are left to their inbox scans.
- **Packed ebook downloads** — a book download's ePub is the `.epub` in it (samples ignored). When it holds several (a whole series posted under one book's name), Novarr takes the one that is the requested book by its own title and author or its file name; when none clearly is, the largest waits in review, and the request is never closed by a guess. Scene releases pack it instead, often in a dozen zips that each hold one volume of a split RAR: when there is no loose ePub, Novarr unpacks the download's `.zip`, `.rar` (with its `.r00`… or `.part01.rar` volumes) and `.7z` files into a work folder of its own and takes the ePub from there. The download itself is never written to (a torrent keeps seeding), and the work folder is removed afterwards. Zips need nothing; RAR and 7z need `unar` or `7z`, and newer RAR5 files `unrar` (`NOVARR_UNRAR`, `NOVARR_UNAR`, `NOVARR_7Z`). One level only: a zip inside a zip is not opened. The ePub is shown under the release's name, not the scene's short file name, and the History says what it was unpacked from. A download that cannot be unpacked (no tool, a missing first volume, a password, more than 2 GB) fails with the reason.
- **Seeding forever** — Novarr's torrents seed with no ratio or idle limit (`NOVARR_TRANSMISSION_SEED_FOREVER`; Transmission's global limits stay for everything else), TorrentDay-style, and their files are copied, never moved, out of the download folder. The **Seeding** tab shows each one's ratio, uploaded, seeding time and peers, with **Seed all without limit**.
- **Ranking and profiles** — every result is scored: how much of the title and the author it names, the format (ePub before AZW3 and MOBI; M4B before M4A and MP3; CBZ before CBR, CB7, PDF), abridged editions, samples and study guides, another language, an implausible size, seeders, post age, and "another book of the series" ("Book 6" when the request is book 2; for an audiobook also "Red Rising 06 - Light Bringer" for "Red Rising", and a longer title around the wanted one, "The Road to Dune" for "Dune"). An audiobook release that is one part or disc of the recording ("Part 2", "Disc 01"; not "Part 1-2") is marked too. A result is **grabbed automatically** only when it is a confident match: the exact title and the author, an allowed format, a plausible size, no warning, enough seeders (`NOVARR_DOWNLOADS_MIN_SEEDERS`), a score of at least 80 (`NOVARR_DOWNLOADS_MIN_SCORE`), and not blocklisted. Single releases come before packs, then the preferred protocol (`NOVARR_DOWNLOADS_PREFER_PROTOCOL`, Usenet first by default). Anything less waits for the owner's choice (emailed once).
- **The wanted list, with backoff** — every pending book request without an ePub, every pending comic request, every pending audiobook request (bound to the library book of its title when there is one, so the download is linked to that book) and every book whose audiobook is wanted is searched at once, then after 1 h, 6 h, 24 h and every 3 days (`NOVARR_DOWNLOADS_BACKOFF_HOURS`) by `downloads:search-wanted` (every 15 minutes, 10 a run, 60 automatic searches a day across all indexers: `NOVARR_DOWNLOADS_SEARCHES_PER_DAY`; manual searches count but are never refused). A request that is not out yet is held until its release day ("Held until 12 Mar 2027", listed under *Coming soon* at the bottom of Wanted, soonest first), not searched, grabbed or counted before then, by Novarr or by the owner (its row has no *Search now* or *Choose*, and the server refuses both, and a Grab, with 409 `not_out_yet`); a comic request's Suwayomi match is not added before then either. Each other item can be searched now, unmonitored or monitored again.
- **Failed downloads and the blocklist** — a download the client reports failed, no longer lists (three checks in a row, over at least 10 minutes), or whose progress has not moved for 6 hours of downloading (`NOVARR_DOWNLOADS_STALL_HOURS`; time queued, paused or unpacking does not count) is failed, its release blocklisted (never grabbed automatically again; a manual grab still works) and the item searched again at once. A failure that is not the release's fault is only reported, with what to fix: no blocklist entry and no new search when the download client's own disk is full or not writable, or when Novarr could not unpack or store the files (a full or read-only library disk, a missing unpack tool, a database error). Removing a blocklist entry searches its item again too.
- **The right library book** — a grab remembers the request, book or wanted item it was for. A downloaded ePub whose own title and author are the requested book's is added at once with the request's catalogue details and series (`NOVARR_DOWNLOADS_AUTO_APPROVE`); otherwise it waits in review as "Downloaded — check it's the right book". When the requested book is already in the library the request is closed as that book. A finished download can also be imported by hand into the request or book you pick.
- **The Downloads page** (Manage → Downloads, with a "need you" count in the nav): **Needs you** (audiobook uploads to approve, audiobooks to match, books to check, wanted titles that are not downloaded yet and wait for you to pick a result, failed this week, finished but not imported), **Queue**, **Seeding**, **History** (one row per release with its latest state; open a row for its timeline of events and their details; filter by state, kind and title), **Wanted**, **Blocklist** and **Settings** (search the wanted list by itself, grab a clear match by itself, add a matching ePub at once, Usenet or torrents first, minimum seeders, searches a day; these override the `NOVARR_DOWNLOADS_*` defaults). A finished download that was not imported has an **Import as** choice by title (the request it answers, or the book or comic series it goes to; a library with more than 300 to choose from keeps a number box under the title). On a narrow screen the tabs are one row that scrolls sideways. **Choose** on a result to pick opens that item's own search and runs it at once, so the results are there to choose from: a wanted book's review page, Audiobook inbox or Comics inbox pointed at the request, a series' *Find more issues* (unfolded). It runs once: a reload does not search again, as every search counts against the day's. A failure leaves *Failed this week* by itself once what it was for has arrived another way (a later download of it is under way or imported, its request is answered or its ePub waits to be checked, its book has an audiobook in the library's language, its comic series has no missing issue left), at every poll and whenever the page is opened; the owner can also **Dismiss** one or **Dismiss all**. Either only hides it there: it stays in the History and its release stays blocklisted.
- **Unreadable inboxes** — `inboxes:check` (every five minutes) checks that Novarr can list the comics, audiobooks and books inboxes. A network share that went stale ("Stale file handle") looks like an empty folder to the scans, so downloads would finish and never be imported without a word: instead Health and Downloads show a warning naming the folder and the reason (and "has not answered" when the check itself is stuck on the share for 2 minutes), and the owner is told once (webhook and email; not again for that folder within 24 hours) and again when it can be read. An inbox left at its default folder under `storage/app` that does not exist is simply unused, not a problem. The pages only read the last check's result, so a dead share never hangs them.
- **The inbox tidy-up** — `downloads:tidy` (nightly at 05:40) deletes what imported downloads, and failed ones whose release was at fault, left in the inboxes: Usenet leftovers at once, torrent files only once no Transmission torrent uses them any more. A download that failed on Novarr's side (a full disk, a permission, an error on the way) is kept for 30 days after the failure, so it can be imported again from Downloads. It **never touches anything a Transmission torrent uses**, in any state, the owner's own torrents included, and deletes nothing at all when Transmission is set up but cannot be asked. It also clears files put into the books inbox by hand once they have been there for 30 days (`NOVARR_BOOKS_INBOX_KEEP_DAYS`, `0` = never), `_failed` audiobook entries after 30 days and abandoned audiobook uploads.

### Requests
- **Readers request what they want to read** — books, web novels, manga and comics (Requests in the nav, books first; the picker remembers the reader's choice): search every source of that medium, request a result (with a note, or "Request it anyway" by title), or tap **Me too** on someone else's request. The owner approves or declines; the requester and everyone who tapped Me too are told (feed and email) when it is ready to read.
- **Which one exactly** — every request row (the owner’s review queue and decided list, and a reader’s My requests) has a **Details** line linking the record the request was made from, in a new tab: the Comic Vine volume, or the Open Library, Google Books, Hardcover or Apple Books page of the search result that was picked; the Audible page of an audiobook asked for from Discover; an uploaded book’s edition by the ISBN in its file; and, once it is in the library, what it became (the audiobook’s Audible page, the comic’s Comic Vine run, the book’s edition by its ISBN). The owner also sees the candidate sources’ own series pages (never one on the home network). A request with no catalogue record (typed in by title, an upload without an ISBN, a manga or web novel found only on the sites it is read from) gets a search on the fitting catalogue, last on the line and labelled **Search …** so it is not taken for the exact record.
- **Books from the catalogues or a link** — book searches ask Google Books, Open Library, Hardcover (with a token) and Apple Books (the same title by another author is another book), or take a pasted **Goodreads, Amazon, Audible, Hardcover, Google Books or Open Library** link (`BookLinkReader`: the page's structured data, Goodreads' page data, Amazon's byline and series widget; "(Series, #1)" becomes the series and its number; when Amazon refuses, the ISBN is looked up instead). Only those hosts are fetched. A result whose title only adds a series note in brackets ("Return of the Thief (Queen's Thief Book 6)": a number, the book's series, or "A Novel") is the library's "Return of the Thief", so it is marked in the library and cannot be requested again, unless its author says it is another book; "(2019)" or two different numbers stay apart.
- **Wanted books are fulfilled by an upload or a download** — a requested book waits for its ePub: the owner uploads it on the request's page (*Upload the ePub*), or the [download automation](#automated-downloads-usenet--torrents) finds it, and approving it marks the request ready.
- **Audiobooks too** — on a book result a reader ticks **Book**, **Audiobook** or both (a book already in the library or requested offers *Ask for the audiobook*); each is its own request, joined with **Me too** separately. An audiobook already in the library (by its title, or as the audiobook of the matching library book) is refused with a link to it, unless its author says it is another book (the same title by another author is not a match; an unknown author never decides). An audiobook request goes on the [wanted list](#automated-downloads-usenet--torrents) and is approved and ready in one step when its audiobook arrives: grabbed for it, dropped into the audiobooks inbox with the same title, uploaded by a reader and approved, or matched to the requested book (an audiobook found by title only, whose author contradicts the request's, fulfils nothing); the owner can also approve it with an audiobook already in the library (**Use one in the library** on the Requests page). Its readers are told once that it is ready to listen.
- **Coming soon** — a request for something that is not out yet waits under *Coming soon* (in My requests, soonest first, and below the owner's review queue), its card says *Not out yet · out 12 Mar 2027*, and nothing is searched for or downloaded before that day, not even by the owner (*Search now*, the interactive search and *Find the audiobook* are refused or hidden for it; the owner changes the day with **Release date** on the Requests page, and can still fulfil it by hand: upload the ePub, use an audiobook already in the library, drop a file into an inbox). It does not count towards a reader's pending requests until its day comes. The day comes from the catalogue result when it gives a full date; a book, audiobook or comic request without one is looked up once before its first search (automatic or the owner's) (`NOVARR_REQUESTS_RELEASE_LOOKUP_BEFORE_SEARCH`), and `requests:release-dates` (daily) looks up the rest and checks dates still ahead again weekly, as they slip. A comic made from a Comic Vine series takes its first issue's on-sale day (with a Comic Vine key), else the book catalogues' date. Novels and manga have no catalogue dates. The owner can set any pending request's day by hand on the Requests page (**Release date**: a day, *It's out*, or back to *the catalogue's date*; `PUT /api/v1/requests/{id}/release-date`), and no lookup changes a day the owner set.
- **Discover shelves for every medium** — the Requests page's shelf follows the picker: Open Library's Popular this week, Trending today and Classics (plus Trending and Popular on Hardcover with a token) for books, which can also be browsed as Fiction or Non-fiction and by genre (Fantasy, Mystery & crime, Biography & memoir, True crime… — `App\Books\BookGenres`), each with Most read, Reading now, Top rated and Recent from Open Library's search, or with a Hardcover token Trending now (the books Hardcover readers finished most this month, of that genre by its first three Hardcover genre tags, topped up from New & popular), New & popular (books of the genre from this year and last that are already out, the most read first, from Hardcover), then Open Library's Most read and Top rated. A non-fiction genre leaves out a book whose leading tags mark it as fiction (a classic novel tagged Philosophy, a thriller tagged Psychology), and each genre also answers to Hardcover's other names for it ("Business & Economics", "Biography & Autobiography"). When Hardcover can't be reached, or has no book for a genre, Open Library's chart shows in its place (`App\Books\HardcoverCharts`, rebuilt nightly by `books:charts`; the choice is kept in the page's address; in the apps from Android 1.32 and iOS 2.6), NovelPing's Popular / New for web novels, MangaDex's Popular, New & popular and Top rated for manga (none for comics). Series already in the library are left out, and page 1 of each list is kept warm (`requests:browse-warm`).
- **Categories chosen on a request** — a reader can pick the categories a requested series should go into (long-press **Add to category** while browsing, `PUT /api/v1/requests/{id}/categories`); when it becomes available it is added to them, for the requester and for each follower who chose some.
- **My requests** in compact rows filtered by state (In progress, Coming soon, Ready to read, Declined, All). `requests:availability` (every 10 minutes) marks an approved series available once it has a downloaded chapter, and tells the readers once.

### Categories, Want to read and Favourites
- **Categories (Mihon-style)** — every reader has their own categories (reading lists: up to 30, 40 characters a name, 2,000 series each), in the order they set, each one shown or hidden on Home. A series can be in several. The Library's bulk bar (long-press on touch to start selecting) has **Set categories**, **Mark as read** and **Mark as unread** for the selected series (the owner also gets Mark complete and Delete).
- **Want to read and Favourites** — two built-in categories per reader, made on first use, always listed first, never renamed or deleted and outside the 30-category cap: Want to read (newest first; web novels, manga and books alike) for what to read next, Favourites (the heart) for what you love. Both are in Library ▾ and the apps.
- **A category-first Home** — once you have a category, Home is a summary of your categories, with New chapters below. **Customise Home** switches Continue reading, Continue listening, Favourites and Want to read on or off (per browser; in the Android app under Settings › Home).
- **Home, per account** — a reader who does not use categories can take the "Create your first category" card off Home, and hide the Want to read and Favourites shelves: three switches under **Home** on the Account page (on Settings while sign-in is off). They are kept with the account, so they hold on the website and in both apps; the apps have the same under Settings › Home (**Suggest categories on Home**, and the eye beside Want to read and Favourites). The card also goes by itself once the reader has a category.

### Reading
- **A proper reading screen** — a centred 680px column set in **Literata** (19px/1.75), a minimal 52px chrome bar, a 2px amber chapter-progress rail, a "CHAPTER 12 OF 323 · 9 MIN LEFT" kicker, and a footer with prev/next blocks around a primary **"Mark read & continue"**.
- **Persisted preferences** behind one **Aa** popover: font size (15–24px), measure (56–80ch), margins, justification/hyphenation, theme (dark/sepia/light), font (Literata / sans / Georgia / Atkinson Hyperlegible), line spacing, auto-scroll and read-aloud — with optional **per-novel overrides** ("This novel only").
- **Continuous reading** — the next chapter loads inline as you approach the end (toggleable), with swipe gestures on touch and a slide-out **chapter list** with filtering.
- **Scroll or Pages** — Aa › Layout › **Reading: Scroll / Pages**. Pages is Kindle-style: tap the right third (or swipe) for the next page, the left third for the previous one, the middle for the bar; Space / Page Down / ↓ and Shift-Space / Page Up / ↑ (and ← → , j / k) turn pages, and a mouse wheel or trackpad turns one page per gesture. There are no half lines: the line cut by the bottom edge is masked and becomes the first line of the next page, going back returns to exactly the page you came from, and the page after the last one opens the next chapter (back from the first opens the previous one). Pages fit the visible screen, so on iPhone Safari a page never ends under the browser's bottom bar.
- **Taps and the bar on phones** — taps are read from the touch itself (pointer down / up: at most 10 px and 450 ms), anywhere on the screen including the margins, so a tap that stops a scroll on iPhone Safari still counts. The bar hides after 48 px of scrolling down and shows again after 24 px up, measured from the last change of direction, always shows within 80 px of the top, and stays up briefly after a tap brings it; on touch screens scrolling never brings it back (bounce and momentum made it flicker): a tap or the top of the page does. In Pages mode only taps and page turns decide.
- **Full screen on iPhone** — in Safari, Share → **Add to Home Screen**: Novarr then opens as a full-screen app with a translucent status bar and no browser bars (the page declares `apple-mobile-web-app-capable`).
- **Focus mode** — hides all chrome; tap the page to peek at the controls.
- **`/continue`** — jumps straight to your resume point (the PWA's "Continue reading" shortcut uses it).
- **Read tracking** — a chapter is marked read by itself once you have reached its end **and** it has been on screen long enough to have been read (the chapter's length at a very fast pace, between 4 and 30 seconds; time in a hidden tab does not count). Opening a chapter, or jumping to its end, does not mark it; "Mark read" and "Mark to here" (which bulk-marks earlier chapters) work at once as before. "Continue reading" resumes **mid-chapter across devices** (scroll position syncs to the server). Opening a chapter you have already read to look something up changes nothing: the next Continue still goes to the first chapter you have not read. A chapter opened at a passage (from **Highlights** or a full-text search result) is not marked read by opening it, however short it is or however near its end the passage sits: only once you have scrolled or turned a page yourself and reached its end (the website and both apps). On a series' page the chapter that Continue opens is labelled **Up next**, or **In progress** when you are part-way through it; the whole row opens the chapter, and after Mark read / Mark unread the button, the percentage (rounded to the nearest, so 2 of 3 is 67%) and the counts update without a reload. A book's sections go by their titles ("Continue: Prologue"), not by a chapter number.
- **Auto-scroll** (adjustable speed) and **read-aloud** text-to-speech with paragraph highlighting and speed control.
- **Bookmarks & highlights** — select text to save an excerpt with an optional note; browse them per novel on the **Highlights** page (`/highlights`; the old `/bookmarks` address redirects there). Single-word selections offer a **dictionary lookup**.
- **Reading and listening stats** (`/stats`, `GET /api/v1/stats`, the Android app's *Your stats* and the KOReader plugin's *My stats*; `App\Services\ReaderStats`) — over the last 30, 90 or 365 days: chapters, words and time listened (today, this week, per day; the tiles' big figures are the chosen range with the all-time figure underneath, and every duration reads "4 h 37 min"), current and best streak (a day counts with any reading or listening: part of a chapter or a re-read on any device too, and reading or listening before 4 am also keeps the day before; marking chapters read in bulk does not count), series, books and audiobooks finished, a year heatmap, daily and weekly charts, a split by medium (web novels, manga, books, audiobooks, comics), top genres, series and audiobooks, time of day, weekdays, the year in review, milestones and *Listening now* (up to three started audiobooks, where you are in each, and how long the rest takes at your speed). Reading time is estimated (250 words a minute, 5 minutes a manga chapter, 10 a comic issue); listening is measured. Chapters marked read in bulk count only in the all-time totals. The API carries each tile's range value under `range_totals` (`chapters`, `words`, `listening_seconds`, `series_finished`, `books_finished`, `audiobooks_finished`) beside the all-time value under `headline`, and `series_finished_by_medium` (`novel`, `manga`, `book`, `comic`: the parts add up to `series_finished`; audiobooks are counted apart) in both. Figures (*Listening now* included) are cached for 5 minutes (forgotten sooner when an audiobook is started, finished or marked as unread / finished, so those show at once).
- **Full-text search** across chapter content (MySQL `FULLTEXT`), paginated, scoped to one novel or the whole library, with a series section (title/author) above the chapter hits. The navbar field opens the command palette; `/search` is the full results page.

### Export
- **ePub generation** per novel (cover, table of contents, clean formatting).
- **Generated brand covers** — a novel with no artwork gets a designed 1600×2400 fallback cover (title auto-sized to length, brand mark, chapter count) rendered server-side with GD, so nothing ships with a blank cover.
- **Send to Kindle** — emails the ePub to your Kindle address (optionally auto-sent on completion).
- **OPDS catalog** at `/opds` — browse and download your generated ePubs from KOReader, Moon+ Reader, or any OPDS-capable app.

### Offline (PWA)
- **Installable** to a phone/tablet home screen (with a polite install prompt and app shortcuts); chapters you open are cached automatically.
- **Download for offline** with **range options** (next 100 unread, all unread, all, or a custom chapter range) — practical even for multi-thousand-chapter series.
- **Offline library** view and a **read-state sync queue** that replays your offline progress when you reconnect.
- See [Offline reading](#offline-reading-pwa) for details.

### Accounts & sharing
- **Optional sign-in** — off by default (everyone on your network is the owner). Turn it on and every page and API call needs an account.
- **One admin, invited readers** — the owner manages the library; readers can read everything, check a series for new chapters, download ePubs and see their own stats, and nothing else.
- **Each reader has their own progress** — read marks, reading position, highlights and stats are kept per account.
- **See what your readers read and listen to** — System → **Readers** (admin, home network only) covers every medium: web novels, books, manga and comics in chapters (issues for comics) and audiobooks in time listened. A switch at the top (All · Web novels · Books · Manga · Comics · Audiobooks) narrows the whole page to one medium. It shows who is reading or listening right now, the day's, week's and month's totals, a By medium table (today, 7 days, 30 days, all-time and active readers per medium), stacked charts of chapters and of time listened per day by reader, each account's figures with a per-medium breakdown, time listened, streak (a day with any reading or listening, part of a chapter or a re-read too) and newest activity, the most read series and most listened audiobooks, and the full history with a medium filter: reading sessions with the device and address each chapter was read from, and listening sessions (back-to-back hours of one audiobook, kept as time per hour, so without device or address). A reader's page breaks their activity down by medium too. Highlights stay private.
- **Invite by email** — type a name and an email; the person opens the link, picks a password and is signed in. The email also links to the Android app when one is published.
- **Link a Kindle with a code** — the KOReader plugin shows a 6-character code that you enter on the website; no typing passwords on an e-reader.
- **Sign-in history and alerts** — every sign-in, failed attempt and account change is logged (Settings → Users → Sign-in history); each reader sees their own recent sign-ins and signed-in browsers (each one can be signed out on its own), and gets an email when their account is signed in to from a new device.
- **A second step on the public address** — after the password, a passkey, a code from an authenticator app, an emailed code or a recovery code; "Sign in with a passkey" does it in one step. The home network keeps the password alone.
- **Catalogue passwords** — e-reader apps browse OPDS with a generated password of their own, never the account password, on the public address.
- **A daily summary for each reader** — new chapters and completed series across the library, emailed once a day; each reader can turn it off.
- **Reader requests** — readers search every source for a book, web novel, manga or comic and request it (or tap **Me too** on someone else's request); the owner approves or declines. The Requests page also has a Discover shelf for each medium (for manga: MangaDex's Popular, New & popular (most followed of the last 30 days) and Top rated lists, ten pages each), with the series already in the library left out. A manga request made from the shelf then looks the title up on every other manga source for its shortlist. See [Requests](#requests).
- See [Accounts and sign-in](#accounts-and-sign-in).

### Apps & API
- **JSON API** at `/api/v1` — library, chapters, reading progress, Discover, adding novels, on-demand checks for new chapters and ePub builds, categories, stats, requests, audiobooks (streaming, progress, bookmarks, chunked uploads), book uploads and Send to Kindle. See [Apps and JSON API](#apps-and-json-api).
- **iPhone / iPad app** (`ios/`, 2.0) — a native SwiftUI app with the Android app's features: category-first Home, Library tabs (Web Novels · Manga · Comics · Books) with categories and multi-select, the text reader (scroll or pages), the page reader for manga and comics, offline downloads, audiobooks (Listen tab, full player, background and Lock Screen controls, offline, uploads), requests in every medium, stats, Send to Kindle and opening ePubs into Novarr from Files. No CarPlay (needs Apple's entitlement) and no in-app updater; see [iPhone / iPad app](#iphone--ipad-app-ios).
- **Android app** (`android/`, currently **1.49**, build 50) — a native Compose reader for web novels, manga, books and comics (left to right in the page reader), with an **audiobook player** (background playback, lock-screen and headset controls, sleep timer, speed, skip silence, bookmarks, offline downloads) that also plays in the car through **Android Auto** ("play <title> on Novarr" by voice too), categories with long-press multi-select (add to categories, mark read / unread), a category-first Home, Want to read and Favourites, *Your stats*, requests with Discover shelves (hold to request into a category; books by Fiction, Non-fiction and genre), Send to my Kindle / email, **Share to Novarr** for ePubs (and audio files, as an audiobook upload that resumes in the background), offline downloads and the shared reading position. It checks the server for new versions and its update prompt shows the release notes. Built with AGP 9 (Gradle 9.9), compileSdk 37.2, targetSdk 36, minSdk 26. The server hands the APK out at `/app/android`.
- **KOReader plugin** (`koreader/`, currently **1.17.0**) — read on a Kindle or any KOReader device straight from the server: web novels, books (with their series and the original ePub), every book series by author and each author's page with what the library lacks, manga and comics as CBZ, Want to read, Favourites and your lists, requests, the new-chapters feed and *My stats*, a cover-shelf home, chapters joined into groups so chapter changes are plain page turns, 100 chapters saved ahead with Wi-Fi switched off in between, Novarr first in KOReader's menu, a quick menu while reading (tap the top of the page or hold the status bar; with *Latest chapter*), a corner tap for the chapter list and a two-finger tap for home, reading info at the bottom or the top of the page, Discover and "check for new chapters" on the device, reading stats, a second server address for away from home, and plugin updates over Wi-Fi.

### Operations
- **Settings UI** — FlareSolverr URL, notification webhook, Kindle email, scrape delays, summary-email time, minimum chapter words, chapters per novel per run, run-time bound, NovelUpdates match threshold and snapshot retention — each with its default and effective value, plus one-click **test** buttons. The Tailscale **Funnel** switch is red, asks before enabling, and shows an app-wide banner while on.
- **System health** — scheduler heartbeat, queue status, FlareSolverr reachability, a warning for each download inbox Novarr cannot read (`inboxes:check`), failed-job inspection/retry/cleanup, and the **Needs attention** panel with Snooze (7 days) / Wake. **Activity** lists missing chapters and recent downloads; the home status strip links to both.
- **Log viewer** — live tail, download, clear, delete; logs rotate daily with 14-day retention.
- **Command runner** — execute whitelisted Artisan commands from the web UI with async job-status polling; a **persistent queue worker** picks jobs up instantly.
- **Daily email** — one message a day covering everything since the last one was sent (not a fixed 24 hours): where you left off with a Resume link, five figures (chapters downloaded, novels updated, queued, completed, needing attention), one row per novel with the chapter range and a Read link (capped at 25, with the remainder counted), newly completed novels, and an attention list that is only repeated when it changes. Plain-text alternative included; nothing is sent when there is nothing to say.
- **Stalled-source alert** — an hourly check posts to the notification webhook when a source has stopped delivering chapters (once per new set of stalled sources), without waiting for the daily email (`novel:email-summary --stalled-only`; it sends no email).
- **Storage** (System → Storage, `storage:measure` daily at 05:10) — where the disk goes: web novels, manga, books, comics and audiobooks (with MB per listening hour), audiobook uploads waiting, the download inboxes, covers, ePubs, backups, logs and the database, per series too; a volume with less than 10% free (`NOVARR_STORAGE_LOW_FREE_PERCENT`) shows a warning and the owner is told (not again within 24 hours, then once a week while it stays low, and again at once when it falls under `NOVARR_STORAGE_CRITICAL_FREE_PERCENT`, 3%). **Manga pages** counts only the series folders on the manga disk (`NOVARR_MANGA_PATH/{series id}/…`) and its download scratch (`.tmp`); anything else at the top of that disk (backups, a database's directory, the book and audiobook libraries) is named under the row ("Also on this disk, not counted here"), not counted again. Leftovers there are measured too: folders of series or chapters with no row at all (series and chapters in the Trash are not leftovers: they can be restored) and downloads that never finished (scratch older than a day); when there are some, **Clean up** (asks first) runs `storage:prune-leftovers` and measures again. It never runs on a schedule.
- **Trash** (System → Trash, owner) — deleted series with when they were deleted, their chapters and the space they still hold. **Restore** puts a series back with the chapters deleted with it (refused when the same source has been added again since); **Delete permanently** removes its chapters, texts, pages, cover, ePub, highlights and reading history for good (a background job; its audiobooks stay). Nothing leaves the Trash by itself unless `NOVARR_TRASH_PURGE_DAYS` is above 0: then `novel:purge-deleted` (daily at 04:50) removes series deleted longer ago than that.
- **Source health** (System → Sources) — each source's chapter downloads, chapter-list walks and searches counted per hour and judged over 24 hours (Failing under 50% ok, Degraded under 85%, from 20 attempts; rate limits alone never make a source Failing). The page shows one state per source: Failing, Rate limited (its latest failure was a rate limit, or rate limits are most of its failures), Paused (Novarr is backing off from it until the time shown), Degraded, Healthy or No recent activity; the ones that need attention come first with their last error on a line of its own, and the healthy ones are folded into one group. `sources:health-check` tells the owner (webhook and email) when one turns Failing, at most once a day (`NOVARR_SOURCE_HEALTH_*`). A chapter download counts against the site its own URL is on: after a series moves to another source, the chapters the new one does not list keep their old URLs and count against the old site, not the new one.
- **One email design** — every mail Novarr sends (daily summary, invites, sign-in codes and new sign-in alerts, request mails, the books-inbox reply, audiobook upload decisions, Send to Kindle, owner alerts, the test mail and the Android release email) uses one shared layout (`resources/views/emails/layout` and `layout_text`, with heading, card, list, facts, quote, button and code components; colours and fonts from `App\Mail\MailTheme`), table-based with a plain-text part.
- **New Android versions are announced by email** — `make release-android` builds the signed APK, puts the release notes of its `## <version> (<build>)` section of `android/CHANGELOG.md` into the APK's `novarr.apk.json` (`scripts/android-release-json.php`; it refuses to release while the section is missing or says "Notes to come"), keeps the published APK as `novarr-<version>.apk.bak`, copies both to the server, then runs `php artisan app:announce-android` there: the owner and every reader who uses the Android app (an active account with an app token, seen on Android) get "Novarr 1.20 is out" with the notes and a download button, once per build (`--dry-run` lists them, `--force` sends again), each with a link to stop app update emails. A note that starts with `Owner:` is only in the owner's email; when a version has no other notes, the readers are not emailed. `NO_ANNOUNCE=1` skips the email; `make announce-android` sends it later. The same notes appear in the app's update prompt and on `/app/android/whats-new`.
- **Fast by design** — chapter body text lives in its own `chapter_texts` table so the hot `novel_chapters` table stays small; dashboard panels are pre-warmed by the scheduler.

---

## How it works

```
                 ┌──────────────┐     background jobs (web UI)
                 │   Scheduler  │ ───────────────────────────┐
                 └──────┬───────┘                            │
        novel:toc (daily + hourly priority)                  ▼
        novel:chapter (5 min, lanes)              persistent queue worker
                 │                                 (+ cron fallback drain)
                 ▼                                            │
        ┌──────────────────┐   Fetcher (FlareSolverr   ┌──────────────┐
        │  Source adapter  │ ◄──── / plain HTTP) ────► │ novelping /  │
        │ (TOC + selectors)│                           │ empirenovel /│
        └────────┬─────────┘                           │ novelfull    │
                 │  ContentExtractor + ChapterLabelParser └──────────────┘
                 │  (cleaned chapters, structured numbers; failure snapshots)
                 ▼
          ┌─────────────┐   metadata    ┌──────────────┐
          │  MySQL DB   │ ◄──────────── │ NovelUpdates │
          └──────┬──────┘               └──────────────┘
                 │
                 ▼
   Web UI (Blade + Turbo) ── Reader · Search · ePub · Kindle · PWA offline
   JSON API (/api/v1)     ── Android app · iPhone/iPad app · KOReader plugin
```

- **Scraping is abstracted behind source adapters** (`app/Sources`). A `SourceResolver` picks the right adapter for a novel's URL; each adapter knows how to fetch that site's table of contents and metadata and declares where chapter text lives. `app/Scraping` holds the shared machinery: `Fetcher` (the only place that touches the network; fakeable in tests), `ContentExtractor` (per-source selectors, then a density scorer), `ChapterLabelParser` (volume / number / part / title / sort key from a label), `NovelUpdatesMatcher` (identity scoring) and `FailureSnapshot`.
- **Background work runs through the database queue.** Commands triggered from the web UI are dispatched as jobs and drained every minute by the scheduler's `queue:work --stop-when-empty` (this is how the Docker stacks run); on bare metal a persistent `queue:work` systemd unit picks them up instantly, with the scheduled drain as a fallback. The scheduler also runs the recurring TOC/chapter/verify/email tasks.
- **Chapter body text is stored separately** (`chapter_texts`, one row per downloaded chapter with a `FULLTEXT` index). The main `novel_chapters` table holds only metadata, keeping every list/stat query and schema change fast. On the `NovelChapter` model, `description` remains a virtual attribute backed by that table.
- **Settings are DB-backed** (`app_settings` table) with an `.env` fallback, so most operational config is editable from the Settings page without redeploying. (Runtime code reads env only via `config/` — the app is safe to run with `config:cache`/`route:cache`/`view:cache`.)

---

## Supported sources

| Adapter | Site | Notes |
|---|---|---|
| `EmpireNovelSource` | `empirenovel.com` | Paginated TOC via FlareSolverr + cookie reuse |
| `NovelFullSource` | `novelfull.com` | AJAX chapter-list endpoint |
| `NovelFireSource` | `novelfire.net` | Plain HTTP (FlareSolverr only if refused). TOC from `/book/{slug}/chapters?page=N&sort_by=desc`, 100 rows a page, with the incremental early stop; chapters fetched plain, retried when the site diverts a request to its partner site. Metadata from the book page, NovelUpdates fills gaps. Discover: search only |
| `RoyalRoadSource` | `www.royalroad.com` | Whole TOC from the fiction page's `window.chapters` JSON (table as fallback), one request; `chapter` = position in the site's list (titles are free text). Identity is the fiction id. Metadata from the fiction page only (no NovelUpdates). Hidden anti-piracy lines stripped via `PageNoiseSelectors`. Discover: search only |
| `NovelArrowSource` | NovelPing — `novelping.com` (formerly `novelarrow.com`, which now redirects there; both hosts are recognised) — and the **default** fallback | JSON api-web chapter list or page parse; browse/search results also carry a synopsis. Every outgoing URL (API, chapter pages, `images.{host}` covers) is built on `NOVARR_NOVELARROW_HOST` (config `novarr.novelarrow_host`, default `novelping.com`); migration `2026_10_04_000001` rewrote stored novelarrow URLs |
| `SuwayomiSource` | Manga through your own [Suwayomi-Server](https://github.com/Suwayomi/Suwayomi-Server) (off until `NOVARR_SUWAYOMI_URL` is set) | Local GraphQL API, no account; see [Suwayomi (manga)](#suwayomi-manga) |

Metadata for all sources is enriched from **NovelUpdates** (description, genres, cover, completion status), with the source's own page as a fallback.

### Suwayomi (manga)

When a manga or comic chapter moves to a new address at its source, Novarr keeps the old pages readable until the new ones have fully downloaded. Issues imported from files, and chapters filled from another source, are never re-downloaded or removed because of a change in the source's chapter list.

`SuwayomiSource` downloads manga through a Suwayomi-Server you run yourself: Suwayomi runs the Tachiyomi/Mihon extensions and fetches from the sites, Novarr only talks to its local API (`POST {url}/api/graphql`, page images from `{url}/api/v1/…`). A series is added by its Suwayomi web-UI URL, `{url}/manga/{id}` (Discover builds it for you); the manga does not have to be in Suwayomi's library.

| Variable | Meaning | Default |
|---|---|---|
| `NOVARR_SUWAYOMI_URL` | Base URL of the server, e.g. `http://192.168.1.37:4567`. Empty = the source is off: it claims no URL, lists nothing on Discover and never makes a request | empty |
| `NOVARR_SUWAYOMI_LANGUAGES` | Comma list of Suwayomi source languages offered on Discover | `en` |
| `NOVARR_SUWAYOMI_EXCLUDE_SOURCES` | Comma list of Suwayomi source names left off Discover (case-insensitive) — Novarr has its own MangaDex source | `MangaDex,Local source` |
| `NOVARR_SUWAYOMI_COMIC_SOURCES` | Comma list of Suwayomi source names whose series are comics, in preference order (see [Comics & graphic novels](#comics--graphic-novels)); `NOVARR_SUWAYOMI_COMIC_AUTO_ADD=false` stops a comic request's clear match being added without the owner | `ReadComicsOnline.lol,Read Comics Online,ZipComic,XOXO Comics,ComicHubFree,Digital Comic Museum` |

Optional: `NOVARR_SUWAYOMI_TIMEOUT` (seconds per API call, default `90` — a chapter list makes Suwayomi fetch from the site and can take a minute). On Discover every remaining Suwayomi source is its own entry ("Suwayomi · MangaPill", key `suwayomi:{source id}`) with Search and Popular; covers are served through Novarr (`/discover/cover`), so the browser never needs to reach the server. All Suwayomi series share the server's host, so the sweep's per-host pace and cooldowns apply to them together.

**Chapters a manga's source keeps failing on** are downloaded from the same series on another installed source (`manga:fill-missing`, hourly; `NOVARR_MANGA_FALLBACK_ENABLED=false` turns it off). Every installed manga source is searched over a search cycle, a few per run (not only the reader search's first `NOVARR_REQUESTS_MAX_SOURCES_PER_SEARCH`). Of a mirror family (`NOVARR_REQUESTS_SOURCE_FAMILIES`, e.g. Mangakakalot / Manganato / Mangabat) only the best-placed member is searched, but when it has no such series the other members are tried in turn and the first that has it stands in. Comics are filled the same way from the Suwayomi comic sources, the run told apart by the years in the site's title. The series is matched by exact title and the chapter by number; a chapter much shorter than the series' usual length is refused unless two sources list the same page count for it (a short extra). A chapter no source can provide (none lists its number, or none could deliver it) is set aside until the next weekly search: nothing retries it meanwhile, the series is no longer counted as failing, and it shows as **Unavailable** on the series page and under *Not available on the source* on the Health page. A comic's set-aside issues are then looked for on Usenet & torrents (`comics:fill-missing`, see [Comics](#comics--graphic-novels)). `php artisan manga:fill-missing --novel=<id> --refresh` searches the other sources again now; `--dry-run` only lists what it would do.

**A series whose address died** is moved to the address it has now (`manga:rehome`, hourly; `NOVARR_MANGA_REHOME_ENABLED=false` turns it off). A site that changes its series addresses (MangaFire did) leaves the old one answering no chapters: when a manga's or comic's chapter list has come back empty `NOVARR_MANGA_REHOME_AFTER_TOC_FAILURES` runs in a row (default `2`; a shrinking or partly read list is not a dead address), the series is looked up again, on its own source first (a new address on the same site), then on the other installed sources in the gap filler's order. A match is taken only when its chapter list carries the series' chapters: at least 95% of its numbered chapters and up to its last one. Its title must match exactly (as the gap filler matches: the Novarr name, the alternative titles, the title the dead address still reports, reader requests' titles; colored editions and a comic's run years kept apart), or, on the series' own site only, a series of 30+ chapters may be matched by its chapter list alone (98% of ours, and ours at least 80% of its list) when exactly one search hit there has it — that finds a series the site renamed ("JoJo no Kimyou na Bouken Part 5: Ougon no Kaze"). At most five chapter lists are fetched per series per run on its own site, and at most five more across all the other sources together. The move points the series at the new address (the old one is kept and named on the series page: "Moved from MangaFire to MangaFire (new address) on 30 Nov 2026"), matches its chapters to the new list by number and adds the new ones; a downloaded chapter is never reset, its pages never removed and nothing is downloaded again. When nothing is found, the series' *Needs attention* row says so ("Not found at a new address on MangaFire or on 7 other sources. Novarr looks again on 7 Dec 2026.") and it is looked up again after `NOVARR_MANGA_REHOME_SEARCH_DAYS` (default `7`). Text novels and books are never moved. `php artisan manga:rehome --novel=<id>` looks one series up now; `--source="Weeb Central"` with it looks only on that installed source (its name or its key), by the same rules, and a look that finds nothing there is not remembered; `--dry-run` only says what it would move where.

### Adding a source

A source is one adapter class plus one config entry; the resolver, the TOC and chapter generators and the Discover page all read the registry, so no other file needs editing.

1. **Write an adapter** in `app/Sources` extending `App\Sources\AbstractSource`. Implement `name()`, `tableOfContents(Novel)` (TOC rows from `generateTocChapterInfo($label, $url)`; the caller runs `finalizeTocResult()`) and `metadata(Novel)` (`description`, `author`, `no_of_chapters`, `image`, `genres`, `cover_candidates`). Override `hosts()` so the default `matches()` / `matchesUrl()` recognise your URLs (a URL containing one of the hosts). Optional overrides, all with defaults in `AbstractSource`:
   - `contentSelectors()`, `removeSelectors()`, `supportsMultiPage()` — chapter-extraction hints (where the body is, what to strip, a "next part" link selector or `null`).
   - `chapterContent($url, &$failure)` — an API fast path for chapter text. Return `null` for "no fast path for this URL" (the default: the page is fetched and extracted), or the paragraphs (`[]` plus a `$failure` reason when the API gave nothing; `'rate_limited'` stops the fetch, anything else falls back to the page). `chapterGenerator()` asks the source that claims the chapter URL first, then every other registered source in registry order.
   - `siteMetadata(Novel)` + a `METADATA_PRECEDENCE` constant to merge your site's metadata with NovelUpdates' (`novelUpdatesMetadata()`) through `App\Sources\MetadataMerger::merge()` — the precedence keys are documented on that class; the three built-in adapters are worked examples.
   - Discover: `discoverLists()` (any of `search`, `popular`, `completed`, and `trending` / `top`, which the Requests page's Discover shelf offers to readers; the default `[]` keeps the source off the Discover page), `discover($type, $query)` (result items, or `null` when the site can't be reached), `discoverLabel()`, `discoverHost()`, and `librarySlug()` for "In library" matching by slug. Sources with browse lists are listed first, then search-only ones.
2. **Register it** in `config/novarr.php` under `sources` (key => class). Order matters: the first adapter whose `matches()` accepts a novel wins, and `NovelArrowSource` accepts everything, so it stays **last** as the catch-all. The key is the source's `?source=` id on the Discover page.
3. **Add fixtures and a golden test**: save real pages under `tests/fixtures/{yoursource}/` and add a `tests/Feature/Golden{YourSource}Test.php` extending `GoldenTestCase`, which serves them through `Tests\Support\FakeFetcher` (any un-faked URL fails the test). All network access must go through `App\Scraping\Fetcher` (`html()` via FlareSolverr, `sessionPage()`, `page()`, `plain()`, `json()`) for that to work. Refresh expectations with `GOLDEN_UPDATE=1 php artisan test --filter Golden` and review the diff.

```php
namespace App\Sources;

use App\Novel;
use App\Scraping\Fetcher;
use Symfony\Component\DomCrawler\Crawler;

class ExampleSource extends AbstractSource
{
    public function name(): string { return 'example'; }

    public function hosts(): array { return ['example-novels.com']; }

    public function tableOfContents(Novel $novel): array
    {
        $html = app(Fetcher::class)->html($novel->translator_url);
        $rows = [];
        if ($html !== null) {
            (new Crawler($html))->filter('.chapter-list a')->each(function (Crawler $a) use (&$rows) {
                $rows[] = generateTocChapterInfo($a->text(), $a->attr('href'));
            });
        }

        return $rows;
    }

    public function metadata(Novel $novel): array
    {
        // NovelUpdates only; see MetadataMerger to merge your own page in.
        $metadata = $this->novelUpdatesMetadata($novel);
        $metadata['cover_candidates'] = array_values(array_filter([$metadata['image'] ?? null]));

        return $metadata;
    }

    public function contentSelectors(): array
    {
        return ['#chapter-body', ...self::GENERIC_CONTENT_SELECTORS];
    }
}
```

```php
// config/novarr.php
'sources' => [
    'empirenovel' => \App\Sources\EmpireNovelSource::class,
    'novelfull' => \App\Sources\NovelFullSource::class,
    'example' => \App\Sources\ExampleSource::class,
    'novelarrow' => \App\Sources\NovelArrowSource::class, // catch-all, keep last
],
```

`tests/Feature/NewSourceDryRunTest.php` registers a fourth adapter through config alone and checks the resolver, TOC generator, chapter fast path and Discover pick it up.

**Install-specific ids.** A few database ids from the original install are config, not code (defaults = the original install; override with comma-separated env lists, empty = none): `alternative_url_group_ids` (`NOVARR_ALTERNATIVE_URL_GROUP_IDS`, `1,3,6`: groups whose novels' `alternative_url` builds chapter URLs), `dotted_chapter_url_novel_ids` (`NOVARR_DOTTED_CHAPTER_URL_NOVEL_IDS`, `72`: novels whose `alternative_url` chapter number is written `12-5` instead of floored), `novelarrow_api_group_ids` (`NOVARR_NOVELARROW_API_GROUP_IDS`, `1`: groups whose NovelPing TOC comes from the JSON API) and `webnovel_unique_id_group_ids` (`NOVARR_WEBNOVEL_UNIQUE_ID_GROUP_IDS`, `6`: webnovel groups whose TOC entries get a `unique_id` from the URL).

---

## Requirements

> Using the [one-command Docker install](#quick-install-one-command)? **Skip this section** — that stack bundles MySQL, Redis, **and FlareSolverr**, so the only host requirement is Docker. The list below is for a manual / bare-metal install.

- **PHP 8.3, 8.4 or 8.5** (the Docker image runs 8.5 and the suite is tested on 8.3 and 8.5; PHP 8.6 needs Laravel 13 and is not supported yet)
- **MySQL 8.4 (8.0 still works) or MariaDB 10.6+** (chapter full-text search uses `FULLTEXT` indexes)
- **Composer** and **Node.js 22.12 or newer + Yarn** (Vite 8 needs Node 20.19+ or 22.12+)
- **A running [FlareSolverr](https://github.com/FlareSolverr/FlareSolverr) instance** (for Cloudflare-protected sites) — *bundled automatically in the one-click stack; only a separate requirement here*
- **Cron** (to drive the scheduler)
- Optional: **Resend** account (or any SMTP server) for summary/Kindle emails; **Redis** for cache/session
- Optional, per feature: **ffmpeg** (`ffprobe`) for audiobooks; **unrar**, **unar** or **7z** and **pdftoppm** (poppler-utils) for CBR / CB7 and PDF comics (unar or 7z also unpack RAR / 7z-packed ebook downloads; zip needs nothing); [Prowlarr](https://prowlarr.com/) with **NZBGet** and/or **Transmission** for automated downloads; a Calibre-Web for the Calibre import and sync

---

## Installation

Bare-metal / manual install:

```bash
# 1. Clone & install dependencies
git clone <repo> novarr && cd novarr
composer install
yarn install

# 2. Environment
cp .env.example .env
php artisan key:generate
#   → edit .env (DB credentials, APP_URL, FlareSolverr URL, mail — see Configuration)

# 3. Database
php artisan migrate
php artisan storage:link        # serve covers from storage/app/public

# 4. Build front-end assets
yarn build

# 5. Wire up the scheduler (see Scheduler & queue)
#    * * * * * cd /path/to/novarr && php artisan schedule:run >> /dev/null 2>&1
```

**Production tips:** enable OPcache in php.ini, run the persistent queue worker (see [Scheduler & queue](#scheduler--queue)), and cache the framework on every deploy:

```bash
php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan queue:restart
```

Then visit `APP_URL`. Add your first series from **Manage → Add a series**, or via the CLI:

```bash
php artisan novel:create "Beyond the Timescape" "https://novelfull.com/outside-of-time.html"
```

---

## Configuration

Most operational settings are editable from the **Settings** page (stored in `app_settings`); they fall back to the corresponding `.env` value when unset.

### Key `.env` variables

| Variable | Purpose | Default |
|---|---|---|
| `APP_NAME` | Display name | `Novarr` |
| `APP_URL` | Public URL (set to your **HTTPS** origin — required for the PWA) | — |
| `APP_TIMEZONE` | Schedule/timestamp timezone | `UTC` |
| `DB_CONNECTION` / `DB_*` | MySQL connection | `mysql` |
| `CACHE_STORE` | Cache driver | `redis` (or `file`/`database`) |
| `SESSION_DRIVER` | Session driver | `redis` (or `file`) |
| `QUEUE_CONNECTION` | Queue driver — keep as `database` | `database` |
| `MAIL_MAILER` | `resend`, `smtp`, or `failover` | `resend` |
| `RESEND_KEY` | Resend API key (if using Resend) | — |
| `MAIL_FROM_ADDRESS` | Sender address | — |
| `FLARESOLVERR_URL` | FlareSolverr endpoint | `http://192.168.1.41:8191/v1` |
| `KINDLE_EMAIL` | Send-to-Kindle recipient | — |
| `NOTIFICATION_WEBHOOK_URL` | Discord/ntfy webhook for scraping alerts | — |
| `NOVARR_SNAPSHOTS_ENABLED` / `_KEEP` / `_DAYS` | Failure-snapshot retention defaults (overridable in Settings) | `true` / `5` / `14` |
| `NOVARR_TLS_VERIFY` | TLS verification for every scraper/FlareSolverr request (keep on) | `true` |
| `NOVARR_NOVELARROW_HOST` | Canonical host for the NovelPing (ex-novelarrow) source; API, chapter and cover URLs are built on it | `novelping.com` |
| `NOVARR_SUWAYOMI_URL` / `_LANGUAGES` / `_EXCLUDE_SOURCES` | Manga through your own Suwayomi-Server (see [Suwayomi (manga)](#suwayomi-manga)); empty URL = off | — / `en` / `MangaDex,Local source` |
| `NOVARR_MANGA_FALLBACK_ENABLED` / `_AFTER_ATTEMPTS` / `_SEARCH_DAYS` | Download manga chapters the series' own source keeps failing on from another source (`false` = off), after how many failed attempts, and how many days pass before the other sources are searched again (chapters no source has are set aside until then) | `true` / `3` / `7` |
| `NOVARR_MANGA_FALLBACK_MAX_SOURCES` / `_CHAPTERS_PER_RUN` / `_MAX_MINUTES` | Limits on one fallback run: other sources searched per series, chapters downloaded per series, and minutes before it stops starting new work | `8` / `30` / `20` |
| `NOVARR_REQUESTS_BROWSE` / `_BROWSE_CACHE_MINUTES` | The Requests page's Discover manga shelf (`false` = off), and how long each page of its lists is kept | `true` / `360` |
| `NOVARR_REQUESTS` / `NOVARR_REQUESTS_MAX_PENDING_PER_READER` | Reader requests on or off, and how many pending requests a reader may have by default (requests under *Coming soon* do not count until their day; the owner is not limited; **Settings → Requests → Pending requests per reader** overrides it, 0 = no limit); the search's other tunables (`NOVARR_REQUESTS_SEARCH_*`, `_SOURCE_ORDER`, `_MAX_CANDIDATES`, …) are described in `config/novarr.php` › `requests` | `true` / `5` |
| `NOVARR_SOURCE_HEALTH_MIN_ATTEMPTS` / `_FAILING_BELOW` / `_DEGRADED_BELOW` / `_ALERT_REPEAT_HOURS` / `_RETENTION_DAYS` | Source health: attempts before a source is judged, the success shares under which it is Failing / Degraded, hours between alerts, days of counters kept | `20` / `0.5` / `0.85` / `24` / `90` |
| `NOVARR_PUBLIC_PROXIES` | LAN addresses of the tunnel connector(s): requests straight from them count as the public address whatever hostname they carry | — |
| `NOVARR_BOOKS_MAX_UPLOAD_MB` | Largest ePub a reader can upload (PHP's `upload_max_filesize` / `post_max_size` and nginx's `client_max_body_size` must allow it) | `50` |
| `NOVARR_BOOKS_MAX_TEXT_MB` / `_MAX_DOCUMENTS` | Most text an ePub may unpack to, and most reading documents in it; a bigger one is refused | `128` / `10000` |
| `NOVARR_BOOKS_LOOKUP` / `NOVARR_GOOGLE_BOOKS_KEY` / `NOVARR_BOOKS_LOOKUP_TIMEOUT` | Book matches from Google Books and Open Library (`false` = the ePub's own details only), an optional Google Books key, seconds per lookup | `true` / — / `15` |
| `NOVARR_BOOKS_PATH` | Where uploaded ePubs are kept (inside `storage/app` by default, so the daily backup includes them) | `storage/app/books` |
| `NOVARR_BOOKS_CALIBRE_PATH` | Where the originals of books imported from Calibre are kept; put it outside `storage/app` (a big disk) to keep them out of the backups, as Calibre holds them | with the uploads |
| `NOVARR_CALIBRE_WEB_URL` / `_USERNAME` / `_PASSWORD` | Your Calibre-Web (its OPDS feed) and a read-only account with download permission; empty URL = off | — |
| `NOVARR_CALIBRE_WEB_LANGUAGES` / `_SYNC` | Calibre language codes listed and imported (books with no language are included; empty = all), and the hourly import of new Calibre books | `eng` / `true` |
| `NOVARR_BOOKS_MAX_FILES_PER_UPLOAD` / `_MAX_BATCH_MB` / `_MAX_PENDING_UPLOADS` | ePubs in one upload, total size of one upload, uploads one reader may have waiting | `20` / `48` / `50` |
| `NOVARR_BOOK_SOURCES` | Catalogues asked for book matches: any of `google`, `openlibrary`, `hardcover`, `itunes` (Apple Books) | all four |
| `NOVARR_HARDCOVER_TOKEN` / `_INTERVAL_MS` / `_SERIES_LIMIT` | Hardcover's API token (hardcover.app → Settings → API; empty = Hardcover off: no Hardcover matches, series or genre charts), the pause between its calls, books asked per `books:series --hardcover` run | — / `1000` / `150` |
| `NOVARR_BOOKS_AUTHOR_CATALOGUE` | Store the series Hardcover lists for each of the library's authors, asked nightly (needs the Hardcover token); `false` = off | `true` |
| `NOVARR_ITUNES_COUNTRY` | Apple Books store searched | `us` |
| `NOVARR_CATALOGUE_TIMEOUT` / `_CACHE_HOURS` | Seconds per Hardcover / Apple Books / Audible / Audnexus request, and hours an answer is kept | `8` / `24` |
| `NOVARR_BOOKS_INBOX_ADDRESS` / `NOVARR_BOOKS_INBOX_SECRET` | The books-by-email address, and the secret the Cloudflare Email Worker sends (at least 32 characters); either empty = off | — |
| `NOVARR_BOOKS_INBOX_REQUIRE_AUTH` | Only take books by email whose From address passed Cloudflare's DMARC check | `false` |
| `NOVARR_BOOKS_INBOX` | Where book downloads finish (NZBGet's `Novarr-Books` category, Transmission's books folder), as Novarr sees it | `storage/app/books-inbox` |
| `NOVARR_BOOKS_INBOX_KEEP_DAYS` | Days a file put into that folder by hand is kept, from when it arrived, before the nightly tidy-up deletes it; `0` = never | `30` |
| `NOVARR_BOOKS_WEBNOVEL_CHECK_DELAY` / `_MAX_FAILURES` / `_ROYALROAD` | `books:webnovel-check`: seconds between NovelUpdates lookups, failures in a row that end a run, the Royal Road search | `3` / `5` / `true` |
| `NOVARR_BOOKS_WEB_FICTION_HOSTS` | More web-fiction hosts (comma list) whose ePubs move to Web Novels, on top of the built-in list | — |
| `NOVARR_CALIBRE_WEB_PUSH` / `_TIMEOUT` | Send books added or edited in Novarr to Calibre-Web (needs Upload and Edit rights), and seconds per Calibre-Web request | `true` / `30` |
| `NOVARR_AUDIOBOOKS_INBOX` / `NOVARR_AUDIOBOOKS_PATH` | The audiobooks drop-in folder, and the audiobook library (put it on a big disk) | `storage/app/audiobooks-inbox` / `storage/app/audiobooks` |
| `NOVARR_FFPROBE` / `NOVARR_FFMPEG` | The binaries that read audiobooks | `ffprobe` / `ffmpeg` |
| `NOVARR_AUDIOBOOKS_SETTLE_SECONDS` / `_PROBE_TIMEOUT` | Seconds an inbox entry must stay unchanged before it is imported, and seconds per ffprobe / ffmpeg call | `120` / `120` |
| `NOVARR_AUDIOBOOK_SOURCES` / `NOVARR_AUDIBLE_REGION` | Audiobook metadata (`audible` = Audible + Audnexus, `itunes` = Apple Books cover; empty = off), and Audible's store (`us`, `uk`, `au`, `de`, …) | `audible,itunes` / `us` |
| `NOVARR_AUDIBLE_FALLBACK_REGIONS` | The other Audible stores asked, in order, when the home store knows the book but not the files' recording (comma list of stores; the home store is left out; empty = off) | `uk,au` |
| `NOVARR_AUDIOBOOK_REQUIRE_EXISTING` | An audiobook can be requested or wanted only when one of those Audible stores lists it (allowed when Audible cannot be asked, or is not one of the sources); `false` = any title | `true` |
| `NOVARR_AUDIOBOOK_UPLOADS` | Readers' audiobook uploads on or off | `true` |
| `NOVARR_AUDIOBOOK_UPLOAD_MAX_FILE_MB` / `_MAX_TOTAL_MB` / `_MAX_FILES` / `_MAX_PENDING` | Upload limits: per file, per upload, files per upload, uploads one reader may have waiting | `3072` / `10240` / `200` / `5` |
| `NOVARR_AUDIOBOOK_UPLOAD_CHUNK_MB` / `_MIN_FREE_GB` / `_INLINE_MB` / `_ABANDONED_HOURS` | Chunk size (must fit nginx's and the tunnel's request limits), free space kept on the drive, uploads checked during the request (larger ones by a queued job), hours before an upload with no new chunk is removed | `8` / `5` / `256` / `48` |
| `NOVARR_COMICS_INBOX` | The comics drop-in folder (also where comic downloads finish) | `storage/app/comics-inbox` |
| `NOVARR_UNRAR` / `NOVARR_UNAR` / `NOVARR_7Z` / `NOVARR_PDFTOPPM` | Binaries for CBR / CB7 and PDF comics (CBZ and CBT need none), and for RAR / 7z-packed ebook downloads | `unrar` / `unar` / `7z` / `pdftoppm` |
| `NOVARR_COMICS_SETTLE_SECONDS` / `_PDF_DPI` / `_EXTRACT_TIMEOUT` / `_MAX_PAGE_MB` | Seconds unchanged before import, PDF page resolution, seconds per unpack, largest page image | `120` / `150` / `600` / `60` |
| `NOVARR_COMICS_FILL_FROM_DOWNLOADS` | Look for comic issues no comic site has on Usenet & torrents (`comics:fill-missing`); needs Prowlarr and a download client | `true` |
| `NOVARR_COMICS_FILL_MAX_GRABS` / `_SERIES_PER_RUN` / `_BACKOFF_HOURS` | Single-issue grabs per series per run, series searched per run, hours before a series is searched again (the last repeats) | `3` / `5` / `24,72,168` |
| `NOVARR_COMICS_UPLOAD_MAX_MB` | The largest comic file the owner may upload (Upload issues / Upload a comic); the web server's user must be able to write the comics inbox | `2048` |
| `NOVARR_COMICVINE_API_KEY` | Comic Vine API key (free, comicvine.gamespot.com/api); empty = Comic Vine off | — |
| `NOVARR_COMICVINE_URL` / `_TIMEOUT` / `_PER_HOUR` / `_CACHE_HOURS` | Comic Vine's API, seconds per call, calls an hour Novarr allows itself, hours an answer is kept | `https://comicvine.gamespot.com/api` / `20` / `150` / `24` |
| `NOVARR_PROWLARR_URL` / `_API_KEY` / `_TIMEOUT` | Prowlarr (every indexer searched); either empty = downloads off; seconds one search may take | — / — / `60` |
| `NOVARR_NZBGET_URL` / `_USERNAME` / `_PASSWORD` / `_TIMEOUT` | NZBGet for Usenet results; empty URL = Usenet results can't be grabbed | — / — / — / `20` |
| `NOVARR_NZBGET_CATEGORY_BOOKS` / `_AUDIOBOOKS` / `_COMICS` | NZBGet categories (must exist and finish into the matching inbox) | `Novarr-Books` / `Novarr-Audiobooks` / `Novarr-Comics` |
| `NOVARR_TRANSMISSION_URL` / `_USERNAME` / `_PASSWORD` / `_TIMEOUT` | Transmission for torrent results; empty URL = torrents can't be grabbed | — / — / — / `20` |
| `NOVARR_TRANSMISSION_DIR_BOOKS` / `_AUDIOBOOKS` / `_COMICS` | Transmission's own path of each inbox | `/downloads/Novarr-Books` / `/downloads/Audiobooks` / `/downloads/Comics` |
| `NOVARR_TRANSMISSION_SEED_FOREVER` | Novarr's torrents seed with no ratio or idle limit | `true` |
| `NOVARR_DOWNLOADS_AUTO_SEARCH` / `_AUTO_GRAB` / `_AUTO_APPROVE` | Search the wanted list by itself, grab a confident match by itself, add a downloaded ePub that matches its request at once (the Downloads page's Settings override these) | `true` / `true` / `true` |
| `NOVARR_DOWNLOADS_SEARCHES_PER_DAY` / `_SEARCHES_PER_RUN` / `_BACKOFF_HOURS` | Automatic searches a day and a run, and the hours between searches of one wanted item (the last repeats) | `60` / `10` / `1,6,24,72` |
| `NOVARR_DOWNLOADS_ADD_MANY_SPACING_MINUTES` | Minutes between the first searches of books the owner adds many at a time (`0` = all at once); widened when their share of the day allows fewer (30 a day: 48 minutes) | `30` |
| `NOVARR_DOWNLOADS_ADD_MANY_BACKOFF_HOURS` | The hours between searches of such a book that was not found, instead of `_BACKOFF_HOURS` (the last repeats) | `24,72,168` |
| `NOVARR_DOWNLOADS_ADD_MANY_SHARE` | The share of `_SEARCHES_PER_DAY` such books may use by themselves, 0 to 1; everything else on the wanted list is searched before them (`0` = only **Search now** searches them, `1` = no limit of their own) | `0.5` |
| `NOVARR_DOWNLOADS_MIN_SCORE` / `_MIN_SEEDERS` / `_MAX_AGE_DAYS` / `_PREFER_PROTOCOL` / `_LANGUAGE` | Automatic grabs: lowest ranking score, fewest seeders, oldest Usenet post (`0` = any), `usenet` or `torrent` first, the language wanted | `80` / `2` / `0` / `usenet` / `en` |
| `NOVARR_DOWNLOADS_STALL_HOURS` | A download whose progress doesn't move this long is failed and replaced (`0` = never) | `6` |
| `NOVARR_MANGA_PATH` | The manga disk: manga and comic pages | `storage/app/manga` |
| `NOVARR_MANGA_REHOME_ENABLED` / `_AFTER_TOC_FAILURES` / `_SEARCH_DAYS` | Moving a manga or comic whose address died (`manga:rehome`, see [Suwayomi](#suwayomi-manga)): the hourly job, the empty chapter lists in a row before a series is looked up, the days before a series nothing was found for is looked up again | `true` / `2` / `7` |
| `NOVARR_STORAGE_LOW_FREE_PERCENT` | Free space under which the Storage page warns and the owner is told | `10` |
| `NOVARR_COVERS_AI_PAINTER_URL` / `NOVARR_COVERS_AI_OLLAMA_URL` / `NOVARR_COVERS_AI_BRIEF_MODEL` | AI covers: the cover painter (SDXL), Ollama, and the model that writes the brief; the painter empty = off (see `config/novarr.php` › `covers.ai` for the rest) | — / — / `qwen3:8b` |
| `NOVARR_ANDROID_APK` | The APK served at `/app/android` (its `.json` sidecar beside it) | `storage/app/apps/novarr.apk` |
| `NOVARR_ANDROID_LEGACY_APK` | The legacy channel's APK, the old package's (`studio.visns.novarr`) last build, served at `/app/android/legacy` (its `.json` sidecar beside it); missing = no legacy channel | `storage/app/apps/novarr-legacy.apk` |
| `NOVARR_KOREADER_PLUGIN_PATH` | Folder served to KOReader devices as the plugin update (see [Apps and JSON API](#apps-and-json-api)) | `koreader/novarr.koplugin` |
| `TRUSTED_PROXIES` | Proxies whose `X-Forwarded-*` headers are trusted (nginx / Tailscale / the Cloudflare Tunnel connector in front) | `*` |
| `NOVARR_AUTH` | Force sign-in `on` or `off`, overriding the switch in Settings → Users (which is then shown locked); see [Accounts and sign-in](#accounts-and-sign-in) | — (use the switch) |
| `NOVARR_PUBLIC_HOSTS` / `NOVARR_PUBLIC_URL` | Hostnames published on the internet (see [Publishing on the internet with a Cloudflare Tunnel](#publishing-on-the-internet-with-a-cloudflare-tunnel)); empty = off | — / `https://` + first host |
| `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY` | Cloudflare Turnstile keys: the human check on the public address's sign-in and invite forms (see [Publishing on the internet](#publishing-on-the-internet-with-a-cloudflare-tunnel)); either empty = off | — |
| `NOVARR_PASSWORD_BREACH_CHECK` | `off` stops refusing new passwords found in a data leak (Have I Been Pwned range API; see [Accounts and sign-in](#accounts-and-sign-in)) | on |
| `NOVARR_AUTH_LOG_DAYS` | Days of sign-in history kept, and of the addresses recorded with reads (Readers); `0` = forever | `180` |
| `NOVARR_PRIVACY_OPERATOR` / `NOVARR_PRIVACY_CONTACT` | The privacy page (`/privacy`, public; the Android app's store listing links to it): who runs this server, and an email address or `https://` link to reach them; empty = "the person who runs this Novarr server" / "ask the person who invited you" | — |
| `DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER` | Must exceed the 3600 s job timeout | `3700` |
| `NOVARR_QUEUE_LONG` | A queue of its own for the long jobs, so short ones never wait behind them ([Scheduler & queue](#scheduler--queue)); give it a worker | unset (they share the usual queues) |

### DB-backed settings (Settings UI)

| Setting | Purpose |
|---|---|
| `flaresolverr_url` | Override the FlareSolverr endpoint |
| `notification_webhook_url` | Override the alert webhook |
| `scrape_min_delay` / `scrape_max_delay` | Polite delay window between chapter fetches (seconds) |
| `summary_time` | When the daily summary email is sent (e.g. `08:00`) |
| `summary_readers` | Send each reader their own daily summary (default on; see [Accounts and sign-in](#accounts-and-sign-in)) |
| `kindle_email` | Override the Kindle recipient |
| `auto_kindle` | Auto-send the ePub to Kindle when a novel completes |
| `min_chapter_words` | Word count below which a scraped chapter is treated as a stub and rejected (default `250`; special chapters and author notes are accepted from 50 words regardless) |
| `max_chapters_per_novel_per_run` | Cap per novel per lane run (default `25`, `0` = no cap) |
| `max_run_minutes` | A lane run starts no new work after this (default `100`, 10–140) |
| `novelupdates_match_threshold` | Minimum identity score to persist a NovelUpdates match and allow auto-completion (default `0.85`) |
| `snapshots_enabled` / `snapshots_keep_per_novel` / `snapshots_days` | Failure-snapshot retention |

---

## Scheduler & queue

Novarr is **scheduler-driven**. Add the single Laravel cron entry and everything else is orchestrated from `routes/console.php`:

```cron
* * * * * cd /path/to/novarr && php artisan schedule:run >> /dev/null 2>&1
```

| Task | Schedule | What it does |
|---|---|---|
| Scheduler heartbeat | every minute | Records last-run time for the health check |
| Attention pre-warm | every 5 min | Pre-computes the Needs attention panel (shown on **System → Health**, summarised on the dashboard) |
| Queue drain (fallback) | every minute | `queue:work --stop-when-empty` — safety net behind the persistent worker; with `NOVARR_QUEUE_LONG` set, a second one for that queue |
| TOC refresh | daily @ 01:00 | `novel:toc` — refresh chapter lists for active novels |
| Priority TOC refresh | hourly | `novel:toc --frequent-only` — novels flagged "hourly checks" |
| Chapter download | every 5 min | `novel:chapter` — the dispatcher: starts one `novel:chapter --lane=…` process per source with chapters due (one download per source at a time, sources in parallel) and returns within seconds |
| Completion verify | daily @ 06:00 | `novel:verify-completion` — mark fully-downloaded series complete |
| Manga fallback | hourly @ :35 | `manga:fill-missing` — download manga chapters the series' own source keeps failing on from another installed source; set aside the ones no source has |
| Requests shelf warm-up | every 3 hours | `requests:browse-warm` — refetch page 1 of each Discover shelf list on the Requests page, so no reader waits for a cold list |
| AI covers | daily @ 02:10 | `covers:generate --limit=30` — paint covers for series without a real one (only when the cover painter is set up) |
| Request availability | every 10 min | `requests:availability` — mark approved requests available once their series has a chapter, tell the readers, prune old feed items |
| Request release dates | daily 05:20 | `requests:release-dates` — look up the release day of pending book, audiobook and comic requests (never one the owner dated); nothing is searched for before it |
| Stalled-source alert | hourly @ :20 | `novel:email-summary --stalled-only` |
| Source health | hourly @ :25, prune daily @ 04:25 | `sources:health-check` — tell the owner when a source turns Failing; `--prune` drops counters older than 90 days |
| Dead series addresses | hourly @ :15 | `manga:rehome` — move a manga or comic whose chapter list keeps coming back empty to the address it has now (`NOVARR_MANGA_REHOME_ENABLED`) |
| Manga fallback | hourly @ :35 | `manga:fill-missing` — chapters a manga's source keeps failing on, from another source (`NOVARR_MANGA_FALLBACK_ENABLED`) |
| Comic issues from downloads | hourly @ :45 | `comics:fill-missing` — comic issues no comic site has, searched and grabbed on Usenet & torrents (`NOVARR_COMICS_FILL_FROM_DOWNLOADS`) |
| Calibre import / push | hourly @ :50 / :55 | `books:calibre-import` (new Calibre books, oldest first; a failed one is tried again on the next runs, five times in all, then the owner is told) and `books:calibre-push` (books Calibre doesn't have yet, failed sends); only with Calibre-Web set up |
| Audiobooks inbox | every 10 min | `audiobooks:scan` — import settled audiobooks from the inbox |
| Comics inbox | every 10 min | `comics:scan` — import settled comics from the inbox |
| Inbox health | every 5 min | `inboxes:check` — check the comics, audiobooks and books inboxes can be read; Health and Downloads warn and the owner is told once when one cannot |
| Downloads poll | every 2 min | `downloads:poll` — follow grabs in NZBGet / Transmission, take in finished ebooks, fail stalled downloads |
| Wanted search | every 15 min | `downloads:search-wanted` — search the wanted items that are due, within the daily cap |
| Web-novel check | daily @ 03:20 | `books:webnovel-check --limit=200` — move books that are web novels to Web Novels |
| Backups | daily @ 03:30 / 03:45 | `backup:clean` / `backup:run` (see [Backup and restore](#backup-and-restore)) |
| Comic identity | daily @ 04:40 | `comics:identify --limit=20` — which Comic Vine run each comic series is, for series never asked (only with Comic Vine set up) |
| Failed jobs prune | daily @ 04:05 | `queue:prune-failed --hours=336` — drop failed jobs older than two weeks |
| Cover thumbnails / book covers | daily @ 04:15 | `covers:thumbs` (missing thumbnails) and `books:covers --limit=300` (better covers for books) |
| Book series | daily @ 04:45 | `books:series` (with `--calibre` / `--hardcover` when those are set up) |
| Book series' info | daily @ 05:10 | `books:series-info --limit=200` (Hardcover: series never asked or asked 30+ days ago) |
| Hardcover book charts | daily @ 05:30 | `books:charts` (only with a Hardcover token: the Requests page's Trending now and New & popular of every book shelf and genre) |
| Authors' series | daily @ 05:45 | `books:author-catalogue --limit=100` (only with a Hardcover token: authors never asked or asked 30+ days ago) |
| Storage | daily @ 05:10 | `storage:measure` — the Storage page's figures, low-space alert (repeated weekly while low, and at the critical level) |
| Queue health | every 10 min | `queue:health-check --alert` — tells the owner once when jobs have waited too long (`NOVARR_HEALTH_QUEUE_MAX_AGE_MINUTES`, 90), and once when it recovers |
| Trash | daily @ 04:50 | `novel:purge-deleted` — only with `NOVARR_TRASH_PURGE_DAYS` above 0 |
| Inbox tidy-up | daily @ 05:40 | `downloads:tidy` — imported downloads' leftovers no torrent uses, old files in the books inbox, old failed audiobook entries, abandoned uploads |
| Book ISBN check | daily @ 05:50 | `books:check-isbn --limit=200` — which books' ISBNs Open Library has a page for (never checked, or not found 90+ days ago) |
| Sign-in history prune | daily @ 04:35 | `novarr:prune-auth-log` — drop history older than `NOVARR_AUTH_LOG_DAYS` (180 days) and clear the addresses of reads that old |
| Summary email | daily @ `summary_time` | `novel:email-summary` — recap since the previous summary (`summary_last_sent_at`): continue-reading block, headline figures, one row per updated novel, completed novels, and the attention list when it has changed (`summary_attention_hash`); a table-based brand email with a text part, built to survive Gmail/Outlook. Then each reader's own summary of the same downloads (see [Readers' daily summary](#accounts-and-sign-in)) |

Jobs queued from the web UI use the **database** queue (`jobs` table); failures land in `failed_jobs` and are inspectable/retryable from the **Health** page. For instant pickup, run a **persistent worker** alongside the cron (on bare metal use a systemd unit; the Docker stacks rely on the scheduler's every-minute drain):

```ini
# /etc/systemd/system/novarr-worker.service
[Service]
User=www-data
WorkingDirectory=/path/to/novarr
ExecStart=/usr/bin/php artisan queue:work --queue=commands,default --sleep=1 --tries=1 --timeout=3600 --max-time=3600
Restart=always
```

One worker runs one job at a time; the scheduler's every-minute drain picks up what waits behind a long job within a minute. For instant pickup of a second job, run a second copy of the unit (e.g. `novarr-worker-2.service`, same contents): jobs are claimed atomically from the `jobs` table and each novel's scrape is guarded by its own lock, so workers never share a job or a novel.

**A queue of their own for the long jobs (optional).** A web-started download runs up to 45 minutes, a painted cover up to 25, an inbox scan or the check of an uploaded audiobook up to an hour; with every worker on one of those, sending a book to a Kindle or ranking a request waits. Set `NOVARR_QUEUE_LONG` to give them a queue of their own. They are: a series' download, commands run over the whole library, the storage measure and clean-up, *Scan now* for audiobooks and comics (and a completed comic upload), *Generate a cover*, the check of an uploaded audiobook, and *Delete permanently*. Unset (the default), they go to `commands` and `default` as always. To turn it on:

1. Add a worker for it, and start it (`systemctl daemon-reload && systemctl enable --now novarr-worker-long`):

   ```ini
   # /etc/systemd/system/novarr-worker-long.service
   [Service]
   User=www-data
   WorkingDirectory=/path/to/novarr
   ExecStart=/usr/bin/php artisan queue:work --queue=long --sleep=1 --tries=1 --timeout=3600 --max-time=3600
   Restart=always
   ```

2. Then put the same name in `.env`, `NOVARR_QUEUE_LONG=long` (letters, digits, `-` and `_`; anything else counts as unset), run `php artisan config:cache` if the config is cached, and `php artisan queue:restart`.

The scheduler drains that queue every minute too, in a run of its own, so its jobs still run without the worker (the Docker stacks need only the `.env` line), and the queue health check and Health's job count include it. Before you change the name or unset it again, let the queue empty (Health): jobs already on the old name are not moved.

Run `php artisan queue:restart` after each deploy so the worker reloads new code. Scheduled scrapes hold `withoutOverlapping` locks of 90 min (TOC) and 10 min (the chapter dispatcher) — short enough that a killed run can't block the next day; each download lane holds its own lock (`download-lane:{lane}`, 30 minutes, renewed while it works) — and every `novel:chapter` and `novel:toc` run, scheduled or UI-triggered (the reader's single-chapter download excepted), takes a per-novel lock (`novel-scrape:{id}`, released when the run ends, with a 3-hour expiry that long manual runs renew) before working a novel and skips any novel whose lock another run holds, so two scrapes never work the same novel at once.

---

## Artisan commands

| Command | Description |
|---|---|
| `novel:create {name} {url} {--force}` | Create a novel and auto-fetch its metadata; refuses a series already in the library unless `--force` |
| `novel:toc {novel=0} {--frequent-only}` | Scrape table(s) of contents (0 = all active novels) |
| `novel:chapter {novel=0} {--chapter=}` | Download pending chapters (or one chapter by id) |
| `novel:metadata {novel?} {--novelupdates-url=}` | Refresh metadata (description, author, genres, cover); `--novelupdates-url` forces a NovelUpdates match (score 1.0) |
| `novel:epub {novel=0}` | Generate ePub(s) (0 = all not-yet-generated) |
| `novel:send-to-kindle {novel} {--to=} {--generate}` | Email a novel's ePub to Kindle (`--generate` builds it first and aborts if that fails) |
| `novel:verify-completion {novel=0} {--dry-run} {--force} {--no-kindle}` | Verify against NovelUpdates and mark complete |
| `novel:email-summary {--hours=} {--to=} {--reader=} {--stalled-only}` | Send the daily summary; the window runs from the last summary sent (else 24 h) unless `--hours` is given. Then each reader's own summary (with sign-in on). `--to` sends only the owner's summary, to that address. `--reader=<sign-in name>` sends only that reader's summary (with `--to`, a preview to that address, sent even when nothing is new). `--stalled-only` sends only the stalled-source alert (run hourly by the scheduler) |
| `novel:origin {novel=0} {--force} {--no-fetch} {--delay=2}` | Mark novels translated / original from NovelUpdates, else inference; `--force` re-evaluates inferred rows and re-fetches NovelUpdates ones, `--no-fetch` infers from stored data only. Manual choices are never overwritten |
| `books:calibre-import {--all} {--limit=} {--dry-run}` | Import books from Calibre-Web: those added since the last run (hourly; the first run only sets the starting point), or `--all` for the whole library. New books are taken oldest first, so `--limit=N` imports the N oldest and leaves the rest for the next run; a failed book is retried on the next runs (five tries). Books already in (or deleted) are skipped |
| `novel:normalize_labels {novel} {--dry-run} {--renumber} {--dedupe}` | Tidy labels; keeps stored numbers (decimals included) unless `--renumber`; duplicate removal only with `--dedupe` (the same rule as a series page's **Remove duplicates**; `--dry-run` lists what would go) |
| `novel:fix_chapters {novel=0}` | Resolve chapters with missing numbers by elimination against the sequence |
| `novel:clean_chapter_content {novel} {--dry-run}` | Remove leftover CSS and ad-widget text; refuses to save if more than half the words would go |
| `novel:chaptercleaner {novel} {--dry-run}` | Re-queue downloaded chapters that fail the scraper's word gate (text kept until re-downloaded) |
| `novel:info` | Print novel info, chapter counts, completion % |
| `queue:health-check {--alert} {--max-age=}` | Report queue system health; `--alert` (the scheduled run) tells the owner once per incident |
| `novel:purge-deleted {--days=} {--dry-run}` | Remove for good the series deleted more than `--days` ago (default `NOVARR_TRASH_PURGE_DAYS`; 0 does nothing) |
| `novarr:auth {on\|off\|status}` | Turn "Require sign-in" on or off, or show its state, the public address and emails two accounts share |
| `novarr:password {username?} {--password=}` | Set an account's password (prompts when `--password` is not given; same rules as the website); the way back in if you are locked out |
| `manga:fill-missing {--novel=} {--refresh} {--dry-run} {--max-minutes=}` | Manga only: download chapters a series' own source keeps failing on from the same series on another source (hourly at :35). `--novel` limits it to one series, `--refresh` searches the other sources again now, `--dry-run` lists what it would do and changes nothing |
| `requests:browse-warm` | Refresh page 1 of the Requests page's Discover shelf lists (every three hours); a list that can't be fetched keeps its cached page |
| `covers:generate {--id=*} {--limit=20} {--regenerate} {--recheck} {--dry-run}` | Paint AI covers for series whose cover is missing or a placeholder (books once the online search found nothing); `--id` skips the waiting rules, `--regenerate` repaints AI covers; never a cover the owner chose. Stops after `NOVARR_COVERS_AI_MAX_FAILURES` failures in a row. `--recheck` paints nothing: it looks again at the series marked as having a real cover (all, or `--id`) and puts those whose cover is a placeholder by today's rules back in the queue for the nightly runs, a book through the online cover search first; with `--dry-run` it only lists them |
| `novel:chapter {novel=0} {--chapter=} {--lane=*} {--max-minutes=0}` | (Also above.) `--lane` downloads one source's due chapters (started by the scheduled dispatcher); `--max-minutes` stops a single-novel run early and leaves the rest to the scheduler |
| `novel:origin … {--reinfer} {--dry-run} {--medium=novel\|manga}` | (Also above.) `--reinfer` re-runs detection for inferred rows, `--dry-run` prints old → new with the reason, `--medium=manga` uses MangaDex |
| `novel:metadata … {--all}` | (Also above.) `--all` includes completed novels |
| `books:calibre-push {--id=*} {--limit=50} {--dry-run}` | Send books added or edited in Novarr to Calibre-Web (hourly retry of books Calibre doesn't have yet or whose send failed) |
| `books:covers {--missing} {--upgrade} {--id=*} {--limit=200} {--recheck} {--dry-run}` | Find covers for books without a real one, and larger covers for the rest; never a cover the owner chose |
| `books:backfill-isbn {--limit=} {--dry-run}` | Store the ISBN of books that have none yet, from their ePub, else from the request that added them, for the book's Details link; never overwrites one. `-v` lists each book, `--dry-run` stores nothing. Not scheduled |
| `books:check-isbn {--limit=} {--delay=} {--dry-run}` | Ask Open Library whether it has a page for each book's ISBN (never checked, or not found 90+ days ago), so a book it does not know links a search instead; one request per book, `--delay` milliseconds apart (default 1000), stops after 5 requests in a row without a clear answer. `-v` lists each book, `--dry-run` asks but stores nothing. Daily at 05:50 with `--limit=200` |
| `books:series {--dry-run} {--calibre} {--hardcover} {--limit=}` | Group the Books library into series: from titles, `--calibre` backfills Calibre-Web's series, `--hardcover` asks Hardcover (each book once) |
| `books:series-info {--series=} {--limit=40} {--all} {--dry-run}` | A row per book series (the series page), then Hardcover's author, description, book count and reading order for up to `--limit` series never asked or asked 30+ days ago (or `--series` only; `--all`: every series again, whatever its age, `--limit` ignored); stops after 3 failures in a row |
| `books:charts` | Rebuild the Hardcover charts of the Requests page's book shelves and genres (Trending now, New & popular): this month's 300 most finished books and each shelf and genre's recent popular books, about thirty Hardcover calls; kept 26 hours, and a chart that can't be fetched keeps its cached list. Nightly with a Hardcover token |
| `books:author-catalogue {--author=} {--limit=100} {--all} {--dry-run}` | A row per author of the library's books and audiobooks, then the series Hardcover lists for up to `--limit` authors never asked or asked 30+ days ago (or `--author` only; `--all`: every author again, whatever its age, `--limit` ignored); stops after 3 failures in a row. Nightly with a Hardcover token |
| `books:webnovel-check {--limit=} {--dry-run} {--evidence-only} {--all} {--id=*} {--undo=}` | Move books that are web novels to Web Novels (ePub evidence, NovelUpdates, Royal Road); `--evidence-only` reads only the ePubs (no network), `--undo=<id>` puts a converted series back in Books |
| `audiobooks:scan {--path=} {--dry-run}` | Import audiobooks from the inbox (every 10 minutes; `--path` one entry) |
| `audiobooks:enrich {--id=*} {--all} {--missing} {--limit=200}` | Fill audiobooks' ASIN, narrator, description, series, cover and chapter names from Audible / Audnexus (and Apple Books); `--all` looks up every one again, `--missing` the ones Audible has not identified (scheduled weekly) |
| `audiobooks:duplicates {--remove=} {--force}` | List audiobooks the library holds more than once (the same ASIN, or the same book and length within 1%, in one language), with each copy's id, title, language, date added, size, source and listeners; `--remove=<id>` removes that copy (files deleted, row kept as removed) and moves its listeners' positions, bookmarks and listening time to the group's oldest other copy, asking first unless `--force`. Also on Audiobook inbox → Inbox → Duplicate copies. Not scheduled |
| `library:titles {--apply} {--kind=all}` | Name audiobooks and books the library's way: the plain title, the series and number from it in their own fields, the old title kept. A dry run listing each change unless `--apply`; `--kind=audiobooks` or `books` limits it. Not scheduled |
| `comics:scan {--path=} {--dry-run}` | Import comics and graphic novels from the comics inbox (every 10 minutes) |
| `inboxes:check` | Check that the comics, audiobooks and books inboxes can be read, for the warning on Health and Downloads; tells the owner once when one cannot and when it is back (every five minutes) |
| `comics:identify {--id=} {--force} {--dry-run} {--limit=20}` | Identify comic series on Comic Vine (daily, the series never asked; `--id` one series again, `--force` every series not chosen by hand, `--dry-run` each candidate and why) |
| `comics:fill-missing {--novel=} {--dry-run}` | Search Usenet & torrents for comic issues no comic site has and grab releases of the same run for their series (hourly; `--dry-run` searches and says what it would grab) |
| `downloads:poll` | Follow the grabs in NZBGet / Transmission and take in finished ebooks (every 2 minutes) |
| `downloads:search-wanted {--force}` | Search Prowlarr for the wanted items whose search is due (every 15 minutes); `--force` even when automatic search is off |
| `downloads:tidy {--dry-run}` | Delete imported downloads no torrent uses any more, old files in the books inbox, old failed audiobook entries and abandoned uploads (nightly) |
| `app:announce-android {--dry-run} {--force}` | Email the published Android version and its release notes to the owner and the readers who use the app, once per build (`make release-android` runs it) |
| `requests:availability` | Mark approved requests available once their series has a downloaded chapter, and tell the requesters (every 10 minutes) |
| `requests:release-dates {--id=*} {--dry-run}` | Look up the release day of pending book, audiobook and comic requests (20 a run, never-checked first; dates still ahead again after 7 days; a comic's Comic Vine series first; never a request the owner dated by hand); a request not out yet is not searched for before that day (daily) |
| `sources:health-check {--prune}` | Tell the owner when a source starts failing (hourly), or `--prune` old counters |
| `storage:measure {--exact}` | Measure the storage of every medium, the inboxes, backups, logs and the database for Health → Storage (daily); `--exact` sums every chapter's text |
| `storage:prune-leftovers {--dry-run}` | Delete the manga disk's leftovers and nothing else: folders of series or chapters with no row at all (soft-deleted ones are kept) and scratch downloads older than 24 hours; each is checked again against the database just before it goes, symlinks are never followed, it does nothing when the disk is missing, never runs alongside a measurement, then measures again ("Clean up" on Health → Storage; not scheduled). `--dry-run` lists what it would remove |
| `manga:fill-missing {--novel=} {--dry-run} {--refresh} {--max-minutes=}` | Download chapters a manga's own source keeps failing on from the same series on another source (hourly) |
| `manga:rehome {--novel=} {--source=} {--dry-run}` | Move a manga or comic whose series address died (its chapter list keeps coming back empty) to the address it has now, on its own source or another; downloaded chapters stay downloaded (hourly). `--source=` (with `--novel=`) looks only on that installed source |
| `covers:thumbs {--force}` | Generate missing cover thumbnails (daily) |
| `chapters:word-counts` | Backfill stored word counts for chapter texts that have none |
| `novarr:prune-auth-log` | Delete sign-in history older than `NOVARR_AUTH_LOG_DAYS` and clear the addresses of reads that old, forget signed-in browsers and remember-me rows past their lifetime, and unfinished second steps (daily at 04:35) |

Any of these can also be run from the **Commands** page in the UI with live job-status polling, or from the command palette ("scrape toc <novel>"). The destructive ones (normalize, fix, clean, cleaner) run as a **dry run first** from the novel page and ask before applying.

---

## Accounts and sign-in

Novarr starts with **sign-in off**: there is one account, the owner, and every request is treated as the owner. That suits a server only you can reach. To share the library, turn sign-in on.

**Turning it on**

1. Settings → Users: give the owner account a sign-in name and a password. The switch stays locked until that is done.
2. Flip **Require sign-in** (or run `php artisan novarr:auth on`). You are signed in on the spot.
3. Sign in again on each app: the iPhone and Android apps ask for the name and password (and, on the public address, a sign-in code: see [The second step](#the-second-step-public-address)), or choose **Link with a code** and enter the code they show under Account → Link a device on the website; a Kindle is always linked with a code (below).

`NOVARR_AUTH=on|off` in `.env` overrides the switch. Locked out? `php artisan novarr:password <name>` sets a new password and `php artisan novarr:auth off` turns sign-in off.

**Who can do what**

| | Owner (admin) | Reader |
|---|---|---|
| Read novels and manga, own progress, highlights and stats | ✓ | ✓ |
| Check one series for new chapters, build and download its ePub, OPDS | ✓ | ✓ |
| Add, edit, pause or delete series; Discover; tags; bulk actions | ✓ | — |
| Settings, sources, commands, logs, health, Send to Kindle, users | ✓ | — |
| Readers: what every account reads and when | ✓ | — |

The rule is enforced on the server for every route; a route that is not explicitly listed as public or reader is admin-only, and a test walks the route list to keep it that way. There is one admin.

**Inviting a reader**

Settings → Users → **Invite a reader**: enter a name and an email. Novarr emails a link (valid 7 days, shown once on screen as well) where the person picks a sign-in name and password. Pending invites can be resent (the old link stops working) or cancelled. Readers can sign in with their name or their email. Disabling an account stops its sessions and app tokens at once; deleting it removes its read state.

**Readers' daily summary**

With sign-in on, the daily summary run (`novel:email-summary`, at `summary_time`) also emails each reader a summary of their own, after the owner's. It goes to every reader who accepted their invite, is not turned off and has an email address (and only when mail is set up). Like the owner's, it lists everything downloaded and every series completed (with the ePub link), but with that reader's own progress, "Read from" link and Continue reading block. It has no attention list, stalled sources, queue figures or admin links. Links use the public address when one is set up. A reader's window runs from their last summary (24 hours the first time, never more than 7 days back), and nothing is sent when nothing new was downloaded or completed.

A reader turns it off under Account → **Daily summary email**, or with **Stop these emails** at the bottom of the email (the link opens a page with a button; opening it alone changes nothing). The owner can turn all reader summaries off with Settings → **Send readers their daily summary**. To see what a reader would get, run `php artisan novel:email-summary --reader=<sign-in name> --to=you@example.com`: it is sent to that address even when nothing is new, and does not move the reader's window.

**Passwords**

Every new or changed password (accepting an invite, the Account page, Settings → Users, "Add without an invite", `php artisan novarr:password`) must be 12 to 255 characters, with no rules about which characters, and must not be the account's display name, sign-in name or email. It is also refused when it appears in a known data leak: Novarr asks [Have I Been Pwned](https://haveibeenpwned.com/Passwords)'s range API, sending only the first 5 characters of the password's SHA-1 (with padding on), so neither the password nor its hash leaves the server. If that service cannot be reached within 3 seconds the password is allowed (a warning goes to the log, at most once an hour). `NOVARR_PASSWORD_BREACH_CHECK=off` turns the check off. Existing passwords keep working; nobody is asked to change one.

**Sign-in history**

Settings → Users → **Sign-in history** (admin, home network only) lists, newest first, every sign-in and sign-out, failed attempt, refusal by a limit, account lock, second step passed or failed, sign-in code emailed, recovery code used, passkey or authenticator added or removed, recovery codes made, emailed codes turned on or off, catalogue password made or revoked, browser signed out, second step reset by the admin, password change or reset, account created / edited / turned off / deleted, invite sent / resent / cancelled / accepted, app or device signed in or out, and the sign-in switch (also when changed with `novarr:auth`). Each line shows the account, the address (the visitor's, through `TRUSTED_PROXIES`), whether it came in on the public address, and the browser or app. Filter by account or by sign-ins / failures / admin actions. A failed attempt names the account only when the name matches one. Passwords, tokens and invite links are never stored. History older than 180 days is dropped daily (`NOVARR_AUTH_LOG_DAYS`, `0` = keep forever); the addresses recorded with reads (Readers, below) are cleared after the same time.

Each reader's **Account** page shows their own **Recent sign-ins** (the last 20, failed ones and failed second steps included) and their **Signed-in browsers** (device, address, public address or home network, when it signed in and was last active, "This browser"). **Sign out** on a row ends that browser's session at once and forgets its remember-me; every other browser stays signed in. **Sign out all other browsers** does it for all but this one; apps stay. Signing out of a browser never signs out another. Settings → Users shows "N browsers" next to "N devices" for each account.

**Readers (reading activity)**

System → **Readers** (`/readers`; admin, so home network only, like every admin page) is the owner's view of what every account reads, sign-in on or off (with it off it is usually just the owner). It shows what each reader reads and when, but never their highlights, which stay private to each reader.

- **Reading now**: a reader whose reading position (the one the apps, the Kindle plugin and the web reader write) moved in the last 10 minutes, with the series, chapter, how far in, the device, the address (flagged "Public address" when it came in on the public address) and how long ago. One per reader, their newest. The panel refreshes every 30 seconds while the page is open.
- **Figures**: readers active today, chapters today, this week (7 days) and in the last 30 days, a 30-day chart of chapters per day stacked by reader (also as a table), and one row per account with last seen, last read (with its device), today, 7 days, 30 days, all-time and streak. Days follow the server's timezone, as on Stats. These figures are cached for a minute.
- **Most popular**: the series with the most different readers in the last 30 days, then the most chapters.
- **History** (`/readers/history`): every read, newest first, filtered by reader, series and address (`?ip=`; click an address anywhere to filter by it), 100 reads a page. Reads are grouped into **sessions**: one reader's chapters of one series on one device read no more than 30 minutes apart ("Chapters 12–31 (20 chapters)"), grouped within a page; reading on the phone and then on the Kindle is two sessions. Each session shows its device and address ("+1" when it used more than one). "Marked by hand" shows chapters ticked as read rather than opened.
- **One reader** (`/readers/{id}`, also "Reading activity" on Settings → Users): their stats as on their own Stats page, their reading positions (with device and address), their signed-in apps and browsers (read-only; browsers with their address), an **Addresses** card (each address they read from in the last 30 days, home network or public address, how many chapters and when last) and their recent sessions, with links to their sign-in history and account settings.

Activity is a chapter read, ticked or finished. Chapters **marked read in bulk** (catching up on a series) are not reading: they count in the all-time totals only, and the history leaves them out unless you tick **Include chapters marked read in bulk**. Chapters that were deleted are left out everywhere.

**Device and address.** When a chapter is marked read, Novarr stores where from with the read mark (and with the reading position): the visitor's address (through `TRUSTED_PROXIES`, as in the sign-in history), whether it came in on the public address, the device and a short description of the client ("KOReader", "Novarr app on Android", "Firefox on macOS"). The device is the name the device gives itself (the apps and the KOReader plugin send one; a browser names itself after its platform, such as "Web · iPhone"), else the name of the app token it signed in with. A chapter already read keeps the device and address of its first read, as it keeps its date; marking it unread forgets them; a bulk mark stores the device and address that made it. Only reads after the upgrade carry them (older ones show "—"). Offline reads sent later carry the address they were sent from. Addresses are cleared with the sign-in history, after `NOVARR_AUTH_LOG_DAYS` (180 days by default, `0` = keep), by `novarr:prune-auth-log`; the device stays.

**Remember-me**

Every web sign-in is remembered on that browser by its own remember-me row (a random selector and token in the cookie; only the token's SHA-256 is stored). A row stops working after 30 days without use (any use of the browser keeps it alive) and a year after it was made whatever happens. Signing out deletes only that browser's row. Sign out everywhere, a password change (the other browsers), an admin password reset, turning an account off and "Reset second step" delete the account's rows. Remember-me cookies from before this release are not honoured anywhere (on the home network too): everyone signs in once more on each browser after the upgrade.

<a id="the-second-step-public-address"></a>
**The second step (public address)**

On the public address (`NOVARR_PUBLIC_HOSTS`, sign-in on) a correct password is not enough: the website shows "One more step", and the apps get `401 second_step_required` (see the API below). Ways through, in the order they are offered:

1. **Passkey** (website only) — added under Account → **Sign-in steps**. A passkey belongs to the address it was made on (the public hostname, or an https Tailscale name) and only works there; plain-http addresses cannot use passkeys at all (browsers allow them only on https), so the page says so there. **Sign in with a passkey** on the sign-in page replaces the password and the second step. Novarr requires the device to verify it is you (fingerprint, face, PIN), checks the origin, the address, a one-time challenge and the signature counter.
2. **Authenticator app** — any app that makes 6-digit codes (RFC 6238: 30 seconds, SHA-1). Set up under Account → Sign-in steps: scan the QR code (drawn by Novarr itself, so the secret never goes anywhere else) and type a code. The secret is stored encrypted with `APP_KEY`. A code is accepted for 30 seconds either side, and never twice.
3. **Emailed code** — "Email me a code" (never sent unasked): 6 digits, valid 10 minutes, at most 3 per sign-in and 6 per account an hour. Every account with an email address has it without any setup, as long as mail is set up (`MAIL_MAILER` not `log`). It can be turned off once a passkey or authenticator exists, and comes back on when the last of those is removed.
4. **Recovery codes** — once a passkey or authenticator exists, Account → Sign-in steps → **Make recovery codes**: 10 codes like `k7m4q-x9p2a`, shown once, each usable once; making new ones kills the old set.

Five wrong codes end the attempt (sign in again); the attempt also expires after 10 minutes and grants nothing on its own. Wrong codes count toward the account lock and the per-address limit, like wrong passwords. A browser that passed the second step stays signed in there (remember-me, above); a browser signed in on the home network does not count on the public address. An account with no way through there (no email, nothing set up) is refused after the correct password with "This account needs a second sign-in step before it can be used here. Set one up from your home network, or ask the person who runs this Novarr." — methods are only ever set up after signing in, never with the password alone on the public address. Someone who lost their phone or passkey: Settings → Users → **Reset second step** (removes passkeys, authenticator and recovery codes, turns emailed codes back on, signs them out everywhere). Each account's second steps are listed on Settings → Users.

An invite accepted on the public address makes the account and goes on to the second step (the emailed code: the invite went to that address).

**Confirm it's you**

Adding or removing a passkey or the authenticator, new recovery codes, emailed codes on or off, a new password, a catalogue password and linking a device need a confirmation from this browser within the last 10 minutes: the password on the home network, a second step on the public address. Signing in counts. Wrong passwords there are limited to 5 per 15 minutes per account; on the public address the per-address cap and the account lock apply first, and wrong codes count toward them, as when signing in. The Account page is sent `Cache-Control: no-store, private` (it can show an authenticator key, recovery codes or a new catalogue password). Bearer tokens do not open it.

**New sign-in email**

When an account is signed in to with its password (the website or an app) from a device it has not used before, Novarr emails the account's address: when, which device, from which address, and whether it was the public address. A browser is recognised by a random id in a long-lived cookie, an app by the device id it sends; only their SHA-256 is kept (50 per account). The first device of an account (the browser an invite is accepted on, or the first sign-in after this was installed) sends nothing, nor does an account without an email, nor a server whose mail is not set up. The email goes out after the sign-in has answered, so a slow mail server never holds it up.

**Devices**

- **Apps** sign in with name and password (plus a sign-in code on the public address) and keep a token; each one is listed under **Account → Signed-in apps and devices** with a Revoke button. An account whose only second step is a passkey links its apps with a code instead (**Link with a code** in the app, then Account → Link a device on the website).
- **Kindle / KOReader**: the plugin (1.9.0+) shows a 6-character code; enter it under **Account → Link a device** on the website and confirm. See [koreader/README.md](koreader/README.md).
- **OPDS** readers use HTTP Basic: the sign-in name (or email) and a **catalogue password** (below); on the home network the account password works too.

**Details**

- Sign-in attempts are limited to 5 a minute per name and address. On the public address there are two more limits: 20 attempts per address per 10 minutes, and a per-account lock (see [Publishing on the internet](#publishing-on-the-internet-with-a-cloudflare-tunnel)). Every 429 says how long to wait and carries `Retry-After`.
- Emails are unique, ignoring case (Settings → Users → Edit sets or changes one). On SQLite, whose unique index on emails is case-sensitive, older data can hold one address twice in different cases (MySQL/MariaDB's index already refuses that): signing in with such an address is then refused (the sign-in names still work), and `php artisan novarr:auth status` lists it.
- Cover and manga page image URLs are signed per reader, so they load in `<img>` tags and in the apps without a session.
- Pages and API responses that contain reader state are cached per account (`Cache-Control: private`, per-reader `ETag`).
- To reach Novarr from outside your network, see [Publishing on the internet with a Cloudflare Tunnel](#publishing-on-the-internet-with-a-cloudflare-tunnel): admin features are switched off on the public address.

---

## OPDS catalog

Every novel with a generated ePub is published as an **OPDS 1.2 acquisition feed** at `/opds` — point KOReader, Moon+ Reader, Calibre, or any OPDS-capable reader at `https://<your-host>/opds` to browse your library with covers and download ePubs directly. No configuration needed; the feed reflects whatever `novel:epub` has produced.

With sign-in on, the reader app asks for a user name and password (HTTP Basic). Use your sign-in name (or email) and a **catalogue password**: Account → **Catalogue passwords** → name it after the app → **Make a catalogue password**, and copy it (it is shown once; only its SHA-256 is kept). It opens `/opds` and the ePub downloads only — no other page or API — is listed with when it was last used, and can be revoked. On the public address the catalogue does not accept the account password at all (it is not even checked); on the home network the account password still works as before.

---

## Apps and JSON API

Three readers besides the website live in this repository: the iPhone / iPad app, the Android app and the KOReader plugin. All talk to the server through the JSON API and share reading position with the website. With sign-in off the API needs no credentials, so keep the server on your own network or tailnet; with sign-in on, every call except `GET /meta`, the sign-in endpoints and the plugin files needs a token (see [Accounts and sign-in](#accounts-and-sign-in)).

### JSON API (`/api/v1`)

| Endpoint | What it does |
|---|---|
| `GET /meta` | App id, API version and server version; the apps use it to check an address is Novarr. It also says what the server offers (`requests`, `lists`, `home_prefs`, `favourites`, `updates`, `books`, `book_uploads` {max_mb, max_files, email}, `audiobooks`, `manga_cbz`, `comics`, `search`, `series_authors`, `library_filters`, and `author_catalogue`: whether an author's page lists the series Hardcover has and the library lacks) and the published Android builds: `android` (version, build, url, size, sha256, notes) for apps of the old package `studio.visns.novarr`, which is the legacy channel's APK (`/app/android/legacy`) when there is one, else the main APK as long as its sidecar names no other package, else null; and `android_app` (package first, then the same keys) for the current app, the main APK when its sidecar names a package other than `studio.visns.novarr`, else null. `auth: {required, available, second_step, methods}` says whether to sign in, whether this address accepts sign-ins (`false` on the public address while sign-in is off), and whether a sign-in code follows the password here |
| `POST /auth/token`, `DELETE /auth/token`, `GET /auth/me` | Sign in with name (or email) and password for a bearer token, sign out, and who is signed in. On the public address the password answers `401 {"code":"second_step_required","message","challenge","expires_in":600,"methods":["totp","email","recovery"],"email_hint"}` (only the account's methods; `email_hint` whenever `"email"` is listed), or `403 {"code":"second_step_unavailable","message"}` when the account has no method an app can use |
| `POST /auth/token/email-code`, `POST /auth/token/second-step` | The second step: `{challenge, device_id}` emails a code (204); `{challenge, method: totp\|email\|recovery, code, device_id}` answers `200 {token, user}`, `422 {"code":"wrong_code","message","tries_left"}` (always ≥ 1) or `404 {"code":"challenge_expired","message"}` (timed out, used, or the 5th wrong code). A challenge is single use, 10 minutes, bound to the account and the `device_id` of the password request: when that sent one, both calls must send the same (missing or different: 404) |
| `POST /auth/pairings`, `GET /auth/pairings/{secret}` | Link a device by code: the device asks for a code, the user enters it on the website, the device collects its token |
| `GET /home` | The novel being read and the shelves of the home screen, and `category_prompt`: whether this account still wants the "Create your first category" suggestion |
| `PATCH /home/preferences` | `{category_prompt}` (a boolean; 422 without one): show or hide that suggestion for this account everywhere. Answers `{category_prompt}`. The Want to read and Favourites shelves are hidden with their lists' `hidden_on_home` (`PATCH /lists/{list}`) |
| `GET /novels`, `GET /novels/{id}` | The library and one novel's details. Every entry has `series` and `series_index`: a book's series and its number in it, a comic's [collection](#comics--graphic-novels) and its order there (both null without one); the apps make one tile of two or more books of a series, or comics of a collection. Every entry also has what the Library's filters read: `genres` (names worked out from its tags, `[]` for none), `fiction` (books only: true, false, or null when unknown) and `publisher` (comics only). A comic's details also carry its run: `publisher`, `start_year`, `issue_count` (the run's on Comic Vine; null when not identified) and `comicvine_url`, and `missing_issues`: the whole issue numbers between its lowest and highest issue that it has no row for, as ascending runs `[{from, to, count}]` (`[]` for anything that is not a comic). `source_url`, the page its chapters are fetched from, is null for everyone but the owner, and `source_unavailable.message` names that site to the owner only. One novel’s details end with `catalogue_links`: the item’s catalogue pages, best first, `[{catalogue, label, url, exact, kind}]` (`exact` false: a search, and the label says “Search …”; `kind` `source`, the page on the site it is read from, only for the owner) |
| `GET /novels/{id}/chapters` | A novel's chapters in reading order |
| `GET /chapters/{id}` | One chapter (paragraphs and sanitised HTML); never marks it read |
| `POST /chapters/{id}/progress`, `POST /chapters/{id}/read`, `POST /chapters/bulk-read` | Reading position and read marks |
| `GET /discover`, `GET /discover/browse` | The sources with their lists, and one page of a list or search (`type`, `source`, `q`, `page`) |
| `POST /discover/searches`, `GET /discover/searches/{id}` | The same browse or search run in the background (after the response is sent), then fetched by id (kept 15 minutes) |
| `POST /novels` | Add a novel from a Discover result (`title`, `url`); 409 with the existing series when it is already in the library, unless `force=1` |
| `POST /novels/{id}/check`, `GET /novels/{id}/check` | Ask the server to check a novel's source for new chapters, and follow that check. Its `message` names the source site, or gives the error's details, to the owner only |
| `POST /novels/{id}/epub`, `GET /novels/{id}/epub` | Build a novel's ePub and download it |
| `GET /requests/browse` | The Requests page's Discover shelf: `medium` (`manga`), `list` (default the first; `popular`, `trending`, `top` as the source offers them), `page` (1–10), and for books `genre` (`fiction`, `nonfiction`, or a shelf and a genre such as `fiction:fantasy`; an unknown value is no genre). Answers `{medium, lists: [{id, name}], list, source_name, page, has_more, results, audiobook_requests}`, and for books also `genre` (the one the page is for, or null) and `genres` (`{shelves: [{id, name, all_name, genres: [{id, name}]}], lists: [{id, name}]}`: what can be sent as `genre`, and the charts a shelf offers, in order; `lists` is already the right set for what was asked). A shelf or genre's charts are `popular` (Most read), `trending` (Reading now), `top` (Top rated) and `new` (Recent), or with a Hardcover token `trending` (Trending now), `new` (New & popular), `popular`, `top` in that order; `list` omitted is the first with results shaped as a request search's (`requested` included; series already in the library are left out); an empty `lists` when the shelf is off. 502 `browse_unavailable` when the source can't be reached, 503 `browse_busy` (`Retry-After`) while another reader loads the same page; 30 calls a minute per reader |
| `POST /requests` | Request a series: `{search_id, key, note?}` from a request search, `{list, page?, key, note?, medium?, genre?}` from the Discover shelf (`genre` when the result came from a genre page; 410 `browse_expired` when that result is no longer on the list), or `{title, medium, link?, note?}` as free text (medium `audiobook` too). Any body may add `format`: `ebook` (default) or `audiobook` (the audiobook of a book result: a request of medium `audiobook`; 422 `format_not_available` for other media, 422 `no_audiobook` when Audible lists no audiobook of the title, unless its release day is known and ahead). 201 a new request, 200 `joined` when someone else already asked for it, 409 `in_library` (`audiobook_id` for an audiobook) / `already_requested`, 429 `pending_limit` (a request not out yet does not count, and one whose release day is known and ahead is never refused for it). Every request carries `audiobook_id`; book results of searches and the shelf carry `audiobook {in_library, audiobook_id, requested}`, and the lists, searches and shelf say `audiobook_requests` |
| `POST /wanted` | The owner's Add: a book straight on the wanted list, as the owner's own request (`title`, `author`, `cover_url`; only `title` is required). 200 `{state, message, label, request_id}`: `state` is `added`, or `already` when the title has an open request (`request_id` is that one), and `label` is what to show in place of Add. 403 for a reader, 404 `requests_disabled`, 409 `in_library`, 422 `invalid_title` |
| `POST /wanted/series` | The owner's **Add all** on an author's page: the missing books of a Hardcover series onto the wanted list, searched one after another (`author`, `hardcover_id` from `GET /authors/catalogue`; which books is worked out on the server). 200 `{added, already, refused: [{title, message, code}], message, last_search_at}`, `added` 0 when nothing is left to add. 403 for a reader, 404 `requests_disabled`, `unknown_author` or `unknown_series`, 409 `author_uncertain` (the page's `catalogue.uncertain`), 422 `too_many` |
| `GET /highlights`, `POST /highlights`, `DELETE /highlights/{id}` | Highlights (the website's bookmarks: an excerpt with an optional note), newest first, per novel with `novel_id` |
| `GET /search` | Full-text search in downloaded chapters, the website's `/search` (series are not listed): `q` (2 to 200 characters), `novel_id` (inside one series), `page` (1 to 1000, 40 per page). Answers `{query, page, has_more, results}`, chapters whose title matches first, then those whose text does. A result is `{chapter, novel, excerpt, matches}`: `chapter` as in `/novels/{id}/chapters` plus `novel_id`, `novel` `{id, name, author, medium, cover_url}`, `excerpt` plain text around the first match (`""` for a chapter without text, such as a manga chapter), `matches` the ranges to highlight in it, `[{start, length}]` in UTF-16 code units (what Kotlin's `String` and Swift's `NSString` count; an emoji is 2), `[]` when the match is only in the chapter's title. A bad parameter is 422; 30 searches a minute per reader (not the owner), then 429 |
| `GET /stats` | Reading and listening stats (`range` = 30, 90 or 365 days): headline, range totals, daily / weekly, heatmap, by medium, top genres, series and audiobooks, hours, weekdays, the year, milestones |
| `GET /lists`, `POST /lists`, `PATCH /lists/order`, `PUT /lists/memberships`, `PATCH`/`DELETE /lists/{list}`, `PUT`/`DELETE /lists/{list}/novels/{novel}` | Categories (reading lists): create, reorder, hide on Home, rename, delete, and add or remove series, also many at once |
| `GET /want-to-read`, `PUT`/`DELETE /novels/{id}/want-to-read`, `GET /favourites`, `PUT`/`DELETE /novels/{id}/favourite` | The built-in Want to read and Favourites |
| `POST /novels/bulk-read` | Mark whole series read or unread |
| `GET /chapters/{id}/pages`, `GET /chapters/{id}/cbz` | A manga chapter's or comic issue's pages, and the same as a CBZ (the KOReader plugin). `max_width` goes up to the next of a fixed list of widths, so a chapter has few cached variants; building is limited (`NOVARR_CBZ_*`): 429 `throttled` after 60 builds a minute per reader, 503 `busy` / `disk_full` with `Retry-After` when too many are being built or the disk is nearly full. Cached archives are never counted |
| `GET /novels/{id}/position` | The reader's latest position in a series (`position`), and, when that is the asking device's own, the place another device left (`other`, with `ahead`), and the furthest place any other device has read (`furthest`, with `ahead` measured against the optional `?chapter=&progress=`, or the asking device's own place): what the readers' "Jump to latest" and the Kindle's question go to |
| `GET`/`POST /novels/{id}/send` | Send to my Kindle / email: the last send, or start one (202; 422 `no_address`, 429 `too_many` after 20 an hour) |
| `POST /novels/{id}/audiobook/ask` | Ask for the audiobook of a book without one |
| `POST /requests/searches`, `GET /requests/searches/{id}`, `GET /requests`, `GET`/`DELETE /requests/{id}`, `PUT /requests/{id}/categories`, `POST /requests/{id}/approve`, `/decline`, `/rerank`, `PUT /requests/{id}/release-date` | Request searches, my requests (cancel or leave), categories for when it arrives, and the owner's decisions (and the release day of one not out yet). Every request object ends with `catalogue_links`: the item’s catalogue pages, best first, `[{catalogue, label, url, exact, kind}]`: the record it was made from, then what it became in the library; a search (`exact` false) when nothing identifies it |
| `GET /notifications`, `GET /updates` | The request feed and the new-chapters feed |
| `POST /books/uploads`, `POST /books/inbox` | ePubs from the apps (`epub[]`, `note`; 201 with what was sent and refused), and the books-by-email Worker (shared secret) |
| `GET /audiobooks`, `GET /audiobooks/continue`, `GET /audiobooks/{id}`, `GET /audiobooks/{id}/parts/{index}` | Audiobooks, continue listening, one audiobook (parts, chapters, bookmarks), and a part streamed with HTTP Range (signed URL). An audiobook's `series` / `series_index` are its BOOK series: its book's, else its own. Its `language` (the detail's last key but one; in the summary before `status` and `ebook_asked`) is ISO 639-1 (`"de"`), or null when unknown (counted as the library's, `NOVARR_DOWNLOADS_LANGUAGE`); one in another language fulfils no request and leaves its book's audiobook wanted. `foreign_language` (after it) is the language tag to show: the language's name for one in another language (`"German"`), the library's own (`"English"`) for one in its language whose book also has an audiobook in another language, else null. `status` is `ready` or `unmatched` (waiting for the owner to match it), and `ebook_asked` is true while it has no book and waits on a pending book request (*Ask for the ebook*); both are in the summary and the detail, as are `genres` and `fiction`, its book's (`[]` and null without one). A removed audiobook answers 404 `{message, code: audiobook_missing}` on every audiobook endpoint (an unknown route's 404 has no `code`: how the apps tell a removed audiobook from an older server). The detail ends with `catalogue_links`: the item’s catalogue pages, best first, `[{catalogue, label, url, exact, kind}]`: its Audible page in the store of its ASIN, else a search of Audible |
| `GET /series?name=` | One book series as the website's series page shows it: what Hardcover knows of it and its reading order, each entry with the library's book and audiobooks or what to search for to request it (shape below). Last, `catalogue_links` (`[{catalogue, label, url, exact, kind}]`): the series' own Hardcover page, or a search there (`exact` false) when it has none. 404 `{message}` when the library has no book or audiobook of that series, 422 without `name` |
| `GET /authors/catalogue?author=` | An author's page as the website shows it (the first person of `author` the library has): `{author: {name, key}, also, catalogue: {state, name, url, checked_at, linked_by_owner, uncertain}, can_add, add_all_spacing_minutes, add_all_note, library, more, minor}`. `also`: the names of the other people `author` names that the library has works of (a co-written book's "Ada Wren, Bo Lark" gives `["Bo Lark"]`), each with a page of their own. `uncertain`: Hardcover's author was picked by the name alone and may be another writer of that name; offer no **Add all** until the owner has confirmed the author on the website. `add_all_note`: what **Add all** costs, in the server's words, to show after the question ("Add 12 books of … to the wanted list?"). `state` is `found`, `none` (Hardcover lists no series), `looking` (not looked up yet: it is queued), `hidden` (by the owner) or `off`. `library`: the library's series `{key, name, held, listed, known, works, theirs, description, completed, cover_url, hardcover_name}`; `more`, and `minor` (hardly anyone on Hardcover has them): the series it lacks `{hardcover_id, name, url, description, books_count, completed, years: [from, to], cover_url, held, missing, in_sets, to_add, entries: [{position, title, authors, year, cover_url, in_library, novel_id, in_set, wanted}]}` (`in_set`: `{novel_id, title}` of the library's set that holds a book it lacks by itself, else `null`, and `in_sets` counts them; `to_add`: how many books the owner's **Add all** would add, the missing ones in no set and with no open request). `wanted` is for the owner: `true` on the wanted list, `false` an upload waiting for review, `null` no open request (always `null` for a reader). 404 `unknown_author`, 422 without `author` |
| `GET /series/authors?author=` | Every book series under its authors, as the website's **Series by author** shows it, in its order: `{authors: [{key, name, initial, series: [{key, name, held, listed, known, works, theirs}]}], totals: {authors, series}, author, filtered}` (shape below). `author` (optional: a name as a book or a series writes it) gives that author's headings only, each person's of a field naming several; a name nobody in the library has gives every author with `filtered` false. Answers a conditional GET (`ETag` / `If-None-Match` → 304 while the list is unchanged), like `GET /novels` |
| `PUT /audiobooks/{id}/progress`, `POST /audiobooks/{id}/bookmarks`, `DELETE /audiobooks/{id}/bookmarks/{bookmarkId}` | Listening position (the newest write wins; older ones answer `stale`; optional `played_ms`, the milliseconds actually played since the last acknowledged write, 0–86,400,000, is what listening time is counted from) and bookmarks |
| `GET /audiobooks/inbox`, `POST /audiobooks/scan`, `POST /audiobooks/{id}/match` | The owner's inbox, Scan now, and linking an audiobook to a book (also as another part of a book that has audiobooks). Linked to a book while it waits on its *Ask for the ebook* request, that request is approved with the book (made available, its readers told); left standalone, it keeps waiting |
| `GET /audiobooks/{id}/book-matches?q=&author=` | The owner's book search for matching an audiobook, as its match page: `q` blank is the audiobook's cleaned title, `author` absent its own author and empty none (the title alone). `{q, author, exact, books: [{id, title, author, series, series_index, cover_url, has_audiobook}], asked_ebook}`: `q` / `author` as searched (`""` for no author), `exact` false when the books (at most 20) are only the closest, `has_audiobook` when the book has another audiobook already, `asked_ebook` `{request_id, title, author}` while the ebook asked for it waits, else null |
| `POST /audiobooks/{id}/ask-ebook` | The owner's *Ask for the ebook* `{title?, author?}` (the audiobook's own when absent): 201 `{request: {id, title, author, status}, joined, message}` (`joined` when someone's request for the book was joined); 422 `{message, code, novel_id?}` when refused (`already_asked`, `not_unmatched`, `in_library` with the library's book as `novel_id`, …) |
| `POST /audiobook-uploads`, `GET`/`DELETE /audiobook-uploads/{id}`, `PUT /audiobook-uploads/{id}/files/{index}/chunks/{n}`, `POST /audiobook-uploads/{id}/complete` | A chunked, resumable audiobook upload: create (limits checked), send chunks (idempotent), complete (checked inline or by a queued job), status, cancel |
| `GET /koreader/plugin`, `GET /koreader/plugin/files/{path}` | The KOReader plugin's update manifest and files |

**`GET /series?name=<series name>`** (any spelling: names are compared lower case with their whitespace collapsed):

```json
{ "series": {
    "name": "Skyward", "author": "Brandon Sanderson", "description": "…", "books_count": 4, "completed": true,
    "in_library": 3, "source": "hardcover", "url": "https://hardcover.app/series/skyward-brandon-sanderson",
    "entries": [
      { "position": 1.0, "title": "Skyward", "author": "Brandon Sanderson", "year": 2018, "cover_url": "https://…",
        "in_library": true, "novel": { …a novel summary, as GET /novels lists it… },
        "audiobooks": [ { …an audiobook summary, as GET /audiobooks lists it… } ], "request_query": null },
      { "position": 2.0, "title": "Starsight", "author": "Brandon Sanderson", "year": 2019, "cover_url": "https://…",
        "in_library": false, "novel": null, "audiobooks": [], "request_query": "Starsight Brandon Sanderson" }
    ],
    "missing_numbers": [ { "from": 11, "to": 26, "count": 16 } ],
    "catalogue_links": [ { "catalogue": "hardcover", "label": "Hardcover", "url": "https://hardcover.app/series/skyward-brandon-sanderson", "exact": true, "kind": "catalogue" } ] } }
```

`author`, `description`, `books_count` (the series' main books), `completed`, `source` (`hardcover`, `manual` or null), `url` (the series on Hardcover), `position`, `year` and `cover_url` are null when unknown; `author` falls back to the author most of the library's works name. `in_library` (the series) counts the entries the library has. Entries are in series order (unnumbered first, then by number; novellas such as 2.1 included): Hardcover's reading order (one edition per position: the library's, else the book's own record over a translation or a duplicate, else the most read; no box sets, no translations, no part of a book split into volumes and no hardly read edition between two books unless the library has them) with every work of the library it does not list merged in by its own number. When the library numbers the series differently from Hardcover and holds numbered works Hardcover does not list, the entries carry the library's numbers: an entry the library has is at its work's number, and one it lacks has `position` null. `novel` is null when the library has only the audiobook; `request_query` is null for an entry the library has and is the search for the Requests page otherwise (the website links `/requests?medium=book&q=<request_query>`, which runs it). For an entry the library has, `cover_url` is the library's own cover (the novel summary's, else the audiobook's), absolute; otherwise the catalogue's. A series never looked up yet is queued for a look-up (`books:series-info`) and answers what the library has meanwhile. `missing_numbers` lists the gaps, ascending: each run of whole numbers from 1 to the highest number of any entry that no entry holds (a novella such as 2.5 holds none), `from` and `to` inclusive; `[]` when there are none or the highest number is past 500. A missing entry with a title is in `entries`, never in `missing_numbers`.

Every 429 from the sign-in endpoints is `{"code":"throttled","message":"… Try again in N seconds.","retry_after":N}` with `Retry-After`. With sign-in on, send `Authorization: Bearer <token>` (it is read on `/api/*`, `/opds` and the ePub download only; on web pages a bearer token is ignored); a missing or bad token answers 401 `{"message", "code": "unauthenticated"}` and an admin-only endpoint answers 403 `{"message", "code": "forbidden"}` to a reader (Discover and adding novels are admin-only). List endpoints answer conditional requests (`ETag` / `If-None-Match`). A Discover search can take a minute or two when the source sits behind FlareSolverr. A check runs on the queue (`novel:toc`, then `novel:chapter`), so it needs the queue worker or the scheduler's drain. A background Discover search does not use the queue.

**`GET /series/authors`** (optionally `?author=<name>`):

```json
{ "authors": [
    { "key": "brandon sanderson", "name": "Brandon Sanderson", "initial": "B",
      "series": [
        { "key": "skyward", "name": "Skyward", "held": 3, "listed": 4, "known": true, "works": 3, "theirs": 3 },
        { "key": "the reckoners", "name": "The Reckoners", "held": 2, "listed": 2, "known": false, "works": 2, "theirs": 2 } ] },
    { "key": "", "name": "Unknown author", "initial": "#",
      "series": [ { "key": "orphans", "name": "Orphans", "held": 1, "listed": 1, "known": false, "works": 1, "theirs": 1 } ] }
  ],
  "totals": { "authors": 1, "series": 3 }, "author": null, "filtered": false }
```

Authors are in the page's order (by name as written, one entry per person whatever the spelling), each with their series by name; the series whose books name nobody come last, under `key` `""`. A series' `held` and `listed` are its page's "3 of 4 in your library"; `known` false means nothing says how long the series is, so only `held` counts ("2 books"). `works` is how many of the series' works the library has and `theirs` how many of those the author is on: under `works` for a co-written series ("1 by this author"), which is listed under each of its authors. `initial` is the name's first letter, A to Z, else `#`. `totals` are the whole library's whatever was asked ("Unknown author" is not counted as an author). `author` is the name asked (null when none) and `filtered` whether `authors` holds only that name's headings: the name is matched as the series page's author link is (spelling aside, and the catalogue's "J.R.R. Tolkien" finds the library's "John Ronald Reuel Tolkien"). The answer is one page: a fixed number of database statements whatever the size of the library, with each series' figures stored between calls.

### iPhone / iPad app (`ios/`)

A native SwiftUI app (iOS 17+, **version 2.23 (25)** in `ios/project.yml`; what changed in each version is in `ios/CHANGELOG.md`, bundle id `au.com.atomicinsights.novarr`) that does what the Android app does. Connect to the server by address and sign in when the server has accounts (name and password, then a sign-in code when the address asks for a second step: authenticator app, emailed code or recovery code; or **Link with a code instead**, entered on the website under Account → Link a device). Then:

- **Home** — a summary of your categories, new chapters underneath, your stats; Settings › Home turns Continue, Favourites, Want to read and Reading & listening back on and picks the tab Novarr opens on. **Suggest categories on Home** there takes the "Create your first category" card off Home for the account (the website and other devices too), and the eye beside Want to read and Favourites in Manage categories hides either shelf, also before there is a category.
- **Comic collections** — on the Comics tab, two or more comics of one collection (set by the owner on the website) share one tile ("7 SERIES") with their combined progress. It opens the collection: its comics in order, each under its short title ("Season 8"), made from the library already loaded, so it works offline. Touch and hold the tile to mark them all read, set their categories or download them. A search, a filter or a selection lists the comics one by one.
- **Library** — tabs Web Novels · Manga · Comics (when the server has comics) · Books (when the library has books), a tab per category plus Uncategorised; press and hold a cover → **Select** to set categories (three-state sheet, new category), mark read / unread (with Undo) or download several at once; Favourites and Want to read; Manage categories (create, rename, reorder, hide on Home, delete). Status, origin and sort are behind one **Filters** control that shows how many are on; the chosen ones show as removable chips.
- **Reading** — the text reader in **Scroll** or **Pages** mode (finishing a chapter or tapping Next chapter marks it read; 95% scrolled counts), the **page reader** for manga and comics (left to right / right to left / vertical from the series' reading mode, offline pages), books with "The end", Highlights, and a **Chapters** button in the reader (or a tap on the title) that opens the chapter list with search. A series' main button names the chapter it opens ("Read again" once finished), a long chapter list has **Jump to where I am**, and the series menu has **Download ePub** (a web novel's is built on the server first, a book's is its uploaded file; it is fetched, then offered to Files, Books or AirDrop). The page reader has a **page slider** ("Page 80 of 212" while dragged, a jump on release, right to left in right-to-left series, in vertical scroll too) and, in landscape on a reader at least 600 points wide, **two pages side by side** by the same pairing rule as Android (the first page and wide pages alone; **Two pages side by side in landscape** in the reading mode menu turns it off). With a hardware keyboard, arrows, space and Page Up / Down turn pages in the paged modes (in right-to-left manga the left arrow goes forward, as on the website) and scroll a screenful in Scroll mode and vertical comics. **Showing the controls:** in Scroll mode tap anywhere; in Pages mode tap the top fifth of the screen (full width) or the middle third; the outer thirds turn pages, swipes too. With **Clock and progress** on in the reader's settings (on to begin with), the foot of the page shows the time, where you are in the chapter and, at the right, how far you are through the whole book.
- **Read aloud** — the headphones button at the top of the text reader reads the chapter with the system's voices (`AVSpeechSynthesizer`), from the first paragraph on screen: the paragraph being read is marked and kept in view (Pages mode turns the page), the bar has previous / next paragraph, pause, stop, **Voice speed** (0.8×, 1×, 1.25×, 1.5×) and **Voice** (the English voices installed, by name; both remembered on the device), and the place is saved as it reads. It carries on into the next chapter, keeps reading with the screen locked (Lock Screen and headphone controls; previous / next there move by chapter), pauses for calls and unplugged headphones, and stops when the reader is left; it and the audiobook player never play together.
- **Search inside chapters** — when the server offers it (`meta.search`), Home's search has **Titles | In chapters** and a series page's search has **Search in the text** (not for manga or comics). The search is sent only when the keyboard's search key is pressed (`GET /api/v1/search`), results show the excerpt with the matched words in bold and load further pages as the list is scrolled, and a result opens the chapter at the matched passage as a look-up, so the reading place is not moved.
- **Continue from outside the app** — a **Continue** widget (Home Screen small and medium, and the Lock Screen's rectangle) shows the book or audiobook used last with its cover and place; it reads only a snapshot the app leaves in its App Group (`group.au.com.atomicinsights.novarr`), never the network or the sign-in token, and is cleared on sign-out. A tap opens the reader, or the player paused, through the app's own `novarr://` links (`novarr://continue`, `novarr://listen`; anything else is ignored). **Continue reading** and **Resume audiobook** are App Intents, so they appear in Shortcuts, Spotlight and Siri. The widget is a second target (`NovarrWidgets`, bundle id `au.com.atomicinsights.novarr.widgets`): the first build for a device registers that id and the App Group with the signing team.
- **Offline** — download chapters, manga and comic pages, books and audiobooks; a Downloads screen. Chapter and manga downloads try again after a connection or server problem, and **Download chapters on Wi-Fi only** (Settings, off to begin with) holds them on mobile data. An **audiobook bookmark** added without a connection shows at once and is sent later, by the same rules as Android. A saved chapter opens after at most 1.5 seconds when the server does not answer, and progress made offline is kept until the server itself confirms it (a hotel Wi-Fi sign-in page or a proxy error does not count).
- **Audiobooks** — a Listen tab and a full player (speed 0.5–3×, skip back / forward, chapters, bookmarks with notes, sleep timer, and **Big button** in the ⋯ menu: the whole screen plays or pauses until the button at the bottom is held), touch and hold → **Select** on the Listen tab to categorise, mark, download or remove downloads for several at once, background playback with Lock Screen / Control Centre / headphone and car Bluetooth controls, pause on calls and unplugged headphones, a stream that lost its connection carrying on from the same place when the network is back within about two minutes, position and listening time synced like Android, offline downloads, chunked resumable uploads (in the app or by opening audio files from Files; an `.mp4` that holds sound only is picked on the upload screen, as Novarr does not offer itself for every video).
- **Requests** — every medium (Books · Web Novels · Manga · Comics): search, ISBN, a pasted Goodreads / Amazon link, Me too, the Discover shelves (books by Fiction, Non-fiction and genre), hold a card to request it into a category, My requests (with uploads, and **Categories** to change a request's categories); Ask for the audiobook. The owner's **Decided** list opens a request whenever the library has the title.
- **Series by author** — on the Library's Books tab, **Series by author** (in the **…** menu on an iPhone, its own button at the top on an iPad) lists every book series in the library under its authors (`GET /series/authors`, in the website's order), each with "3 of 9" or "3 books" and, for a co-written series, "1 by this author"; a series the library has all of is in the accent colour. The find field narrows the list to the authors and series you type (capitals and accents aside), a series opens its series screen, and an author's name opens the author's screen. The list is saved for offline. Shown while the server offers it (`meta.series_authors`).
- **An author's screen** — opened from an author's name in the Series by author list, on a book series screen and on a book's own page (`GET /authors/catalogue`; a field naming several people opens the first, with the others under **Also named**). **In the library**: the author's series with cover, how much of each you have and its description; a series opens its series screen. **More on Hardcover**: the series Hardcover lists that the library lacks or has only a part of ("24 of 56 in the library"), each with its years, whether it is complete and a link to Hardcover; **Books** unfolds its books, each in the library (opens the book) or missing. For a missing book a reader has **Request** (the Requests search for it); the owner has **Add** (straight onto the wanted list, `POST /wanted`) and **Search**, and a book already asked for says "On the wanted list" or "Waiting for review". A book the library lacks by itself but holds inside a set (an omnibus of books 1 to 3) says "In a set you have" with the set's title, which opens it; **Add all** leaves those out. The owner's **Add all N missing** asks first, naming how many books and what the server says it costs (`add_all_note`), then adds them (`POST /wanted/series`). When Hardcover's author was picked by name alone (`catalogue.uncertain`) the screen says so and offers no **Add all** until the owner confirms the author on the website. Series hardly anyone on Hardcover has are folded away at the end. **All authors** goes to the whole list; the page is saved for offline. The owner's Hardcover author tools (paste an address, refresh, hide) are on the website only.
- **Details links** — every request (My requests and the owner's To review), and the series, book, comic, audiobook and book series screens, have a **Details** line: the title's page on its catalogue (Comic Vine, NovelUpdates, Audible, Open Library, Hardcover …), or a **Search …** link when the server knows no exact page. The app shows the links the server sends (`catalogue_links`), in its order, at most four; one without a label or with an address that is not http(s) is left out. They open in Safari. A server that does not send them shows no line.
- **Books** — Send to my Kindle / email; open an ePub in Novarr from Files or any app's Share sheet (or pick one in Settings) to upload it.
- **Stats** — 30 / 90 / 365 days with Swift Charts, a year heatmap, top series and genres, milestones.
- **Notifications** — request news and one combined new-chapters notification, from background refresh (iOS decides when it runs) and a check on every open.
- **Privacy** — Settings › About links to the server's Privacy Policy page, and the app carries Apple's privacy manifest (`ios/Novarr/Resources/PrivacyInfo.xcprivacy`: no tracking, no data collected by the developer; it declares the app's use of UserDefaults and of elapsed system time).

Not on iOS: **CarPlay** (Apple's CarPlay audio entitlement is needed), skip silence and volume boost (AVPlayer has neither), the in-app updater, e-ink mode and volume-button page turns, push notifications, a share extension (document types are used instead).

**Building.** The Xcode project is generated from `ios/project.yml` with [XcodeGen](https://github.com/yonaskolb/XcodeGen): `cd ios && xcodegen generate`, then open `ios/Novarr.xcodeproj`, or test with `xcodebuild -project Novarr.xcodeproj -scheme Novarr -destination 'platform=iOS Simulator,name=iPhone 17' test` (`NovarrTests`). `DEVELOPMENT_TEAM` in `project.yml` is the owner's own team.

**Installing on your own iPhone without a paid developer account.** Sign your Apple ID into Xcode (Settings › Accounts), connect the iPhone by cable and trust the Mac, turn on Settings › Privacy & Security › **Developer Mode** (the phone restarts), choose your *Personal Team* for the Novarr target, then build and run (or `xcodebuild … -destination 'id=<UDID>' -allowProvisioningUpdates -allowProvisioningDeviceRegistration build` and `xcrun devicectl device install app --device <UDID> <path>/Novarr.app`). The first launch needs Settings › General › **VPN & Device Management** › your Apple ID › **Trust**. A Personal Team build stops opening after **7 days**: build and install it again (your data stays). With a paid developer account the same project goes to TestFlight.

### Android app (`android/`)

A native Kotlin / Jetpack Compose app (Android 8.0+, API 26; currently 1.49, build 50, from `versionName` / `versionCode` in `android/app/build.gradle.kts`): connect to the server by address, sign in when the server has accounts, then Home (a summary of your categories, with new chapters below), Library (Web Novels, Manga, Books, Comics and a tab per category), Listen (audiobooks), series pages with **Check for new chapters** and offline downloads, the text reader, the page reader for manga and comics, Highlights, Stats, Requests and Settings. There is no library management (adding, editing or deleting series), whoever signs in. Reading progress, read marks and listening positions sync through the API and are queued while offline. What changed in each version is in `android/CHANGELOG.md`.

**Signing in.** With sign-in on, the app asks for the name (or email) and password; on the public address it then asks for a sign-in code: from an authenticator app, emailed on request (**Email me a code**, **Send again** after 30 seconds) or a recovery code, whichever the account has. The password is never stored, and the code step lives only in memory (it survives turning the device, not the app being closed by Android). **Link with a code instead** (when the server offers linking, and always after the server says the account can't pass the second step in an app, such as a passkey-only account) shows a code like `K7M 4QX` to enter on the website under Account → Link a device; the app checks every few seconds until the code is used or expires. When sign-in is switched off at the address the app uses, it says so instead of showing the form.

- **Scroll or Pages** — the text reader scrolls continuously or turns screen-sized pages (tap the right or left side, swipe, or use the volume keys). The place is kept when you switch modes, rotate or change the text size. With **Clock and progress** on in the reader's settings (on by itself in e-ink mode), the foot of the page shows the time, where you are in the chapter and, at the right, how far you are through the whole book.
- **Manga** — paged left-to-right or right-to-left, or vertical scroll, following the series' reading mode; each series can be overridden on the device (Follow series / Pages / Scroll). A **page slider** jumps to any page (it shows "Page 80 of 212" while dragged and jumps on release; right to left in right-to-left series, and in vertical scroll too). In landscape on a window at least 600 dp wide, paged modes show **two pages side by side**: the first page and any wide page (a double-page scan) stay alone, the earlier page of a pair is on the left (on the right in right-to-left), and the place saved is the pair's later page; **Two pages side by side in landscape** in the reading mode menu turns it off. A page that did not load has **Try again**.
- **Reading fonts** — Literata (default), Geist, or the device's serif and sans; the app uses the same mark, colours and fonts as the website.
- **Audiobooks** — a Media3 player in a background service: notification, lock-screen, Bluetooth and headset controls, pause on unplugging headphones, speed, sleep timer, skip silence, chapters, bookmarks with notes, **Download for offline** (resumable, optionally Wi-Fi only). **Big button** (the player's ⋮ menu) turns the whole screen into one play / pause button with nothing that skips or seeks, kept on and with the screen awake until you hold "Hold to leave big button" or press Back twice (one Back, or a swipe in from the edge, only shows "Press Back again to leave"; a short tap on the control shows "Keep holding to leave"). **Android Auto** shows Continue listening, Downloaded, Favourites and Browse (Want to read, All audiobooks, each category with an audiobook), and "play <title> on Novarr" works by voice. Upload an audiobook from a book's page, the Listen tab or by sharing audio files to Novarr: a background upload in 8 MB chunks, three at a time, that resumes after drops and lists its outcome in My requests. An `.mp4` that holds sound only is chosen with the upload screen's own picker (Novarr is not on the share sheet for every video).
- **Categories** — hold any series to select it, then add it to categories or mark it read or unread in one go; Library has a tab per category plus Uncategorised; Manage categories creates, renames, reorders and hides them; Want to read and Favourites are built in. Settings › Home chooses the start tab (Home, Library or Listen) and turns Continue and Reading & listening back on; Favourites and Want to read are rows like any category, shown or hidden with the eye in Choose what Home shows, also before there is a category; **Suggest categories on Home** takes the "Create your first category" card off Home for the account (the website and other devices too).
- **Comic collections** — on the Comics shelf, two or more comics of one collection (set by the owner on the website) share one tile ("7 series") with their combined progress. It opens the collection: its comics in order, each under its short title ("Season 8"), made from the library already loaded, so it works offline. Long-press the tile to select all of its comics. A search, a filter or a selection lists the comics one by one.
- **Settings** — a list of sections, each on its own screen. **A series' page** — long chapter lists have a scroll handle that names the chapter it is at and "Jump to where I am"; a title longer than three lines is cut until tapped; a comic's issues are called issues and the ones the library lacks show in their places (the API's `missing_issues`). **Your stats** — the tiles follow the 30 / 90 day / 1 year switch with the all-time figure underneath. Copies on the device are called "Downloaded".
- **Your stats** — the same figures as the website's Stats (range switch, a year of activity, chapters and listening per day and week, by medium, top genres, series and audiobooks, time of day, weekdays, milestones), with a card on Home.
- **Share to Novarr** — open or share ePubs from any app (one or several) and they go to the owner's approval queue with the outcome per file; **Send to my Kindle / email** on a book or web novel.
- **E-ink mode** for Onyx Boox and similar readers (black on white, no animations, page keys in every reader).
- **Update notifications** — about every 12 hours, while it has a network connection and even when closed, the app asks the saved server's public `GET /meta` (no credentials) whether a newer build is published, and posts one quiet notification per build ("Novarr 1.20 is available", channel *App updates*). Tapping it opens Home, whose banner offers **Update** and shows what's new (the release notes from `meta.android.notes`). Settings › Notifications › **Notify me about app updates** turns it off; on Android 13+ the app asks for the notification permission once on Home after you connect, and Settings explains how to allow it if it was denied. No Google services are involved (WorkManager on the device); failures, such as being away from your home network, wait quietly for the next check.
- **Requests** — when the server offers them (`meta.requests`), Home's **Requests** row and its top bar (the rail on tablets) open Requests: search every source for a book, web novel, manga or comic (or paste a Goodreads or Amazon link) and request it, browse the Discover shelf (hold a result to request it straight into a category), (with a note, or "Request it anyway" by title), or tap **Me too** on a series someone else already asked for to be told when it's ready, follow your requests (cancel a pending one, leave one you joined, open an available one), and, for the owner on the home network, review everyone's pending requests oldest first (pick a source from the ranked shortlist, or give a series URL; approve or decline with a reason), with a **Decided** list beside it: everyone's requests already approved or declined, a server page at a time. These need a connection; nothing is queued. The app reads the server's request feed (`GET /notifications`) hourly in the background and posts a notification per item (channel *Requests*; Settings › **Notify me about requests**), and when opened shows a dot on Requests instead. Each item is shown once: the feed's cursor is saved per server and account only after the items were shown.
- **Series by author** — the Books library's **⋮** menu has **Series by author**: every book series in the library under its authors (`GET /series/authors`, in the website's order), each with "3 of 9" or "3 books" and, for a co-written series, "1 by this author"; a series the library has all of is in the accent colour. The find field narrows the list to the authors and series you type (capitals and accents aside), a series opens its series screen, and an author's name opens the author's screen. The list is saved for offline. Shown while the server offers it (`meta.series_authors`).
- **An author's screen** — opened from an author's name in the Series by author list, on a book series screen and on a book's own page (`GET /authors/catalogue`; a field naming several people opens the first, with the others under **Also named**). **In the library**: the author's series with cover, how much of each you have and its description; a series opens its series screen. **More on Hardcover**: the series Hardcover lists that the library lacks or has only a part of ("24 of 56 in the library"), each with its years, whether it is complete and a link to Hardcover; **Books** unfolds its books, each in the library (opens the book) or missing. For a missing book a reader has **Request** (the Requests search for it); the owner has **Add** (straight onto the wanted list, `POST /wanted`) and **Search**, and a book already asked for says "On the wanted list" or "Waiting for review". A book the library lacks by itself but holds inside a set (an omnibus of books 1 to 3) says "In a set you have" with the set's title, which opens it; **Add all** leaves those out. The owner's **Add all N missing** asks first, naming how many books and what the server says it costs (`add_all_note`), then adds them (`POST /wanted/series`). When Hardcover's author was picked by name alone (`catalogue.uncertain`) the screen says so and offers no **Add all** until the owner confirms the author on the website. Series hardly anyone on Hardcover has are folded away at the end. **All authors** goes to the whole list; the page is saved for offline. The owner's Hardcover author tools (paste an address, refresh, hide) are on the website only.
- **Details links** — every request (My requests and the owner's To review), and the series, book, comic, audiobook (not in Big button mode) and book series screens, have a **Details** line: the title's page on its catalogue (Comic Vine, NovelUpdates, Audible, Open Library, Hardcover …), or a **Search …** link when the server knows no exact page. The app shows the links the server sends (`catalogue_links`), in its order, at most four; one without a label or with an address that is not http(s) is left out. They open in the browser (or the app that handles that site's links). A server that does not send them shows no line.
- **Read aloud** — the headphones button in the text reader reads the chapter with the device's text-to-speech engine, from the first paragraph on screen: the paragraph being read is marked and kept in view (Pages mode turns the page), the bar has previous / next paragraph, pause, stop and **Voice speed** (0.8×, 1×, 1.25×, 1.5×) and **Voice** (the engine's English voices; both remembered on the device), and the reading place is saved as it goes. It carries on into the next chapter when that can be opened, keeps reading with the screen off (a media notification with lock-screen and headset controls, where previous / next move by chapter), pauses for calls and unplugged headphones, and stops when the reader is left; it and the audiobook player never play together.
- **Search inside chapters** — when the server offers it (`meta.search`), Home's search has **Titles | In chapters** and a series' chapter search has **Search in the text** (not for manga or comics). The search is sent only when the keyboard's search key is pressed (`GET /api/v1/search`), results show the excerpt with the matched words in bold and load further pages as the list is scrolled, and a result opens the chapter at the matched passage as a look-up, so the reading place is not moved.
- **Continue from the launcher** — holding the app's icon offers **Continue reading** and **Resume audiobook** (each only while there is something to go back to; their labels never carry a title), and a **Continue** home-screen widget (Jetpack Glance) shows the book or audiobook used last with its cover and place. The widget shows only what is saved on the device and never uses the network, a tap opens the reader or the player (paused), and it is cleared on sign-out.
- **Offline** — chapter and manga downloads try again twice after a connection or server problem (after 1 and 3 seconds), stop with a message when the device is out of space, and **Download chapters on Wi-Fi only** (Settings › Offline, off by default) holds them until Wi-Fi is back. Reading and listening progress that could not be sent is kept and retried; Settings shows how many updates are waiting to sync. An **audiobook bookmark** added without a connection shows at once and is sent later (one that was never sent can be deleted offline; a send whose answer was lost is matched to the server's copy instead of being made twice).
- **Also** — **Download ePub** in a web novel's or book's menu (a web novel's is built on the server first, a book's is its uploaded file; saved through the system's file picker), **Appearance** (System / Light / Dark, Settings › Display), **Categories** on My requests, a **Privacy policy** link in Settings › About, and for the owner **Open source page** on a series.

Build with the Gradle wrapper from `android/` (JDK 17 and the Android SDK; AGP 9.5 with its built-in Kotlin, Gradle 9.9, compileSdk 37.2, targetSdk 36): `./gradlew :app:assembleDirectDebug`, and `./gradlew :app:testDirectDebugUnitTest :app:testPlayDebugUnitTest` for its unit tests.

**Release and hand-out.** `./gradlew :app:assembleDirectRelease -Pnovarr.release=/path/to/signing.properties` builds a signed APK; the properties file (kept outside the repository) names the keystore and may set `defaultServer`, the address the connect screen starts with. Keep the keystore: an APK signed with another key cannot update an installed one. Copy the APK to `storage/app/apps/novarr.apk` on the server (with an optional `novarr.apk.json` holding `{"package", "version", "build", "notes"}`, `package` being the APK's applicationId) and Novarr serves it at **`/app/android`** and links it from invite emails.

**Two channels.** Android installs an update only from the same package, and the app moved from `studio.visns.novarr` (builds up to 38) to `au.com.atomicinsights.novarr` (build 39 on). The old package's last build (the bridge) goes to `storage/app/apps/novarr-legacy.apk` with its own `.json` (`NOVARR_ANDROID_LEGACY_APK`): Novarr serves it at `/app/android/legacy` and under meta's `android`, the key installed old apps read. The new app, at `/app/android`, is under meta's `android_app`, which the new app and the bridge read. `/app/android`, its What's new page, the emails and `app:announce-android` are about the main APK only.

**One-command publish.** `make release-android` reads `versionName` / `versionCode` from `android/app/build.gradle.kts`, takes that version's release notes from `android/CHANGELOG.md` (it stops before building when the `## <version> (<build>)` section is missing or still says "Notes to come"), builds the signed APK, writes `novarr.apk.json` (`{"package", "version", "build", "notes"}`, by `scripts/android-release-json.php --package=<applicationId>`, the package read from `applicationId` in the same file), keeps the APK and JSON the server has now as `novarr-<version>.apk.bak` and `novarr-<version>.apk.json.bak` beside them (`scripts/android-keep-previous-apk.sh`, run there over ssh; publishing the same version again leaves its existing backup alone, and a failed backup stops the release before anything is copied), copies the new APK and then the JSON to the server with scp, and finally runs `php artisan app:announce-android` there over ssh to email the new version to the owner and the app's readers (see [Operations](#operations); `NO_ANNOUNCE=1` skips it, `make announce-android` sends it later). `NOVARR_ANDROID_SIGNING`, `NOVARR_DEPLOY_HOST`, `NOVARR_ANDROID_APK_DEST`, `NOVARR_SERVER_APP` and `NOVARR_SERVER_USER` override the defaults; `make release-android-dry` (or `DRY_RUN=1`) prints what it would run. Bump `versionCode` first: installed apps see the new build in meta, offer **Update**, download it, check its size and SHA-256 against the server and hand it to Android's installer (the system still asks to confirm, and the first time asks to allow installs from Novarr). Google Play Protect may call the sideloaded update harmful and block it; the banner says so before the first install, and after one that didn't finish it offers **Update** again (reusing the checked download) and **Download in browser**: choose More details → Install anyway.

**Two builds.** The app is built in two variants with the same package, version and signing key: **direct** (the APK above, which readers download from their server and which updates itself in the app) and **play** (an Android App Bundle for Google Play, which has no in-app updater, no update notifications and no permission to install apps, since Google Play updates it). `make release-android` builds the direct APK; `make bundle-play` builds the signed bundle at `android/app/build/outputs/bundle/playRelease/app-play-release.aab` (`DRY_RUN=1` prints what it would run) and uploads nothing.

**Publishing to Google Play.** `scripts/play-publish.py` (Python 3 and the `openssl` command, nothing to install) publishes through the Play Developer API as a service account. Its key file stays outside the repository (`NOVARR_PLAY_KEY`; the package is `NOVARR_PLAY_PACKAGE`, else the `applicationId` in `android/app/build.gradle.kts`). `make release-play` builds the bundle and puts it on a track with that version's notes from `android/CHANGELOG.md`. Play allows 500 characters: when the section is longer, write a shorter text in `android/play/release-notes/<versionCode>.txt`, which is then sent instead. The notes are checked before anything is built, and `make play-notes` shows them without needing the key. `PLAY_TRACK` is `internal` (the default), `alpha` (the Play Console's "Closed testing - Alpha"), `beta` (open testing) or `production`, and `PLAY_STATUS` is `draft` (the default) or `completed`. `make play-listing` sends the store listing in `android/play/listing/<language>/` (title, short and full description, icon, feature graphic, screenshots), and `python3 scripts/play-publish.py check` prints what is on each track and changes nothing. `DRY_RUN=1` has Play check the change and then discards it; every command is one edit, kept whole or not at all. What the script cannot do is done in the Play Console:

- **The first release of a track.** Until the app's first release has been rolled out Play takes only a `draft`, and a draft is not sent for review. Open it in the Console (the track → **Edit release** → **Next** → **Save**), then send everything waiting from **Publishing overview** (**Send changes for review**). After that, `PLAY_STATUS=completed` releases without the Console.
- **App content**: the declarations listed below, and the sign-in for Google's reviewers.
- **The store listing, when Play answers 403** to `make play-listing`: the service account is not allowed to edit the listing (it was not while the app was still a draft), so the texts and images are entered in the Console from the same files.

A new personal developer account also has to run a closed test with at least 12 testers opted in for 14 days before Play lets it apply for production; the days count from when the testers have joined an approved release.

**What Google Play has been told.** These answers live in the Play Console (App content), not in the repository, and have to stay true as the app changes:

- **Foreground services**: `mediaPlayback` (the audiobook player) and `dataSync` (offline downloads and audiobook uploads; declared as network processing, "other"), each with a link to a short screen recording that shows the notification. A new `foregroundServiceType` in `AndroidManifest.xml` needs its own declaration and recording before the release that adds it.
- **Data safety**: nothing is shared with anyone; what the app sends goes to the reader's own server and is declared as collected (personal info, audio files, files and docs, app activity, device or other IDs). "Encrypted in transit" is answered no, because the app also connects to plain `http://` servers on a home network. Deleting an account is explained at `/privacy#delete`.
- **Privacy policy**: the server's public `/privacy` page (`NOVARR_PRIVACY_OPERATOR` / `NOVARR_PRIVACY_CONTACT`).
- **The rest**: no ads, target audience 18 and over, the content rating questionnaire answered no throughout (Everyone / PEGI 3), category Books & Reference, and the icon and feature graphic declared as made with AI.

**A sign-in for Google's reviewers.** Google signs in to an app that needs an account (App content → **Sign in details**), and Novarr has no server of its own to offer, so the reviewers need an address, a name and a password that work from anywhere without an emailed code. A second, small Novarr does this without letting them into the real library: its own checkout, database and web-server site on its own hostname, holding only public-domain books (Project Gutenberg ePubs, a LibriVox audiobook), with an owner account and one reader account for the reviewers. The sign-in details then name that address in their instructions.

- **Its `.env`**: `NOVARR_AUTH=on`; `NOVARR_PUBLIC_HOSTS` empty, since a public host always asks for [the second step](#the-second-step-public-address), which a reviewer cannot pass; `MAIL_MAILER=log` and `QUEUE_CONNECTION=sync`; and `NOVARR_BOOKS_LOOKUP=false`, `NOVARR_BOOK_SOURCES=`, `NOVARR_AUDIOBOOK_SOURCES=`, `NOVARR_REQUESTS=false`, `NOVARR_REQUESTS_BROWSE=false`, `NOVARR_AUDIOBOOK_UPLOADS=false`, so that nothing is looked up, requested or uploaded. No scheduler and no queue worker.
- **Its web server**: an empty `NOVARR_PUBLIC_HOSTS` also turns off the protections of a public address, so refuse requests that arrive from the internet (through the tunnel) outside `/api/`, `/storage/`, `/build/` and `/privacy`. The apps use nothing else, and the web sign-in and settings pages then answer on the home network only.
- **Keep it running and up to date**: Google signs in again at later reviews, and the app expects a server about as new as itself. `deploy.sh` updates the copy after every successful deploy of the main install when it is at `/var/www/novarr-demo` (or where `NOVARR_REVIEW_COPY_DIR` says). To do it by hand, run the copy's own `scripts/update-review-copy.sh` on the server:

  ```bash
  /path/to/the/copy/scripts/update-review-copy.sh --assets-from /path/to/the/main/install
  ```

  It moves the copy to the commit the main install has checked out (fast-forward only), takes the built assets from there, then runs `composer install`, the migrations and the cache rebuild. It refuses, changing nothing, when the copy has uncommitted changes or cannot be fast-forwarded. The copy's own `deploy.sh` is not for this: it deploys the main install, and refuses to start from anywhere else.
- The app still shows its request and upload buttons there; the server refuses them. The screen recordings for the foreground-service declaration can be served from the same instance (`storage/app/public`).

### KOReader plugin (`koreader/`)

For a Kindle (jailbroken, with KOReader) or any other KOReader device (currently 1.17.0, the `version` in `koreader/novarr.koplugin/_meta.lua`). Copy `koreader/novarr.koplugin` into the device's `koreader/plugins/` folder once, enter the server address, and read. What it does:

- **Web novels, books, manga and comics** — the Library switches between them; a book opens like a novel (with its series and the original ePub to download), and manga chapters and comic issues are downloaded as CBZ scaled to the screen (left to right unless the series is right to left).
- **Want to read, Favourites and your lists**, **Requests** (request a book, web novel, manga or comic, My requests, notifications), the **New chapters** feed and **My stats** (today, this week, the range totals, all time, streaks, top series: the server's `/api/v1/stats`), all under More.
- **Series by author** (1.17.0) — every book series under its authors, and an author's page with the series Hardcover lists for them that the library lacks, as plain text lists: a reader requests a missing book, the owner adds one, or all the missing ones of a series, to the wanted list. Under More and on a book's page (**More by …**).

- **Home shelf** with covers; one tap opens the chapter you are on.
- **Joined chapters** — chapters are read in groups of 20, so a chapter change is a plain page turn.
- **100 chapters saved ahead**, and **Wi-Fi switched off** while reading once everything is saved; it comes back by itself to top up and to send progress.
- **Wi-Fi back on when you leave** — closing the book or exiting KOReader switches Wi-Fi on again when Novarr had switched it off; Settings shows how much of the reading time had Wi-Fi on.
- **Discover** — browse or search the sources and add novels from the device; searches run in the background on the server, so the device stays usable.
- **Check for new chapters** when you have caught up, and **reading stats** on the novel page.
- **Reading info line** — chapters and time left, the clock (it moves on every minute) and the sync state, in the status bar at the bottom, at the top (KOReader's Alt status bar, switched on in Novarr chapters only), or both.
- **Quick menu while reading** (1.11.0+) — hold the status bar for the chapter list, the novel's page, previous / next chapter, sync, check for new chapters and Novarr home. The same places are in KOReader's reader menu and can be given gestures (Novarr: home, chapter list, novel page, quick menu, sync now).
- **Leaving a book** takes you back to the Novarr screen it was opened from.
- **Highlights** — text highlighted in KOReader (with its note) is sent to the server and appears on the website's Highlights page and in the apps; the novel page lists them.
- **Accounts** — when the server requires sign-in, the plugin shows a 6-character code to enter on the website (Account → Link a device); from then on the Kindle reads as that reader.
- **Two server addresses** (home and away, a Tailscale name for example), and `https://` through KOReader's HTTP proxy.
- **Updates over Wi-Fi** — the server serves the plugin folder it was deployed with, so deploying Novarr is how a plugin update reaches the device (Novarr ▸ Settings ▸ version row, or automatically with "Install plugin updates automatically"). The Docker image includes the folder; `NOVARR_KOREADER_PLUGIN_PATH` points it elsewhere.

The full guide, including install, settings and troubleshooting, is [koreader/README.md](koreader/README.md). Development: `cd koreader && make test KOREADER_DIR=<path to a KOReader install>` runs the unit tests and `make package` builds `novarr-koplugin.zip`.

---

## Offline reading (PWA)

Novarr is an installable Progressive Web App. **HTTPS is required** (service workers only run in a secure context) — `localhost` and an HTTPS origin (e.g. via Tailscale Serve) both qualify.

**App shell & automatic caching** — the manifest + service worker (`public/sw.js`) make Novarr installable; static assets are cached-first and any chapter you open is cached for later. Offline navigations fall back to the cache, then a friendly `/offline` page; a page the server answers with an error (5xx, as during a deploy) comes from the cache too when there is a copy.

**Download for offline** — on a novel's page, the **Download ▾** menu pre-caches chapters via the service worker with live progress. Range options keep big series manageable:
- **Next 100 unread**
- **All unread**
- **All chapters**
- **Custom range** (from / to chapter number)

Downloads **merge** into any existing offline copy (union by chapter), so you can pull a long series down in chunks. Only chapters the browser really stored are recorded and announced ("Saved 180 of 200 chapters. Try again to get the rest."); chapters already saved on the device are skipped (remove one and download again to refresh it), and a download stops with the reason when you are signed out or the browser is out of space. A record of what's saved lives in **IndexedDB**, powering the **Offline** page (`/library`, "Saved on this device"), which renders with no connection. Downloads stay on the device when a session merely expires; they are removed when their reader signs out, or when a different reader signs in on that browser. (On the website "Downloads" is the owner's Usenet / torrent page under Manage, and "Activity" under System is chapters being fetched.)

**Read-state sync queue** — marking chapters read (and opening cached chapters) or saving a highlight while offline, or while the server is failing, is queued in IndexedDB and **replayed automatically** (on the `online` event, on each page visit, when the page is shown again and after a write that got through, at least 30 seconds apart while the server keeps failing — iOS Safari has no Background Sync). The read-state endpoints are CSRF-exempt specifically so these tokenless replays succeed. A replayed mark never overwrites newer progress from another device: per chapter, the newest recorded time wins. Places kept in the browser (reading position, audiobook position) are stored per reader, so two people sharing a tablet do not open a book at each other's place, and a tab left open past the session's lifetime fetches a fresh token and sends its write again instead of losing it.

> Explicit downloads live in an unversioned `novarr-offline` cache and survive worker updates. Bump `CACHE_VERSION` in `public/sw.js` when changing the app-shell/page caching; auto-cached pages are migrated into the new page cache (bounded to 60 entries) rather than dropped, and old build bundles are pruned only once no cached page still references them.

---

## Tailscale

Novarr can run **on your tailnet** with a bundled Tailscale sidecar, plus an in-app **Settings → Tailscale** panel for status and HTTPS.

**One-command install on your tailnet** (instead of the plain one-click stack):

```bash
curl -O https://raw.githubusercontent.com/RaihaX/novarr/master/docker-compose.tailscale.yml
TS_AUTHKEY=tskey-auth-xxxx docker compose -f docker-compose.tailscale.yml up -d
```

Grab an auth key from the [Tailscale admin → Keys](https://login.tailscale.com/admin/settings/keys) page. The app shares the sidecar's network, so it joins your tailnet automatically (userspace mode — works in an unprivileged Proxmox LXC, no `/dev/net/tun` needed) and can still reach MySQL/Redis/FlareSolverr on the internal network.

**Then, in Settings → Tailscale:**
- See your machine's tailnet status — node name, `100.x` IP, MagicDNS name.
- **Serve over HTTPS** — one switch gives Novarr a `https://<node>.<tailnet>.ts.net/` URL (and satisfies the [PWA's HTTPS requirement](#offline-reading-pwa) with no reverse proxy). The choice persists across restarts.
- **Funnel** — optionally expose it on the public internet (use with care).

After enabling Serve, set `APP_URL` to that HTTPS origin in the compose file.

> **How it works / why a panel, not a magic button.** Tailscale is a root-level daemon, so the *daemon* runs in the sidecar; the app image ships only the `tailscale` CLI and talks to the sidecar's control socket. The panel **degrades gracefully** — on any install without Tailscale it simply shows "not connected," so nothing breaks. (In this stack the app container runs as root so it can drive the Serve/Funnel socket operations.)
>
> Already running Tailscale on the host instead? Point the panel at the host daemon by mounting its socket into the app container — or just use host-level `tailscale serve` directly.

---

## Deployment

Three supported ways to run Novarr:

| Path | Use it when | Details |
|---|---|---|
| **One-click stack** (`docker-compose.oneclick.yml`, or `docker-compose.tailscale.yml` for your tailnet) | Almost always: prebuilt image, nothing to build | [Quick install](#quick-install-one-command), [Tailscale](#tailscale), [DOCKER.md](DOCKER.md) |
| **Bare metal** (`deploy.sh`) | A plain Linux box with nginx, PHP-FPM and MariaDB/MySQL | Below |
| **Clone-and-run stack** (`docker-compose.yml`) | You want to build the image from the source yourself, run on ARM, or change the code | Below, [DOCKER.md](DOCKER.md) |

Unraid: [UNRAID_DEPLOYMENT.md](UNRAID_DEPLOYMENT.md).

### Bare metal (`deploy.sh`)

On a plain Linux box the repo's `deploy.sh` is the whole release process. It:

1. refuses to run from any other checkout than `/var/www/novarr` (the one it deploys) or while another run is busy, then re-executes itself from a temp copy (so the new code can't change the running script);
2. fetches, and checks that the fast-forward will go through: it refuses when the install has commits of its own, or edited files the new code would overwrite;
3. **builds the new release beside the app**, in `/var/www/novarr.next`, while the site keeps serving: `composer install --no-dev`, `yarn install --frozen-lockfile`, `yarn build`. This needs room for a second copy of the code, `vendor/` and `node_modules/` (about 400 MB, removed at the end of the run);
4. **dumps the database** into `storage/backups/` (five copies kept, written through a private credentials file and verified with `gzip -t`) and refuses to continue if the dump fails. Only when the new commits touch `database/migrations` or migrations are pending: a code-only deploy skips the dump (about 10 minutes on a large library) and is undone by its code alone; the nightly backup runs either way. `--backup` always dumps, `--no-backup` never does (or `NOVARR_DEPLOY_BACKUP=always|never|auto`);
5. records the current commit and that dump (if any) in `storage/backups/last-deploy.state` (the rollback point), then enters maintenance mode, printing a bypass secret. From here on nothing needs the network;
6. fast-forwards the code, moves the built `vendor/`, `node_modules/` and `public/build` into place, migrates from a cleared config, then clears and rebuilds the config/route/view caches one by one, without touching the application cache (so scheduler locks survive);
7. restarts the queue worker, normalises `storage/` and `bootstrap/cache` ownership to `www-data`, and reloads any active `php*-fpm` service (opcache may hold the old code);
8. leaves maintenance mode and **probes `/api/health`** (sent to `127.0.0.1` with the `APP_URL` host, or to `NOVARR_HEALTH_URL` if set). An unhealthy answer makes the script exit non-zero with the response; it does not roll back on its own;
9. brings the reviewers' copy ("A sign-in for Google's reviewers" above) to the same commit, when there is one at `/var/www/novarr-demo` (`NOVARR_REVIEW_COPY_DIR` names another directory, `NOVARR_SKIP_REVIEW_COPY=1` skips the step). A failure here is only a warning with the command to run by hand: the deploy still counts as successful. `--rollback` leaves the copy alone.

**If a step fails** the script exits non-zero and says what the site is serving:

- *before maintenance mode* (steps 1 to 4: a registry that times out, a build error, a failed dump): the running site was not touched;
- *in maintenance mode*: the site comes back up by itself with the previous code, dependencies, assets and caches. When the migrations themselves failed, the database is left as it is (some of them may have run) and the script names the command that restores the dump. When new migrations had all run and a later step failed, the site comes up with the new code instead, because that is what the database fits by then, and the script prints an exact rollback recipe;
- *at the health probe*: the new code stays up, and the same recipe is printed.

To go back to the recorded rollback point:

```bash
/var/www/novarr/deploy.sh --rollback          # shows what it will do, asks for "rollback"
/var/www/novarr/deploy.sh --rollback --yes    # no prompt
```

`--rollback` builds the recorded commit beside the app first (the site stays up), then goes into maintenance mode, resets the code, moves the built dependencies and assets into place, **replaces the database with the recorded dump** when that deploy took one (anything written since is lost; tables are dropped first with `db:wipe`; a code-only deploy leaves the database alone), rebuilds caches, brings the site up and probes it. A failure brings the site back up as in a deploy, with one exception: if it stops while the database is being replaced, the site stays in maintenance mode, because it would otherwise serve an empty database without accounts; run it again. It works after a failed deploy and after a successful one, once per deploy. The next `deploy.sh` run pulls `master` again, so fix forward before re-deploying.

The script needs `mysqldump`/`mariadb-dump` and the `mariadb`/`mysql` client (`apt install mariadb-client`), plus `curl` for the health probe. Put immutable caching on `/build/assets/` and `no-cache` on `/sw.js` and `/build/manifest.json` in your nginx site (see `docker/nginx/nginx.conf` for the blocks).

### Clone-and-run stack (`docker-compose.yml`)

The same services as the [one-command install](#quick-install-one-command) (app, one-shot migration, scheduler, MySQL, Redis, FlareSolverr), but the image is built from your checkout instead of pulled:

```bash
git clone https://github.com/RaihaX/novarr.git && cd novarr
docker compose up -d --build        # or: make deploy
```

Open **http://localhost/**. There is nothing to configure: the app key is generated on first start and kept in the `storage` volume, migrations run in the `init` service before the app starts, and all data lives in named volumes (`docker compose down` keeps it, `docker compose down -v` deletes it). The image builds for the machine it is built on, so this also works on Apple Silicon and ARM boards.

Optional settings come from the shell or a `.env` file next to the compose file:

| Variable | Default | Purpose |
|---|---|---|
| `NOVARR_PORT` | `80` | Host port |
| `APP_URL` | `http://localhost` | The origin you browse to (set it when behind HTTPS) |
| `APP_TIMEZONE` | `UTC` | Timezone for schedules and dates |
| `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD` | internal defaults | Only applied when the MySQL volume is first created; the database port is never published |
| `MAIL_MAILER`, `RESEND_KEY`, `MAIL_FROM_ADDRESS` | mail off | Daily summary and Send-to-Kindle |
| `NOTIFICATION_WEBHOOK_URL` | none | Failure alerts |

Update with `git pull --ff-only && docker compose up -d --build` (take a backup first: `make backup`). The `Makefile` wraps the common commands (run `make help` for the full list):

| Command | Description |
|---|---|
| `make deploy` | Build the image and (re)start the stack; migrations run in `init` |
| `make logs` / `make logs-app` | Tail logs (all, or a single service) |
| `make shell` / `make tinker` | App container shell / Tinker REPL |
| `make db-shell` | MySQL shell |
| `make backup` / `make backup-list` | `php artisan backup:run` / `backup:list` in the app container |
| `make health` / `make smoke-test` | Health endpoints / smoke tests |
| `make restart` / `make down` / `make up` | Lifecycle control |
| `make dev` | Adds `docker-compose.dev.yml`, which bind-mounts the checkout for live editing |

The production image has no Composer, Node or dev dependencies: run tests and linting on a development machine (see [Development](#development)).

- **Full Docker guide:** [DOCKER.md](DOCKER.md)
- **Unraid guide:** [UNRAID_DEPLOYMENT.md](UNRAID_DEPLOYMENT.md)
- **Moving a library to a new install:** take a backup and restore it there (see [Backup and restore](#backup-and-restore)).

For PWA installs you'll want HTTPS in front of the stack — terminate TLS at your reverse proxy (or Tailscale Serve) and point `APP_URL` at the HTTPS origin.

### Continuous integration

`.github/workflows/docker-publish.yml` runs on every push and pull request to `master`. The **test** job has three legs. PHP 8.3 with sqlite installs the image's extensions and the locked Composer and Yarn dependencies, builds the assets, then runs `php artisan test --fail-on-incomplete`, `yarn test:js`, the Python tests in `tests/scripts` and `composer analyse` (static analysis: a problem that is not in `phpstan-baseline.neon` fails the build); `composer audit` runs there too and fails on a known advisory, while `yarn audit` is advisory only. PHP 8.3 against a `mariadb:10.11` service runs the PHP suite on the production engine, migrations included. PHP 8.5 with sqlite runs it on the Docker image's PHP version. The **stack** job then builds the image and boots `docker-compose.yml` on amd64 and arm64. Only after the tests pass does the **build** job (pushes and tags only, not pull requests) publish `ghcr.io/raihax/novarr`.

`.github/workflows/app-tests.yml` runs the unit tests of the apps and of the KOReader plugin, which the workflow above does not. The **Android** job runs on a push or pull request to `master` that changes `android/` or the workflow itself: `testDirectDebugUnitTest` and `testPlayDebugUnitTest`, and a debug APK of each flavor, on Linux with JDK 17. The **KOReader** job runs when `koreader/` or the workflow changes: it downloads the pinned KOReader Linux release named in the workflow, checks its SHA-256 and runs `make test` with that release's LuaJIT. The **iOS** job runs only when the workflow is started by hand (Actions → App tests → Run workflow, or `gh workflow run "App tests"`), because it needs one of GitHub's macOS runners and was often cancelled unstarted after fifteen minutes in their queue. A change to `ios/` is therefore tested on a Mac before it is merged: `xcodegen generate` in `ios/`, then the `Novarr` scheme's tests on an iPhone simulator, on the oldest iOS the change should work on as well as the newest (a layout can differ between them). When started by hand the job generates the project with xcodegen and runs the test scheme on an iPhone simulator with the newest Xcode the runner has; a test that fails there is run again, up to three times in all, because the tests that host a real window are sensitive to a slow shared runner. None of these jobs signs or publishes anything.

### Publishing on the internet with a Cloudflare Tunnel

Novarr can be reached from the internet at one hostname (say `read.example.com`) through a [Cloudflare Tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/): Cloudflare terminates HTTPS and a `cloudflared` connector on your LAN forwards plain HTTP to nginx, keeping the public `Host` header and adding `X-Forwarded-Proto: https` and `X-Forwarded-For`. The LAN and Tailscale addresses keep working as before.

1. Point the tunnel's public hostname at nginx (`http://<novarr-box>:80`) and turn on **Always Use HTTPS** for the zone.
2. Turn sign-in on (Settings → Users, or `php artisan novarr:auth on`).
3. In `.env`:

   ```dotenv
   NOVARR_PUBLIC_HOSTS=read.example.com
   # optional, default https:// + the first host:
   # NOVARR_PUBLIC_URL=https://read.example.com
   # the connector's address (127.0.0.1 if cloudflared runs on the Novarr box;
   # keep 127.0.0.1 in the list if Tailscale Serve proxies to it):
   TRUSTED_PROXIES=192.168.1.50,127.0.0.1
   # optional: Cloudflare's human check on the sign-in and invite forms
   # TURNSTILE_SITE_KEY=…
   # TURNSTILE_SECRET_KEY=…
   ```

   then `php artisan config:cache` (deploy.sh does it) and check `php artisan novarr:auth status` — it shows the public address and warns while sign-in is off.

What changes **on the public address only**:

- **No admin features, even for the admin.** Every admin page and API endpoint answers 403 "Admin features are only available on your home network."; admin buttons, Home cards and palette commands are hidden. The admin can sign in there and read like any reader. Do admin work (adding series, settings, users, invites) from the home network or Tailscale.
- **Sign-in is required, with a second step.** With sign-in off every page except sign-in, health and the app-download/pairing endpoints answers 403 "This address is only available once sign-in is turned on." — accepting an invite and the apps' sign-in (`POST /api/v1/auth/token` and its second step) included, so no account or token is made there before sign-in is on — and `/api/v1/meta` reports `auth.required: true, auth.available: false`. With it on, the password is followed by a second step (see [The second step](#the-second-step-public-address)) and `auth.second_step` is `true`; OPDS takes catalogue passwords only.
- **HTTPS only:** links are generated as `https://read.example.com/…`, session and remember-me cookies are `Secure`, and responses carry `Strict-Transport-Security: max-age=31536000`.
- **Not for search engines:** `X-Robots-Tag: noindex, nofollow, noarchive` on every response (and `robots.txt` disallows everything on every host), plus `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin` and `X-Frame-Options: DENY`.
- **Tighter limits:** on top of the per-name sign-in limit, at most 20 credential attempts per IP per 10 minutes across the web login, `POST /api/v1/auth/token`, wrong second-step codes and passkeys, OPDS (HTTP Basic) and invite acceptance (429 with `Retry-After`). The second-step and passkey endpoints are also limited to 30 requests a minute per address. This relies on `TRUSTED_PROXIES` naming the connector, so the visitor's address (from `X-Forwarded-For`) is the one counted. `CF-Connecting-IP` is not used.
- **Account lock:** 10 wrong passwords for one sign-in name as typed (a name, an email, or a name nobody has: all alike), or 10 wrong second-step codes for one account (Confirm it's you included), within 15 minutes and from any addresses (home network included), lock password sign-in with that name — or the account, under every name — on the public address for 15 minutes: web login, `POST /api/v1/auth/token`, the second step and Confirm it's you alike (429 "Too many sign-in attempts. Try again in N seconds.", `Retry-After`). Every failure is counted before the answer is checked, so requests sent in parallel cannot get past it. The home network is never locked: signing in there works throughout and lifts the locks. Known and unknown names get exactly the same lock and answers, so they never tell whether a name or an email belongs to an account. The lock is logged in the sign-in history.
- **Human check (optional):** with `TURNSTILE_SITE_KEY` and `TURNSTILE_SECRET_KEY` set (a [Cloudflare Turnstile](https://developers.cloudflare.com/turnstile/) widget for the public hostname), the sign-in and invite forms on the public address show Cloudflare's check and Novarr verifies the answer with Cloudflare before looking at the password. A missing or wrong answer gets "Please complete the check below and try again." and counts as a failed attempt; if Cloudflare cannot be reached the form says "The sign-in check is not available right now. Try again in a minute." (it fails closed). The home network never shows it (the forms work without JavaScript there), and the apps, OPDS and Kindle pairing never need it.

Invite links and the Android-app link always use the public address once it is set, whichever address you send the invite from.

---

## Backup and restore

### What is backed up

`php artisan backup:run` ([spatie/laravel-backup](https://spatie.be/docs/laravel-backup), configured in `config/backup.php`) writes one zip containing:

- `db-dumps/mysql-<database>.sql` — a dump of the database (`mariadb-<database>.sql` for a `mariadb` connection, `sqlite-….sql` for SQLite);
- `app/…` — `storage/app`: covers (with their thumbnails) and uploads, settings files, and the Docker stacks' `storage/app/.appkey`.

Left out: the backups themselves, `storage/app/backup-temp`, failure snapshots (`storage/app/snapshots`), generated ePubs (`storage/app/ePub`: rebuild them with `php artisan novel:epub`), ePub build scratch directories, framework caches and logs. Code, `vendor/` and `node_modules` come back from git and the lockfiles; **back up `.env` yourself** (it holds `APP_KEY` and passwords).

The scheduler runs `backup:clean` at 03:30 and `backup:run` at 03:45 every day. Retention: one backup a day for 7 days, then one a week for 4 weeks, then one a month for 3 months (the newest is never deleted). A failed run is logged and the owner is told (the notification webhook, when set, and an email).

**Watching from outside.** `GET /api/health/background` (no sign-in) answers 200, or 503 when the scheduler has not run for 5 minutes, a queued job has waited more than 90 minutes, or the newest local backup is older than 30 hours (`NOVARR_HEALTH_SCHEDULER_MAX_AGE_MINUTES`, `NOVARR_HEALTH_QUEUE_MAX_AGE_MINUTES`, `NOVARR_HEALTH_BACKUP_MAX_AGE_HOURS`; 0 turns the backup check off). Every alert Novarr sends depends on its own scheduler, so point an uptime monitor outside this machine at that address: it is the only thing that notices when the scheduler itself has stopped. `/api/health` is unchanged (database, cache, storage).

The dump needs the MySQL/MariaDB client tools where the backup runs: `apt install mariadb-client` on bare metal (provides `mysqldump` and `mariadb-dump`); the Docker image already includes them.

`deploy.sh` keeps its own pre-deploy database dumps in `storage/backups/` (last five) for rollbacks; those are separate from these.

**Disk space.** A run first writes the uncompressed database dump and builds the zip in a scratch folder (`storage/app/backup-temp`), then copies the zip to the backup disk and empties the scratch folder: it needs room for the dump plus the zip, every night, on the app's disk. When that disk is small or thin-provisioned, set `BACKUP_TEMP_DIRECTORY` in `.env` to a folder on a larger disk (absolute path, writable by the scheduler's user), and `DEPLOY_BACKUP_DIR` to move `deploy.sh`'s dumps and its rollback point (`last-deploy.state`) the same way. After changing `DEPLOY_BACKUP_DIR`, move the existing `novarr-*.sql.gz` files and `last-deploy.state` into the new folder and correct the `BACKUP_FILE=` path inside the state file, or the next `--rollback` will not find them.

### Where backups land

Zips go to the filesystem disk named by `BACKUP_DISK` (default `local`), under `<disk root>/<APP_NAME>/`:

| Install | Default location |
|---|---|
| Bare metal | `/var/www/novarr/storage/app/private/Novarr/` |
| Docker stacks (one-click, Tailscale, clone-and-run) | `storage/app/private/Novarr/` inside the `storage` volume (`docker compose exec scheduler ls storage/app/private/Novarr`) |

```bash
php artisan backup:run      # back up now
php artisan backup:list     # list backups, age, size
# Docker: docker compose -f docker-compose.oneclick.yml exec scheduler php artisan backup:run
```

### Sending backups to a second disk

The default location is on the same disk as the data. To keep copies elsewhere:

- **Bare metal:** mount the second disk (or a directory on it) over the backup folder, so the zips are written there directly:
  ```bash
  mkdir -p /mnt/backup/novarr /var/www/novarr/storage/app/private/Novarr
  chown www-data:www-data /mnt/backup/novarr
  echo '/mnt/backup/novarr /var/www/novarr/storage/app/private/Novarr none bind 0 0' >> /etc/fstab
  mount /var/www/novarr/storage/app/private/Novarr
  ```
  Or copy them off after each run, e.g. a root cron line `15 4 * * * rsync -a --delete /var/www/novarr/storage/app/private/Novarr/ /mnt/backup/novarr/`.
- **Docker:** mount a host directory over the same folder in the `scheduler` service (owned by uid/gid 82, the image's `www-data`) — see [DOCKER.md → Backups](DOCKER.md#backups).

### Restore (bare metal)

```bash
cd /var/www/novarr
php artisan down
mkdir -p /tmp/novarr-restore
unzip -o storage/app/private/Novarr/<backup>.zip -d /tmp/novarr-restore

# Database: drop every table, then load the dump (the client prompts for DB_PASSWORD).
php artisan db:wipe --force
mariadb -h <DB_HOST> -u <DB_USERNAME> -p <DB_DATABASE> < /tmp/novarr-restore/db-dumps/mysql-<DB_DATABASE>.sql

# Files: storage/app as it was.
rsync -a /tmp/novarr-restore/app/ storage/app/
chown -R www-data:www-data storage

php artisan migrate --force   # only if the code is newer than the backup
php artisan up
rm -rf /tmp/novarr-restore
```

### Restore (Docker one-click / Tailscale stack)

Run from the directory with the compose file (`-f docker-compose.tailscale.yml` for the Tailscale stack; for the clone-and-run stack leave `F` empty). Copy the zip out of the volume first if that is where it is (`docker compose -f docker-compose.oneclick.yml cp scheduler:/var/www/html/storage/app/private/Novarr/<backup>.zip .`).

```bash
F="-f docker-compose.oneclick.yml"
mkdir -p restore && unzip -o <backup>.zip -d restore

docker compose $F stop app scheduler

# Database
docker compose $F run --rm --no-deps app php artisan db:wipe --force
docker compose $F exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot "$MYSQL_DATABASE"' \
  < restore/db-dumps/mysql-novarr.sql

# Files (including storage/app/.appkey, so the restored data keeps its key)
docker compose $F run --rm --no-deps --user root -v "$PWD/restore:/restore:ro" app \
  sh -c 'cp -a /restore/app/. /var/www/html/storage/app/ && chown -R www-data:www-data /var/www/html/storage/app'

docker compose $F up -d          # init re-runs migrations first
docker compose $F exec app php artisan up
rm -rf restore
```

If `BACKUP_ARCHIVE_PASSWORD` is set, the zips are AES-encrypted: extract them with `7z x <backup>.zip -orestore` (p7zip) instead of `unzip`.

### Offsite (Hetzner, restic)

The spatie backup above keeps running and stays the quick local undo (one zip a night, on the same machine). On top of it, the bare-metal production install sends an **encrypted, deduplicated copy of everything** offsite every night with [restic](https://restic.net/) to a Hetzner Storage Box: `scripts/offsite-backup.sh`, run by `scripts/systemd/novarr-offsite-backup.{service,timer}`. It covers what the spatie zip leaves out (the library disk with the manga and comic pages, audiobooks and book originals, generated ePubs, `.env`), and restores a whole server, not only the database and `storage/app`.

The paths in the script are that install's (`/var/www/novarr`, the library disk at `/mnt/manga`); edit them in the script (`APP`, `DUMP_DIR` and the `restic backup` paths and excludes) for another layout.

**Install** (as root on the Novarr server; restic and `mariadb-dump` installed, an ssh alias `hetzner-backup` in `/root/.ssh/config` for the storage box, the restic repository initialised):

```bash
install -m 755 scripts/offsite-backup.sh /usr/local/bin/novarr-offsite-backup
cp scripts/systemd/novarr-offsite-backup.service scripts/systemd/novarr-offsite-backup-failed.service scripts/systemd/novarr-offsite-backup.timer /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now novarr-offsite-backup.timer
systemctl start novarr-offsite-backup.service    # a first run now (it uploads the whole library)
```

**What one run does**

- **When:** every night at **04:30 Australia/Perth** (`OnCalendar=*-*-* 04:30:00 Australia/Perth`, up to 10 minutes' random delay, `Persistent=true` so a missed night runs at boot), after Novarr's own 03:30 / 03:45 backup jobs. The service is a oneshot at `Nice=10` and idle I/O priority, allowed 72 hours (the first upload of the whole library is large; later nights send only what changed).
- **Repository** `sftp:hetzner-backup:novarr`, passphrase from `/root/.restic-hetzner.pass` (keep a copy in your password manager: without it the repository cannot be read). The run stops at once if the passphrase file is missing or the repository cannot be opened, and clears stale locks before starting.
- **The database** as a consistent `mariadb-dump --single-transaction --quick --routines --triggers --events --skip-dump-date` of `DB_DATABASE` (read from `.env`, default `novarr`), written uncompressed to `/mnt/manga/.offsite-dump/<database>.sql` so restic can deduplicate it night to night. The live MySQL data directory itself (`/mnt/manga/mysql`) is never copied: a copy of a running datadir is torn and cannot be restored.
- **The files:** `/mnt/manga` (the library HDD: manga and comic pages, audiobooks, books, and the dump above), `/var/www/novarr/storage` and `/var/www/novarr/.env` (the repository is encrypted, so keys and passwords may go in it). Left out: `/mnt/manga/mysql`, the local backup copies (`/mnt/manga/backups`, `storage/backups`, and the spatie zips' default folder `storage/app/private/Novarr`), `storage/framework`, `storage/logs`, `storage/app/backup-temp`, `storage/app/cbz-cache`, `storage/backup-webp-*` and `.DS_Store` files.
- **Retention:** `restic forget --keep-daily 7 --keep-weekly 4 --keep-monthly 6` after every run. On **Sundays** it also runs `restic prune --max-unused 10%` and an integrity check that reads back a random **2%** of the data (`restic check --read-data-subset=2%`).
- **Failure email:** a failed dump, backup or Sunday check (and a missing passphrase or unreachable repository) emails the **owner** through Novarr's own mailer (the address comes from the owner account; it is not in the script), subject "Novarr backup failed". A failed `forget` or `prune` (the snapshot is saved, but old ones were not tidied) sends "Novarr backup warning" and the script exits 2. That email needs Novarr and its database, so for the case where they are what failed set `NOVARR_BACKUP_PING_URL` (in `.env`) to a check at a monitor such as healthchecks.io: the script requests it after a clean run and `<address>/fail` otherwise, and `novarr-offsite-backup-failed.service` does the same when the run was killed or timed out. Only logged: a file that was removed while the backup ran (a cover replaced by the nightly cover jobs: restic saves the snapshot without it and exits 3, logged as "skipped N file(s) removed while the backup ran"); any other file restic could not read still fails the run. The log is `/var/log/novarr-offsite-backup.log`.
- **Metrics:** when `/var/lib/prometheus/node-exporter` exists, each run writes `novarr_offsite_backup.prom` there for node-exporter's textfile collector: `novarr_offsite_backup_last_run_timestamp_seconds`, `novarr_offsite_backup_last_success_timestamp_seconds` (kept from the last good run after a failure) and `novarr_offsite_backup_duration_seconds`. Alert on the last success being more than a day or two old.

**Restoring** (as root, with the same `RESTIC_REPOSITORY` and `RESTIC_PASSWORD_FILE` exported as in the script):

```bash
export RESTIC_REPOSITORY=sftp:hetzner-backup:novarr RESTIC_PASSWORD_FILE=/root/.restic-hetzner.pass
restic snapshots --host novarr                    # pick a snapshot, or use "latest"

# Files: everything, or only a path (e.g. one manga folder or .env), into a scratch folder first
restic restore latest --host novarr --target /tmp/novarr-restore
restic restore latest --host novarr --target /tmp/novarr-restore --include /var/www/novarr/.env

# Database: stream the dump straight into MariaDB (stop the site and wipe the tables first)
cd /var/www/novarr && php artisan down && php artisan db:wipe --force
restic dump latest --host novarr /mnt/manga/.offsite-dump/novarr.sql | mariadb novarr
php artisan migrate --force && php artisan up
```

Copy restored files back into place with `rsync -a` (and `chown -R www-data:www-data storage`), as for the local restore above. Run artisan as the web user (`sudo -u www-data php artisan …`) on a real server.

---

## Design & branding

Novarr's look is a documented design system, not ad-hoc CSS. The full brand pack (spec, tokens, logo SVGs, visual reference canvas) lives in **`design_handoff_novarr_brand/`**; the implementation follows it exactly.

- **Dark is canonical, light is real** — `#0F1216` ground with two surface steps, and a full light companion (`#F7F8FA`) the whole shell renders in. Every colour token is exposed at runtime as a `--nv-*` custom property under `[data-bs-theme=dark|light]`, so a page reads correctly in both themes without per-page work; the reader's own dark / sepia / light setting overrides on its page. Contrast is ≥ 4.5:1 for every text token on every surface in both themes. One 1px hairline separates everything; there are **no shadows** anywhere.
- **Tokens are the single source of truth** — `resources/css/_variables.scss` holds the palette, type scale, spacing, and radii, mapped onto Bootstrap 5.3's variables (Bootstrap itself is imported trimmed via `_bootstrap-trim.scss`). Component recipes live in `_components.scss`; per-area styling in `_dashboard` / `_home` / `_library` / `_reader` / `_views` / `_palette` / `_tables` / `_a11y` / `_status`.
- **Type**: **Geist** for UI, **Geist Mono** for counts/timestamps/chapter numbers, **Literata** for reading — all self-hosted (Fontsource, OFL). Static TTF instances are bundled in `resources/fonts/` for server-side (GD) rendering of ePub covers.
- **One status recipe everywhere** — badges, panels, and progress bars all use the same triad (full-value text, 12% fill, 35% border) across the states in `App\Enums\NovelState`, rendered through `<x-status>`: downloaded (green), queued (**cyan**, deliberately not blue so it never collides with links), needs-attention (amber), failed (red), paused (muted). Amber is otherwise reserved for *reading* signals (bookmark, reading-progress bars); indigo `#6470FF` carries all primary action.
- **Logo suite** — **Serial**: four flat horizontal bars on a 32×32 grid (three indigo `#6470FF`, stepping down in length, the last and shortest in amber `#F0B429`; radius 0, no gradient), beside the "NOVARR." wordmark (Geist 600, amber full stop). Below 20px a heavier three-bar cut takes over; the mono variant is `currentColor` with the last bar at 55%. Ships as `<x-brand-mark>` in Blade (`variant="mono"`/`"favicon"`, auto three-bar under 20px), `public/logo.svg` (wordmark outlined, no font dependency), `favicon.svg` + pixel-hinted 16/32/48 `favicon.ico`, PWA icons (`icon-192/512`, full-bleed `icon-maskable-512`, `apple-touch-icon`), and the GD-drawn mark on generated ePub covers.

The Android app follows the same system: the Serial mark as its launcher icon, the `_variables.scss` palette as its Material colour scheme, and Geist, Geist Mono and Literata bundled under the OFL (`android/app/src/main/res/font/`).

Restyling something? Start from the tokens and the recipes in `_components.scss`; if a value isn't a token, it probably shouldn't exist.

---

## Project structure

```
app/
├── Console/Commands/      # Artisan commands (novel:toc, novel:chapter, …)
├── Enums/NovelState       # Status states → triad classes (used by <x-status>)
├── Http/
│   ├── Controllers/       # Novel, NovelChapter, Discover, Search (+ palette),
│   │                      #   Home, Activity, Attention (snooze), Metadata
│   │                      #   (NovelUpdates candidates), Snapshot, Stats,
│   │                      #   Bookmark, Opds, Settings, SystemHealth, Health,
│   │                      #   Log, Command, Tailscale; Api/V1/ (JSON API: Library,
│   │                      #   Chapter, Discover, AddNovel, Check, Epub, KoreaderPlugin)
│   ├── Helpers.php        # Scraping/TOC helpers, metadata, Kindle helpers
│   └── Middleware/        # PerformanceMonitoring (CSRF exemptions live in bootstrap/app.php)
├── Audiobooks/            # Inbox scan, importer, matcher, Audible/Audnexus enrichment, uploads, listening time
├── Books/                 # ePub reading, uploads, catalogue lookups (Google, Open Library, Hardcover, Apple),
│                          #   BookLinkReader, books inbox (email), Calibre import/push, covers, series,
│                          #   web-novel check
├── Comics/                # Inbox scan, page extraction, ComicInfo / name parsing, Comic Vine
├── Covers/                # AI covers (brief, painter, composer)
├── Downloads/             # Prowlarr search, ranking/profiles, NZBGet/Transmission, poller, wanted list,
│                          #   blocklist, inbox tidy-up
├── Jobs/                  # RunNovelCommand (queued Artisan command runner, per-novel lock,
│                          #   3600s timeout), FinishNovelCheck (closes an API-started check)
├── Scraping/              # Fetcher (all network I/O), ContentExtractor, ChapterLabelParser
│                          #   (+ ChapterLabel DTO), NovelUpdatesMatcher, FailureSnapshot,
│                          #   OriginInference (translated vs original)
├── Services/              # NovelHealth (needs-attention: scrape, stall, TOC branches; progress),
│                          #   DefaultCoverGenerator (brand fallback covers), ChapterNumberResolver,
│                          #   CoverThumbnails, Discover (source lists/search for web + API),
│                          #   NovelCheck (on-demand check for new chapters)
├── Sources/               # Source interface, AbstractSource (content selectors),
│                          #   NovelArrow/EmpireNovel/NovelFull adapters, SourceResolver
└── *.php                  # Models: Novel, NovelChapter, ChapterText (body text),
                           #   Bookmark, File, Tag, Group, Language, Setting
database/migrations/       # Schema (novels, novel_chapters, chapter_texts,
                           #   bookmarks, tags, app_settings, …)
design_handoff_novarr_brand/  # Brand pack: spec (README), tokens, logo SVGs, canvas
resources/
├── css/                   # Design system: _variables (tokens) → _bootstrap-trim →
│   │                      #   _components → _dashboard / _home / _library / _reader /
│   │                      #   _views / _status / _palette / _tables / _a11y, entry app.scss
├── fonts/                 # Static Geist/Literata TTFs for GD cover rendering (OFL)
├── js/
│   ├── app.js             # Entry: Turbo, window.Novarr API, SW + install prompt
│   ├── fonts.js           # Self-hosted faces; Atkinson loaded on the reader only
│   ├── bootstrap.js       # The Bootstrap plugins in use (aliased as 'bootstrap')
│   ├── theme.js · modal.js · palette.js   # Light/dark, focus traps + sheets, command palette
│   ├── commands.js        # Async command execution + job polling
│   ├── offline.js         # PWA: IndexedDB library, range downloads, sync queue
│   └── funnel.js · navsearch.js · tagpicker.js · toast.js · confirm.js
└── views/                 # Blade templates (home, activity, novels, chapters, library, …)
    ├── components/        # <x-icon> (34 Lucide icons), <x-brand-mark>, <x-status>, <x-cover>
    └── partials/          # tab bar, palette, breadcrumb, snoozed note
public/
├── sw.js                  # Service worker (app shell + offline downloads)
├── manifest.webmanifest   # PWA manifest
└── icon-*.png             # App / maskable / apple-touch icons
routes/
├── web.php                # All web routes
├── api.php                # JSON API v1 (apps)
└── console.php            # Scheduler definitions
tests/
├── Feature/ · Unit/       # PHP suite (incl. Golden*Test adapters-over-fixtures)
├── fixtures/              # Saved source pages + expected JSON per adapter
├── js/                    # node --test suites: offline queue, service worker, palette, perf
├── scripts/               # python3 -m unittest suite: Google Play release notes
└── Support/FakeFetcher    # Network fake that fails any un-faked URL
android/                   # Android app (Kotlin, Jetpack Compose; Gradle wrapper; CHANGELOG.md = release notes;
                           # play/listing = the Google Play store listing, play/release-notes = short notes for Play)
cloudflare/books-inbox/    # Email Worker for books by email (worker.js, deploy.sh)
scripts/                   # android-release-json.php, android-keep-previous-apk.sh, play-publish.py (Google Play), offsite-backup.sh + systemd/ units,
                           # update-review-copy.sh (the Google reviewers' copy)
ios/                       # iPhone/iPad app (SwiftUI; project.yml → Novarr.xcodeproj)
koreader/                  # KOReader plugin: novarr.koplugin/ (served for Wi-Fi updates),
                           #   spec/ (unit tests), Makefile, README
deploy.sh                  # Bare-metal release script (build aside → backup → down → swap → migrate → up → reviewers' copy)
docker/ · Dockerfile · docker-compose.yml · Makefile   # Container stack
```

---

## Development

```bash
yarn dev          # Vite dev server (HMR)
yarn build        # production assets (Bootstrap trimmed, Latin-only font faces, vendor chunk)
php artisan serve # local app server
php artisan test  # PHP suite (golden adapter tests make no network calls)
yarn test:js      # JS suites: offline queue, service worker, palette, bundle guards
python3 -m unittest discover -s tests/scripts  # scripts/play-publish.py: release notes (no network, no key)
composer analyse  # PHPStan (Larastan, level 5) over app/; fails on anything not in phpstan-baseline.neon
```

`GOLDEN_UPDATE=1 php artisan test --filter Golden` regenerates the adapter expectations (and marks those tests incomplete; CI runs with `--fail-on-incomplete`, so the flag can never make CI green). Tests flush the cache per test; `phpunit.xml` pins the array cache/session drivers.

For remote/tablet access to the Vite dev server (e.g. over Tailscale), the dev assets must be advertised at the externally-reachable HTTPS origin — set `server.origin`, `server.allowedHosts`, and `server.hmr` in `vite.config.js` from `.env`, and confirm `public/hot` shows the external URL.

**Tech stack:** Laravel 12 · PHP 8.3 to 8.5 · MySQL 8.4 / MariaDB · Bootstrap 5.3 under the Novarr design system · Hotwire Turbo · Vite 8 · self-hosted fonts (Geist, Geist Mono, Literata via Fontsource; Atkinson Hyperlegible loaded on the reader as the "Legible" option) · Lucide icons (inlined) · FlareSolverr · Resend · GD (cover rendering) · PWA (service worker + IndexedDB) · Swift 6 / SwiftUI (iOS app) · Lua (KOReader plugin).

---

*Novarr is a personal, single-user, self-hosted tool. Scrape responsibly and respect the source sites' terms and rate limits.*
