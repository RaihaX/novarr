@extends('layouts.app')

@section('title', 'Stats')

{{-- Stats 2.0 (App\Services\ReaderStats; the same figures as GET /api/v1/stats).
     Charts are drawn here, server-side: HTML bar charts (stats/_bars) and
     inline SVG for the heatmap and the donut; no chart library. Every chart
     has a text alternative (aria-label or a table). --}}
@use('App\Support\StatsMath')
@php
    $h = $s['headline'];
    $rt = $s['range_totals'];
    $rangeLabel = $range === 365 ? 'the last year' : "the last {$range} days";
    $mediumTone = ['novel' => 'is-novel', 'manga' => 'is-manga', 'book' => 'is-book', 'comic' => 'is-comic', 'audiobook' => 'is-audio'];
    $day = fn(string $date, string $format) => \Carbon\CarbonImmutable::parse($date)->format($format);
    $nothing = $h['chapters_read'] === 0 && $h['listening_seconds'] === 0;
@endphp

@section('content')
<div class="page-toolbar stats-toolbar">
    <div>
        <h1 class="page-title mb-0">Your stats</h1>
        <span class="mono-muted">Reading and listening · {{ $s['timezone'] }}</span>
    </div>
    <nav class="btn-group segmented stats-range" aria-label="Range">
        @foreach([30 => '30 days', 90 => '90 days', 365 => '1 year'] as $value => $text)
            <a href="{{ route('stats.index', ['range' => $value]) }}" class="btn btn-secondary {{ $range === $value ? 'active' : '' }}" @if($range === $value) aria-current="page" @endif>{{ $text }}</a>
        @endforeach
    </nav>
</div>

{{-- Headline tiles. The ranged ones show the selected range's figure big
     and the all-time figure under it; the streaks, which no range changes,
     sit apart after them. --}}
@php
    // "4 h 37 min" with the units in the small unit style.
    $durationValue = fn(int $seconds) => preg_replace('/ (h|min)\b/', '<span class="dash-stat-unit"> $1</span>', e(StatsMath::duration($seconds)));
    $perDay = fn(float $n) => rtrim(rtrim(number_format($n, 1), '0'), '.');
    $finishedParts = fn(array $byMedium) => implode(' · ', array_map(
        fn($m, $n) => number_format($n) . ' ' . \App\Http\Helpers\LibraryMedium::countNoun($m, $n),
        array_keys(array_filter($byMedium)), array_filter($byMedium)
    ));
@endphp
<p class="stats-tiles-head">{{ ucfirst($rangeLabel) }} <span class="text-muted">· all time underneath</span></p>
<div class="stats-tiles mb-3">
    <div class="card dash-stat stats-tile">
        <div class="card-body">
            <div class="dash-stat-value {{ $rt['chapters'] > 0 ? '' : 'text-muted' }}">{{ StatsMath::compact($rt['chapters']) }}</div>
            <div class="dash-stat-label">Chapters read</div>
            <div class="health-detail">{{ StatsMath::compact($h['chapters_read']) }} all time</div>
        </div>
    </div>
    <div class="card dash-stat stats-tile">
        <div class="card-body">
            <div class="dash-stat-value {{ $rt['words'] > 0 ? '' : 'text-muted' }}">{{ StatsMath::compact($rt['words']) }}</div>
            <div class="dash-stat-label">Words read</div>
            <div class="health-detail">{{ StatsMath::compact($h['words_read']) }} all time</div>
        </div>
    </div>
    <div class="card dash-stat stats-tile" title="Time you spent listening. At a faster speed you cover more of the book than this: an hour at 1.5x is an hour and a half of the book.">
        <div class="card-body">
            <div class="dash-stat-value is-duration {{ $rt['listening_seconds'] > 0 ? '' : 'text-muted' }}">{!! $durationValue($rt['listening_seconds']) !!}</div>
            <div class="dash-stat-label">Time listened</div>
            <div class="health-detail">{{ StatsMath::duration($h['listening_seconds']) }} all time</div>
        </div>
    </div>
    <div class="card dash-stat stats-tile">
        <div class="card-body">
            <div class="dash-stat-value {{ $rt['series_finished'] > 0 ? '' : 'text-muted' }}">{{ number_format($rt['series_finished']) }}</div>
            <div class="dash-stat-label">Series &amp; books finished</div>
            @if($rt['series_finished'] > 0)<div class="health-detail">{{ $finishedParts($rt['series_finished_by_medium']) }}</div>@endif
            <div class="health-detail">{{ number_format($h['series_finished']) }} all time</div>
        </div>
    </div>
    <div class="card dash-stat stats-tile">
        <div class="card-body">
            <div class="dash-stat-value {{ $rt['audiobooks_finished'] > 0 ? '' : 'text-muted' }}">{{ number_format($rt['audiobooks_finished']) }}</div>
            <div class="dash-stat-label">Audiobooks finished</div>
            <div class="health-detail">{{ number_format($h['audiobooks_finished']) }} all time</div>
        </div>
    </div>
    <div class="card dash-stat stats-tile">
        <div class="card-body">
            <div class="dash-stat-value {{ $h['chapters_per_day'] > 0 ? '' : 'text-muted' }}">{{ $perDay($h['chapters_per_day']) }}<span class="dash-stat-unit">/day</span></div>
            <div class="dash-stat-label">Chapters a day</div>
            <div class="health-detail">{{ $h['listening_minutes_per_day'] > 0 && $h['listening_minutes_per_day'] < 1 ? 'Under 1 min' : StatsMath::duration((int) round($h['listening_minutes_per_day'] * 60)) }} listening a day · active {{ $rt['active_days'] }} of {{ $rt['days'] }} days</div>
        </div>
    </div>
</div>
<p class="stats-tiles-head">Streaks <span class="text-muted">· every day counts, whatever the range; until 4 am counts for the day before</span></p>
<div class="stats-tiles is-streaks mb-4">
    <div class="card dash-stat stats-tile">
        <div class="card-body">
            <div class="dash-stat-value {{ $h['current_streak'] > 0 ? 'value-amber' : 'text-muted' }}">{{ number_format($h['current_streak']) }}<span class="dash-stat-unit">day{{ $h['current_streak'] === 1 ? '' : 's' }}</span></div>
            <div class="dash-stat-label">Current streak</div>
            <div class="health-detail">{{ $h['active_today'] ? 'Today done' : 'Nothing yet today' }}</div>
        </div>
    </div>
    <div class="card dash-stat stats-tile">
        <div class="card-body">
            <div class="dash-stat-value {{ $h['best_streak'] > 0 ? '' : 'text-muted' }}">{{ number_format($h['best_streak']) }}<span class="dash-stat-unit">day{{ $h['best_streak'] === 1 ? '' : 's' }}</span></div>
            <div class="dash-stat-label">Best streak</div>
            <div class="health-detail">Your longest run</div>
        </div>
    </div>
</div>

{{-- Listening now: started, unfinished audiobooks (up to 3, newest first), shown only when there are some. --}}
@php $listeningNow = $s['listening_now'] ?? []; @endphp
@if($listeningNow !== [])
    <div class="card stats-now mb-4">
        <div class="panel-head">
            <h2 class="panel-title">Listening now</h2>
            <span class="chart-note">Where you are</span>
        </div>
        <ul class="stats-now-list">
            @foreach($listeningNow as $b)
                @php
                    $speed = (float) $b['speed'];
                    $restSeconds = intdiv(max(0, $b['duration_ms'] - $b['position_ms']), 1000);
                @endphp
                <li>
                    <div class="now-head">
                        <a class="now-title" href="{{ route('audiobooks.show', $b['audiobook_id']) }}">{{ $b['title'] }}</a>
                        @if($b['author'])<span class="now-author">{{ $b['author'] }}</span>@endif
                    </div>
                    <div class="now-figure">{{ StatsMath::duration(intdiv($b['position_ms'], 1000)) }} of {{ StatsMath::duration(intdiv($b['duration_ms'], 1000)) }} · {{ $b['percent'] }}%</div>
                    <span class="now-progress" role="progressbar" aria-label="{{ $b['title'] }}: {{ $b['percent'] }}% listened" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $b['percent'] }}"><span style="width: {{ $b['percent'] }}%"></span></span>
                    @if(abs($speed - 1.0) > 0.001 && $restSeconds > 0)
                        <div class="now-note">At {{ rtrim(rtrim(number_format($speed, 2), '0'), '.') }}× the rest takes about {{ StatsMath::duration((int) round($restSeconds / $speed)) }}.</div>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif

@if($nothing)
    <x-empty id="statsEmpty" icon="chart-column" title="No reading yet" class="mb-4">
        Read or listen to something and your stats will show up here.
    </x-empty>
@endif

{{-- Activity heatmap: always the last 12 months (whatever the range), one
     square a day, Monday at the top. On a phone it starts at the latest
     weeks (resources/js/stats-heatmap.js). --}}
@php
    $cells = $s['heatmap']['days'];
    $weeks = array_chunk($cells, 7);
    $cell = 12; $gap = 3; $step = $cell + $gap; $left = 30; $topPad = 18;
    $width = $left + count($weeks) * $step;
    $heightSvg = $topPad + 7 * $step;
    $activeCells = count(array_filter($cells, fn($c) => $c['level'] > 0));
    $busiest = collect($cells)->sortByDesc('minutes')->first();
@endphp
<div class="card mb-4">
    <div class="panel-head">
        <h2 class="panel-title">Activity in the last 12 months</h2>
        <span class="chart-note">{{ $activeCells }} active days · darker = more time</span>
    </div>
    <div class="card-body">
        <div class="stats-heatmap-scroll" data-heatmap-scroll>
            <svg class="stats-heatmap" width="{{ $width }}" height="{{ $heightSvg }}" viewBox="0 0 {{ $width }} {{ $heightSvg }}" role="img"
                 aria-label="Activity heatmap for the last 12 months: {{ $activeCells }} active days{{ $busiest && $busiest['minutes'] > 0 ? ', busiest ' . $day($busiest['date'], 'j M') . ' with about ' . StatsMath::duration($busiest['minutes'] * 60) : '' }}">
                @foreach(['Mon' => 0, 'Wed' => 2, 'Fri' => 4] as $name => $row)
                    <text x="0" y="{{ $topPad + $row * $step + $cell - 2 }}" class="hm-label">{{ $name }}</text>
                @endforeach
                @php $lastMonth = null; @endphp
                @foreach($weeks as $w => $week)
                    @php $month = substr($week[0]['date'], 0, 7); @endphp
                    @if($month !== $lastMonth)
                        @if($w > 0 || (int) substr($week[0]['date'], 8, 2) <= 7)
                            <text x="{{ $left + $w * $step }}" y="11" class="hm-label hm-month">{{ $day($week[0]['date'], 'M') }}</text>
                        @endif
                        @php $lastMonth = $month; @endphp
                    @endif
                    @foreach($week as $d => $c)
                        <rect x="{{ $left + $w * $step }}" y="{{ $topPad + $d * $step }}" width="{{ $cell }}" height="{{ $cell }}" rx="2" class="hm-{{ $c['level'] }}"><title>{{ $day($c['date'], 'D j M Y') }}: {{ $c['chapters'] }} chapter{{ $c['chapters'] === 1 ? '' : 's' }}, ≈{{ StatsMath::duration($c['minutes'] * 60) }}</title></rect>
                    @endforeach
                @endforeach
            </svg>
        </div>
        <div class="hm-legend" aria-hidden="true">Less @for($l = 0; $l <= 4; $l++)<span class="hm-swatch hm-{{ $l }}"></span>@endfor More</div>
    </div>
</div>

{{-- Chapters per day (per week over a year) and listening minutes. --}}
@php
    $useWeeks = $range === 365;
    $series = $useWeeks ? $s['weekly'] : $s['daily'];
    // A year of weeks: a date under every ninth bar collided. Name the month
    // under its first week instead ("Jan", "Feb"…), as the heatmap does; each
    // bar keeps its own date in its hover text. (Labels only: the bars are the same.)
    $monthTick = function (int $i) use ($series, $day): ?string {
        $start = $series[$i]['start'];
        $isFirst = $i === 0 ? (int) substr($start, 8, 2) <= 7 : substr($start, 0, 7) !== substr($series[$i - 1]['start'], 0, 7);

        return $isFirst ? $day($start, 'M') : null;
    };
    $chapterBars = array_map(fn($p, $i) => [
        'label' => $day($useWeeks ? $p['start'] : $p['date'], 'j M'),
        'value' => $p['chapters'],
        'title' => ($useWeeks ? 'Week of ' . $day($p['start'], 'j M') : $day($p['date'], 'D j M')) . ': ' . $p['chapters'] . ' chapters, ≈' . number_format($p['words']) . ' words',
    ] + ($useWeeks ? ['tick' => $monthTick($i)] : []), $series, array_keys($series));
    $listenBars = array_map(fn($p, $i) => [
        'label' => $day($useWeeks ? $p['start'] : $p['date'], 'j M'),
        'value' => (int) round($p['listening_seconds'] / 60),
        'title' => ($useWeeks ? 'Week of ' . $day($p['start'], 'j M') : $day($p['date'], 'D j M')) . ': ' . StatsMath::duration($p['listening_seconds']) . ' listened',
    ] + ($useWeeks ? ['tick' => $monthTick($i)] : []), $series, array_keys($series));
    $every = max(1, (int) ceil(count($series) / 6));
@endphp
<div class="stats-grid mb-4">
    <div class="card">
        <div class="panel-head">
            <h2 class="panel-title">Chapters per {{ $useWeeks ? 'week' : 'day' }}</h2>
            <span class="chart-note">{{ number_format($rt['chapters']) }} chapters · ≈{{ StatsMath::compact($rt['words']) }} words</span>
        </div>
        <div class="card-body">
            @include('stats._bars', ['bars' => $chapterBars, 'label' => "Bar chart of chapters read per " . ($useWeeks ? 'week' : 'day') . " over {$rangeLabel}: {$rt['chapters']} in all", 'tone' => '', 'every' => $every])
        </div>
    </div>
    <div class="card">
        <div class="panel-head">
            <h2 class="panel-title">Listening minutes per {{ $useWeeks ? 'week' : 'day' }}</h2>
            <span class="chart-note">{{ StatsMath::duration($rt['listening_seconds']) }} in {{ $rangeLabel }}</span>
        </div>
        <div class="card-body">
            @include('stats._bars', ['bars' => $listenBars, 'label' => "Bar chart of minutes listened per " . ($useWeeks ? 'week' : 'day') . " over {$rangeLabel}", 'tone' => 'is-listen', 'every' => $every])
        </div>
    </div>
</div>

{{-- By medium (donut) and genres. --}}
@php
    $mediumMinutes = array_column($s['by_medium'], 'minutes', 'medium');
    $arcs = StatsMath::donut($mediumMinutes, 80, 80, 58);
    $genreMax = max(array_column($s['top_genres'], 'minutes') ?: [0]);
@endphp
<div class="stats-grid mb-4">
    <div class="card">
        <div class="panel-head">
            <h2 class="panel-title">By medium</h2>
            <span class="chart-note">Share of time · {{ $rangeLabel }}</span>
        </div>
        <div class="card-body stats-donut-wrap">
            @if($arcs === [])
                <p class="text-muted mb-0">Nothing in {{ $rangeLabel }} yet.</p>
            @else
                <svg class="stats-donut" width="160" height="160" viewBox="0 0 160 160" role="img"
                     aria-label="Donut chart of time by medium: @foreach($s['by_medium'] as $m){{ $m['label'] }} {{ round($m['share'] * 100) }}%@if(!$loop->last), @endif @endforeach">
                    <circle cx="80" cy="80" r="58" class="donut-track"></circle>
                    @foreach($arcs as $arc)
                        <path d="{{ $arc['path'] }}" class="donut-arc {{ $mediumTone[$arc['key']] }}"></path>
                    @endforeach
                    <text x="80" y="78" text-anchor="middle" class="donut-total">{{ StatsMath::duration((int) array_sum($mediumMinutes) * 60) }}</text>
                    <text x="80" y="96" text-anchor="middle" class="donut-caption">total</text>
                </svg>
            @endif
            <ul class="stats-legend">
                @foreach($s['by_medium'] as $m)
                    <li>
                        <span class="legend-dot {{ $mediumTone[$m['medium']] }}" aria-hidden="true"></span>
                        <span class="legend-name">{{ $m['label'] }}</span>
                        <span class="legend-figure">{{ round($m['share'] * 100) }}%</span>
                        <span class="legend-detail">{{ $m['medium'] === 'audiobook' ? StatsMath::duration($m['listening_seconds']) : number_format($m['chapters']) . ' ch' }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
    <div class="card">
        <div class="panel-head">
            <h2 class="panel-title">Top genres</h2>
            <span class="chart-note">By time · {{ $rangeLabel }}</span>
        </div>
        <div class="card-body">
            @if($s['top_genres'] === [])
                <p class="text-muted mb-0">Genres show up once you read tagged series.</p>
            @else
                <ol class="stats-hbars">
                    @foreach($s['top_genres'] as $g)
                        <li>
                            <span class="hbar-name">{{ $g['name'] }}</span>
                            <span class="hbar-track" aria-hidden="true"><span class="hbar-fill" style="width: {{ $genreMax > 0 ? max(2, round($g['minutes'] / $genreMax * 100, 1)) : 0 }}%"></span></span>
                            <span class="hbar-figure">{{ StatsMath::duration($g['minutes'] * 60) }}</span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </div>
</div>

{{-- Top series and audiobooks. --}}
<div class="stats-grid mb-4">
    <div class="card">
        <div class="panel-head">
            <h2 class="panel-title">Most read</h2>
            <span class="chart-note">{{ ucfirst($rangeLabel) }}</span>
        </div>
        @if($s['top_series'] === [])
            <div class="card-body"><p class="text-muted mb-0">No chapters read in {{ $rangeLabel }}.</p></div>
        @else
            <div class="table-responsive">
                <table class="table table-hover align-middle table-responsive-cards stats-rank-table mb-0">
                    <caption class="visually-hidden">Most-read novels in {{ $rangeLabel }}</caption>
                    <thead>
                        <tr>
                            <th>Series</th>
                            <th class="text-end" style="width: 100px;">Chapters</th>
                            <th class="text-end" style="width: 130px;">Last read</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($s['top_series'] as $row)
                            <tr>
                                <td class="cell-primary text-truncate" style="max-width: 260px;">
                                    <span class="legend-dot {{ $mediumTone[$row['medium']] ?? '' }}" title="{{ \App\Services\ReaderStats::MEDIUM_LABELS[$row['medium']] ?? '' }}"></span>
                                    <a href="{{ route('novels.show', $row['id']) }}">{{ $row['name'] }}</a>
                                </td>
                                <td class="text-end" data-label="Chapters"><span class="mono-figure text-amber">{{ number_format($row['chapters']) }}</span></td>
                                <td class="text-end mono-muted" data-label="Last read">{{ $row['last_read_at'] ? \Carbon\Carbon::parse($row['last_read_at'])->diffForHumans() : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
    <div class="card">
        <div class="panel-head">
            <h2 class="panel-title">Most listened</h2>
            <span class="chart-note">{{ ucfirst($rangeLabel) }}</span>
        </div>
        @if($s['top_audiobooks'] === [])
            <div class="card-body"><p class="text-muted mb-0">No listening in {{ $rangeLabel }}.</p></div>
        @else
            <ol class="stats-rank">
                @foreach($s['top_audiobooks'] as $row)
                    <li>
                        <span class="rank-no">{{ $loop->iteration }}</span>
                        <span class="rank-name">{{ $row['title'] }}@if($row['author']) <span class="text-muted">· {{ $row['author'] }}</span>@endif</span>
                        <span class="rank-figure">{{ StatsMath::duration($row['listening_seconds']) }}</span>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</div>

{{-- When: time of day and weekday. --}}
@php
    $hourBars = array_map(fn($x) => ['label' => sprintf('%02d', $x['hour']), 'value' => $x['minutes'], 'title' => sprintf('%02d:00–%02d:59', $x['hour'], $x['hour']) . ": {$x['chapters']} chapters, ≈" . StatsMath::duration($x['minutes'] * 60)], $s['hours']);
    $weekdayBars = array_map(fn($x) => ['label' => $x['label'], 'value' => $x['minutes'], 'title' => "{$x['label']}: {$x['chapters']} chapters, ≈" . StatsMath::duration($x['minutes'] * 60)], $s['weekdays']);
    $peakHour = collect($s['hours'])->sortByDesc('minutes')->first();
    $peakDay = collect($s['weekdays'])->sortByDesc('minutes')->first();
@endphp
<div class="stats-grid mb-4">
    <div class="card">
        <div class="panel-head">
            <h2 class="panel-title">Time of day</h2>
            <span class="chart-note">@if(($peakHour['minutes'] ?? 0) > 0) Most around {{ sprintf('%02d:00', $peakHour['hour']) }} @else Minutes, {{ $rangeLabel }} @endif</span>
        </div>
        <div class="card-body">
            @include('stats._bars', ['bars' => $hourBars, 'label' => 'Bar chart of minutes by hour of day' . (($peakHour['minutes'] ?? 0) > 0 ? ', peak at ' . sprintf('%02d:00', $peakHour['hour']) : ''), 'tone' => 'is-pattern', 'every' => 6, 'clear' => 1, 'height' => 140])
        </div>
    </div>
    <div class="card">
        <div class="panel-head">
            <h2 class="panel-title">Day of the week</h2>
            <span class="chart-note">@if(($peakDay['minutes'] ?? 0) > 0) {{ $peakDay['label'] }} is your day @else Minutes, {{ $rangeLabel }} @endif</span>
        </div>
        <div class="card-body">
            @include('stats._bars', ['bars' => $weekdayBars, 'label' => 'Bar chart of minutes by day of the week', 'tone' => 'is-pattern', 'every' => 1, 'height' => 140])
        </div>
    </div>
</div>

{{-- Year in review --}}
@php $y = $s['year']; @endphp
<div class="card stats-year mb-4">
    <div class="panel-head">
        <h2 class="panel-title">{{ $y['year'] }} so far</h2>
        <span class="chart-note">Year in review</span>
    </div>
    <div class="card-body">
        <div class="stats-year-grid">
            <div><span class="year-figure">{{ number_format($y['chapters']) }}</span><span class="year-label">chapters</span></div>
            <div><span class="year-figure">{{ StatsMath::compact($y['words']) }}</span><span class="year-label">words</span></div>
            <div><span class="year-figure">{!! $durationValue($y['listening_seconds']) !!}</span><span class="year-label">listened</span></div>
            <div><span class="year-figure">{{ number_format($y['series_finished'] + $y['audiobooks_finished']) }}</span><span class="year-label">finished</span></div>
            <div><span class="year-figure">{{ number_format($y['active_days']) }}</span><span class="year-label">active days</span></div>
        </div>
        <p class="stats-year-line mb-0">
            @if($y['top_genre'])Mostly <strong>{{ $y['top_genre'] }}</strong>. @endif
            @if($y['top_series'])Most read: <a href="{{ route('novels.show', $y['top_series']['id']) }}">{{ $y['top_series']['name'] }}</a>. @endif
            @if($y['busiest_month'])Busiest month: <strong>{{ $y['busiest_month']['label'] }}</strong> ({{ number_format($y['busiest_month']['chapters']) }} chapters).@endif
            @if(!$y['top_genre'] && !$y['top_series'] && !$y['busiest_month'])Your year starts with the next chapter.@endif
        </p>
    </div>
</div>

{{-- Milestones --}}
<div class="card mb-4">
    <div class="panel-head">
        <h2 class="panel-title">Milestones</h2>
        <span class="chart-note">{{ count(array_filter($s['milestones'], fn($m) => $m['earned'])) }} of {{ count($s['milestones']) }} earned</span>
    </div>
    <div class="card-body">
        <ul class="stats-badges">
            @foreach($s['milestones'] as $m)
                <li class="stats-badge {{ $m['earned'] ? 'is-earned' : '' }}">
                    <span class="badge-mark" aria-hidden="true">{{ $m['earned'] ? '★' : '☆' }}</span>
                    <span class="badge-title">{{ $m['title'] }}</span>
                    <span class="badge-detail">{{ $m['detail'] }}</span>
                    @unless($m['earned'])
                        <span class="badge-progress" role="progressbar" aria-label="{{ $m['title'] }} progress" aria-valuemin="0" aria-valuemax="{{ $m['target'] }}" aria-valuenow="{{ min($m['current'], $m['target']) }}"><span style="width: {{ round($m['progress'] * 100, 1) }}%"></span></span>
                        <span class="badge-count">{{ StatsMath::compact($m['current']) }} / {{ StatsMath::compact($m['target']) }}</span>
                    @endunless
                </li>
            @endforeach
        </ul>
    </div>
</div>

<p class="page-note">Reading time is estimated (250 words a minute, 5 minutes a manga chapter); listening time is measured. Chapters marked read in bulk count in the totals but not as activity. Stats refresh every 5 minutes.</p>

@endsection
