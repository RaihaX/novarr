{{-- Inboxes Novarr cannot read (App\Services\InboxHealth::problems(), from
     the cache inboxes:check fills): one warning each. Admin only, as it
     names server paths. Expects $inbox_problems (a list; empty = nothing). --}}
@can('admin')
    @foreach($inbox_problems ?? [] as $problem)
        <div class="alert alert-warning mb-4 inbox-warning" role="status">
            @if($problem['hanging'])
                The {{ $problem['label'] }} (<code>{{ $problem['path'] }}</code>) has not answered since
                {{ $problem['since']?->format('j M Y, H:i') ?? 'the last check' }}: the network share may be down.
                Finished downloads are not imported until it is back.
            @else
                Novarr cannot read the {{ $problem['label'] }} (<code>{{ $problem['path'] }}</code>): {{ $problem['reason'] }}.
                Finished downloads are not imported until it is back.
                {{ \App\Services\InboxHealth::advice($problem['reason']) }}
                @if($problem['since'])
                    Unreadable since {{ $problem['since']->format('j M Y, H:i') }}.
                @endif
            @endif
        </div>
    @endforeach
@endcan
