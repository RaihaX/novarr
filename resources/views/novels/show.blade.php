@extends('layouts.app')

@section('title', $data->name)

@php
    // ---- Figures, each stated once on the page -----------------------------
    $unread = max(0, $current_chapters - $read_count);
    // Not downloaded = waiting for a first fetch (queued) + whose last fetch
    // failed (failed). "Gaps" are numbers missing from the 1..latest sequence.
    $queued = max(0, $current_chapters_not_downloaded - $failed_count);
    // A comic counts its missing issues by the list's rule (App\Comics\MissingIssues), so the card agrees with the rows.
    $gaps = $data->isComic() ? array_sum(array_column($missing_issues ?? [], 'count')) : count($missing_chapters);
    $dupes = count($duplicate_chapters);
    // Readers see "not downloaded yet" in place of failures, reviews and gaps.
    $isAdmin = Gate::allows('admin');

    // Download progress uses the one shared definition — downloaded ÷
    // chapters known to the source — so it matches the Library.
    $dl = \App\Services\NovelHealth::downloadProgress(
        (int) $current_chapters,
        (int) $current_chapters + (int) $current_chapters_not_downloaded,
        (int) ($data->no_of_chapters ?? 0)
    );
    // Reading progress is read ÷ chapters known to the source, the same
    // figure the Library grid and table show.
    $readTotal = max((int) $dl['total'], (int) $read_count);
    $readPct = \App\Services\NovelHealth::readPercent((int) $read_count, $readTotal);
    $dlState = \App\Services\NovelHealth::progressState(
        $dl['percent'],
        (bool) $data->status,
        !$data->status && (bool) $data->paused_at,
        isset(\App\Services\NovelHealth::attentionIds()[$data->id])
    );
    $dlComplete = $dl['total'] > 0 && $dl['downloaded'] >= $dl['total'];

    // What one part of the series is called: "issue" on a comic, else "chapter" (LibraryMedium::unit()).
    $unit = \App\Http\Helpers\LibraryMedium::unit($data->medium);
    $units = \App\Http\Helpers\LibraryMedium::unit($data->medium, 2);
    // "chapter 12" / "issue 12", or for a book its section's title (App\Support\ChapterName).
    // A long section title would stretch the button.
    $continueLabel = \App\Support\ChapterName::of($data->isBook(), Str::limit((string) ($continue_title ?? ''), 60), $continue_number, $unit);

    $metaItems = [];
    // An uploaded book's book:// identity is no page to link to.
    $isBook = $data->isBook();
    // The source by name, never a LAN address (App\Support\SourceLabel); a link for the owner only.
    if ($data->translator_url && !$data->hasLibraryFile() && preg_match('#^https?://#i', $data->translator_url)) $metaItems[] = ['href' => $isAdmin ? $data->translator_url : null, 'text' => \App\Support\SourceLabel::forNovel($data)];
    // A book moved to Novels: where the story was published (its ePub's source, the Royal Road page).
    elseif ($data->web_source_url && preg_match('#^https?://#i', $data->web_source_url)) $metaItems[] = ['href' => $isAdmin ? $data->web_source_url : null, 'text' => \App\Support\SourceLabel::forUrl($data->web_source_url)];
    if ($data->isManga()) $metaItems[] = ['text' => 'Manga'];
    if ($isBook) $metaItems[] = ['text' => 'Book'];
    if ($data->isComic()) $metaItems[] = ['text' => 'Comic'];
    // A comic identified on Comic Vine says its publisher and start year in its identity line (comics._identity), not twice.
    $comicIdentified = $data->isComic() && in_array(\App\Comics\ComicIdentity::state($data), [\App\Comics\ComicIdentity::IDENTIFIED, \App\Comics\ComicIdentity::CHOSEN], true);
    if ($data->isComic() && !$comicIdentified && $data->publisher) $metaItems[] = ['text' => $data->publisher];
    if ($data->isComic() && !$comicIdentified && $data->start_year) $metaItems[] = ['text' => (string) $data->start_year];
    if ($originLabel = $data->originLabel()) $metaItems[] = ['text' => $originLabel];
    if ($data->group && $data->group->label) $metaItems[] = ['text' => $data->group->label];
    if ($data->language && $data->language->label) $metaItems[] = ['text' => $data->language->label];
    // Its catalogue pages, or a search (App\Services\CatalogueLinks), nothing twice: a source's link is the
    // source item above, an identified comic's Comic Vine page is in its identity line (comics._identity).
    $linked = array_column($metaItems, 'href');
    foreach ($catalogueLinks as $link) {
        if ($link['kind'] === \App\Support\CatalogueLink::KIND_SOURCE || in_array($link['url'], $linked, true)) continue;
        if ($comicIdentified && $link['exact'] && $link['catalogue'] === \App\Support\CatalogueLink::COMICVINE) continue;
        $metaItems[] = ['href' => $link['url'], 'text' => $link['label'] . ' ↗', 'catalogue' => true];
    }

    // The Book column only earns its space when some chapter is in a book.
    $showBookCol = $chapters->contains(fn($c) => (int) $c->book !== 0);
    $chapterUrl = route('chapters.show', '__ID__');
    // Links back to the library go to this series' own library (Novels / Manga).
    $seriesMedium = $data->isManga() ? \App\Novel::MEDIUM_MANGA : ($isBook ? \App\Novel::MEDIUM_BOOK : ($data->isComic() ? \App\Novel::MEDIUM_COMIC : \App\Novel::MEDIUM_NOVEL));
    $libraryUrl = route('novels.index', ['medium' => $seriesMedium]);
@endphp

@section('content')
<a href="{{ $libraryUrl }}" class="back-link">
    <x-icon name="chevron-left" :size="14" :stroke="1.5" /> {{ \App\Http\Helpers\LibraryMedium::title($seriesMedium) }}
</a>

{{-- ===================================================================== --}}
{{-- Hero — cover, identity, about, actions; the progress card beside it.  --}}
{{-- Grid areas re-order it on phones (resources/css/_novel.scss).         --}}
{{-- ===================================================================== --}}
<div class="nv-hero">
    <div class="nv-cover" data-cover-slot>
        <x-cover :novel="$data" size="lg" :progress="$readPct" eager />
        @can('admin')
        {{-- An AI-painted cover (App\Covers): said to the owner only; the brief is in the tooltip. --}}
        @if($data->cover_source === \App\Books\BookCovers::SOURCE_GENERATED)
            @php $coverBrief = is_array($data->cover_brief) ? $data->cover_brief : []; @endphp
            <p class="nv-cover-note" id="aiCoverNote" title="{{ trim(($coverBrief['key_scene'] ?? '') . (isset($coverBrief['style']) ? ' — ' . $coverBrief['style'] : '')) }}">AI cover{{ $data->cover_generated_at ? ' · ' . $data->cover_generated_at->format('j M Y') : '' }}{{ ($coverBrief['brief_source'] ?? '') === 'fallback' ? ' · from the genres' : '' }}</p>
        @endif
        @php $aiCoverStatus = \App\Covers\CoverGenerator::status((int) $data->id); @endphp
        <p class="nv-cover-note" id="aiCoverStatus" role="status" aria-live="polite" hidden
           data-status-url="{{ route('novels.covers.generate_status', $data->id) }}"
           @if(in_array($aiCoverStatus['state'] ?? null, [\App\Covers\CoverGenerator::STATE_QUEUED, \App\Covers\CoverGenerator::STATE_PAINTING], true) && now()->getTimestamp() - (int) $aiCoverStatus['at'] < \App\Http\Controllers\GeneratedCoverController::STALE_AFTER) data-pending="{{ $aiCoverStatus['state'] }}" @endif></p>
        @endcan
    </div>

    <div class="nv-head">
        <h1 class="nv-title">{{ $data->name }}</h1>
        @if($isBook && ($series_books ?? collect())->isNotEmpty())
            @php
                // "Book 2 of The Iron Sky Trilogy", previous / next in series order.
                $seriesPos = $series_books->search(fn($b) => (int) $b->id === (int) $data->id);
                $seriesPrev = $seriesPos !== false && $seriesPos > 0 ? $series_books[$seriesPos - 1] : null;
                $seriesNext = $seriesPos !== false ? $series_books->get($seriesPos + 1) : null;
                // Its own series, else the one stored reading order that lists it (SeriesPage::listedSeriesOf()).
                $seriesName = $series_name ?? $data->series;
                $seriesNumber = \App\Books\BookSeries::formatIndex($series_index ?? $data->series_index);
                // The series page (SeriesController): its reading order, books and audiobooks.
                $seriesUrl = route('series.show', ['name' => $seriesName]);
            @endphp
            <nav class="nv-series" aria-label="Series">
                <span class="nv-series-of">
                    {{ $seriesNumber !== null ? "Book {$seriesNumber} of" : 'Part of' }}
                    <a href="{{ $seriesUrl }}" class="nv-series-link">{{ $seriesName }}</a>
                    @if($series_books->count() > 1)
                        <span class="nv-series-count">· {{ $series_books->count() }} books</span>
                    @endif
                </span>
                @if($seriesPrev || $seriesNext)
                    <span class="nv-series-nav">
                        @if($seriesPrev)
                            <a href="{{ route('novels.show', $seriesPrev->id) }}" class="nv-series-step" rel="prev" title="{{ $seriesPrev->name }}">
                                <x-icon name="chevron-left" :size="13" /><span>Previous<span class="visually-hidden">: {{ $seriesPrev->name }}</span></span>
                            </a>
                        @endif
                        @if($seriesNext)
                            <a href="{{ route('novels.show', $seriesNext->id) }}" class="nv-series-step" rel="next" title="{{ $seriesNext->name }}">
                                <span>Next<span class="visually-hidden">: {{ $seriesNext->name }}</span></span><x-icon name="chevron-right" :size="13" />
                            </a>
                        @endif
                    </span>
                @endif
            </nav>
        @elseif($data->isComic() && (string) $data->series !== '')
            {{-- A comic's collection (set by the owner), opening it in the Comics library. --}}
            <nav class="nv-series" aria-label="Collection">
                <span class="nv-series-of">
                    Part of the collection
                    <a href="{{ route('novels.index', ['medium' => \App\Novel::MEDIUM_COMIC, 'series' => $data->series]) }}" class="nv-series-link">{{ $data->series }}</a>
                </span>
            </nav>
        @endif
        <p class="nv-byline">
            <span class="nv-author">{{ $data->author ?: 'Unknown author' }}</span>
            {{-- A series' publication status; a book is one whole book: none. --}}
            @unless($isBook)
            <span class="nv-sep" aria-hidden="true">·</span>
            @if($data->status)
                <x-status state="completed" as="text" id="novelStatusBadge" data-completed="1" publication />
            @elseif($data->paused_at)
                <x-status state="paused" as="text" id="novelStatusBadge" title="Paused {{ $data->paused_at->format('j M Y') }} — automatic downloads skip this novel" />
            @else
                <x-status state="active" as="text" id="novelStatusBadge" publication />
            @endif
            @endunless
            <x-origin :novel="$data" class="nv-origin" />
            @foreach($metaItems as $item)
                <span class="nv-sep" aria-hidden="true">·</span>
                @if(!empty($item['catalogue']))
                    {{-- A catalogue's page (every reader); the source's own link below is the owner's. --}}
                    <a href="{{ $item['href'] }}" class="nv-meta-link" target="_blank" rel="noopener noreferrer">{{ $item['text'] }}<span class="visually-hidden"> (opens in a new tab)</span></a>
                @elseif(isset($item['href']))
                    <a href="{{ $item['href'] }}" class="nv-meta-link" target="_blank" rel="noopener">{{ $item['text'] }}<span class="visually-hidden"> (source site, opens in a new tab)</span></a>
                @else
                    <span>{{ $item['text'] }}</span>
                @endif
            @endforeach
        </p>
        {{-- A comic's Comic Vine run (App\Comics\ComicIdentity): the line, or the owner's "Which comic is this?". --}}
        @if($data->isComic())
            @include('comics._identity', ['novel' => $data, 'isAdmin' => $isAdmin])
        @endif
        {{-- Moved from Books by books:webnovel-check (App\Books\WebNovelCheck): why, and the owner's Undo. --}}
        {{-- The source took the book down (NovelScraper::recordTocHealth() paused it): say so. --}}
        @if(!$data->status && ($removedNote = $data->removedFromSourceNote()) !== null)
            <p class="nv-moved" id="removedFromSource">
                {{ $removedNote }}. Your downloaded chapters stay{{ $data->paused_at ? '; downloads are paused' : '' }}.
            </p>
        @endif
        @if($data->wasConvertedFromBook())
            <p class="nv-moved" id="movedFromBooks">
                Moved from Books: {{ $data->converted_reason ?: \App\Books\WebNovelCheck::REASON_NOVELUPDATES }}
                @if($isAdmin)
                    <form method="POST" action="{{ route('novels.undo_conversion', $data->id) }}" class="d-inline"
                          data-confirm="Put this back in Books, with its own title, author and cover? It will not be moved to Novels again."
                          data-confirm-title="Back to Books" data-confirm-text="Undo">
                        @csrf
                        <button type="submit" class="nv-link-btn">Undo</button>
                    </form>
                @endif
            </p>
        @endif
    </div>

    <div class="nv-about">
        {{-- Tags --}}
        <div>
            <div id="tagDisplay" class="nv-tags">
                <span class="visually-hidden">Tags:</span>
                <span id="tagList" class="nv-tag-list">
                    @forelse($data->tags as $tag)
                        <a href="{{ route('novels.index', ['medium' => $seriesMedium, 'tag' => $tag->id]) }}" class="nv-tag">{{ $tag->name }}</a>
                    @empty
                        <span class="tag-empty">No tags</span>
                    @endforelse
                </span>
                @can('admin')
                <button type="button" id="editTags" class="nv-link-btn">Edit tags</button>
                @endcan
            </div>
            @can('admin')
            <div id="tagEditor" class="d-none">
                <div class="label-caption mb-2">Tags</div>
                <div class="d-flex gap-2 align-items-start flex-wrap">
                    @include('partials.tag-picker', ['selectedIds' => $data->tags->pluck('id')->all()])
                    <button type="button" id="saveTags" class="btn btn-primary btn-sm" data-id="{{ $data->id }}">Save</button>
                    <button type="button" id="cancelTags" class="btn btn-secondary btn-sm">Cancel</button>
                </div>
            </div>
            @endcan
        </div>

        {{-- Synopsis --}}
        @if($synopsis)
            <div class="detail-synopsis" id="synopsis">
                <div class="synopsis-body" id="synopsisBody">{!! $synopsis !!}</div>
                <button type="button" class="synopsis-toggle d-none" id="synopsisToggle" aria-expanded="false" aria-controls="synopsisBody">Read more</button>
            </div>
        @else
            <div class="detail-no-synopsis">
                <em>No summary available.</em>
                @can('admin')
                <span>Fetch one with <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-proxy-click="#refreshMetadataBtn">Refresh metadata</button>.</span>
                @endcan
            </div>
        @endif
    </div>

    {{-- Listen: the book's audiobooks (App\Audiobook, in listening order), where the reader is in each, and the player.
         One renders as a single line; several (the parts of a collection) as a row each. --}}
    @if(!empty($audiobook) && count($audiobook['items']) === 1)
        @php
            $ab = $audiobook['audiobook'];
            $abProgress = $audiobook['progress'];
            $abFinished = $abProgress && $abProgress->finished_at !== null;
            $abStarted = $abProgress && (int) $abProgress->position_ms > 0 && !$abFinished;
            $abPercent = $abStarted && $ab->duration_ms > 0 ? (int) min(100, round($abProgress->position_ms / $ab->duration_ms * 100)) : 0;
        @endphp
        <div class="nv-listen" id="listenPanel">
            <x-icon name="headphones" :size="16" />
            <span class="nv-listen-meta">
                Audiobook · {{ \App\Audiobooks\AudiobookLibrary::humanDuration((int) $ab->duration_ms) }}@if($ab->narrator) · read by {{ $ab->narrator }}@endif
                @if($abFinished) · finished @elseif($abStarted) · {{ $abPercent }}% listened, {{ \App\Audiobooks\AudiobookLibrary::humanDuration(max(0, (int) $ab->duration_ms - (int) $abProgress->position_ms)) }} left @endif
            </span>
            <a href="{{ route('audiobooks.show', $ab->id) }}" class="btn btn-primary btn-sm ms-auto" id="listenBtn">
                <x-icon name="play" :size="13" /> {{ $abStarted ? 'Continue listening' : 'Listen' }}
            </a>
        </div>
    @elseif(!empty($audiobook))
        @php
            $abRows = array_map(function ($item) {
                $a = $item['audiobook'];
                $p = $item['progress'];
                $finished = $p && $p->finished_at !== null;
                $started = $p && (int) $p->position_ms > 0 && !$finished;

                return $item + [
                    'finished' => $finished,
                    'started' => $started,
                    'percent' => $started && $a->duration_ms > 0 ? (int) min(100, round($p->position_ms / $a->duration_ms * 100)) : 0,
                ];
            }, $audiobook['items']);
            // The first one not finished is where to go on: its button is the primary one.
            $abNext = null;
            foreach ($abRows as $i => $row) {
                if (!$row['finished']) {
                    $abNext = $i;
                    break;
                }
            }
            $abTotal = array_sum(array_map(fn ($row) => (int) $row['audiobook']->duration_ms, $abRows));
        @endphp
        <div class="nv-listen nv-listen-parts" id="listenPanel">
            <div class="nv-listen-head">
                <x-icon name="headphones" :size="16" />
                <span class="nv-listen-meta">Audiobook · {{ count($abRows) }} parts · {{ \App\Audiobooks\AudiobookLibrary::humanDuration($abTotal) }}</span>
            </div>
            <ol class="nv-listen-list">
                @foreach($abRows as $i => $row)
                    @php $ab = $row['audiobook']; @endphp
                    <li class="nv-listen-part">
                        <span class="nv-listen-part-body">
                            <span class="nv-listen-part-title">{{ $ab->title }}</span>
                            <span class="nv-listen-meta">
                                {{ \App\Audiobooks\AudiobookLibrary::humanDuration((int) $ab->duration_ms) }}@if($ab->narrator) · read by {{ $ab->narrator }}@endif
                                @if($row['finished']) · finished @elseif($row['started']) · {{ $row['percent'] }}% listened, {{ \App\Audiobooks\AudiobookLibrary::humanDuration(max(0, (int) $ab->duration_ms - (int) $row['progress']->position_ms)) }} left @endif
                            </span>
                        </span>
                        <a href="{{ route('audiobooks.show', $ab->id) }}" class="btn {{ $i === $abNext ? 'btn-primary' : 'btn-secondary' }} btn-sm ms-auto" data-audiobook="{{ $ab->id }}">
                            <x-icon name="play" :size="13" /> {{ $row['started'] ? 'Continue listening' : 'Listen' }}
                        </a>
                    </li>
                @endforeach
            </ol>
        </div>
    @endif

    {{-- The owner looks for another part of a book that has audiobooks (a
         collection whose stories each have one). A grab made here is linked
         to this book as one more (App\Audiobooks\AudiobookMatcher::expected()). --}}
    @if($isBook && !empty($audiobook) && $isAdmin && \App\Downloads\Downloads::enabled())
        <details class="nv-find-audiobook" id="findAudiobookPart">
            <summary><x-icon name="headphones" :size="14" /> Find another part of the audiobook</summary>
            @include('downloads._finder', [
                'kind' => 'audiobook',
                'query' => \App\Downloads\DownloadSearch::defaultQuery(null, $data),
                'requestId' => null,
                'novelId' => $data->id,
                'grabs' => \App\DownloadGrab::where('kind', 'audiobook')->where('novel_id', $data->id)->orderByDesc('id')->limit(10)->get(),
                'heading' => 'Search Usenet & torrents for another part',
                'finderId' => 'audiobookPartFinder',
            ])
        </details>
    @endif

    {{-- A comic series (App\Comics), the owner's: find more issues / volumes on
         Usenet & torrents (finished downloads come in through comics:scan), each
         result with what it brings or why the automation would not take it; and
         upload issues he has (App\Comics\ComicUploads), bound to this series.
         One block in the hero grid. --}}
    @if($data->isComic() && $isAdmin)
        <div class="nv-comic-tools">
            @if(\App\Downloads\Downloads::enabled())
                <details class="nv-find-audiobook" id="findComics">
                    <summary><x-icon name="download" :size="14" /> Find more issues</summary>
                    @include('downloads._finder', [
                        'kind' => 'comic',
                        'query' => \App\Downloads\DownloadSearch::defaultQuery(null, $data, 'comic'),
                        'requestId' => null,
                        'novelId' => $data->id,
                        'grabs' => \App\DownloadGrab::where('kind', 'comic')->where('novel_id', $data->id)->orderByDesc('id')->limit(10)->get(),
                        'heading' => 'Search Usenet & torrents for more of it',
                        'finderId' => 'comicFinder',
                        'autoSearch' => request()->boolean('search'),
                    ])
                </details>
            @endif
            @php $comicUploads = \App\ComicUpload::where('novel_id', $data->id)->orderByDesc('id')->limit(10)->get(); @endphp
            <details class="nv-find-audiobook" id="uploadIssues" @if($comicUploads->contains(fn ($u) => $u->status === \App\ComicUpload::STATUS_WAITING)) open @endif>
                <summary><x-icon name="upload" :size="14" /> Upload issues</summary>
                @include('comics._upload', ['novel' => $data, 'config' => \App\Http\Controllers\ComicUploadController::config((int) $data->id), 'uploads' => $comicUploads])
            </details>
        </div>
    @endif

    {{-- No audiobook yet (App\Downloads): the owner finds it or has Novarr look
         for it ("Want the audiobook"); a reader asks for it. --}}
    @if($isBook && empty($audiobook) && \App\Downloads\Downloads::enabled())
        @php
            $abWanted = \App\Downloads\WantedList::audiobookFor((int) $data->id);
            // Who asked: a reader's audiobook request bound to this book, else an older ask (requested_by).
            $abAsker = $abWanted ? ($abWanted->request?->requester ?? $abWanted->requester) : null;
            // Asked for by a reader but not out yet (Coming soon): nothing to search for before its day.
            $abNotOut = $abWanted && $abWanted->novel_request_id && $abWanted->request?->isUnreleased() ? $abWanted->request : null;
        @endphp
        @if($isAdmin)
            <details class="nv-find-audiobook" id="findAudiobook">
                <summary><x-icon name="headphones" :size="14" /> Find the audiobook
                    @if($abWanted)<span class="chip-mono chip-mono-pending">{{ $abNotOut ? 'Coming soon' : ($abWanted->needs_choice ? 'Needs your choice' : 'Wanted') }}{{ $abAsker && !$abAsker->isAdmin() ? ' · asked for by ' . $abAsker->name : '' }}</span>@endif
                </summary>
                <form method="POST" action="{{ route('novels.audiobook_monitor', $data->id) }}" class="nv-audiobook-monitor">
                    @csrf
                    <input type="hidden" name="want" value="{{ $abWanted ? 0 : 1 }}">
                    <button type="submit" class="btn btn-sm btn-secondary" id="audiobookMonitorBtn">{{ $abWanted ? 'Stop looking for it' : 'Want the audiobook' }}</button>
                    <span class="form-text">{{ $abWanted ? 'Novarr searches for it by itself' . ($abWanted->next_search_at ? ', next ' . $abWanted->next_search_at->diffForHumans() : '') . ', and grabs a clear match.' : 'Novarr searches for it by itself, again later until it finds one, and grabs a clear match.' }}</span>
                </form>
                @if($abNotOut)
                    <p class="form-text" id="audiobookNotOutYet">{{ \App\Downloads\WantedList::notOutYetMessage($abNotOut) }}</p>
                @else
                @include('downloads._finder', [
                    'kind' => 'audiobook',
                    'query' => \App\Downloads\DownloadSearch::defaultQuery(null, $data),
                    'requestId' => null,
                    'novelId' => $data->id,
                    'grabs' => \App\DownloadGrab::where('kind', 'audiobook')->where('novel_id', $data->id)->orderByDesc('id')->limit(10)->get(),
                    'heading' => 'Search Usenet & torrents for the audiobook',
                    'finderId' => 'audiobookFinder',
                    'autoSearch' => request()->boolean('search'),
                ])
                @endif
            </details>
        @else
            <div class="nv-listen nv-listen-ask" id="askAudiobook">
                <x-icon name="headphones" :size="16" />
                @if($abWanted)
                    <span class="nv-listen-meta">Audiobook asked for: it appears here once it is in the library.</span>
                    @if(\App\Audiobooks\AudiobookUploads::enabled())
                        <a href="{{ route('audiobooks.upload', ['novel_id' => $data->id]) }}" class="btn btn-ghost btn-sm ms-auto" id="uploadAudiobookBtn">Upload the audiobook</a>
                    @endif
                @else
                    <span class="nv-listen-meta">No audiobook yet.</span>
                    <form method="POST" action="{{ route('novels.audiobook_ask', $data->id) }}" class="ms-auto">
                        @csrf
                        <button type="submit" class="btn btn-secondary btn-sm" id="askAudiobookBtn">Ask for the audiobook</button>
                    </form>
                    @if(\App\Audiobooks\AudiobookUploads::enabled())
                        <a href="{{ route('audiobooks.upload', ['novel_id' => $data->id]) }}" class="btn btn-ghost btn-sm" id="uploadAudiobookBtn">Upload the audiobook</a>
                    @endif
                @endif
            </div>
        @endif
    @elseif($isBook && empty($audiobook) && \App\Audiobooks\AudiobookUploads::enabled())
        {{-- No searching set up: a reader who has the audiobook can still send it. --}}
        <div class="nv-listen nv-listen-ask" id="askAudiobook">
            <x-icon name="headphones" :size="16" />
            <span class="nv-listen-meta">No audiobook yet. Have it? @owner Upload it. @else Send it to the owner. @endowner</span>
            <a href="{{ route('audiobooks.upload', ['novel_id' => $data->id]) }}" class="btn btn-secondary btn-sm ms-auto" id="uploadAudiobookBtn">Upload the audiobook</a>
        </div>
    @endif

    {{-- Actions: one primary, Download for offline, and the overflow menu. --}}
    <div class="nv-actions">
        {{-- #nvContinue, #nvReading, #nvJump, the chip counts and #chRows are
             fetched again after a Mark read / unread (resources/js/novel.js). --}}
        @if($continue_chapter_id)
            <a href="{{ route('chapters.show', $continue_chapter_id) }}" class="btn btn-primary nv-continue" id="nvContinue">
                <x-icon name="play" :size="13" />
                @php $continueStarted = $read_count > 0 || !empty($continue_started) || !empty($continue_page_number); @endphp
                {{ \App\Support\ChapterName::action($isBook, $continueStarted, $continueLabel) }}{{ $continueStarted && !empty($continue_page_number) ? ', page ' . number_format($continue_page_number) : '' }}
            </a>
        @else
            <span id="nvContinue" hidden></span>
        @endif
        {{-- Offline copies hold chapter pages' HTML only: a manga's page
             images are not saved, so it has no "Download for offline". --}}
        @unless($data->hasPages())
        <span id="offlineControls" data-id="{{ $data->id }}" data-total="{{ $current_chapters }}" data-unread="{{ $unread }}" class="nv-offline">
            <div class="dropdown">
                <button type="button" id="offlineBtn" class="btn btn-secondary btn-icon-label" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Download for offline">
                    <x-icon name="download" :size="14" />
                    <span class="offline-btn-label">Download for offline</span>
                    <span class="offline-btn-count d-none"></span>
                    <x-icon name="chevron-down" :size="14" class="icon caret" />
                </button>
                <ul class="dropdown-menu dropdown-menu-end download-menu">
                    <li><h6 class="dropdown-header label-caption">Save on this device</h6></li>
                    <li><button type="button" class="dropdown-item" data-scope="unread-next" data-limit="100">Next 100 unread</button></li>
                    <li><button type="button" class="dropdown-item" data-scope="unread">All unread (<span class="offl-unread">0</span>)</button></li>
                    <li><button type="button" class="dropdown-item" data-scope="all">All chapters (<span class="offl-total">0</span>)</button></li>
                    <li>
                        <div class="download-range">
                            <div class="label-caption mb-2">Chapter range</div>
                            <div class="d-flex gap-1 align-items-center">
                                <input type="number" id="offlFrom" class="form-control form-control-sm" placeholder="From" min="0" step="any" aria-label="Range from chapter">
                                <input type="number" id="offlTo" class="form-control form-control-sm" placeholder="To" min="0" step="any" aria-label="Range to chapter">
                                <button type="button" class="btn btn-sm btn-secondary" data-scope="range">Get</button>
                            </div>
                        </div>
                    </li>
                    <li><button type="button" id="offlineRemove" class="dropdown-item item-danger d-none"><x-icon name="trash-2" :size="14" />Remove offline copy</button></li>
                </ul>
            </div>
        </span>
        @endunless
        {{-- Reading lists: the reader's own (every account; the owner when
             sign-in is off). A tick saves at once through /api/v1/lists…
             (resources/js/lists.js); with no lists yet, one-tap starters. --}}
        {{-- Want to read: the reader's built-in list, one click (resources/js/want-to-read.js).
             The label says the state ("On Want to read"), as do aria-pressed and the filled
             bookmark; a saved change also says so in a toast. --}}
        @php $wanted = (bool) ($want_to_read ?? false); @endphp
        <button type="button" id="wantToReadBtn" class="btn btn-secondary btn-icon-label nv-want {{ $wanted ? 'is-wanted' : '' }}" data-want-to-read data-novel="{{ $data->id }}" data-name="{{ $data->name }}"
                aria-pressed="{{ $wanted ? 'true' : 'false' }}" title="{{ $wanted ? 'On your Want to read list — click to remove it' : 'Add to your Want to read list' }}">
            <x-icon name="bookmark" :size="14" />
            <span data-toggle-text>{{ $wanted ? 'On Want to read' : 'Want to read' }}</span>
        </button>
        {{-- Favourites: the reader's second built-in list, the heart (resources/js/want-to-read.js).
             aria-pressed, the filled heart and its label ("In Favourites") say it is in; a saved
             change also says so in a toast. --}}
        @php $favourite = (bool) ($favourite ?? false); @endphp
        <button type="button" id="favouriteBtn" class="btn btn-secondary btn-icon nv-favourite {{ $favourite ? 'is-favourite' : '' }}" data-favourite data-novel="{{ $data->id }}" data-name="{{ $data->name }}"
                aria-pressed="{{ $favourite ? 'true' : 'false' }}" aria-label="{{ $favourite ? 'In Favourites' : 'Favourite' }}" title="{{ $favourite ? 'In your Favourites — click to remove it' : 'Add to your Favourites' }}">
            <x-icon name="heart" :size="14" />
        </button>
        @php $inLists = collect($reading_lists ?? [])->where('in', true)->count(); @endphp
        <div class="dropdown nv-lists" data-lists-menu data-novel="{{ $data->id }}">
            <button type="button" id="listsBtn" class="btn btn-secondary btn-icon-label {{ $inLists ? 'is-listed' : '' }}" data-lists-toggle data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-controls="listsMenu"
                    aria-label="{{ $inLists ? 'Categories, in ' . $inLists . ' ' . Str::plural('category', $inLists) : 'Categories' }}">
                <x-icon name="list" :size="14" />
                <span>Categories</span>
                <span class="lists-btn-count" data-lists-count @if(!$inLists) hidden @endif>{{ $inLists ?: '' }}</span>
                <x-icon name="chevron-down" :size="14" class="icon caret" />
            </button>
            <div class="dropdown-menu dropdown-menu-end lists-menu" id="listsMenu">
                <p class="dropdown-header label-caption mb-0" id="listsMenuTitle">Your categories</p>
                <ul class="lists-items" data-lists-items aria-labelledby="listsMenuTitle" @if(empty($reading_lists)) hidden @endif>
                    @foreach($reading_lists ?? [] as $list)
                        <li class="lists-item">
                            <label class="lists-check">
                                <input type="checkbox" class="form-check-input" data-list-id="{{ $list['id'] }}" data-list-name="{{ $list['name'] }}" @checked($list['in'])>
                                <span class="lists-name">{{ $list['name'] }}</span>
                            </label>
                            <span class="lists-state" data-list-state aria-hidden="true"></span>
                        </li>
                    @endforeach
                </ul>
                <div class="lists-starters" data-lists-starters @if(!empty($reading_lists)) hidden @endif>
                    <p class="lists-hint" id="listsStartersHint">No categories yet. Start one with a tap — this series goes in it:</p>
                    <ul class="lists-starter-row" data-lists-starter-buttons aria-labelledby="listsStartersHint">
                        @foreach(\App\ReadingList::STARTERS as $starter)
                            <li><button type="button" class="lists-starter" data-starter="{{ $starter }}">{{ $starter }}</button></li>
                        @endforeach
                    </ul>
                </div>
                <div class="dropdown-divider"></div>
                <button type="button" class="dropdown-item" data-lists-new aria-expanded="false" aria-controls="listsNewForm">
                    <x-icon name="plus" :size="14" />New category…
                </button>
                <form class="lists-new-form" id="listsNewForm" data-lists-new-form hidden novalidate>
                    <label for="listsNewName" class="visually-hidden">New category name</label>
                    <input type="text" id="listsNewName" class="form-control form-control-sm" maxlength="{{ \App\ReadingList::MAX_NAME }}" placeholder="List name" autocomplete="off">
                    <button type="submit" class="btn btn-sm btn-primary">Add</button>
                </form>
                <p class="lists-error" id="listsError" data-lists-error role="alert" hidden></p>
                <p class="visually-hidden" data-lists-status role="status" aria-live="polite"></p>
            </div>
        </div>
        @if(!$isBook && \Illuminate\Support\Facades\Gate::denies('admin'))
        {{-- A reader: "check for new chapters" through the API, in plain
             sight (the admin has the commands in Maintenance). A book has none. --}}
        <button type="button" class="btn btn-secondary btn-icon-label nv-check reader-action-btn" data-reader-action="check" data-novel="{{ $data->id }}" title="Ask the source for new chapters and download them" aria-label="Check for new chapters">
            <x-icon name="refresh-cw" :size="14" />
            <span class="cmd-label">Check for new chapters</span>
            <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Checking</span>
            <span class="cmd-done d-none">Done</span>
            <span class="cmd-fail d-none">Failed</span>
        </button>
        @endif
        <div class="dropdown">
            <button type="button" class="btn btn-secondary btn-icon" id="novelMoreBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="More actions" title="More actions">
                <x-icon name="more-horizontal" :size="16" />
            </button>
            <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="novelMoreBtn">
                @can('admin')
                <li><a href="{{ route('novels.edit', $data->id) }}" class="dropdown-item"><x-icon name="pencil" :size="14" />Edit details</a></li>
                @if($isBook)
                <li><a href="{{ route('novels.covers', $data->id) }}" class="dropdown-item" id="findBetterCover"><x-icon name="search" :size="14" />Find a better cover</a></li>
                @endif
                @if(\App\Covers\CoverGenerator::enabled())
                @php $aiCover = $data->cover_source === \App\Books\BookCovers::SOURCE_GENERATED; @endphp
                {{-- AI cover (App\Covers): queued; the page polls and swaps the cover in (resources/js/generated-cover.js). --}}
                <li>
                    <button type="button" class="dropdown-item" id="generateCoverBtn" data-generate-cover data-url="{{ route('novels.covers.generate', $data->id) }}"
                            data-confirm-text="{{ $aiCover ? 'Paint another AI cover for this series? It replaces the current one.' : 'Paint a cover for this series with AI? It replaces the current one; a real cover found later replaces it again.' }}"
                            title="A local AI reads the story's opening and paints a cover that suits it (about a minute)">
                        <x-icon name="image" :size="14" />{{ $aiCover ? 'Regenerate cover' : 'Generate a cover' }}
                    </button>
                </li>
                @endif
                @unless($isBook)
                <li>
                    <button type="button" id="pauseToggle" class="dropdown-item" data-id="{{ $data->id }}" title="Paused series are skipped by automatic downloads; manual commands still work">
                        <x-icon name="pause" :size="14" class="icon pause-icon-pause {{ $data->paused_at ? 'd-none' : '' }}" />
                        <x-icon name="play" :size="14" class="icon pause-icon-play {{ $data->paused_at ? '' : 'd-none' }}" />
                        <span class="pause-label">{{ $data->paused_at ? 'Resume downloads' : 'Pause downloads' }}</span>
                    </button>
                </li>
                @endunless
                <li>
                    <button type="button" class="dropdown-item cmd-btn" id="refreshMetadataBtn" data-command="metadata" data-novel="{{ $data->id }}" title="{{ $isBook ? 'Fill a missing description, genres or cover from Google Books and Open Library' : 'Re-fetch title, author, cover and synopsis from the source' }}">
                        <x-icon name="refresh-cw" :size="14" />
                        <span class="cmd-label">Refresh metadata</span>
                        <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                        <span class="cmd-done d-none">Done</span>
                        <span class="cmd-fail d-none">Failed</span>
                    </button>
                </li>
                @endcan
                {{-- Text-only actions: a manga has page images (no text search, ePub or Kindle). --}}
                @unless($data->hasPages())
                <li><a href="{{ route('search.index', ['novel' => $data->id]) }}" class="dropdown-item"><x-icon name="search" :size="14" />Search the text of this {{ \App\Http\Helpers\LibraryMedium::noun($data->medium) }}</a></li>
                <li><hr class="dropdown-divider"></li>
                <li><h6 class="dropdown-header label-caption">ePub</h6></li>
                {{-- Only once an ePub has been built (hidden until then; a
                     build started here reveals it, see showEpubDownload()). --}}
                <li id="epubDownloadItem" class="{{ $epub_built_at ? '' : 'd-none' }}"><a href="{{ route('novels.download_epub', $data->id) }}" class="dropdown-item" data-turbo="false" data-turbo-prefetch="false" @if($epub_built_at) title="Built {{ $epub_built_at->format('j M Y, H:i') }}" @endif><x-icon name="download" :size="14" />Download ePub<span class="item-suffix">{{ $epub_built_at?->format($epub_built_at->isCurrentYear() ? 'j M' : 'j M Y') }}</span></a></li>
                {{-- A book's ePub is the uploaded original: nothing to build. --}}
                @unless($isBook)
                <li>
                    @can('admin')
                    <button type="button" class="dropdown-item cmd-btn" data-command="epub" data-novel="{{ $data->id }}" title="Build an ePub from the downloaded chapters">
                    @else
                    <button type="button" class="dropdown-item reader-action-btn" data-reader-action="epub" data-novel="{{ $data->id }}" title="Build an ePub from the downloaded chapters">
                    @endcan
                        <x-icon name="refresh-cw" :size="14" />
                        <span class="cmd-label">Generate ePub</span>
                        <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                        <span class="cmd-done d-none">Done</span>
                        <span class="cmd-fail d-none">Failed</span>
                    </button>
                </li>
                @endunless
                {{-- Every reader: email the ePub to their own Kindle / address (App\Services\SendEpub). --}}
                <li>
                    <button type="button" class="dropdown-item reader-action-btn" data-reader-action="send" data-novel="{{ $data->id }}"
                            title="{{ $sendTo ? 'Email the ePub to ' . $sendTo : 'Set your Kindle or email address on your Account page' }}">
                        <x-icon name="external-link" :size="14" />
                        <span class="cmd-label">Send to my Kindle / email</span>
                        <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Sending</span>
                        <span class="cmd-done d-none">Sent</span>
                        <span class="cmd-fail d-none">Failed</span>
                    </button>
                </li>
                @endunless
                @can('admin')
                <li><hr class="dropdown-divider"></li>
                <li><button type="button" id="deleteNovel" class="dropdown-item item-danger" data-id="{{ $data->id }}" data-name="{{ $data->name }}"><x-icon name="trash-2" :size="14" />Delete {{ \App\Http\Helpers\LibraryMedium::noun($data->medium) }}</button></li>
                @endcan
            </ul>
        </div>
    </div>

    {{-- Progress: reading and downloads, each stated once. Exception counts
         (queued / failed / review / gaps / duplicates) only when non-zero. --}}
    <div class="nv-side">
        <section class="nv-progress" aria-labelledby="nvProgressTitle">
            <h2 class="visually-hidden" id="nvProgressTitle">Progress</h2>

            <div class="nv-progress-part" id="nvReading">
                <h3 class="nv-progress-key">Reading</h3>
                @if($current_chapters > 0)
                    <p class="nv-progress-figure">
                        <span class="nv-progress-pct">{{ $readPct }}%</span>
                        <span class="nv-progress-of">{{ number_format($read_count) }} of {{ number_format($readTotal) }} read</span>
                    </p>
                    <div class="progress progress-reading" role="progressbar" aria-label="Reading progress" aria-valuenow="{{ $readPct }}" aria-valuemin="0" aria-valuemax="100" aria-valuetext="{{ number_format($read_count) }} of {{ number_format($readTotal) }} {{ $units }} read">
                        <div class="progress-bar" style="width: {{ $readPct }}%"></div>
                    </div>
                    <p class="nv-progress-note">
                        @if($unread > 0)
                            {{ number_format($unread) }} {{ \App\Http\Helpers\LibraryMedium::unit($data->medium, $unread) }} unread
                        @else
                            All caught up
                        @endif
                    </p>
                @else
                    <p class="nv-progress-note">Nothing downloaded to read yet.</p>
                @endif
            </div>

            @if($isBook)
            {{-- A book arrived whole from its ePub: nothing to download or check. --}}
            <div class="nv-progress-part">
                <h3 class="nv-progress-key">Book</h3>
                <p class="nv-dl-line">
                    <span class="nv-dot {{ \App\Enums\NovelState::Completed->barClass() }}" aria-hidden="true"></span>
                    <span>{{ number_format($dl['total']) }} {{ Str::plural('chapter', $dl['total']) }} from an uploaded ePub</span>
                </p>
                <p class="nv-progress-note">Added {{ $data->created_at?->format('j M Y') }} · the original ePub is in the ⋯ menu</p>
            </div>
            @else
            <div class="nv-progress-part">
                <h3 class="nv-progress-key">Downloads</h3>
                <p class="nv-dl-line">
                    <span class="nv-dot {{ \App\Enums\NovelState::from($dlState)->barClass() }}" aria-hidden="true"></span>
                    @if($dlComplete)
                        <span>All {{ number_format($dl['downloaded']) }} {{ \App\Http\Helpers\LibraryMedium::unit($data->medium, $dl['downloaded']) }} downloaded</span>
                    @else
                        <span>Downloaded {{ number_format($dl['downloaded']) }} of {{ number_format($dl['total']) }} on source · <span data-progress-percent>{{ $dl['percent'] }}%</span></span>
                    @endif
                </p>
                @unless($dlComplete)
                    <div class="progress progress-{{ $dlState }}" role="progressbar" aria-label="Download progress" aria-valuenow="{{ $dl['percent'] }}" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar" style="width: {{ $dl['percent'] }}%"></div>
                    </div>
                @endunless

                @cannot('admin')
                    {{-- A reader cannot retry, review or fix anything: one quiet line. --}}
                    @if($current_chapters_not_downloaded > 0)
                        <p class="nv-progress-note">{{ number_format($current_chapters_not_downloaded) }} {{ \App\Http\Helpers\LibraryMedium::unit($data->medium, $current_chapters_not_downloaded) }} still downloading</p>
                    @endif
                @elseif($queued || $failed_count || $review_count || $gaps || $dupes)
                    <ul class="nv-issues">
                        @if($queued > 0)
                            <li><span class="nv-issue-num tone-pending">{{ number_format($queued) }}</span> queued</li>
                        @endif
                        @if($failed_count > 0)
                            <li>
                                <span class="nv-issue-num tone-danger">{{ number_format($failed_count) }}</span> failed
                                <button type="button" class="nv-link-btn" data-show-chapters="failed">Show</button>
                            </li>
                        @endif
                        @if($review_count > 0)
                            <li title="Failed {{ \App\NovelChapter::REVIEW_ATTEMPTS }} or more times — still retried every 3 days, but worth a look">
                                <span class="nv-issue-num tone-warning">{{ number_format($review_count) }}</span> {{ $review_count === 1 ? 'needs' : 'need' }} review
                            </li>
                        @endif
                        @if($gaps > 0)
                            <li title="{{ $data->isComic() ? 'Whole issue numbers between the lowest and the highest that no issue has' : 'Chapter numbers between 1 and the latest that no chapter covers' }}">
                                <span class="nv-issue-num tone-warning">{{ number_format($gaps) }}</span> missing from the numbering
                            </li>
                        @endif
                        @if($dupes > 0)
                            <li>
                                <span class="nv-issue-num tone-warning">{{ number_format($dupes) }}</span> duplicated {{ \App\Http\Helpers\LibraryMedium::unit($data->medium, $dupes) }}
                                @can('admin')
                                <button type="button" id="removeDupes" class="nv-link-btn" data-id="{{ $data->id }}" title="{{ $dupes }} duplicate chapter group(s) detected">Remove {{ $dupes }} duplicate(s)</button>
                                @endcan
                            </li>
                        @endif
                    </ul>
                @else
                    <p class="nv-progress-note">Nothing queued or failed · checked {{ !$data->status && $data->frequent_toc ? 'hourly' : 'daily' }}</p>
                @endcannot

                @if($queued + $failed_count > 0 && Gate::allows('admin'))
                    <button type="button" class="btn btn-secondary btn-sm cmd-btn nv-progress-action" data-command="chapter" data-novel="{{ $data->id }}" title="Fetch the queued and failed {{ $units }} now">
                        <span class="cmd-label">{{ $failed_count > 0 ? 'Retry downloads now' : 'Download queued now' }}</span>
                        <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                        <span class="cmd-done d-none">Done</span>
                        <span class="cmd-fail d-none">Failed</span>
                    </button>
                @endif

                @if(!$data->status && Gate::allows('admin'))
                    {{-- Hourly checks: a switch, posting to the existing toggle endpoint --}}
                    <div class="form-check form-switch detail-switch mb-0">
                        <input class="form-check-input" type="checkbox" role="switch" id="frequentToggle" data-id="{{ $data->id }}" @checked($data->frequent_toc)>
                        <label class="form-check-label" for="frequentToggle" title="Check this series' source for new {{ $units }} every hour instead of once a day">Check this series hourly</label>
                    </div>
                @endif
            </div>
            @endif
        </section>
        @include('partials.source-unavailable', ['novel' => $data])
    </div>
</div>

{{-- Output pane for header-menu and progress-card commands (Generate ePub,
     Send to Kindle, Refresh metadata, Retry) — near where they are started. --}}
<div id="cmdOutput" class="card mb-4 d-none">
    <pre id="cmdOutputText" class="cmd-output-pane" aria-live="polite"></pre>
</div>

{{-- ===================================================================== --}}
{{-- Chapters — server-rendered page of rows; the filter (resources/js/    --}}
{{-- novel.js) loads chapters-json once and filters it in memory.          --}}
{{-- ===================================================================== --}}
@php
    // A book's sections are numbered 1..n in file order, not by the book:
    // its rows are named by title, with no number column (ChapterName).
    $showNumCol = !$isBook;
    // The number column's heading and phone prefix: "Ch." / "#" on a comic ("#4").
    $unitAbbr = $data->isComic() ? '#' : 'Ch.';
    $unitPrefix = $data->isComic() ? '#' : 'Ch. ';
    $tableCols = 4 + ($showNumCol ? 1 : 0) + ($showBookCol ? 1 : 0);
@endphp
<section class="card chapter-panel nv-chapters" id="chapterPanel" aria-labelledby="chaptersTitle"
         data-novel-chapters
         data-novel-id="{{ $data->id }}"
         data-json-url="{{ route('novels.chapters_json', $data->id) }}"
         data-chapter-url="{{ $chapterUrl }}"
         data-bulk-url="{{ route('chapters.bulk_read') }}"
         data-continue-id="{{ $continue_chapter_id }}"
         data-continue-label="{{ !empty($continue_resumed) ? 'In progress' : 'Up next' }}"
         data-book-col="{{ $showBookCol ? 1 : 0 }}"
         data-num-col="{{ $showNumCol ? 1 : 0 }}"
         data-reasons="{{ $isAdmin ? 1 : 0 }}"
         data-page="{{ $chapters->currentPage() }}"
         data-unit="{{ $unit }}"
         data-units="{{ $units }}"
         data-unit-prefix="{{ $unitPrefix }}">
    <div class="nv-ch-head">
        <h2 class="panel-title" id="chaptersTitle">{{ ucfirst($units) }} <span class="count-chip">{{ number_format($chapters->total()) }}</span></h2>

        <div class="nv-chips" role="group" aria-label="Show {{ $units }}">
            <button type="button" class="nv-chip" data-state-filter="all" aria-pressed="true">All <span class="nv-chip-count">{{ number_format($chapters->total()) }}</span></button>
            <button type="button" class="nv-chip" data-state-filter="unread" aria-pressed="false">Unread <span class="nv-chip-count">{{ number_format($unread) }}</span></button>
            @can('admin')
            @if($queued > 0)
                <button type="button" class="nv-chip" data-state-filter="queued" aria-pressed="false">Queued <span class="nv-chip-count">{{ number_format($queued) }}</span></button>
            @endif
            @if($failed_count > 0)
                <button type="button" class="nv-chip" data-state-filter="failed" aria-pressed="false">Failed <span class="nv-chip-count tone-danger">{{ number_format($failed_count) }}</span></button>
            @endif
            @else
            @if($current_chapters_not_downloaded > 0)
                <button type="button" class="nv-chip" data-state-filter="pending" aria-pressed="false">Not downloaded <span class="nv-chip-count">{{ number_format($current_chapters_not_downloaded) }}</span></button>
            @endif
            @endcan
        </div>

        @if($continue_chapter_id)
            <a href="{{ request()->fullUrlWithQuery(['page' => $continue_page > 1 ? $continue_page : null]) }}#ch-{{ $continue_chapter_id }}" class="nv-jump" id="nvJump" data-jump-current data-jump-page="{{ $continue_page }}">Jump to {{ $continueLabel ?? 'the next ' . $unit }}</a>
        @else
            <span id="nvJump" hidden></span>
        @endif

        <span class="nv-ch-spacer"></span>

        {{-- Typing filters the list; Enter on a number opens that chapter
             (the old "Ch. #" jump), also without JavaScript. --}}
        <form method="GET" action="{{ route('novels.jump_chapter', $data->id) }}" class="nv-filter" role="search" data-chapter-filter-form>
            <label for="chFilter" class="visually-hidden">Filter {{ $units }} by title or number; press Enter on a number to open it</label>
            <x-icon name="search" :size="13" />
            <input type="search" id="chFilter" name="n" class="form-control" placeholder="Filter or go to {{ $unit }}" autocomplete="off" enterkeyhint="go" aria-describedby="chFilterStatus">
        </form>

        <div class="nv-ch-tools">
            {{-- Phones: checkboxes stay hidden until selection mode is on --}}
            <button type="button" id="chSelectToggle" class="btn btn-ghost btn-sm ch-select-toggle" aria-pressed="false" aria-controls="chapterTable">Select</button>
            <div id="chBulkBar" class="bulk-bar">
                <span id="chBulkCount" class="bulk-count"></span>
                <button type="button" id="chMarkRead" class="btn btn-ghost btn-sm">Mark read</button>
                <button type="button" id="chMarkUnread" class="btn btn-ghost btn-sm">Mark unread</button>
            </div>
            <div class="dropdown">
                <button type="button" class="btn btn-secondary btn-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">Mark read</button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><h6 class="dropdown-header label-caption">Needs one {{ $unit }} selected</h6></li>
                    <li><button type="button" class="dropdown-item" id="chReadUpTo">Read up to selected {{ $unit }}</button></li>
                    <li><button type="button" class="dropdown-item" id="chReadFrom">Read from selected {{ $unit }} to end</button></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><button type="button" class="dropdown-item" id="chReadAll">Mark all {{ $units }} read</button></li>
                    <li><button type="button" class="dropdown-item item-danger" id="chUnreadAll">Mark all {{ $units }} unread</button></li>
                </ul>
            </div>
        </div>
    </div>

    <p class="nv-filter-status" id="chFilterStatus" role="status" aria-live="polite"></p>

    <div class="table-responsive">
        <table class="table chapter-table align-middle{{ $showNumCol ? '' : ' no-num-col' }}" id="chapterTable">
            <caption class="visually-hidden">{{ ucfirst($units) }} of {{ $data->name }}</caption>
            <thead>
                <tr>
                    <th class="ch-select" style="width: 46px"><input type="checkbox" id="chSelectAll" class="form-check-input" aria-label="Select all {{ $units }} shown"></th>
                    @if($showNumCol)
                        <th style="width: 84px">{{ $unitAbbr }}</th>
                    @endif
                    @if($showBookCol)
                        <th style="width: 60px">Book</th>
                    @endif
                    <th>Title</th>
                    <th style="width: 150px">State</th>
                    <th class="ch-date-head" style="width: 150px">Downloaded</th>
                </tr>
            </thead>
            <tbody id="chRows">
                {{-- A comic's missing issues: each run one quiet row, just before the issue after it (App\Comics\MissingIssues). --}}
                @php $issueRuns = \App\Comics\MissingIssues::byNextIssue($missing_issues ?? []); @endphp
                @forelse($chapters as $chapter)
                    @php
                        $issueRun = \App\Comics\MissingIssues::before($issueRuns, $chapter->chapter);
                        if ($issueRun !== null) unset($issueRuns[$issueRun['to'] + 1]);
                    @endphp
                    @if($issueRun !== null)
                        <tr class="ch-gap-row" data-gap="{{ $issueRun['from'] }}-{{ $issueRun['to'] }}">
                            <td colspan="{{ $tableCols }}">{{ \App\Comics\MissingIssues::text($issueRun) }}</td>
                        </tr>
                    @endif
                    @php
                        $state = \App\Http\Controllers\NovelController::chapterState($chapter);
                        $isRead = $chapter->isRead();
                        $isCurrent = (int) $chapter->id === (int) $continue_chapter_id;
                        // Set aside by the manga fallback: no source has it right now (a calm state, not a failure).
                        $unavailable = $state !== 'downloaded' && $chapter->isSetAside();
                        $review = !$unavailable && $state !== 'downloaded' && (int) ($chapter->attempts ?? 0) >= \App\NovelChapter::REVIEW_ATTEMPTS;
                    @endphp
                    <tr class="chapter-row is-{{ $unavailable ? 'unavailable' : $state }}{{ $isRead ? ' is-read' : '' }}{{ $isCurrent ? ' is-current' : '' }}" id="ch-{{ $chapter->id }}">
                        <td class="ch-select"><input type="checkbox" class="form-check-input ch-check" value="{{ $chapter->id }}" aria-label="Select {{ \App\Support\ChapterName::of($isBook, $chapter->label, (string) $chapter->chapter, $unit) }}"></td>
                        @if($showNumCol)
                            <td class="ch-num"><span class="ch-num-prefix">{{ $unitPrefix }}</span>{{ $chapter->chapter }}</td>
                        @endif
                        @if($showBookCol)
                            <td class="ch-book"><span class="ch-num-prefix">Book </span>{{ $chapter->book ?: '—' }}</td>
                        @endif
                        <td class="ch-title">
                            @if($chapter->isReadable())
                                <a href="{{ route('chapters.show', $chapter->id) }}" class="chapter-link">{{ Str::limit($chapter->label, 90) }}</a>
                            @else
                                <span class="chapter-label">{{ Str::limit($chapter->label, 90) }}</span>
                            @endif
                            @if($data->hasPages() && $chapter->page_count)
                                <span class="ch-pages text-muted small ms-1">{{ number_format($chapter->page_count) }} {{ $chapter->page_count === 1 ? 'page' : 'pages' }}</span>
                            @endif
                            @if($chapter->isNote())
                                <x-status state="paused" class="ms-1" title="Author's note — a message from the author or translator, not a story chapter">Note</x-status>
                            @endif
                            @if($state === 'failed' && $isAdmin && !$unavailable)
                                <span class="ch-reason">{{ \App\Http\Controllers\NovelController::failureReasonText($chapter->last_failure_reason) . ((int) $chapter->attempts > 1 ? ' · ' . (int) $chapter->attempts . ' attempts' : '') }}</span>
                            @endif
                        </td>
                        <td class="ch-status">
                            @if($isCurrent)
                                <span class="ch-current">{{ !empty($continue_resumed) ? 'In progress' : 'Up next' }}</span>
                            @endif
                            @if($state !== 'downloaded' && !$isAdmin)
                                <x-status state="queued">Not downloaded yet</x-status>
                            @elseif($unavailable)
                                <x-status state="paused" data-unavailable title="Its source keeps failing on this chapter and no other source has it. Checked again on {{ \App\Scraping\MangaFallback::dateText($chapter->unavailable_until) }}.">Unavailable</x-status>
                            @elseif($review)
                                <x-status state="attention" title="Download failed {{ (int) $chapter->attempts }} times — still retried every 3 days, but it needs a look">Needs review</x-status>
                            @elseif($state === 'failed')
                                <x-status state="failed" />
                            @elseif($state === 'queued')
                                <x-status state="queued" />
                            @endif
                            @if($isRead)
                                <span class="ch-read" title="Read {{ $chapter->readAt()->format('Y-m-d H:i') }}"><x-icon name="check" :size="13" :stroke="2.25" />Read</span>
                            @endif
                        </td>
                        <td class="ch-date">{{ $chapter->download_date ? $chapter->download_date->format('Y-m-d H:i') : '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $tableCols }}" class="text-center text-muted py-4">No {{ $units }} found.</td>
                    </tr>
                @endforelse
            </tbody>
            {{-- Filter results, rendered by resources/js/novel.js --}}
            <tbody id="chFiltered" hidden></tbody>
        </table>
    </div>
    <div class="nv-filter-more" id="chFilterMore" hidden>
        <button type="button" class="btn btn-secondary btn-sm" id="chShowMore">Show more</button>
    </div>
    @if($chapters->hasPages())
        <div class="card-footer" id="chPager">
            {{ $chapters->links() }}
        </div>
    @endif
</section>
<template id="checkIconTpl"><x-icon name="check" :size="13" :stroke="2.25" /></template>
{{-- A reader sees one state for every chapter not downloaded yet (no
     failure reasons, no review: nothing they can act on). --}}
<template id="chStatusTpl">
    @if($isAdmin)
    <x-status state="failed" data-tpl="failed" />
    <x-status state="queued" data-tpl="queued" />
    <x-status state="attention" data-tpl="review">Needs review</x-status>
    {{-- __DATE__ is replaced per row (resources/js/novel.js). --}}
    <x-status state="paused" data-tpl="unavailable" data-unavailable title="Its source keeps failing on this chapter and no other source has it. Checked again on __DATE__.">Unavailable</x-status>
    @else
    <x-status state="queued" data-tpl="failed">Not downloaded yet</x-status>
    <x-status state="queued" data-tpl="queued">Not downloaded yet</x-status>
    <x-status state="queued" data-tpl="review">Not downloaded yet</x-status>
    <x-status state="queued" data-tpl="unavailable">Not downloaded yet</x-status>
    @endif
    <x-status state="paused" class="ms-1" data-tpl="note" title="Author's note — a message from the author or translator, not a story chapter">Note</x-status>
</template>

{{-- ===================================================================== --}}
{{-- Maintenance — one disclosure, collapsed by default. The command        --}}
{{-- buttons inside are unchanged (data-dry-run-first wiring below).        --}}
{{-- Admin only.                                                            --}}
{{-- ===================================================================== --}}
@can('admin')
<details class="card maintenance-panel mt-4" id="maintenancePanel">
    <summary class="panel-head maintenance-summary">
        <h2 class="panel-title">Maintenance</h2>
        <span class="panel-note">Scrape, repair and inspect — commands run in the background</span>
        <x-icon name="chevron-down" :size="16" class="icon maintenance-caret" />
    </summary>
    <div class="card-body">
        {{-- Stored size from the last storage:measure (Health → Storage). --}}
        @php $storage = \App\Services\StorageUsage::forSeries((int) $data->id); @endphp
        <div class="qa-section" id="seriesStorage">
            <div class="qa-label">Storage</div>
            <p class="text-muted mb-0">
                @if($storage)
                    <strong class="mono-figure">{{ \App\Support\Bytes::human($storage['total_bytes']) }}</strong>
                    ({{ $storage['pages_bytes'] > 0 ? 'pages ' . \App\Support\Bytes::human($storage['pages_bytes']) . ', ' : '' }}{{ $storage['text_bytes'] > 0 ? 'text ' . ($storage['text_estimated'] ? '≈ ' : '') . \App\Support\Bytes::human($storage['text_bytes']) . ', ' : '' }}cover {{ \App\Support\Bytes::human($storage['cover_bytes']) }}, ePub {{ \App\Support\Bytes::human($storage['epub_bytes']) }}{{ $storage['audiobook_bytes'] > 0 ? ', audiobook ' . \App\Support\Bytes::human($storage['audiobook_bytes']) : '' }})
                    · measured {{ $storage['measured_at']?->diffForHumans() }}
                @else
                    Not measured yet.
                @endif
                · <a href="{{ route('health.storage') }}">Storage</a>
            </p>
        </div>
        {{-- Moved to a new address after the old one died (manga:rehome). --}}
        @if($data->hasPages() && ($movedNote = \App\Scraping\SeriesRehome::movedNote($data)))
            <div class="qa-section" id="seriesRehomed">
                <div class="qa-label">Source address</div>
                <p class="text-muted mb-0">{{ $movedNote }}</p>
            </div>
        @endif
        {{-- Chapters whose pages came from another source (manga:fill-missing), and
             comic issues filled from Usenet / torrents (comics:fill-missing). --}}
        @if($data->hasPages() && ($filledSummary = \App\Scraping\MangaFallback::filledSummary((int) $data->id, $data->isComic())))
            <div class="qa-section" id="seriesFilledFrom">
                <div class="qa-label">Other sources</div>
                <p class="text-muted mb-0">{{ $filledSummary }}</p>
            </div>
        @endif
        <div class="qa-section">
            <div class="qa-label">Acquire</div>
            <div class="qa-buttons">
                <button class="btn btn-secondary cmd-btn" data-command="toc" data-novel="{{ $data->id }}" title="Re-scrape the table of contents to discover new chapters">
                    <span class="cmd-label">Scrape TOC</span>
                    <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                    <span class="cmd-done d-none">Done</span>
                    <span class="cmd-fail d-none">Failed</span>
                </button>
                <button class="btn btn-secondary cmd-btn" data-command="chapter" data-novel="{{ $data->id }}" title="Download the content of any pending chapters">
                    <span class="cmd-label">Download chapters</span>
                    <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                    <span class="cmd-done d-none">Done</span>
                    <span class="cmd-fail d-none">Failed</span>
                </button>
            </div>
        </div>

        <div class="qa-section">
            <div class="qa-label">Repair</div>
            {{-- Buttons with data-dry-run-first preview the change (dry run) and
                 ask for confirmation before the real run; see script below. --}}
            <div class="qa-buttons" id="maintenanceButtons">
                <button class="btn btn-secondary cmd-btn" data-command="normalize_labels" data-novel="{{ $data->id }}" data-dry-run-first title="Rewrite chapter labels/numbers to a consistent format">
                    <span class="cmd-label">Normalize labels</span>
                    <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                    <span class="cmd-done d-none">Done</span>
                    <span class="cmd-fail d-none">Failed</span>
                </button>
                <button class="btn btn-secondary cmd-btn" data-command="fix_chapters" data-novel="{{ $data->id }}" data-dry-run-first title="Resolve chapters with missing numbers by elimination against the novel sequence">
                    <span class="cmd-label">Fix chapter numbers</span>
                    <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                    <span class="cmd-done d-none">Done</span>
                    <span class="cmd-fail d-none">Failed</span>
                </button>
                <button class="btn btn-secondary cmd-btn" data-command="clean_content" data-novel="{{ $data->id }}" data-dry-run-first title="Strip leftover CSS and ad-widget text from downloaded chapters">
                    <span class="cmd-label">Clean formatting</span>
                    <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                    <span class="cmd-done d-none">Done</span>
                    <span class="cmd-fail d-none">Failed</span>
                </button>
                <button class="btn btn-secondary cmd-btn" data-command="chapter_cleaner" data-novel="{{ $data->id }}" data-dry-run-first title="Re-download chapters that saved with little or no content">
                    <span class="cmd-label">Fix empty chapters</span>
                    <span class="cmd-spinner d-none"><span class="spinner-border spinner-border-sm me-1"></span>Running</span>
                    <span class="cmd-done d-none">Done</span>
                    <span class="cmd-fail d-none">Failed</span>
                </button>
                <a href="{{ route('novels.snapshots', $data->id) }}" class="btn btn-secondary" title="Pages the scraper fetched but could not read, kept for diagnosis">Snapshots</a>
            </div>
            <script>
            // Destructive maintenance commands: run a dry run first, show its
            // output, and only start the real run (via the page's normal
            // cmd-btn handler) once the user confirms. Capture phase on the
            // container fires before the button's own click listener.
            (function () {
                const box = document.getElementById('maintenanceButtons');
                box.addEventListener('click', async (e) => {
                    const btn = e.target.closest('button[data-dry-run-first]');
                    if (!btn || btn.disabled) return;
                    if (btn.dataset.confirmed === '1') { delete btn.dataset.confirmed; return; }
                    e.stopImmediatePropagation();
                    e.preventDefault();

                    const label = btn.querySelector('.cmd-label')?.textContent.trim() || btn.dataset.command;
                    const pane = document.getElementById('cmdOutput');
                    const out = document.getElementById('cmdOutputText');
                    pane.classList.remove('d-none');
                    out.textContent = `> ${btn.dataset.command} --novel=${btn.dataset.novel} --dry-run\nPreviewing...`;
                    btn.disabled = true;

                    let result;
                    try {
                        result = await Novarr.executeCommand({ command: btn.dataset.command, novel_id: btn.dataset.novel, dry_run: 1 });
                    } catch (err) {
                        result = { success: false, message: err.message };
                    } finally {
                        btn.disabled = false;
                    }

                    const text = result.output || result.error || result.message || '';
                    out.textContent = `> ${btn.dataset.command} --novel=${btn.dataset.novel} --dry-run\n${text}`;
                    if (!result.success) {
                        Novarr.showToast(`${label}: dry run failed — nothing was changed.`, 'danger');
                        return;
                    }

                    const summary = text.split('\n').map(l => l.trim()).filter(Boolean).slice(-3).join(' · ');
                    const ok = await Novarr.confirmDialog(
                        `Dry run finished (output shown above the chapter list). ${summary} — apply these changes for real?`,
                        { title: label, confirmText: 'Apply', danger: true }
                    );
                    if (!ok) return;
                    btn.dataset.confirmed = '1';
                    btn.click();
                }, true);
            })();
            </script>
        </div>
    </div>
</details>
@endcan
@endsection
@push('scripts')
<script>
(() => {
    // Buttons that stand in for a header-menu action (e.g. "Refresh metadata"
    // in the no-synopsis note) click the real one, so it runs in one place.
    document.querySelectorAll('[data-proxy-click]').forEach(el => el.addEventListener('click', () => {
        document.querySelector(el.dataset.proxyClick)?.click();
    }));

    // Synopsis read-more: only show the toggle when the text actually clamps.
    const synopsisBody = document.getElementById('synopsisBody');
    const synopsisToggle = document.getElementById('synopsisToggle');

    if (synopsisBody && synopsisToggle) {
        if (synopsisBody.scrollHeight > synopsisBody.clientHeight + 2) {
            synopsisToggle.classList.remove('d-none');
        }

        synopsisToggle.addEventListener('click', () => {
            const expanded = synopsisBody.classList.toggle('expanded');
            synopsisToggle.textContent = expanded ? 'Read less' : 'Read more';
            synopsisToggle.setAttribute('aria-expanded', expanded);
        });
    }

    document.querySelectorAll('button.cmd-btn').forEach(btn => {
        btn.addEventListener('click', () => runCommand(btn));
    });

    const deleteBtn = document.getElementById('deleteNovel');
    if (deleteBtn) {
        deleteBtn.addEventListener('click', async () => {
            const ok = await Novarr.confirmDialog(
                `Delete "${deleteBtn.dataset.name}" and all of its {{ $units }}? You can restore it from the Trash.`,
                { title: 'Delete {{ \App\Http\Helpers\LibraryMedium::noun($data->medium) }}', confirmText: 'Delete', danger: true }
            );
            if (!ok) return;
            deleteBtn.disabled = true;
            try {
                const response = await fetch(`/novels/${deleteBtn.dataset.id}`, {
                    method: 'DELETE',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                });
                const data = await response.json();
                if (data.success) {
                    window.location.href = @json($libraryUrl);
                } else {
                    deleteBtn.disabled = false;
                    Novarr.showToast('Failed to delete {{ \App\Http\Helpers\LibraryMedium::noun($data->medium) }}.', 'danger');
                }
            } catch (err) {
                deleteBtn.disabled = false;
                Novarr.showToast('Error: ' + err.message, 'danger');
            }
        });
    }

    const pauseToggle = document.getElementById('pauseToggle');
    if (pauseToggle) {
        pauseToggle.addEventListener('click', async () => {
            pauseToggle.disabled = true;
            try {
                const response = await fetch(`/novels/${pauseToggle.dataset.id}/toggle-pause`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                });
                const data = await response.json();
                if (data.success) {
                    // Update the menu item + status badge in place (no reload).
                    pauseToggle.querySelector('.pause-label').textContent = data.paused ? 'Resume downloads' : 'Pause downloads';
                    pauseToggle.querySelector('.pause-icon-pause')?.classList.toggle('d-none', data.paused);
                    pauseToggle.querySelector('.pause-icon-play')?.classList.toggle('d-none', !data.paused);

                    // Same classes the x-status component (as="text") renders for NovelState::Paused / ::Active.
                    const badge = document.getElementById('novelStatusBadge');
                    if (badge && !badge.dataset.completed) {
                        badge.className = data.paused ? 'tone-muted' : 'tone-success';
                        badge.dataset.state = data.paused ? 'paused' : 'active';
                        badge.textContent = data.paused ? 'Paused' : 'Active';
                    }
                    Novarr.showToast(data.paused ? 'Downloads paused.' : 'Downloads resumed.', 'success');
                } else {
                    Novarr.showToast('Failed to update pause state.', 'danger');
                }
            } catch (err) {
                Novarr.showToast('Error: ' + err.message, 'danger');
            } finally {
                pauseToggle.disabled = false;
            }
        });
    }

    // Hourly checks switch: optimistic, reverts if the request fails.
    const frequentToggle = document.getElementById('frequentToggle');
    if (frequentToggle) {
        frequentToggle.addEventListener('change', async () => {
            const wanted = frequentToggle.checked;
            frequentToggle.disabled = true;
            try {
                const response = await fetch(`/novels/${frequentToggle.dataset.id}/toggle-frequent`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                });
                const data = await response.json();
                if (data.success) {
                    frequentToggle.checked = !!data.frequent;
                    Novarr.showToast(data.frequent ? 'This series is now checked hourly for new {{ $units }}.' : 'Back to the daily check.', 'success');
                } else {
                    frequentToggle.checked = !wanted;
                    Novarr.showToast('Could not change hourly checks.', 'danger');
                }
            } catch (err) {
                frequentToggle.checked = !wanted;
                Novarr.showToast('Error: ' + err.message, 'danger');
            } finally {
                frequentToggle.disabled = false;
            }
        });
    }

    // ---- Tag editing ----
    const editTags = document.getElementById('editTags');
    if (editTags) {
        const tagDisplay = document.getElementById('tagDisplay');
        const tagEditor = document.getElementById('tagEditor');
        const showEditor = (on) => {
            tagDisplay.classList.toggle('d-none', on);
            tagEditor.classList.toggle('d-none', !on);
            if (on) tagEditor.querySelector('.tag-picker-toggle')?.focus();
        };
        editTags.addEventListener('click', () => showEditor(true));
        document.getElementById('cancelTags').addEventListener('click', () => showEditor(false));

        // Rebuild the tag chips in place from the saved tag list.
        const tagBase = @json($libraryUrl);
        function renderTags(tags) {
            const list = document.getElementById('tagList');
            list.innerHTML = '';
            if (!tags || !tags.length) {
                const none = document.createElement('span');
                none.className = 'tag-empty';
                none.textContent = 'No tags';
                list.appendChild(none);
                return;
            }
            tags.forEach(t => {
                const a = document.createElement('a');
                a.href = `${tagBase}&tag=${t.id}`;
                a.className = 'nv-tag';
                a.textContent = t.name;
                list.appendChild(a);
            });
        }

        document.getElementById('saveTags').addEventListener('click', async (e) => {
            const btn = e.target;
            btn.disabled = true;
            try {
                const tagIds = [...document.querySelectorAll('#tagEditor input[name="tags[]"]:checked')].map(c => c.value);
                const response = await fetch(`/novels/${btn.dataset.id}/tags`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({ tags: tagIds }),
                });
                const data = await response.json();
                if (data.success) {
                    renderTags(data.tags);
                    showEditor(false);
                    Novarr.showToast('Tags saved.', 'success');
                } else {
                    Novarr.showToast('Failed to save tags.', 'danger');
                }
            } catch (err) {
                Novarr.showToast('Error: ' + err.message, 'danger');
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ---- Remove duplicate chapters ----
    const removeDupes = document.getElementById('removeDupes');
    if (removeDupes) {
        removeDupes.addEventListener('click', async () => {
            const ok = await Novarr.confirmDialog(
                'Remove duplicate chapters, keeping the best copy of each?',
                { title: 'Remove duplicates', confirmText: 'Remove' }
            );
            if (!ok) return;
            removeDupes.disabled = true;
            try {
                const response = await fetch(`/novels/${removeDupes.dataset.id}/remove-duplicates`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                });
                const data = await response.json();
                if (data.success) {
                    // Chapters that only share a number (split chapters, unnumbered notes) stay.
                    const kept = data.left ? ` ${data.left} more share a number but are different chapters, and were kept.` : '';
                    Novarr.showToast(`Removed ${data.removed} duplicate chapter(s).${kept}`, 'success');
                    Novarr.softRefresh(1000);
                } else {
                    removeDupes.disabled = false;
                    Novarr.showToast('Failed to remove duplicates.', 'danger');
                }
            } catch (err) {
                removeDupes.disabled = false;
                Novarr.showToast('Error: ' + err.message, 'danger');
            }
        });
    }

    // ---- Download for offline (PWA), with range options ----
    function initOfflineBtn() {
        const wrap = document.getElementById('offlineControls');
        if (!wrap || !window.Novarr?.downloadNovel) return;

        const id = parseInt(wrap.dataset.id, 10);
        const btn = document.getElementById('offlineBtn');
        const removeBtn = document.getElementById('offlineRemove');
        const label = btn.querySelector('.offline-btn-label');
        const count = btn.querySelector('.offline-btn-count');

        // Fill the option counts from the page's stats.
        wrap.querySelectorAll('.offl-total').forEach(e => e.textContent = wrap.dataset.total || '0');
        wrap.querySelectorAll('.offl-unread').forEach(e => e.textContent = wrap.dataset.unread || '0');

        async function reflect() {
            const rec = await Novarr.getNovel(id);
            label.textContent = 'Download for offline';
            count.textContent = rec ? `${rec.chapterCount} offline` : '';
            count.classList.toggle('d-none', !rec);
            btn.title = rec ? `${rec.chapterCount} chapters saved on this device` : 'Save for offline or export';
            removeBtn.classList.toggle('d-none', !rec);
        }
        reflect();

        function closeMenu() {
            window.bootstrap?.Dropdown.getOrCreateInstance(btn).hide();
        }

        async function run(opts) {
            closeMenu();
            btn.disabled = true;
            btn.classList.add('disabled');
            try {
                const r = await Novarr.downloadNovel(id, opts, (done, total) => {
                    label.textContent = `Saving ${done}/${total}…`;
                });
                Novarr.showToast(r.notice.text, r.notice.type);
            } catch (err) {
                Novarr.showToast('Download failed: ' + err.message, 'danger');
            } finally {
                btn.disabled = false;
                btn.classList.remove('disabled');
                reflect();
            }
        }

        wrap.querySelectorAll('[data-scope]').forEach(el => el.addEventListener('click', () => {
            const scope = el.dataset.scope;
            if (scope === 'range') {
                const from = document.getElementById('offlFrom').value.trim();
                const to = document.getElementById('offlTo').value.trim();
                if (!from && !to) {
                    Novarr.showToast('Enter a “from” and/or “to” chapter number.', 'warning');
                    return;
                }
                run({ scope: 'range', from, to });
            } else if (scope === 'unread-next') {
                run({ scope: 'unread-next', limit: parseInt(el.dataset.limit, 10) || 100 });
            } else {
                run({ scope });
            }
        }));

        removeBtn.addEventListener('click', async () => {
            closeMenu();
            const rec = await Novarr.getNovel(id);
            const n = rec?.chapterCount;
            const ok = await Novarr.confirmDialog(
                `Remove the offline copy${n ? ` of ${n.toLocaleString()} ${n === 1 ? 'chapter' : 'chapters'}` : ''} from this device? You can download it again later.`,
                { title: 'Remove offline copy?', confirmText: 'Remove', danger: true }
            );
            if (!ok) return;
            removeBtn.disabled = true;
            try {
                await Novarr.removeNovel(id);
                Novarr.showToast('Removed offline copy.', 'info');
            } catch (err) {
                Novarr.showToast('Error: ' + err.message, 'danger');
            } finally {
                removeBtn.disabled = false;
                reflect();
            }
        });
    }

    // window.Novarr is set by the deferred app.js module, which runs after this
    // inline script on a hard load but is already present on Turbo visits.
    if (window.Novarr?.downloadNovel) initOfflineBtn();
    else window.addEventListener('load', initOfflineBtn, { once: true });

    // A build just finished: the menu's download item appears, dated today.
    function showEpubDownload() {
        const item = document.getElementById('epubDownloadItem');
        if (!item) return;
        item.classList.remove('d-none');
        const suffix = item.querySelector('.item-suffix');
        if (suffix) suffix.textContent = new Date().toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
        item.querySelector('a')?.setAttribute('title', 'Built just now');
    }

    async function runCommand(btn) {
        if (btn.disabled) return;

        const command = btn.dataset.command;
        const novelId = btn.dataset.novel;
        const outputText = document.getElementById('cmdOutputText');

        setButtonState(btn, 'running');
        document.getElementById('cmdOutput').classList.remove('d-none');
        outputText.textContent = `> ${command} --novel=${novelId}\nRunning...`;

        // Commands that change the chapter list or stats shown on this page —
        // reload after they finish so the page reflects the new data.
        const reloadAfter = ['toc', 'chapter', 'metadata', 'normalize_labels', 'fix_chapters', 'clean_content', 'chapter_cleaner'];

        try {
            const result = await Novarr.executeCommand({ command, novel_id: novelId });
            setButtonState(btn, result.success ? 'done' : 'fail');
            outputText.textContent = `> ${command} --novel=${novelId}\n${result.output || result.error || 'Done'}`;
            outputText.scrollTop = outputText.scrollHeight;

            if (result.success && command === 'epub') showEpubDownload();
            if (result.success && reloadAfter.includes(command)) {
                Novarr.showToast('Done — refreshing…', 'success');
                Novarr.softRefresh(1200);
            }
        } catch (err) {
            setButtonState(btn, 'fail');
            outputText.textContent = `> ${command}\nError: ${err.message}`;
            Novarr.showToast(err.message, 'danger');
        }
    }

    // State is carried by a modifier class (styled in _views.scss) rather than
    // by rewriting className, so the button keeps its size and layout classes.
    function setButtonState(btn, state) {
        const show = cls => btn.querySelector(cls)?.classList.remove('d-none');
        const hide = cls => btn.querySelector(cls)?.classList.add('d-none');

        ['.cmd-label', '.cmd-spinner', '.cmd-done', '.cmd-fail'].forEach(hide);
        btn.classList.remove('cmd-state-done', 'cmd-state-fail');

        if (state === 'running') {
            show('.cmd-spinner');
            btn.disabled = true;
            return;
        }

        btn.disabled = false;
        show(state === 'done' ? '.cmd-done' : '.cmd-fail');
        btn.classList.add(state === 'done' ? 'cmd-state-done' : 'cmd-state-fail');

        setTimeout(() => {
            ['.cmd-done', '.cmd-fail'].forEach(hide);
            show('.cmd-label');
            btn.classList.remove('cmd-state-done', 'cmd-state-fail');
        }, 4000);
    }

    // ---- Reader accounts: check for new chapters / build the ePub ----
    // Through the API (the web session signs these calls in), polled until
    // the background job settles. The admin uses the commands above.
    const readerActions = {
        check: { url: (id) => `/api/v1/novels/${id}/check`, key: 'check', busy: ['running'], ok: ['done'] },
        epub: { url: (id) => `/api/v1/novels/${id}/epub`, key: 'epub', busy: ['building'], ok: ['ready'] },
        send: { url: (id) => `/api/v1/novels/${id}/send`, key: 'send', busy: ['queued', 'sending'], ok: ['sent'] },
    };
    document.querySelectorAll('button.reader-action-btn').forEach(btn => {
        btn.addEventListener('click', () => runReaderAction(btn));
    });

    async function runReaderAction(btn) {
        const action = readerActions[btn.dataset.readerAction];
        if (!action || btn.disabled) return;
        const url = action.url(btn.dataset.novel);
        const headers = {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        };
        setButtonState(btn, 'running');
        try {
            let res = await fetch(url, { method: 'POST', headers });
            let data = await res.json().catch(() => ({}));
            if (!res.ok && data.code === 'no_address' && data.account_url) {
                setButtonState(btn, 'fail');
                Novarr.showToast(data.message, 'warning');
                setTimeout(() => { window.location.href = data.account_url; }, 1500);
                return;
            }
            if (!res.ok) throw new Error(data.message || `Could not start (${res.status}).`);
            let state = data[action.key] || {};
            const deadline = Date.now() + 30 * 60 * 1000;
            while (action.busy.includes(state.status) && Date.now() < deadline) {
                await new Promise(r => setTimeout(r, 3000));
                res = await fetch(url, { headers });
                data = await res.json().catch(() => ({}));
                if (!res.ok) throw new Error(data.message || `Could not check (${res.status}).`);
                state = data[action.key] || {};
            }
            const ok = action.ok.includes(state.status);
            setButtonState(btn, ok ? 'done' : 'fail');
            if (ok) {
                Novarr.showToast(state.message || (action.key === 'epub' ? 'The ePub is ready to download.' : 'Checked for new chapters.'), 'success');
                if (action.key === 'check') Novarr.softRefresh(1200);
                if (action.key === 'epub') showEpubDownload();
            } else {
                Novarr.showToast(state.message || 'That did not work. Try again later.', 'danger');
            }
        } catch (err) {
            setButtonState(btn, 'fail');
            Novarr.showToast(err.message, 'danger');
        }
    }
})();
</script>
@endpush
