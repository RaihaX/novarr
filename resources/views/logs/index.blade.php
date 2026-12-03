@extends('layouts.app')

@section('title', 'Logs')
@section('breadcrumb')
    @include('partials.breadcrumb', ['trail' => [['System'], ['Logs']]])
@endsection

@section('content')
<h1 class="page-title mb-4">Log files</h1>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle table-responsive-cards">
            <caption class="visually-hidden">Log files</caption>
            <thead>
                <tr>
                    <th>File name</th>
                    <th style="width: 110px;">Size</th>
                    <th style="width: 190px;">Last modified</th>
                    <th style="width: 170px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($logFiles as $file)
                    <tr>
                        <td class="cell-primary"><a href="{{ route('logs.show', $file['name']) }}" class="log-name">{{ $file['name'] }}</a></td>
                        <td class="mono-muted" data-label="Size">{{ $file['size'] }}</td>
                        <td class="mono-muted" data-label="Modified">{{ $file['modified'] }}</td>
                        <td class="cell-actions">
                            {{-- The name opens the log; Download is the row's one button,
                                 the destructive actions sit in its ⋯ menu (each still asks
                                 first). A fixed menu so the table's scroller can't clip it. --}}
                            <div class="job-actions justify-content-start">
                                <a href="{{ route('logs.download', $file['name']) }}" class="btn btn-secondary" data-turbo="false" data-turbo-prefetch="false" aria-label="Download {{ $file['name'] }}">Download</a>
                                <div class="dropdown">
                                    <button type="button" class="btn btn-secondary btn-icon" id="logMenu{{ $loop->index }}" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="More actions for {{ $file['name'] }}" title="More actions">
                                        <x-icon name="more-horizontal" :size="16" />
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="logMenu{{ $loop->index }}">
                                        <li><button type="button" class="dropdown-item log-clear-btn" data-filename="{{ $file['name'] }}" aria-label="Clear {{ $file['name'] }}"><x-icon name="x" :size="14" />Clear</button></li>
                                        <li><button type="button" class="dropdown-item item-danger log-delete-btn" data-filename="{{ $file['name'] }}" aria-label="Delete {{ $file['name'] }}"><x-icon name="trash-2" :size="14" />Delete</button></li>
                                    </ul>
                                </div>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="text-center text-muted py-4">No log files found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function(){

    document.querySelectorAll('.log-clear-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const filename = btn.dataset.filename;

            if (!await Novarr.confirmDialog('Clear ' + filename + '? The file is kept but all entries are removed.', { title: 'Clear log', confirmText: 'Clear', danger: true })) return;

            try {
                const response = await fetch('/logs/' + encodeURIComponent(filename) + '/clear', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                });
                const data = await response.json();

                if (data.success) {
                    location.reload();
                } else {
                    Novarr.showToast(data.message || 'Failed to clear log.', 'danger');
                }
            } catch (err) {
                Novarr.showToast('Error: ' + err.message, 'danger');
            }
        });
    });

    document.querySelectorAll('.log-delete-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const filename = btn.dataset.filename;

            if (!await Novarr.confirmDialog('Delete ' + filename + '?', { title: 'Delete log file', confirmText: 'Delete', danger: true })) return;

            try {
                const response = await fetch('/logs/' + encodeURIComponent(filename), {
                    method: 'DELETE',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                });
                const data = await response.json();

                if (data.success) {
                    location.reload();
                } else {
                    Novarr.showToast(data.message || 'Failed to delete log.', 'danger');
                }
            } catch (err) {
                Novarr.showToast('Error: ' + err.message, 'danger');
            }
        });
    });

})();
</script>
@endpush
