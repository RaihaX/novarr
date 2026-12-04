{{-- A per-day bar chart stacked by reader (Readers dashboard): reading in
     chapters, or listening in minutes. Same axes and ticks as /stats; the
     legend text and hover titles carry the names, so the colours are never
     the only cue; "View as table" has every figure.
       $daily     overview()['daily']
       $listen    true: the listening figures (seconds, drawn in minutes)
       $accounts  every account (table columns), $series [user_id => css class]
       $title, $note, $empty  panel title, its note, the empty-state sentence
       $what      what is counted, for the chart's label ("chapters read")
       $caption   the table's caption
       $windowDays --}}
@php
    use App\Support\StatsMath;
    $byKey = $listen ? 'listen' : 'by';
    $totalKey = $listen ? 'listen_total' : 'total';
    // Readers with something in the window, in account order: the segments and legend.
    $charted = $accounts->filter(function ($u) use ($daily, $byKey) {
        foreach ($daily as $day) {
            if (($day[$byKey][(int) $u->id] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    })->values();
    // Bars are drawn in chapters, or minutes for listening.
    $scale = fn($v) => $listen ? $v / 60 : $v;
    $say = fn(int $v) => $listen ? StatsMath::duration($v) : number_format($v);
    $totals = array_map(fn($d) => $scale($d[$totalKey]), $daily);
    $max = max($totals ?: [0]);
    $n = count($daily);
    $ticks = StatsMath::ticks($max);
    $top = $ticks[0];
    $maxIdx = $max > 0 ? array_search($max, $totals) : null;
    $labelEvery = $n > 14 ? 5 : 1;
    $dayTitle = function (array $day) use ($charted, $byKey, $say, $listen) {
        $parts = [];
        foreach ($charted as $u) {
            if (($c = $day[$byKey][(int) $u->id] ?? 0) > 0) {
                $parts[] = $u->name . ' ' . $say($c);
            }
        }

        return $day['label'] . ': ' . ($parts === [] ? ($listen ? 'nothing listened' : 'nothing read') : implode(', ', $parts));
    };
@endphp
<div class="card mb-4" @isset($id) id="{{ $id }}" @endisset>
    <div class="panel-head">
        <h2 class="panel-title">{{ $title }}</h2>
        <span class="chart-note">{{ $note }}</span>
    </div>
    <div class="card-body">
        @if($max <= 0)
            <div class="chart-empty">
                <div class="chart-empty-rule" aria-hidden="true"></div>
                <p class="mb-0">{{ $empty }}</p>
            </div>
        @else
            @if($charted->count() > 1)
                <ul class="reader-legend" aria-label="Readers in the chart">
                    @foreach($charted as $u)
                        <li><span class="reader-swatch {{ $series[(int) $u->id] }}" aria-hidden="true"></span>{{ $u->name }}</li>
                    @endforeach
                </ul>
            @endif
            <div class="bar-chart bar-chart-stacked" role="img" aria-label="Stacked bar chart of {{ $what }} per day by reader over the last {{ $windowDays }} days; peak {{ $say((int) $daily[$maxIdx][$totalKey]) }} on {{ $daily[$maxIdx]['label'] }}" style="--ticks: {{ count($ticks) - 1 }};">
                <div class="bar-chart-y" aria-hidden="true">
                    @foreach($ticks as $k => $t)
                        <span style="top: {{ count($ticks) > 1 ? round($k / (count($ticks) - 1) * 100, 3) : 100 }}%">{{ StatsMath::compact($t) }}</span>
                    @endforeach
                </div>
                <div class="bar-chart-plot" aria-hidden="true">
                    <div class="bar-chart-grid">
                        @foreach($ticks as $t)<span></span>@endforeach
                    </div>
                    <div class="bar-chart-bars">
                        @foreach($daily as $i => $day)
                            @php $value = $scale($day[$totalKey]); $pct = $value > 0 ? max(1.5, $value / $top * 100) : 0; @endphp
                            <div class="bar-chart-col {{ $i === $maxIdx ? 'is-peak' : '' }}" title="{{ $dayTitle($day) }}">
                                @if($pct > 0)
                                    <div class="bar-chart-bar" style="height: {{ $pct }}%">
                                        @foreach($charted as $u)
                                            @php $c = $day[$byKey][(int) $u->id] ?? 0; @endphp
                                            @if($c > 0)
                                                <span class="bar-chart-seg {{ $series[(int) $u->id] }}" style="height: {{ round($c / $day[$totalKey] * 100, 3) }}%"></span>
                                            @endif
                                        @endforeach
                                        <span class="bar-chart-value">{{ $listen ? StatsMath::compact(round($value)) : $day[$totalKey] }}</span>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
                <div></div>
                <div class="bar-chart-x" aria-hidden="true" style="grid-template-columns: repeat({{ $n }}, minmax(0, 1fr));">
                    @foreach($daily as $i => $day)
                        @php $shown = \App\Support\StatsMath::showsLabel($i, $n, $labelEvery); @endphp
                        <span class="{{ $shown ? 'is-shown' : '' }} {{ $i === $n - 1 ? 'is-last' : '' }}">{{ $shown ? $day['label'] : '' }}</span>
                    @endforeach
                </div>
            </div>
            @if($listen)
                <p class="chart-axis-note mono-muted mb-0">Minutes listened</p>
            @endif
        @endif

        <details class="disclosure">
            <summary>View as table</summary>
            <div class="table-responsive mt-3 table-frame" style="max-height: 260px; overflow-y: auto;">
                <table class="table data-table mb-0">
                    <caption class="visually-hidden">{{ $caption }}</caption>
                    <thead>
                        <tr>
                            <th>Date</th>
                            @foreach($accounts as $u)
                                <th class="text-end">{{ $u->name }}</th>
                            @endforeach
                            <th class="text-end">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_reverse($daily) as $day)
                            <tr>
                                <td class="mono-muted">{{ $day['date'] }}</td>
                                @foreach($accounts as $u)
                                    <td class="num">{{ $say((int) ($day[$byKey][(int) $u->id] ?? 0)) }}</td>
                                @endforeach
                                <td class="num">{{ $say((int) $day[$totalKey]) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    </div>
</div>
