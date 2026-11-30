@extends('layouts.app')

@section('title', $reader->name)

@section('breadcrumb')
    <li><a href="{{ route('readers.index') }}">Readers</a></li>
    <li aria-current="page">{{ $reader->name }}</li>
@endsection

@php
    $isOwner = (int) $reader->id === \App\Support\CurrentReader::ownerId();
    $tz = config('app.timezone');
@endphp

@section('content')
<div class="page-head">
    <div class="page-head-titles">
        <span class="page-head-kicker">Reading activity</span>
        <h1 class="page-title mb-0">{{ $reader->name }}</h1>
        <p class="page-head-sub mb-0 reader-head-meta">
            <span class="mono-muted">{{ $reader->username }}</span>
            <span class="badge {{ $reader->isAdmin() ? 'badge-accent' : 'badge-muted' }}">{{ $isOwner ? 'Owner' : ($reader->isAdmin() ? 'Admin' : 'Reader') }}</span>
            @if($reader->isDisabled())
                <span class="badge badge-muted">Turned off</span>
            @endif
            <span class="mono-muted">
                @if($reader->last_seen_at)
                    Seen <time datetime="{{ $reader->last_seen_at->toIso8601String() }}">{{ $reader->last_seen_at->diffForHumans() }}</time>
                @else
                    Never seen
                @endif
            </span>
        </p>
    </div>
    <div class="page-head-actions">
        <a href="{{ route('settings.users.history', ['user' => $reader->id]) }}" class="btn btn-secondary">Sign-in history</a>
        <a href="{{ route('settings.users') }}#user-{{ $reader->id }}" class="btn btn-secondary">Account settings</a>
    </div>
</div>

@if($now->isNotEmpty() || $listening->isNotEmpty())
    <section class="dash-panel mb-4" id="reading-now-section" aria-labelledby="nowTitle">
        @include('readers._now', ['now' => $now, 'listening' => $listening, 'names' => $names])
    </section>
@endif

@include('stats._body')

{{-- Their reading and listening by medium (ReaderActivity::overview() for this reader); each medium opens their history of it. --}}
@include('readers._media', [
    'media' => $media,
    'windowDays' => $windowDays,
    'mediumLink' => fn($m) => route('readers.history', ['user' => $reader->id, 'medium' => $m]),
    'showReaders' => false,
    'caption' => $reader->name . "'s reading and listening by medium: today, 7 days, " . $windowDays . ' days and all-time',
])

{{-- Where they are in each series and audiobook (their positions). --}}
<div class="card mb-4">
    <div class="panel-head">
        <h2 class="panel-title">In progress</h2>
        <span class="chart-note">Newest {{ $inProgress->count() }}</span>
    </div>
    @if($inProgress->isEmpty())
        <div class="card-body"><p class="text-muted mb-0">No reading positions or audiobooks in progress yet.</p></div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle table-responsive-cards" id="inProgressTable">
                <caption class="visually-hidden">{{ $reader->name }}'s reading positions and audiobooks, newest first</caption>
                <thead>
                    <tr>
                        <th>Title</th>
                        <th>Where</th>
                        <th class="text-end">Progress</th>
                        <th>Device</th>
                        <th class="text-end">When</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($inProgress as $p)
                        @php $pListen = ($p->kind ?? 'read') === 'listen'; @endphp
                        <tr data-position-kind="{{ $pListen ? 'listen' : 'read' }}">
                            <td class="cell-primary reader-session-title">
                                <span class="reader-item">
                                    @if($pListen)
                                        <a href="{{ route('audiobooks.show', $p->audiobook_id) }}">{{ $p->novel_name }}</a>
                                    @else
                                        <a href="{{ route('novels.show', $p->novel_id) }}">{{ $p->novel_name }}</a>
                                    @endif
                                    <span class="reader-medium-tag"><span class="legend-dot {{ \App\Services\ReaderActivity::mediumTone($p->medium) }}" aria-hidden="true"></span>{{ \App\Services\ReaderActivity::mediumLabel($p->medium) }}</span>
                                </span>
                            </td>
                            @if($pListen)
                                <td data-label="Where">{{ $p->finished ? 'Finished' : 'At ' . \App\Support\StatsMath::duration(intdiv($p->position_ms, 1000)) }}</td>
                            @else
                                <td data-label="Where" @if($p->label) title="{{ $p->label }}" @endif>{{ $p->number !== '' ? ucfirst(\App\Services\ReaderActivity::unit($p->medium, 1)) . ' ' . $p->number : ($p->label ?: '—') }}</td>
                            @endif
                            <td class="text-end" data-label="Progress"><span class="mono-figure">{{ $p->progress === null ? '—' : $p->progress . '%' }}</span></td>
                            @php $pLabel = $p->device_name ?? $p->client; @endphp
                            <td data-label="Device">
                                @if($pLabel === null && $p->ip === null)
                                    <span class="text-muted">—</span>
                                @else
                                    <span class="reader-device">
                                        @if($pLabel)<span class="reader-device-name" @if($p->device_name && $p->client && $p->client !== $p->device_name) title="{{ $p->client }}" @endif>{{ $pLabel }}</span>@endif
                                        @if($p->ip && $pListen)<span class="reader-device-ip mono-muted"><span class="reader-ip">{{ $p->ip }}</span></span>@elseif($p->ip)<span class="reader-device-ip mono-muted"><a href="{{ route('readers.history', ['user' => $reader->id, 'ip' => $p->ip]) }}" class="reader-ip">{{ $p->ip }}</a></span>@endif
                                        @if($p->public)<span class="chip-mono chip-mono-pending reader-chip-public">Public address</span>@endif
                                    </span>
                                @endif
                            </td>
                            <td class="text-end mono-muted" data-label="When">
                                @if($p->at)
                                    <time datetime="{{ $p->at->toIso8601String() }}">{{ $p->at->diffForHumans() }}</time>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

{{-- Devices: read-only here (sign out / revoke live on Account and Settings → Users). Browsers show their address; apps have none stored. --}}
<div class="card mb-4">
    <div class="panel-head">
        <h2 class="panel-title">Devices</h2>
        <span class="chart-note">{{ $devices['apps']->count() }} {{ Str::plural('app', $devices['apps']->count()) }} · {{ $devices['browsers']->count() }} {{ Str::plural('browser', $devices['browsers']->count()) }}</span>
    </div>
    @if($devices['apps']->isEmpty() && $devices['browsers']->isEmpty())
        <div class="card-body"><p class="text-muted mb-0">No signed-in apps or browsers.</p></div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle table-responsive-cards" id="devicesTable">
                <caption class="visually-hidden">{{ $reader->name }}'s signed-in apps and browsers</caption>
                <thead>
                    <tr>
                        <th>Device</th>
                        <th>Kind</th>
                        <th>Address</th>
                        <th class="text-end">Last active</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($devices['apps'] as $token)
                        <tr>
                            <td class="cell-primary">{{ $token->name }}</td>
                            <td data-label="Kind">App</td>
                            <td data-label="Address"><span class="text-muted">—</span></td>
                            <td class="text-end mono-muted" data-label="Last active">
                                @if($token->last_used_at)
                                    <time datetime="{{ $token->last_used_at->toIso8601String() }}">{{ $token->last_used_at->diffForHumans() }}</time>
                                @else
                                    Never used
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    @foreach($devices['browsers'] as $browser)
                        <tr>
                            <td class="cell-primary">{{ $browser->device }}</td>
                            <td data-label="Kind">Browser · {{ $browser->public ? 'public address' : 'home network' }}</td>
                            <td data-label="Address">@if($browser->ip)<span class="reader-ip mono-muted">{{ $browser->ip }}</span>@else<span class="text-muted">—</span>@endif</td>
                            <td class="text-end mono-muted" data-label="Last active">
                                @if($browser->last_active_at)
                                    <time datetime="{{ $browser->last_active_at->toIso8601String() }}">{{ $browser->last_active_at->diffForHumans() }}</time>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

{{-- Where they read from (addresses stamped on their reads). --}}
<div class="card mb-4">
    <div class="panel-head">
        <h2 class="panel-title">Addresses</h2>
        <span class="chart-note">Last {{ \App\Services\ReaderActivity::WINDOW_DAYS }} days</span>
    </div>
    @if($addresses->isEmpty())
        <div class="card-body"><p class="text-muted mb-0" id="addressesEmpty">No addresses recorded yet. Addresses are recorded from now on, for each chapter read.</p></div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle table-responsive-cards" id="addressesTable">
                <caption class="visually-hidden">Addresses {{ $reader->name }} read from in the last {{ \App\Services\ReaderActivity::WINDOW_DAYS }} days, newest first</caption>
                <thead>
                    <tr>
                        <th>Address</th>
                        <th>Network</th>
                        <th class="text-end">Chapters</th>
                        <th class="text-end">Last used</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($addresses as $a)
                        <tr>
                            <td class="cell-primary"><a href="{{ route('readers.history', ['user' => $reader->id, 'ip' => $a->ip]) }}" class="reader-ip">{{ $a->ip }}</a></td>
                            <td data-label="Network">
                                @if($a->public)
                                    <span class="chip-mono chip-mono-pending reader-chip-public">Public address</span>
                                @else
                                    Home network
                                @endif
                            </td>
                            <td class="text-end" data-label="Chapters"><span class="mono-figure">{{ number_format($a->chapters) }}</span></td>
                            <td class="text-end mono-muted" data-label="Last used"><time datetime="{{ $a->last_at->toIso8601String() }}">{{ $a->last_at->diffForHumans() }}</time></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

{{-- Their newest sessions. --}}
<div class="card mb-4">
    <div class="panel-head">
        <h2 class="panel-title">Recent history</h2>
        <a href="{{ route('readers.history', ['user' => $reader->id]) }}" class="chart-note">Full history</a>
    </div>
    @if($recent === [])
        <div class="card-body"><p class="text-muted mb-0">Nothing read or listened to yet.</p></div>
    @else
        @include('readers._sessions', ['sessions' => $recent, 'names' => $names, 'caption' => $reader->name . "'s recent reading sessions and listening, newest first", 'showReader' => false, 'ipFilter' => ['user' => $reader->id]])
    @endif
</div>
<p class="page-note">Listening is kept as time per hour: a listening session is back-to-back hours of one audiobook, with no device or address (not recorded for listening). @include('readers._recorded-note')</p>
@endsection
