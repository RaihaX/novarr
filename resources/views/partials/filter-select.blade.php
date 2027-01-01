{{-- One single-choice filter of a Filters sheet as a select, for a list too
     long for pills.
     @param string             $name     the query parameter
     @param string             $legend
     @param string             $all      the "no filter" option's words
     @param array<string, int> $options  value => how many items have it
     @param ?string            $active   the chosen value, null for none --}}
<div class="lib-filter-group">
    <label class="lib-filter-legend" for="libFilter-{{ $name }}">{{ $legend }}</label>
    <select name="{{ $name }}" id="libFilter-{{ $name }}" class="form-select">
        <option value="">{{ $all }}</option>
        @foreach($options as $value => $count)
            <option value="{{ $value }}" @selected((string) $value === (string) $active)>{{ $value }} ({{ number_format($count) }})</option>
        @endforeach
    </select>
</div>
