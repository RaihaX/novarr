{{--
    A comic series' Comic Vine run, under its title (App\Comics\ComicIdentity):

      identified / chosen  "Marvel · 1985 · 3 issues · Comic Vine ↗" (+ Change: the picker)
      ambiguous            the picker, "Which “Dune” is this?" (owner)
      otherwise            "Not identified yet" + Identify (owner)

    @include('comics._identity', ['novel' => $data, 'isAdmin' => bool])
--}}
@php
    $idState = \App\Comics\ComicIdentity::state($novel);
    $idLine = \App\Comics\ComicIdentity::line($novel);
    $idCandidates = (array) ($novel->comicvine_candidates ?? []);
    $idKnown = in_array($idState, [\App\Comics\ComicIdentity::IDENTIFIED, \App\Comics\ComicIdentity::CHOSEN], true);
@endphp
<div class="nv-comic-id" id="comicIdentity" data-state="{{ $idState }}">
    @if($idKnown)
        <p class="nv-comic-id-line" id="comicIdentityLine">
            @foreach($idLine['parts'] as $i => $part)
                @if($i > 0)<span class="nv-sep" aria-hidden="true">·</span>@endif
                <span>{{ $part }}@if($i === count($idLine['parts']) - 1 && $idLine['note']) ({{ $idLine['note'] }})@endif</span>
            @endforeach
            @if($idLine['url'])
                @if($idLine['parts'] !== [])<span class="nv-sep" aria-hidden="true">·</span>@endif
                <a href="{{ $idLine['url'] }}" class="nv-meta-link" target="_blank" rel="noopener noreferrer">Comic Vine ↗<span class="visually-hidden"> (opens in a new tab)</span></a>
            @endif
        </p>
        @if($isAdmin)
            <details class="nv-comic-id-change" id="comicIdentityChange">
                <summary class="nv-link-btn">Change</summary>
                @include('comics._identity_picker', ['novel' => $novel, 'candidates' => $idCandidates, 'heading' => 'Which “' . $novel->name . '” is this?'])
            </details>
        @endif
    @elseif($idState === \App\Comics\ComicIdentity::AMBIGUOUS && $isAdmin)
        @include('comics._identity_picker', ['novel' => $novel, 'candidates' => $idCandidates, 'heading' => 'Which “' . $novel->name . '” is this?'])
    @elseif($isAdmin)
        <p class="nv-comic-id-line is-quiet" id="comicIdentityLine">
            <span>{{ match ($idState) {
                \App\Comics\ComicIdentity::NONE => 'Not on Comic Vine under this name',
                \App\Comics\ComicIdentity::REJECTED => 'Not identified: none of Comic Vine’s series',
                default => 'Not identified yet',
            } }}</span>
            <form method="POST" action="{{ route('comics.lookup', $novel->id) }}" class="d-inline">
                @csrf
                <button type="submit" class="nv-link-btn" id="comicIdentifyBtn">Identify</button>
            </form>
        </p>
        @if($idState === \App\Comics\ComicIdentity::REJECTED && $idCandidates !== [])
            <details class="nv-comic-id-change">
                <summary class="nv-link-btn">Choose after all</summary>
                @include('comics._identity_picker', ['novel' => $novel, 'candidates' => $idCandidates, 'heading' => 'Which “' . $novel->name . '” is this?'])
            </details>
        @endif
    @endif
</div>
