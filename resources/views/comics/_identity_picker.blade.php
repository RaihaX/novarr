{{--
    "Which “Dune” is this?" (owner): Comic Vine's series of the name as
    cards (cover, name, publisher, start year, issues, people, why it fits or
    not, a link to Comic Vine) with "This one"; "None of these"; and a pasted
    Comic Vine series link. App\Http\Controllers\ComicController.

    @include('comics._identity_picker', ['novel' => Novel, 'candidates' => list, 'heading' => string])
--}}
<section class="nv-comic-pick" aria-labelledby="comicPickTitle{{ $novel->id }}" id="comicPicker">
    <h2 class="nv-comic-pick-title" id="comicPickTitle{{ $novel->id }}">{{ $heading }}</h2>
    @if($candidates !== [])
        <p class="form-text mb-2">Comic Vine has {{ count($candidates) }} {{ Str::plural('series', count($candidates)) }} of this name. Choose the one this is: its publisher, start year and issue count are then shown here and used to check downloads and uploads.</p>
        <ul class="ab-list" id="comicCandidates">
            @foreach($candidates as $c)
                @php
                    $cFacts = array_filter([$c['publisher'] ?? null, isset($c['start_year']) ? (string) $c['start_year'] : null, isset($c['issues']) ? $c['issues'] . ' ' . Str::plural('issue', (int) $c['issues']) : null]);
                    $isCurrent = (string) ($c['id'] ?? '') === (string) $novel->comicvine_id;
                @endphp
                <li class="ab-row" data-candidate="{{ $c['id'] }}">
                    <div class="ab-row-cover">@if(!empty($c['cover_url']))<img src="{{ $c['cover_url'] }}" alt="" loading="lazy" referrerpolicy="no-referrer">@endif</div>
                    <div class="ab-row-body">
                        <span class="ab-row-title">{{ $c['name'] }}</span>
                        <span class="ab-row-meta">{{ $cFacts !== [] ? implode(' · ', $cFacts) : 'No details on Comic Vine' }}</span>
                        @if(!empty($c['people']))
                            <span class="ab-row-meta">{{ implode(', ', array_slice((array) $c['people'], 0, 4)) }}</span>
                        @endif
                        @foreach((array) ($c['evidence'] ?? []) as $e)
                            <span class="ab-row-meta nv-comic-why {{ $e['verdict'] === \App\Comics\ComicIdentity::AGREES ? 'is-ok' : 'is-off' }}">{{ $e['verdict'] === \App\Comics\ComicIdentity::AGREES ? '✓' : '✗' }} {{ ucfirst($e['text']) }}</span>
                        @endforeach
                        @if(!empty($c['url']))
                            <a href="{{ $c['url'] }}" class="ab-row-meta nv-meta-link" target="_blank" rel="noopener noreferrer">On Comic Vine ↗<span class="visually-hidden"> (opens in a new tab)</span></a>
                        @endif
                    </div>
                    <div class="ab-row-actions">
                        @if($isCurrent)
                            <span class="ab-row-meta">This one</span>
                        @else
                            <form method="POST" action="{{ route('comics.identity.choose', $novel->id) }}">
                                @csrf
                                <input type="hidden" name="volume_id" value="{{ $c['id'] }}">
                                <button type="submit" class="btn btn-sm btn-primary">This one<span class="visually-hidden">: {{ $c['name'] }}{{ $cFacts !== [] ? ' (' . implode(', ', $cFacts) . ')' : '' }}</span></button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @else
        <p class="form-text mb-2">Comic Vine listed no series of this name when it was asked. Paste its Comic Vine link if you know it.</p>
    @endif
    <div class="nv-comic-pick-tools">
        @if($novel->comicvine_status !== \App\Comics\ComicIdentity::REJECTED)
            <form method="POST" action="{{ route('comics.identity.none', $novel->id) }}">
                @csrf
                <button type="submit" class="btn btn-sm btn-secondary" id="comicNoneBtn">None of these</button>
            </form>
        @endif
        <form method="POST" action="{{ route('comics.identity.link', $novel->id) }}" class="nv-comic-pick-link">
            @csrf
            <label for="comicVineLink{{ $novel->id }}" class="visually-hidden">Comic Vine series link</label>
            <input type="url" name="url" id="comicVineLink{{ $novel->id }}" class="form-control form-control-sm" maxlength="500" required
                   placeholder="https://comicvine.gamespot.com/…/4050-12345/" value="{{ old('url') }}">
            <button type="submit" class="btn btn-sm btn-secondary">Use this link</button>
        </form>
    </div>
</section>
