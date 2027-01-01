{{-- One single-choice filter of a Filters sheet as a row of pills, "All"
     (no filter) first, like the Library's "Show".
     @param string                $name     the query parameter
     @param string                $legend
     @param array<string, string> $choices  value => label
     @param ?string               $active   the chosen value, null for All --}}
<fieldset class="lib-filter-group">
    <legend class="lib-filter-legend">{{ $legend }}</legend>
    <div class="lib-filter-pills">
        @foreach(['' => 'All'] + $choices as $value => $label)
            <input type="radio" class="btn-check" name="{{ $name }}" value="{{ $value }}" id="libFilter-{{ $name }}-{{ $value === '' ? 'all' : $value }}" @checked((string) $active === (string) $value)>
            <label class="lib-chip" for="libFilter-{{ $name }}-{{ $value === '' ? 'all' : $value }}">{{ $label }}</label>
        @endforeach
    </div>
</fieldset>
