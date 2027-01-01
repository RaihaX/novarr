{{-- The filters that are on, each removable; one line that scrolls sideways.
     @param list<array{0: string, 1: string, 2: string}> $chips  filter key, label, the URL without it
     The status chip ("filter") is phone-only: from 768px the status chips
     have their own row, which already shows it. --}}
@php $wide = array_filter($chips, fn(array $chip) => $chip[0] !== 'filter'); @endphp
<div class="lib-active {{ $wide ? '' : 'lib-only-phone' }}" role="group" aria-label="Filters that are on" data-scroll-strip>
    @foreach($chips as [$fKey, $fLabel, $fUrl])
        <a href="{{ $fUrl }}" class="lib-active-chip {{ $fKey === 'filter' ? 'lib-only-phone' : '' }}" data-active-filter="{{ $fKey }}" aria-label="Remove filter: {{ $fLabel }}">
            <span>{{ $fLabel }}</span><x-icon name="x" :size="14" />
        </a>
    @endforeach
</div>
