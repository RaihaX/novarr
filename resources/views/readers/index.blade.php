@extends('layouts.app')

@section('title', 'Readers')

{{-- The admin's Readers dashboard (App\Services\ReaderActivity), for every
     medium or one ($medium, ?medium=): reading in chapters (issues for
     comics), audiobooks in time listened. --}}
@php
    use App\Services\ReaderActivity;
    use App\Support\StatsMath;
    $tiles = $overview['tiles'];
    $daily = $overview['daily'];
    $figures = $overview['readers'];
    $windowDays = $overview['window_days'];
    $ownerId = \App\Support\CurrentReader::ownerId();
    $isAll = $medium === null;
    $isAudio = $medium === ReaderActivity::AUDIOBOOK;
    $mediumName = $isAll ? null : ReaderActivity::mediumLabel($medium);
    // The view's reading noun: "chapters" (also across media, where comics' issues count too) or "issues".
    $noun = fn(int $n) => ReaderActivity::unit($isAll || $isAudio ? 'novel' : $medium, $n);
    $q = fn(array $extra = []) => array_filter(['medium' => $medium] + $extra, fn($v) => $v !== null);

    // A reader's figure in the view's unit: listening seconds on Audiobooks, else chapters / issues.
    $fig = fn(array $f, string $key) => $isAudio ? (int) $f['listen_' . $key] : (int) $f[$key];
    $fmt = fn(int $v) => ReaderActivity::figure($isAudio ? ReaderActivity::AUDIOBOOK : null, $v);
    $blank = ['today' => 0, 'week' => 0, 'month' => 0, 'total' => 0, 'listen_today' => 0, 'listen_week' => 0, 'listen_month' => 0, 'listen_total' => 0, 'month_by_medium' => [], 'streak' => 0, 'last' => null];

    // Series colour per account, by its place in the list (owner first = amber).
    $series = [];
    foreach ($accounts->values() as $i => $u) {
        $series[(int) $u->id] = ReaderActivity::seriesClass($i);
    }

    // Readers table: the view's 30-day figure desc (then listening on All), then name.
    $rowsByActivity = $accounts->sortBy([
        fn($a, $b) => $fig($figures[(int) $b->id] ?? $blank, 'month') <=> $fig($figures[(int) $a->id] ?? $blank, 'month'),
        fn($a, $b) => ($figures[(int) $b->id]['listen_month'] ?? 0) <=> ($figures[(int) $a->id]['listen_month'] ?? 0),
        fn($a, $b) => strcasecmp((string) $a->name, (string) $b->name),
    ])->values();

    $roleOf = fn($u) => (int) $u->id === $ownerId ? 'Owner' : ($u->isAdmin() ? 'Admin' : 'Reader');
    $switch = array_merge([null], ReaderActivity::MEDIA);
@endphp

@section('content')
<div class="page-head">
    <div class="page-head-titles">
        <span class="page-head-kicker">Reading activity</span>
        <h1 class="page-title mb-0">Readers</h1>
    </div>
    <div class="page-head-actions">
        <a href="{{ route('readers.history', $q()) }}" class="btn btn-secondary">History</a>
        <a href="{{ route('settings.users') }}" class="btn btn-secondary">Accounts</a>
    </div>
</div>

{{-- Which medium the page shows: every one, or one of the five. --}}
{{-- The site's one tabs look (.nv-tabs): one row that scrolls sideways on a phone. --}}
<nav class="nv-tabs" aria-label="Medium" data-scroll-strip>
    @foreach($switch as $m)
        <a href="{{ route('readers.index', $m === null ? [] : ['medium' => $m]) }}" class="nv-tab" @if($medium === $m) aria-current="page" @endif data-medium-link="{{ $m ?? 'all' }}">{{ $m === null ? 'All' : ReaderActivity::mediumLabel($m) }}</a>
    @endforeach
</nav>

{{-- Who is reading (and listening) right now; refreshed every 30 s while the tab is visible. --}}
<section class="dash-panel mb-4" id="reading-now-section" aria-labelledby="nowTitle"
         data-refresh-url="{{ route('readers.now', $q()) }}" data-refresh-every="30">
    @include('readers._now', ['now' => $now, 'listening' => $listening, 'names' => $names, 'medium' => $medium])
</section>

{{-- Tiles, across every reader. On All: reading (chapters and issues) and listening (time) side by side. --}}
@php
    $tileList = [[
        'key' => 'active-today', 'value' => $tiles['active_today'], 'text' => number_format($tiles['active_today']),
        'unit' => 'of ' . number_format($tiles['accounts']), 'label' => 'Readers active today', 'amber' => true,
        'detail' => $isAll ? 'Read or listened' : ($isAudio ? 'Listened' : 'Read ' . strtolower($mediumName)),
    ]];
    if ($isAudio) {
        foreach (['today' => 'Listened today', 'week' => 'Listened this week', 'month' => 'Listened in ' . $windowDays . ' days'] as $k => $label) {
            $tileList[] = ['key' => $k, 'value' => $tiles['listen_' . $k], 'text' => StatsMath::duration($tiles['listen_' . $k]), 'label' => $label, 'amber' => $k === 'today', 'duration' => true];
        }
    } else {
        $what = $isAll ? 'Read' : ucfirst($noun(2));
        foreach (['today' => ' today', 'week' => ' this week', 'month' => ' in ' . $windowDays . ' days'] as $k => $when) {
            $tileList[] = ['key' => $k, 'value' => $tiles[$k], 'text' => number_format($tiles[$k]), 'label' => $what . $when, 'amber' => $k === 'today',
                'detail' => $isAll ? 'Chapters and issues' : null];
        }
        if ($isAll) {
            $tileList[] = ['key' => 'listen-today', 'value' => $tiles['listen_today'], 'text' => StatsMath::duration($tiles['listen_today']), 'label' => 'Listened today', 'amber' => true, 'detail' => 'Audiobooks', 'duration' => true];
            $tileList[] = ['key' => 'listen-month', 'value' => $tiles['listen_month'], 'text' => StatsMath::duration($tiles['listen_month']), 'label' => 'Listened in ' . $windowDays . ' days', 'amber' => false, 'detail' => 'Audiobooks', 'duration' => true];
        }
    }
    $tileCol = count($tileList) > 4 ? 'col-6 col-md-4 col-xl-2' : 'col-6 col-lg-3';
@endphp
<div class="row g-3 mb-4 reader-tiles">
    @foreach($tileList as $t)
        <div class="{{ $tileCol }}">
            <div class="card dash-stat">
                <div class="card-body">
                    <div class="dash-stat-value {{ $t['value'] > 0 ? ($t['amber'] ? 'value-amber' : '') : 'text-muted' }} {{ empty($t['duration']) ? '' : 'is-duration' }}" data-tile="{{ $t['key'] }}">{{ $t['text'] }}@isset($t['unit'])<span class="dash-stat-unit">{{ $t['unit'] }}</span>@endisset</div>
                    <div class="dash-stat-label">{{ $t['label'] }}</div>
                    @if(!empty($t['detail']))
                        <div class="health-detail">{{ $t['detail'] }}</div>
                    @endif
                </div>
            </div>
        </div>
    @endforeach
</div>

{{-- Every medium side by side (All only; each name opens its view). --}}
@if($isAll)
    @include('readers._media', [
        'media' => $overview['media'],
        'windowDays' => $windowDays,
        'mediumLink' => fn($m) => route('readers.index', ['medium' => $m]),
        'caption' => 'Reading and listening by medium: today, 7 days, ' . $windowDays . ' days, all-time and readers active in ' . $windowDays . ' days',
    ])
@endif

{{-- Per day, each day's bar stacked by reader: reading, then listening. --}}
@unless($isAudio)
    @include('readers._stacked-chart', [
        'listen' => false,
        'id' => 'readingChart',
        'title' => ($isAll ? 'Chapters and issues' : ucfirst($noun(2))) . ' read per day, by reader',
        'note' => number_format($tiles['month']) . ' ' . ($isAll ? 'read' : $noun($tiles['month'])) . ' · last ' . $windowDays . ' days',
        'empty' => 'Nobody read a ' . $noun(1) . ($isAll ? '' : ' of ' . strtolower($mediumName)) . ' in the last ' . $windowDays . ' days. Days with reading will show up here as bars, one colour per reader.',
        'what' => ($isAll ? 'chapters and issues' : $noun(2)) . ' read',
        'caption' => ($isAll ? 'Chapters and issues' : ucfirst($noun(2))) . ' read per day by each reader, newest first',
    ])
@endunless
@if($isAudio || $tiles['listen_month'] > 0)
    @include('readers._stacked-chart', [
        'listen' => true,
        'id' => 'listeningChart',
        'title' => 'Time listened per day, by reader',
        'note' => StatsMath::duration($tiles['listen_month']) . ' · last ' . $windowDays . ' days',
        'empty' => 'Nobody listened to an audiobook in the last ' . $windowDays . ' days. Days with listening will show up here as bars, one colour per reader.',
        'what' => 'minutes listened',
        'caption' => 'Time listened per day by each reader, newest first',
    ])
@endif

{{-- One row per account. --}}
<div class="card mb-4">
    <div class="panel-head">
        <h2 class="panel-title">Readers</h2>
        <span class="chart-note">{{ number_format($accounts->count()) }} {{ Str::plural('account', $accounts->count()) }} · {{ $isAll ? 'reading in chapters and issues, listening in time' : ($isAudio ? 'time listened' : $noun(2) . ' read') }}</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle table-responsive-cards reader-table" id="readersTable">
            <caption class="visually-hidden">Every account's {{ $isAll ? 'reading and listening' : ($isAudio ? 'listening' : 'reading of ' . strtolower($mediumName)) }}, most active in the last {{ $windowDays }} days first</caption>
            @php $lastHead = $isAll ? 'Last activity' : ($isAudio ? 'Last listened' : 'Last read'); @endphp
            <thead>
                <tr>
                    <th>Reader</th>
                    <th>Last seen</th>
                    <th>{{ $lastHead }}</th>
                    <th class="text-end">Today</th>
                    <th class="text-end">7 days</th>
                    <th class="text-end">{{ $windowDays }} days</th>
                    <th class="text-end">All-time</th>
                    @if($isAll)<th class="text-end">Listened <span class="reader-th-note">{{ $windowDays }} days</span></th>@endif
                    <th class="text-end">Streak</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rowsByActivity as $u)
                    @php $f = $figures[(int) $u->id] ?? $blank; @endphp
                    <tr data-reader="{{ $u->id }}" class="{{ $u->isDisabled() ? 'is-disabled' : '' }}">
                        <td class="cell-primary">
                            <a href="{{ route('readers.show', $u->id) }}">{{ $u->name }}</a>
                            <span class="badge {{ $u->isAdmin() ? 'badge-accent' : 'badge-muted' }}">{{ $roleOf($u) }}</span>
                            @if($u->isDisabled())
                                <span class="badge badge-muted">Turned off</span>
                            @endif
                            <span class="reader-username mono-muted">{{ $u->username }}</span>
                        </td>
                        <td class="mono-muted reader-seen" data-label="Last seen">
                            @if($u->last_seen_at)
                                <time datetime="{{ $u->last_seen_at->toIso8601String() }}">{{ $u->last_seen_at->diffForHumans() }}</time>
                            @else
                                Never
                            @endif
                        </td>
                        <td data-label="{{ $lastHead }}">
                            @if($f['last'])
                                @php
                                    $last = $f['last'];
                                    $lastAt = \Illuminate\Support\Carbon::parse($last['at']);
                                    $lastListen = ($last['kind'] ?? 'read') === 'listen';
                                    $lastMedium = $last['medium'] ?? 'novel';
                                @endphp
                                {{-- One cell child, so the phone card layout keeps the two lines together. --}}
                                <span class="reader-last">
                                    @if($lastListen)
                                        <a href="{{ route('audiobooks.show', $last['audiobook_id']) }}">{{ $last['novel_name'] }}</a>
                                    @else
                                        <a href="{{ route('novels.show', $last['novel_id']) }}">{{ $last['novel_name'] }}</a>
                                    @endif
                                    <span class="reader-last-meta mono-muted">@if($isAll){{ ReaderActivity::mediumLabel($lastMedium) }} · @endif{{ $lastListen ? 'listened' : ($last['number'] !== '' ? ($lastMedium === 'comic' ? 'Issue ' : 'Ch. ') . $last['number'] : $last['label']) }}@if(!empty($last['opened'])) · opened{{ isset($last['progress']) ? ', ' . $last['progress'] . '%' : '' }}@endif · <time datetime="{{ $lastAt->toIso8601String() }}">{{ $lastAt->diffForHumans() }}</time>@if(!empty($last['device'])) · {{ $last['device'] }}@endif</span>
                                </span>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="text-end" data-label="Today"><span class="mono-figure {{ $fig($f, 'today') > 0 ? 'text-amber' : 'text-muted' }}" data-figure="today">{{ $fmt($fig($f, 'today')) }}</span></td>
                        <td class="text-end" data-label="7 days"><span class="mono-figure" data-figure="week">{{ $fmt($fig($f, 'week')) }}</span></td>
                        <td class="text-end" data-label="{{ $windowDays }} days">
                            <span class="reader-month">
                                <span class="mono-figure" data-figure="month">{{ $fmt($fig($f, 'month')) }}</span>
                                @if($isAll && $f['month_by_medium'] !== [])
                                    <span class="reader-mix" data-figure="mix">
                                        @foreach(ReaderActivity::READING_MEDIA as $m)
                                            @if(($f['month_by_medium'][$m] ?? 0) > 0)
                                                <span class="reader-mix-item"><span class="legend-dot {{ ReaderActivity::mediumTone($m) }}" aria-hidden="true"></span>{{ ReaderActivity::mediumLabel($m) }} {{ number_format($f['month_by_medium'][$m]) }}</span>
                                            @endif
                                        @endforeach
                                    </span>
                                @endif
                            </span>
                        </td>
                        <td class="text-end" data-label="All-time"><span class="mono-figure" data-figure="total">{{ $fmt($fig($f, 'total')) }}</span></td>
                        @if($isAll)
                            <td class="text-end" data-label="Listened {{ $windowDays }} days"><span class="mono-figure {{ $f['listen_month'] > 0 ? '' : 'text-muted' }}" data-figure="listen-month">{{ StatsMath::duration($f['listen_month']) }}</span></td>
                        @endif
                        <td class="text-end" data-label="Streak"><span class="reader-streak"><span class="mono-figure" data-figure="streak">{{ number_format($f['streak']) }}</span> <span class="mono-muted">{{ $f['streak'] === 1 ? 'day' : 'days' }}</span></span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

{{-- Most popular in the window: series by distinct readers then chapters;
     audiobooks by distinct listeners then time. Two lists (one unit each)
     on All, side by side on wide screens. --}}
<div class="{{ $isAll ? 'stats-grid' : '' }} mb-4 reader-popular">
    @unless($isAudio)
        <div class="card {{ $isAll ? '' : 'mb-0' }}">
            <div class="panel-head">
                <h2 class="panel-title">Most read</h2>
                <span class="chart-note">Last {{ $windowDays }} days</span>
            </div>
            @if($overview['popular'] === [])
                <div class="card-body"><p class="text-muted mb-0">No {{ $noun(2) }} read in the last {{ $windowDays }} days.</p></div>
            @else
                <div class="table-responsive">
                    <table class="table table-hover align-middle table-responsive-cards mb-0" id="popularTable">
                        <caption class="visually-hidden">Most popular series in the last {{ $windowDays }} days, by readers then {{ $noun(2) }}</caption>
                        <thead>
                            <tr>
                                <th>Series</th>
                                <th class="text-end">Readers</th>
                                <th class="text-end">{{ $isAll ? 'Read' : ucfirst($noun(2)) }}</th>
                                <th class="text-end">Last read</th>
                                <th class="text-end"><span class="visually-hidden">History</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($overview['popular'] as $row)
                                <tr data-popular="{{ $row['novel_id'] }}" data-medium="{{ $row['medium'] }}">
                                    <td class="cell-primary reader-popular-name">
                                        <span class="reader-item">
                                            <a href="{{ route('novels.show', $row['novel_id']) }}">{{ $row['name'] }}</a>
                                            @if($isAll)
                                                <span class="reader-medium-tag"><span class="legend-dot {{ ReaderActivity::mediumTone($row['medium']) }}" aria-hidden="true"></span>{{ ReaderActivity::mediumLabel($row['medium']) }}</span>
                                            @endif
                                        </span>
                                    </td>
                                    <td class="text-end" data-label="Readers"><span class="mono-figure text-amber">{{ number_format($row['readers']) }}</span></td>
                                    <td class="text-end" data-label="{{ $isAll ? 'Read' : ucfirst($noun(2)) }}"><span class="mono-figure">{{ number_format($row['chapters']) }}@if($isAll) <span class="reader-unit">{{ ReaderActivity::unit($row['medium'], $row['chapters']) }}</span>@endif</span></td>
                                    <td class="text-end mono-muted" data-label="Last read">{{ \Illuminate\Support\Carbon::parse($row['last_read'])->diffForHumans() }}</td>
                                    <td class="text-end" data-label="History"><a href="{{ route('readers.history', $q(['novel' => $row['novel_id']])) }}" aria-label="History of {{ $row['name'] }}">History</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endunless
    @if($isAll || $isAudio)
        <div class="card {{ $isAll ? '' : 'mb-0' }}">
            <div class="panel-head">
                <h2 class="panel-title">Most listened</h2>
                <span class="chart-note">Last {{ $windowDays }} days</span>
            </div>
            @if($overview['popular_listened'] === [])
                <div class="card-body"><p class="text-muted mb-0">No audiobooks listened to in the last {{ $windowDays }} days.</p></div>
            @else
                <div class="table-responsive">
                    <table class="table table-hover align-middle table-responsive-cards mb-0" id="popularListenedTable">
                        <caption class="visually-hidden">Most listened audiobooks in the last {{ $windowDays }} days, by listeners then time listened</caption>
                        <thead>
                            <tr>
                                <th>Audiobook</th>
                                <th class="text-end">Listeners</th>
                                <th class="text-end">Listened</th>
                                <th class="text-end">Last listened</th>
                                <th class="text-end"><span class="visually-hidden">History</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($overview['popular_listened'] as $row)
                                <tr data-popular-audiobook="{{ $row['audiobook_id'] }}">
                                    <td class="cell-primary reader-popular-name">
                                        <span class="reader-item">
                                            <a href="{{ route('audiobooks.show', $row['audiobook_id']) }}">{{ $row['title'] }}</a>
                                            @if($isAll)
                                                <span class="reader-medium-tag"><span class="legend-dot is-audio" aria-hidden="true"></span>Audiobook</span>
                                            @endif
                                        </span>
                                    </td>
                                    <td class="text-end" data-label="Listeners"><span class="mono-figure text-amber">{{ number_format($row['listeners']) }}</span></td>
                                    <td class="text-end" data-label="Listened"><span class="mono-figure">{{ StatsMath::duration($row['seconds']) }}</span></td>
                                    <td class="text-end mono-muted" data-label="Last listened">{{ \Illuminate\Support\Carbon::parse($row['last_listened'])->diffForHumans() }}</td>
                                    <td class="text-end" data-label="History">
                                        @if($row['novel_id'])
                                            <a href="{{ route('readers.history', ['medium' => ReaderActivity::AUDIOBOOK, 'novel' => $row['novel_id']]) }}" aria-label="History of {{ $row['title'] }}">History</a>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif
</div>

{{-- The newest sessions, reading and listening (not cached). --}}
<div class="card mb-4">
    <div class="panel-head">
        <h2 class="panel-title">Recent activity</h2>
        <a href="{{ route('readers.history', $q()) }}" class="chart-note">Full history</a>
    </div>
    @if($recent === [])
        <div class="card-body"><p class="text-muted mb-0">{{ $isAudio ? 'Nothing listened to yet.' : 'Nothing read yet.' }}</p></div>
    @else
        @include('readers._sessions', ['sessions' => $recent, 'names' => $names, 'caption' => 'Recent reading sessions' . ($isAll || $isAudio ? ' and listening' : '') . ', newest first'])
    @endif
</div>

<p class="page-note">
    @unless($isAudio)Chapters marked read in bulk count in All-time only. A reading session is a reader's {{ $noun(2) }} of one series read no more than {{ ReaderActivity::SESSION_GAP_MINUTES }} minutes apart. Any reading keeps a streak, part of a chapter or a re-read too. @endunless
    @if($isAll || $isAudio)Listening is kept as time per hour: a listening session is a reader's back-to-back hours of one audiobook, and has no device or address (they are not recorded for listening). A day with any listening counts as active, for streaks too. @endif
    Figures refresh every minute; Reading now every 30 seconds. @include('readers._recorded-note')
</p>
@endsection

@push('scripts')
@include('partials.refresh-sections')
@endpush
