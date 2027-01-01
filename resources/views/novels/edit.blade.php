@extends('layouts.app')

@php
    // Worded by medium: "Edit web novel", "Edit manga", "Edit book", "Edit comic".
    $mediumNoun = \App\Http\Helpers\LibraryMedium::noun((string) $novel->medium);
    // Only a scraped series (web novel, manga) has a source to read chapters
    // from; only a web novel is looked up on NovelUpdates (a manga's details
    // come from its own source, a book's and a comic's from their files).
    $isScraped = !$novel->isBook() && !$novel->isComic();
    $isWebNovel = $isScraped && !$novel->isManga();
@endphp

@section('title', 'Edit · ' . $novel->name)

@section('content')
<div class="novel-form-column">
    <a href="{{ route('novels.show', $novel->id) }}" class="back-link">
        <x-icon name="chevron-left" :size="14" :stroke="1.5" /> Back to {{ Str::limit($novel->name, 40) }}
    </a>

    <div class="page-head">
        <div class="page-head-titles">
            <span class="page-head-kicker">{{ ucfirst($mediumNoun) }} #{{ $novel->id }}</span>
            <h1 class="page-title mb-0">Edit {{ $mediumNoun }}</h1>
        </div>
        <div class="page-head-actions">
            <a href="{{ route('novels.show', $novel->id) }}" class="btn btn-secondary">View {{ $mediumNoun }}</a>
        </div>
    </div>

    {{-- novalidate: the server's checks show one way on every form (under each field, a summary for several). --}}
    <form method="POST" action="{{ route('novels.update', $novel->id) }}" enctype="multipart/form-data" novalidate>
        @csrf
        @method('PUT')
        <x-form-errors :fields="['name' => 'name', 'author' => 'author', 'no_of_chapters' => 'no_of_chapters', 'group_id' => 'group_id', 'series' => 'series', 'series_index' => 'series_index', 'fiction_override' => 'fiction_override', 'origin' => 'origin', 'origin_language' => 'origin_language', 'description' => 'description', 'translator_url' => 'translator_url', 'novelupdates_url' => 'novelupdates_url', 'chapter_url' => 'chapter_url', 'alternative_url' => 'alternative_url', 'image' => 'image']" />

        <div class="novel-form">
            <div class="novel-form-section">
                <div class="novel-form-section-head">
                    <span class="novel-form-section-title">Identity</span>
                    <span class="novel-form-section-note">Fix titles here, then run Refresh Metadata</span>
                </div>
                <div class="form-grid">
                    <div class="field field-full">
                        <label for="name" class="form-label">Name</label>
                        <input type="text" name="name" id="name" class="form-control @error('name') is-invalid @enderror" value="{{ old('name', $novel->name) }}" required @invalid('name', 'name')>
                        <x-field-error field="name" input="name" />
                        @if($isWebNovel)
                            <div class="form-text">Novarr finds the series on NovelUpdates by this name when it refreshes the details.</div>
                        @endif
                    </div>
                    <div class="field field-half">
                        <label for="author" class="form-label">Author</label>
                        <input type="text" name="author" id="author" class="form-control @error('author') is-invalid @enderror" value="{{ old('author', $novel->author) }}" @invalid('author', 'author')>
                        <x-field-error field="author" input="author" />
                    </div>
                    <div class="field field-quarter">
                        <label for="no_of_chapters" class="form-label">Total chapters</label>
                        <input type="number" name="no_of_chapters" id="no_of_chapters" class="form-control @error('no_of_chapters') is-invalid @enderror" value="{{ old('no_of_chapters', $novel->no_of_chapters) }}" min="0" @invalid('no_of_chapters', 'no_of_chapters')>
                        <x-field-error field="no_of_chapters" input="no_of_chapters" />
                    </div>
                    {{-- The group is the site a series is scraped from: a book or a comic has none to choose. --}}
                    @if($isScraped)
                    <div class="field field-quarter">
                        <label for="group_id" class="form-label">Source site</label>
                        <select name="group_id" id="group_id" class="form-select @error('group_id') is-invalid @enderror" @invalid('group_id', 'group_id')>
                            @foreach($groups as $group)
                                <option value="{{ $group->id }}" @selected(old('group_id', $novel->group_id) == $group->id)>{{ $group->label }}</option>
                            @endforeach
                        </select>
                        <x-field-error field="group_id" input="group_id" />
                    </div>
                    @endif
                    @if($novel->isBook())
                        @php
                            $seriesSetBy = match ($novel->series_source) {
                                'calibre' => 'Set by Calibre',
                                'epub' => "Set by the ePub's own metadata",
                                'inferred' => 'Guessed from the titles of the author\'s books',
                                'title' => 'Taken from the book\'s title',
                                'manual' => (string) $novel->series === '' ? 'Set by you: no series (no guess will add one)' : 'Set by you',
                                default => 'No series',
                            };
                        @endphp
                        <div class="field field-half">
                            <label for="series" class="form-label">Series</label>
                            <input type="text" name="series" id="series" class="form-control @error('series') is-invalid @enderror" maxlength="255" value="{{ old('series', $novel->series) }}" @invalid('series', 'series', 'seriesSetBy')>
                            <x-field-error field="series" input="series" />
                            <div class="form-text" id="seriesSetBy" data-series-source="{{ $novel->series_source }}">{{ $seriesSetBy }}. A change here is yours; clear it for no series.</div>
                        </div>
                        <div class="field field-quarter">
                            <label for="series_index" class="form-label">Number in series</label>
                            <input type="number" name="series_index" id="series_index" class="form-control @error('series_index') is-invalid @enderror" min="0" max="999999" step="any" value="{{ old('series_index', \App\Books\BookSeries::formatIndex($novel->series_index)) }}" @invalid('series_index', 'series_index')>
                            <x-field-error field="series_index" input="series_index" />
                        </div>
                        {{-- Blank hands it back to the tags (App\Support\LibraryGenres). --}}
                        @php $fictionValue = (string) old('fiction_override', $novel->fiction_override === null ? '' : (int) $novel->fiction_override); @endphp
                        <div class="field field-half">
                            <label for="fiction_override" class="form-label">Fiction or non-fiction</label>
                            <select name="fiction_override" id="fiction_override" class="form-select @error('fiction_override') is-invalid @enderror" @invalid('fiction_override', 'fiction_override', 'fictionFromTags')>
                                <option value="" @selected($fictionValue === '')>Work it out from the genres</option>
                                <option value="1" @selected($fictionValue === '1')>Fiction</option>
                                <option value="0" @selected($fictionValue === '0')>Non-fiction</option>
                            </select>
                            <x-field-error field="fiction_override" input="fiction_override" />
                            <div class="form-text" id="fictionFromTags">{{ match ($fictionFromTags) {
                                true => 'Worked out from its genres: fiction.',
                                false => 'Worked out from its genres: non-fiction.',
                                null => 'Its genres do not say which it is.',
                            } }} A choice here is yours; the book's tags stay as they are.</div>
                        </div>
                    @elseif($novel->isComic())
                        {{-- A comic's collection: the same columns as a book's series, set here only. --}}
                        <div class="field field-half">
                            <label for="series" class="form-label">Collection</label>
                            <input type="text" name="series" id="series" class="form-control @error('series') is-invalid @enderror" maxlength="255" value="{{ old('series', $novel->series) }}" @invalid('series', 'series', 'collectionHint')>
                            <x-field-error field="series" input="series" />
                            <div class="form-text" id="collectionHint">Comics of one collection share a tile in the Comics library, in this order. Clear it for no collection.</div>
                        </div>
                        <div class="field field-quarter">
                            <label for="series_index" class="form-label">Order in collection</label>
                            <input type="number" name="series_index" id="series_index" class="form-control @error('series_index') is-invalid @enderror" min="0" max="999999" step="any" value="{{ old('series_index', \App\Books\BookSeries::formatIndex($novel->series_index)) }}" @invalid('series_index', 'series_index')>
                            <x-field-error field="series_index" input="series_index" />
                        </div>
                    @endif
                    @php
                        // Auto unless you set it; a manual value shows as itself.
                        $isMangaForm = $novel->isManga();
                        $manualValue = match (true) {
                            ($novel->origin ?? 'unknown') === 'unknown' => 'unknown',
                            in_array($novel->origin_language, ['ja', 'ko', 'zh'], true) => $novel->origin_language,
                            $novel->origin === 'original' || $novel->origin_language === 'en' => 'en',
                            default => 'translated',
                        };
                        $originValue = old('origin', $novel->origin_source === 'manual' ? $manualValue : 'auto');
                        $originLanguage = old('origin_language', $novel->origin_language ?: 'other');
                        $originLanguages = ['vi' => 'Vietnamese', 'th' => 'Thai', 'id' => 'Indonesian', 'tl' => 'Filipino', 'es' => 'Spanish', 'other' => 'Other'];
                        $originChoices = ['ja' => 'JP', 'ko' => 'KR', 'zh' => 'CN', 'en' => 'EN'];
                        $detected = $novel->origin_source !== 'manual' ? ($novel->originCountryLabel() ?? $novel->originLabel()) : null;
                        $originSetBy = match ($novel->origin_source) {
                            'novelupdates' => 'Set by NovelUpdates' . ($novel->origin_type ? ' (' . $novel->origin_type . ')' : ''),
                            'inferred' => 'Inferred from the author and chapters' . ($novel->origin_confidence ? " ({$novel->origin_confidence} confidence)" : ''),
                            'source' => "Set by the series' source" . ($novel->origin_confidence ? " ({$novel->origin_confidence} confidence)" : ''),
                            'manual' => 'Set by you',
                            default => 'Not detected yet',
                        } . ($detected ? " — {$detected}" : '');
                    @endphp
                    <div class="field field-half">
                        <label for="origin" class="form-label">Origin</label>
                        <select name="origin" id="origin" class="form-select @error('origin') is-invalid @enderror" @invalid('origin', 'origin', 'originSetBy originHelp')>
                            <option value="auto" @selected($originValue === 'auto')>Auto (detect)</option>
                            @foreach($originChoices as $oValue => $oCode)
                                <option value="{{ $oValue }}" @selected($originValue === $oValue || ($oValue === 'en' && $originValue === 'original'))>{{ \App\Novel::originCountryName($oCode, $isMangaForm) }}</option>
                            @endforeach
                            @unless($isMangaForm)
                                <option value="translated" @selected($originValue === 'translated')>Translated (other language)</option>
                            @endunless
                            <option value="unknown" @selected($originValue === 'unknown')>Unknown</option>
                        </select>
                        <x-field-error field="origin" input="origin" />
                        <div class="form-text" id="originSetBy" data-origin-source="{{ $novel->origin_source }}">{{ $originSetBy }}.</div>
                        <div class="form-text" id="originHelp">Any choice but Auto is yours: automatic detection will not change it. Choose Auto to hand it back.</div>
                    </div>
                    {{-- Only "Translated (other language)" needs the language: hidden otherwise (the
                         origin choice then ignores it, so its stored value stays as it is). --}}
                    @unless($isMangaForm)
                    <div class="field field-half" id="originLanguageField" @if($originValue !== 'translated') hidden @endif>
                        <label for="origin_language" class="form-label">Original language</label>
                        <select name="origin_language" id="origin_language" class="form-select @error('origin_language') is-invalid @enderror" @invalid('origin_language', 'origin_language')>
                            @foreach($originLanguages as $code => $label)
                                <option value="{{ $code }}" @selected($originLanguage === $code)>{{ $label }}</option>
                            @endforeach
                        </select>
                        <x-field-error field="origin_language" input="origin_language" />
                    </div>
                    @endunless
                    <div class="field field-full">
                        <label for="description" class="form-label">Synopsis</label>
                        {{-- Stored as HTML, edited as text; left unchanged, the stored HTML is kept (App\Support\SynopsisText). --}}
                        <textarea name="description" id="description" class="form-control @error('description') is-invalid @enderror" rows="8" @invalid('description', 'description', 'descriptionHelp')>{{ old('description', \App\Support\SynopsisText::toPlain($novel->description)) }}</textarea>
                        <x-field-error field="description" input="description" />
                        <div class="form-text" id="descriptionHelp">Leave a blank line between paragraphs.</div>
                    </div>
                </div>
            </div>

            {{-- A book or a comic has no source to scrape: its identity is its file. --}}
            @if($isScraped)
            <div class="novel-form-section">
                <div class="novel-form-section-head">
                    <span class="novel-form-section-title">Sources</span>
                    <span class="novel-form-section-note">Where Novarr reads the chapters from</span>
                </div>
                <div class="form-grid">
                    {{-- A book moved to Novels as a web novel keeps its ePub as its identity. --}}
                    @unless($novel->hasLibraryFile())
                    <div class="field field-full">
                        <label for="translator_url" class="form-label">Source page</label>
                        <input type="url" name="translator_url" id="translator_url" class="form-control @error('translator_url') is-invalid @enderror" value="{{ old('translator_url', $novel->translator_url) }}" @invalid('translator_url', 'translator_url', 'translatorUrlHelp')>
                        <x-field-error field="translator_url" input="translator_url" />
                        <div class="form-text" id="translatorUrlHelp">The page Novarr reads the chapter list from.</div>
                    </div>
                    @endunless
                    @if($isWebNovel)
                    <div class="field field-full">
                        <label for="novelupdates_url" class="form-label">NovelUpdates page <span class="field-hint">optional</span></label>
                        <input type="url" name="novelupdates_url" id="novelupdates_url" class="form-control @error('novelupdates_url') is-invalid @enderror" value="{{ old('novelupdates_url', $novel->novelupdates_url) }}" placeholder="https://www.novelupdates.com/series/…" @invalid('novelupdates_url', 'novelupdates_url')>
                        <x-field-error field="novelupdates_url" input="novelupdates_url" />
                        <div class="form-text">Set this when the series has another name on NovelUpdates. Leave it blank for Novarr to find it, then run Refresh Metadata.</div>
                    </div>
                    <div class="field field-full" id="nuMatch" data-candidates-url="{{ route('novels.metadata_candidates', $novel->id) }}" data-choose-url="{{ route('novels.metadata_choose', $novel->id) }}">
                        @php
                            $nuScore = $novel->novelupdates_match_score;
                            $nuThreshold = \App\Scraping\NovelUpdatesMatcher::threshold();
                        @endphp
                        <label class="form-label">NovelUpdates match</label>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            @if($novel->novelupdates_url)
                                <a href="{{ $novel->novelupdates_url }}" target="_blank" rel="noopener" class="mono">{{ Str::after($novel->novelupdates_url, 'novelupdates.com') }}</a>
                            @else
                                <span class="text-muted">No series matched yet</span>
                            @endif
                            @if($nuScore === null)
                                <x-status state="paused">not checked</x-status>
                            @elseif((float) $nuScore >= $nuThreshold)
                                <span class="badge badge-success">sure match</span>
                            @else
                                <span class="badge badge-warning">unsure match</span>
                            @endif
                            <button type="button" class="btn btn-secondary btn-sm" data-nu-find>Find candidates</button>
                        </div>
                        <div class="form-text">Novarr only takes the series' finished status from NovelUpdates when it is sure this is the right series.</div>
                        <ul class="list-unstyled mt-2 mb-0 d-none" data-nu-list></ul>
                    </div>
                    {{-- chapter_url: kept and saved, but nothing in Novarr reads it now.
                         alternative_url: for the sources set in novarr.alternative_url_group_ids,
                         a chapter is fetched from it followed by the chapter number (chapterSourceUrl()). --}}
                    <div class="field field-half">
                        <label for="chapter_url" class="form-label">Chapter address prefix</label>
                        <input type="url" name="chapter_url" id="chapter_url" class="form-control @error('chapter_url') is-invalid @enderror" value="{{ old('chapter_url', $novel->chapter_url) }}" @invalid('chapter_url', 'chapter_url', 'chapterUrlHelp')>
                        <x-field-error field="chapter_url" input="chapter_url" />
                        <div class="form-text" id="chapterUrlHelp">Kept for your records: Novarr does not use it.</div>
                    </div>
                    <div class="field field-half">
                        <label for="alternative_url" class="form-label">Alternative chapter address</label>
                        <input type="url" name="alternative_url" id="alternative_url" class="form-control @error('alternative_url') is-invalid @enderror" value="{{ old('alternative_url', $novel->alternative_url) }}" @invalid('alternative_url', 'alternative_url', 'alternativeUrlHelp')>
                        <x-field-error field="alternative_url" input="alternative_url" />
                        <div class="form-text" id="alternativeUrlHelp">For a few sites, Novarr fetches each chapter from this address followed by the chapter number.</div>
                    </div>
                    @endif
                </div>
            </div>
            @endif

            <div class="novel-form-section">
                <div class="novel-form-section-head">
                    <span class="novel-form-section-title">Presentation</span>
                    <span class="novel-form-section-note">Tags and cover art</span>
                </div>
                <div class="form-grid">
                    <div class="field field-half">
                        <label class="form-label">Tags</label>
                        @include('partials.tag-picker', ['selectedIds' => $novel->tags->pluck('id')->all()])
                    </div>
                    <div class="field field-half">
                        <label for="image" class="form-label">Replace cover image <span class="field-hint">optional</span></label>
                        <input type="file" name="image" id="image" class="form-control @error('image') is-invalid @enderror" accept="image/*" @invalid('image', 'image')>
                        <x-field-error field="image" input="image" />
                    </div>
                </div>
            </div>

            <div class="novel-form-actions">
                <button type="submit" class="btn btn-primary">Save changes</button>
                <a href="{{ route('novels.show', $novel->id) }}" class="btn btn-secondary">Cancel</a>
                <span class="novel-form-actions-note">ID {{ $novel->id }}</span>
            </div>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
(() => {
    // The original language matters only when Origin is "translated".
    const origin = document.getElementById('origin');
    const languageField = document.getElementById('originLanguageField');
    if (!origin || !languageField) return;
    origin.addEventListener('change', () => { languageField.hidden = origin.value !== 'translated'; });
})();

(() => {
    // NovelUpdates match: list scored search candidates, pick one by hand.
    const box = document.getElementById('nuMatch');
    if (!box) return;

    const list = box.querySelector('[data-nu-list]');
    const findBtn = box.querySelector('[data-nu-find]');

    const row = (c, threshold) => {
        const li = document.createElement('li');
        li.className = 'd-flex flex-wrap align-items-center gap-2 py-1';

        const badge = document.createElement('span');
        badge.className = 'badge ' + (c.score >= threshold ? 'badge-success' : 'badge-muted');
        badge.textContent = c.score.toFixed(3);

        const link = document.createElement('a');
        link.href = c.url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.textContent = c.title || c.url;

        const use = document.createElement('button');
        use.type = 'button';
        use.className = 'btn btn-ghost btn-sm';
        use.textContent = 'Use this';
        use.addEventListener('click', () => choose(c, use));

        li.append(badge, link, use);
        return li;
    };

    async function choose(candidate, btn) {
        const ok = await Novarr.confirmDialog(
            `Use "${candidate.title || candidate.url}" as this series' NovelUpdates page? Metadata will be refreshed from it.`,
            { title: 'Use this match', confirmText: 'Use this' }
        );
        if (!ok) return;

        btn.disabled = true;
        try {
            const { ok: saved, data } = await Novarr.api('POST', box.dataset.chooseUrl, { url: candidate.url });
            if (!saved || !data.success) throw new Error(data.message || 'Could not save the match.');

            Novarr.showToast(data.message, 'success');
            const urlInput = document.getElementById('novelupdates_url');
            // Saved already, so not a typed text the refresh would lose.
            if (urlInput) urlInput.value = urlInput.defaultValue = data.url;
            Novarr.softRefresh(800);
        } catch (err) {
            Novarr.showToast(err.message, 'danger');
            btn.disabled = false;
        }
    }

    findBtn.addEventListener('click', async () => {
        findBtn.disabled = true;
        const label = findBtn.textContent;
        findBtn.textContent = 'Searching…';
        list.replaceChildren();
        try {
            const response = await fetch(box.dataset.candidatesUrl, { headers: { 'Accept': 'application/json' } });
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.message || 'Search failed.');

            if (!data.candidates.length) {
                const li = document.createElement('li');
                li.className = 'text-muted';
                li.textContent = 'No NovelUpdates results for this name — paste the series URL above instead.';
                list.append(li);
            } else {
                data.candidates.forEach(c => list.append(row(c, data.threshold)));
            }
            list.classList.remove('d-none');
        } catch (err) {
            Novarr.showToast(err.message, 'danger');
        } finally {
            findBtn.disabled = false;
            findBtn.textContent = label;
        }
    });
})();
</script>
@endpush
