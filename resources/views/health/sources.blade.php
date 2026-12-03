@extends('layouts.app')

@section('title', 'Sources · Health')
@section('breadcrumb')
    @include('partials.breadcrumb', ['trail' => [['System'], ['Health', route('health.index')], ['Sources']]])
@endsection

@section('content')
@php
    $tone = fn (?float $rate) => $rate === null ? 'tone-muted'
        : ($rate < $thresholds['failing_below'] ? 'tone-danger' : ($rate < $thresholds['degraded_below'] ? 'tone-warning' : 'tone-success'));
    $pct = fn (?float $rate) => $rate === null ? '—' : (int) floor($rate * 100) . '%';
    $counts = collect($sources)->countBy('state');
    // Those that need the owner first, the rest folded into one group (SourceHealth::overview() sorts them so).
    [$attention, $rest] = collect($sources)->partition(fn ($row) => in_array($row['state'], \App\Services\SourceHealth::NEEDS_ATTENTION, true));
    $healthyCount = $rest->where('state', \App\Services\SourceHealth::HEALTHY)->count();
    $idleCount = $rest->count() - $healthyCount;
@endphp
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <h1 class="page-title mb-0">Sources</h1>
    <a href="{{ route('health.index') }}" class="btn btn-secondary">Back to Health</a>
</div>

<p class="text-muted mb-4">
    How often each site answered over the last 24 hours and 7 days: chapter downloads, chapter lists and searches.
    A source is <strong>Failing</strong> with at least {{ $thresholds['min_attempts'] }} attempts of one kind in 24 hours and under
    {{ (int) round($thresholds['failing_below'] * 100) }}% of them ok, <strong>Degraded</strong> under {{ (int) round($thresholds['degraded_below'] * 100) }}%.
    A source is <strong>Rate limited</strong> when its latest failure was a rate limit or rate limits are most of its failures: that is Novarr's pace,
    not a broken site, and never Failing by itself. <strong>Paused</strong>: Novarr is backing off from it for a while (a Cloudflare challenge or failed fetches in a row). The owner is told when a source starts failing.
</p>

<div class="card mb-4" id="sourceHealth">
    <div class="panel-head">
        <h2 class="panel-title">
            Sources
            @if(($counts[\App\Services\SourceHealth::FAILING] ?? 0) > 0)
                <span class="count-chip is-danger">{{ $counts[\App\Services\SourceHealth::FAILING] }} failing</span>
            @endif
            @if(($counts[\App\Services\SourceHealth::RATE_LIMITED] ?? 0) > 0)
                <span class="count-chip is-warning">{{ $counts[\App\Services\SourceHealth::RATE_LIMITED] }} rate limited</span>
            @endif
            @if(($counts[\App\Services\SourceHealth::PAUSED] ?? 0) > 0)
                <span class="count-chip">{{ $counts[\App\Services\SourceHealth::PAUSED] }} paused</span>
            @endif
            @if(($counts[\App\Services\SourceHealth::DEGRADED] ?? 0) > 0)
                <span class="count-chip is-warning">{{ $counts[\App\Services\SourceHealth::DEGRADED] }} degraded</span>
            @endif
            <span class="count-chip">{{ count($sources) }}</span>
        </h2>
    </div>
    @if(count($sources))
        {{-- A grid on a wide screen; on a phone one line per source that opens to its details (resources/js/source-health.js). --}}
        <div class="src-list" data-src-list>
            <div class="src-row src-headrow" aria-hidden="true">
                <span>Source</span><span>State</span>
                @foreach(\App\Services\SourceHealth::KIND_LABELS as $kindLabel)<span>{{ $kindLabel }}</span>@endforeach
                <span>7 days</span><span>Last success</span>
            </div>
            @if($attention->isNotEmpty())
                <ul class="src-items" id="sourcesAttention" aria-label="Sources that need attention">
                    @foreach($attention as $row)
                        @include('health._source_row', ['row' => $row, 'tone' => $tone, 'pct' => $pct])
                    @endforeach
                </ul>
            @endif
            @if($rest->isNotEmpty())
                {{-- Open on a wide screen; source-health.js closes it on a phone. --}}
                <details class="src-group" id="sourcesFolded" open data-src-fold>
                    <summary class="src-group-sum">
                        {{ $healthyCount }} healthy {{ \Illuminate\Support\Str::plural('source', $healthyCount) }}{{ $idleCount > 0 ? ", {$idleCount} with no recent activity" : '' }}
                    </summary>
                    <ul class="src-items">
                        @foreach($rest as $row)
                            @include('health._source_row', ['row' => $row, 'tone' => $tone, 'pct' => $pct])
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>
    @else
        <div class="card-body">
            <p class="text-muted mb-0">No sources yet — calls are counted from the next download, chapter-list check or search.</p>
        </div>
    @endif
</div>
@endsection
