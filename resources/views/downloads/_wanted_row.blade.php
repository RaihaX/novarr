{{-- One row of the Downloads page's wanted list (downloads/index.blade.php). --}}
@php $busy = $row->busyGrab(); $unreleased = $row->novel_request_id && $row->request?->isUnreleased(); @endphp
<li class="ab-row" data-wanted-id="{{ $row->id }}">
    <div class="ab-row-body">
        <span class="ab-row-title">{{ $row->title() }}</span>
        <span class="ab-row-meta">
            {{ \App\Downloads\Downloads::kindLabel($row->kind) }}{{ $row->author() ? ' · ' . $row->author() : '' }}
            @if($row->requester) · asked for by {{ $row->requester->name }}@endif
            · {{ $row->last_searched_at ? 'searched ' . $row->last_searched_at->diffForHumans() : 'not searched yet' }}
            @if($row->monitored && $unreleased) · <span class="wanted-held">Held until {{ $row->request->release_date->format('j M Y') }} (not out yet)</span>
            @elseif($row->monitored && $row->next_search_at) · next {{ $row->next_search_at->diffForHumans() }}@endif
            @if($row->last_error) · <span class="dl-status-failed">{{ $row->last_error }}</span>@endif
        </span>
    </div>
    {{-- A badge only when the state is not plain wanted (the tab says that already). --}}
    @if(!$row->monitored || $busy || $row->needs_choice)
    <span class="chip-mono {{ $busy ? 'chip-mono-success' : ($row->needs_choice ? 'chip-mono-danger' : 'chip-mono-pending') }}">
        @if(!$row->monitored) Unmonitored
        @elseif($busy) {{ \App\Downloads\Downloads::statusLine($busy) }}
        @else Needs your choice: {{ $row->results_count }} {{ \Illuminate\Support\Str::plural('result', $row->results_count) }}
        @endif
    </span>
    @endif
    <div class="ab-row-actions">
        {{-- Not out yet (Coming soon): nothing to search for before its day (the server refuses it too). --}}
        @unless($unreleased)
        <form method="POST" action="{{ route('downloads.wanted.search', $row->id) }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-primary">Search now</button>
        </form>
        {{-- "Choose": the results listed to pick from (chooseUrl() runs the search as the page opens); "Search now" takes the best match by itself. --}}
        @if($row->chooseUrl())<a href="{{ $row->chooseUrl() }}" class="btn btn-sm btn-secondary">Choose<span class="visually-hidden">: {{ $row->title() }}</span></a>@endif
        @endunless
        <form method="POST" action="{{ route($row->monitored ? 'downloads.wanted.unmonitor' : 'downloads.wanted.monitor', $row->id) }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-ghost">{{ $row->monitored ? 'Unmonitor' : 'Monitor' }}</button>
        </form>
    </div>
</li>
