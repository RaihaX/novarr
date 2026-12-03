@extends('layouts.app')

@section('title', 'Reading history')

@php
    use App\Services\ReaderActivity;
    // Every filter link keeps the others.
    $keep = fn(array $drop = []) => array_filter(
        array_diff_key(['user' => $userId, 'medium' => $medium, 'novel' => $novel?->id, 'ip' => $ip, 'bulk' => $bulk ? 1 : null], array_flip($drop)),
        fn($v) => $v !== null
    );
@endphp

{{-- The way back to Readers keeps the medium. --}}
@section('breadcrumbEntry', route('readers.index', array_filter(['medium' => $medium])))
@section('breadcrumb')
    <li aria-current="page">History</li>
@endsection

@section('content')
<div class="page-head">
    <div class="page-head-titles">
        <span class="page-head-kicker">Reading activity</span>
        <h1 class="page-title mb-0">Reading history</h1>
    </div>
</div>

<section class="card mb-4" aria-labelledby="historyTitle">
    <div class="card-body">
        <h2 class="visually-hidden" id="historyTitle">Sessions</h2>
        <form method="GET" action="{{ route('readers.history') }}" class="history-filter" id="readerHistoryFilter">
            <div class="form-row">
                <label class="form-label" for="history-user">Reader</label>
                <select name="user" id="history-user" class="form-select">
                    <option value="">All readers</option>
                    @foreach($accounts as $u)
                        <option value="{{ $u->id }}" @selected($userId === (int) $u->id)>{{ $u->name }} ({{ $u->username }})</option>
                    @endforeach
                </select>
            </div>
            <div class="form-row">
                <label class="form-label" for="history-medium">Medium</label>
                <select name="medium" id="history-medium" class="form-select">
                    <option value="">All media</option>
                    @foreach(ReaderActivity::MEDIA as $m)
                        <option value="{{ $m }}" @selected($medium === $m)>{{ ReaderActivity::mediumLabel($m) }}</option>
                    @endforeach
                </select>
            </div>
            @if($novel)
                <input type="hidden" name="novel" value="{{ $novel->id }}">
            @endif
            @if($ip)
                <input type="hidden" name="ip" value="{{ $ip }}">
            @endif
            <div class="form-row form-check">
                <input type="checkbox" name="bulk" id="history-bulk" class="form-check-input" value="1" @checked($bulk)>
                <label for="history-bulk" class="form-check-label">Include chapters marked read in bulk</label>
            </div>
            <div class="acct-actions">
                <button type="submit" class="btn btn-secondary">Show</button>
            </div>
        </form>

        @if($novel || $ip)
            <p class="mb-3 reader-filter-chips">
                @if($novel)
                    <span class="filter-chip" id="historyNovelChip">
                        {{ $novel->name }}
                        <a href="{{ route('readers.history', $keep(['novel'])) }}" class="filter-chip-clear" title="All series" aria-label="Remove series filter">&times;</a>
                    </span>
                @endif
                @if($ip)
                    <span class="filter-chip" id="historyIpChip">
                        <span class="reader-ip">{{ $ip }}</span>
                        <a href="{{ route('readers.history', $keep(['ip'])) }}" class="filter-chip-clear" title="All addresses" aria-label="Remove address filter">&times;</a>
                    </span>
                @endif
            </p>
        @endif

        @if($sessions === [])
            <p class="text-muted mb-0" id="historyEmpty">{{ $medium === ReaderActivity::AUDIOBOOK ? 'Nothing listened to' : 'Nothing read' }}{{ $novel || $userId || $ip || $medium ? ' that matches' : ' yet' }}.</p>
        @else
            @include('readers._sessions', ['sessions' => $sessions, 'names' => $names, 'caption' => 'Reading sessions, newest first', 'absolute' => true, 'ipFilter' => array_filter(['user' => $userId])])
        @endif

        @if($rows->hasPages())
            <div class="history-pages">{{ $rows->links() }}</div>
        @endif
    </div>
</section>

<p class="page-note">A reading session is a reader's chapters of one series read no more than {{ ReaderActivity::SESSION_GAP_MINUTES }} minutes apart, grouped within each page of {{ ReaderActivity::HISTORY_PER_PAGE }} entries. Chapters marked read in bulk are not reading and are left out unless you include them. Listening is kept as time per hour: a listening session is a reader's back-to-back hours of one audiobook, with no device or address (not recorded for listening), so filtering by address shows reading only. @include('readers._recorded-note')</p>
@endsection
