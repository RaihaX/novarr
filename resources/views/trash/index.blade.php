@extends('layouts.app')

@section('title', 'Trash')
@push('styles')
<style>
    .trash-series { display: flex; align-items: center; gap: 12px; }
    .trash-series .cover { flex: 0 0 44px; width: 44px; }
    .trash-num { text-align: right; white-space: nowrap; }
    .trash-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; }
    @media (min-width: 992px) { .trash-actions { flex-wrap: nowrap; } .trash-actions .btn, #trashList time { white-space: nowrap; } }
</style>
@endpush

@section('content')
@php
    $tz = config('app.timezone');
    $mediumLabel = [\App\Novel::MEDIUM_NOVEL => 'Web Novel', \App\Novel::MEDIUM_MANGA => 'Manga', \App\Novel::MEDIUM_BOOK => 'Book', \App\Novel::MEDIUM_COMIC => 'Comic'];
@endphp

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <h1 class="page-title mb-0">Trash</h1>
    <a href="{{ route('health.storage') }}" class="btn btn-secondary">Storage</a>
</div>

<p class="text-muted mb-4">
    Deleted series keep their files and every reader's progress, so they can be restored as they were.
    @if($purgeDays > 0)
        They are removed for good {{ $purgeDays }} {{ \Illuminate\Support\Str::plural('day', $purgeDays) }} after they were deleted.
    @else
        They stay here until you delete them permanently.
    @endif
</p>

@if($novels->isEmpty())
    <x-empty title="The Trash is empty" icon="trash-2" id="trashEmpty">
        Series you delete come here first.
    </x-empty>
@else
    <div class="card mb-4" id="trashList">
        <div class="table-responsive">
            <table class="table align-middle table-responsive-cards mb-0">
                <caption class="visually-hidden">Deleted series, last deleted first</caption>
                <thead>
                    <tr><th>Series</th><th>Medium</th><th>Deleted</th><th class="trash-num">Chapters</th><th class="trash-num">Size</th><th><span class="visually-hidden">Actions</span></th></tr>
                </thead>
                <tbody>
                    @foreach($novels as $novel)
                        @php
                            $removing = $novel->purge_requested_at !== null;
                            $stalled = \App\Services\SeriesTrash::stalled($novel);
                            $bytes = $sizes[$novel->id] ?? null;
                        @endphp
                        <tr data-trash="{{ $novel->id }}">
                            <td class="cell-primary">
                                <div class="trash-series">
                                    <x-cover :novel="$novel" size="sm" :chapters="0" decorative />
                                    <div>
                                        <strong>{{ $novel->name }}</strong>
                                        @if($removing)
                                            <div><x-status :state="$stalled ? 'failed' : 'queued'">{{ $stalled ? 'Not fully removed' : 'Being removed' }}</x-status></div>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td data-label="Medium">{{ $mediumLabel[$novel->medium] ?? $novel->medium }}</td>
                            <td data-label="Deleted"><time datetime="{{ $novel->deleted_at->toIso8601String() }}" title="{{ $novel->deleted_at->timezone($tz)->format('Y-m-d H:i') }}">{{ $novel->deleted_at->diffForHumans() }}</time></td>
                            <td class="trash-num" data-label="Chapters">{{ number_format($chapters[$novel->id] ?? 0) }}</td>
                            <td class="trash-num mono-figure" data-label="Size">{{ $bytes === null ? '—' : \App\Support\Bytes::human($bytes) }}</td>
                            <td class="cell-actions">
                                <div class="trash-actions">
                                    @unless($removing)
                                        <form method="POST" action="{{ route('trash.restore', $novel->id) }}">
                                            @csrf
                                            <button type="submit" class="btn btn-secondary btn-sm" aria-label="Restore {{ $novel->name }}">Restore</button>
                                        </form>
                                    @endunless
                                    @if(!$removing || $stalled)
                                        <form method="POST" action="{{ route('trash.destroy', $novel->id) }}"
                                              data-confirm="Delete “{{ $novel->name }}” permanently? Its chapters, files and cover are removed from the server, with every reader's progress, reading history and highlights in it. This cannot be undone."
                                              data-confirm-title="Delete permanently?" data-confirm-text="Delete permanently">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-outline-danger btn-sm" aria-label="{{ $stalled ? 'Try again to delete' : 'Delete' }} {{ $novel->name }} permanently">{{ $stalled ? 'Try again' : 'Delete permanently' }}</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <p class="text-muted">Sizes are from the last daily storage measurement and leave out audiobooks, which are kept.</p>
    {{ $novels->links() }}
@endif
@endsection
