{{-- The Genre filter of a Filters sheet (the Library's and Audiobooks'):
     several may be chosen, and an item must have them all. Only genres some
     item has are listed, with their counts.
     @param array<string, int> $genreCounts   genre name => how many have it
     @param list<string>       $activeGenres  the chosen ones
     The list and its type-to-filter box are the tag filter's
     (resources/js/tagpicker.js). --}}
<fieldset class="lib-filter-group lib-genre-filter lib-tag-filter" data-tag-filter>
    <legend class="lib-filter-legend">Genre</legend>
    @if(count($genreCounts) > 8)
        <input type="search" class="form-control tag-picker-search" placeholder="Filter genres…" aria-label="Filter the genres">
    @endif
    <div class="tag-picker-options lib-tag-options">
        @foreach($genreCounts as $genre => $count)
            <label class="tag-picker-option">
                <input type="checkbox" class="form-check-input" name="genre[]" value="{{ $genre }}" @checked(in_array($genre, $activeGenres, true))>
                <span>{{ $genre }} ({{ number_format($count) }})</span>
            </label>
        @endforeach
    </div>
</fieldset>
