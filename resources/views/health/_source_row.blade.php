{{-- Health → Sources: one source (App\Services\SourceHealth::overview() row).
     A grid row on a wide screen; on a phone its name and state, which open
     to the rest (resources/js/source-health.js). The last error has a line
     of its own, as wide as the row. --}}
@php
    $chip = [
        \App\Services\SourceHealth::FAILING => 'failed',
        \App\Services\SourceHealth::RATE_LIMITED => 'attention',
        \App\Services\SourceHealth::PAUSED => 'paused',
        \App\Services\SourceHealth::DEGRADED => 'attention',
        \App\Services\SourceHealth::HEALTHY => 'downloaded',
        \App\Services\SourceHealth::IDLE => 'paused',
    ];
    $max = max(1, collect($row['daily'])->max(fn ($d) => $d['ok'] + $d['failed']));
    $bodyId = 'srcBody-' . substr(md5($row['key']), 0, 10);
@endphp
<li class="src-row" data-source="{{ $row['key'] }}" data-state="{{ $row['state'] }}" data-status="{{ $row['status'] }}">
    <div class="src-head">
        <div class="src-name">
            <strong>{{ $row['name'] }}</strong>
            <span class="src-meta mono-muted">
                {{ $row['host'] !== '' ? $row['host'] : $row['key'] }} · {{ $row['medium'] }} · {{ number_format($row['series']) }} {{ \Illuminate\Support\Str::plural('series', $row['series']) }}
            </span>
        </div>
        <div class="src-state">
            <x-status :state="$chip[$row['state']] ?? 'paused'">{{ $row['state_label'] }}</x-status>
            @if($row['cooling_until'] instanceof \Carbon\Carbon)
                <span class="src-meta">until {{ $row['cooling_until']->format('H:i') }}</span>
            @elseif($row['cooling_until'])
                <span class="src-meta">for now</span>
            @elseif($row['low_volume'])
                <span class="src-meta">few attempts</span>
            @endif
        </div>
        <button type="button" class="src-toggle" aria-expanded="false" aria-controls="{{ $bodyId }}" data-src-toggle hidden>
            <span class="visually-hidden">Details of {{ $row['name'] }}</span>
        </button>
    </div>
    <div class="src-body" id="{{ $bodyId }}">
        @foreach(\App\Services\SourceHealth::KINDS as $kind)
            @php $k = $row['kinds'][$kind]; @endphp
            <div class="src-cell src-rate">
                <span class="src-label">{{ \App\Services\SourceHealth::KIND_LABELS[$kind] }}</span>
                <span class="src-value">
                    @if($k['week']['attempts'] === 0)
                        <span class="mono-muted">—</span>
                    @else
                        <span class="mono-figure {{ $tone($k['day']['rate']) }}" title="Last 24 hours: {{ $k['day']['ok'] }} ok of {{ $k['day']['attempts'] }}">{{ $pct($k['day']['rate']) }}</span>
                        <span class="mono-muted">of {{ number_format($k['day']['attempts']) }}</span>
                        <small class="mono-muted" title="Last 7 days: {{ $k['week']['ok'] }} ok of {{ $k['week']['attempts'] }}">7d {{ $pct($k['week']['rate']) }} of {{ number_format($k['week']['attempts']) }}</small>
                    @endif
                </span>
            </div>
        @endforeach
        <div class="src-cell">
            <span class="src-label">7 days</span>
            <span class="src-value">
                <span class="src-spark" role="img" aria-label="Calls per day over 7 days: {{ collect($row['daily'])->map(fn ($d) => \Carbon\Carbon::parse($d['day'])->format('D') . ' ' . $d['ok'] . ' ok, ' . $d['failed'] . ' failed')->implode('; ') }}">
                    @foreach($row['daily'] as $d)
                        <span class="src-spark-day" title="{{ \Carbon\Carbon::parse($d['day'])->format('D j M') }}: {{ $d['ok'] }} ok, {{ $d['failed'] }} failed">
                            @if($d['ok'] > 0)<span class="bar-success" style="height: {{ round(100 * $d['ok'] / $max, 1) }}%"></span>@endif
                            @if($d['failed'] > 0)<span class="bar-danger" style="height: {{ round(100 * $d['failed'] / $max, 1) }}%"></span>@endif
                        </span>
                    @endforeach
                </span>
            </span>
        </div>
        <div class="src-cell">
            <span class="src-label">Last success</span>
            <span class="src-value mono-muted">
                @if($row['last_ok_at'])
                    <time datetime="{{ $row['last_ok_at']->toIso8601String() }}" title="{{ $row['last_ok_at']->format('Y-m-d H:i') }}">{{ $row['last_ok_at']->diffForHumans() }}</time>
                @else
                    never recorded
                @endif
            </span>
        </div>
        @if($row['last_error'] || $row['top_reason'])
            <div class="src-extra">
                @if($row['last_error'])
                    <p class="src-error">
                        <span class="src-error-head">Last error, {{ strtolower(\App\Services\SourceHealth::KIND_LABELS[$row['last_error']['kind']] ?? $row['last_error']['kind']) }},
                            <time datetime="{{ $row['last_error']['at']->toIso8601String() }}" title="{{ $row['last_error']['at']->format('Y-m-d H:i') }}">{{ $row['last_error']['at']->diffForHumans() }}</time>:</span>
                        {{ $row['last_error']['message'] ?? \App\Services\SourceHealth::reasonLabel($row['last_error']['reason']) }}
                    </p>
                @endif
                @if($row['top_reason'])
                    <p class="src-reason">Most failures this week: {{ $row['top_reason']['label'] }} <span class="mono-muted">×{{ number_format($row['top_reason']['count']) }}</span></p>
                @endif
            </div>
        @endif
    </div>
</li>
