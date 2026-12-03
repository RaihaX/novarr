@extends('layouts.app')

@section('title', 'Offline')

@section('content')
{{-- The service worker's fallback, also reachable as /offline: when the
     server answers after all, resources/js/offline-page.js shows the
     "back online" block instead (without JS the offline text stays). --}}
<div class="offline-state" data-offline-page data-probe-url="/up">
    <x-brand-mark variant="mono" :size="48" class="offline-mark" />
    <div data-offline-when="offline">
        <h1 class="offline-title">You're offline</h1>
        <p class="offline-body">This page isn't available without a connection.</p>
        <p class="offline-body">Chapters you've already opened are still readable — head back and pick one up.</p>
        {{-- The Offline page is part of the cached app shell; the Library is not. --}}
        <a href="{{ route('library') }}" class="btn btn-primary">Open Offline</a>
    </div>
    <div data-offline-when="online" hidden>
        <h1 class="offline-title">You're back online</h1>
        <p class="offline-body">Novarr can be reached again.</p>
        <div class="d-flex flex-wrap justify-content-center gap-2">
            <a href="{{ route('home') }}" class="btn btn-primary">Home</a>
            <a href="{{ route('library') }}" class="btn btn-secondary">Open Offline</a>
        </div>
    </div>
</div>
@endsection
