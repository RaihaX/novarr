@extends('layouts.app')

@section('title', 'Health')
@section('content')
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <h1 class="page-title mb-0">System health</h1>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('health.sources') }}" class="btn btn-secondary" id="sourcesLink">Sources</a>
        <a href="{{ route('health.storage') }}" class="btn btn-secondary" id="storageLink">Storage</a>
        <a href="{{ route('audiobooks.manage') }}" class="btn btn-secondary" id="audiobooksManageLink">Audiobooks</a>
        <a href="{{ route('downloads.index') }}" class="btn btn-secondary" id="downloadsLink">Downloads</a>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-4">
        <div class="card dash-stat">
            <div class="card-body">
                <div class="dash-stat-value {{ $scheduler_stale ? 'value-danger' : 'value-success' }}">
                    {{ $scheduler_stale ? 'STALE' : 'OK' }}
                </div>
                <div class="dash-stat-label">Scheduler</div>
                <span class="health-detail">{{ $scheduler_last_run ? 'Last ran ' . \Carbon\Carbon::parse($scheduler_last_run)->diffForHumans() : 'never recorded' }}</span>
            </div>
        </div>
    </div>
    <div class="col-sm-4">
        <div class="card dash-stat">
            <div class="card-body">
                <div class="dash-stat-value {{ $queue_depth > 0 ? 'value-pending' : 'value-success' }}">{{ number_format($queue_depth) }}</div>
                <div class="dash-stat-label">Queued jobs</div>
                <span class="health-detail">{{ $queue_depth > 0 ? 'waiting for a worker' : 'queue drained' }}</span>
            </div>
        </div>
    </div>
    <div class="col-sm-4">
        <div class="card dash-stat">
            <div class="card-body">
                <div class="dash-stat-value" id="flareValue">…</div>
                <div class="dash-stat-label">FlareSolverr</div>
                <span class="health-detail" id="flareMsg">checking…</span>
            </div>
        </div>
    </div>
</div>

@if($scheduler_stale)
    <div class="alert alert-warning mb-4">
        The scheduler hasn't run in the last 3 minutes. Check that cron is invoking <code>php artisan schedule:run</code> every minute.
    </div>
@endif

{{-- Inboxes inboxes:check could not read (App\Services\InboxHealth). --}}
@include('partials.inbox-warnings', ['inbox_problems' => $inbox_problems ?? []])

{{-- Needs attention: owned by this page (the dashboard shows a one-line
     summary linking here). Same cached list the dashboard counts from, so
     the two never disagree; snoozed novels are listed under it. --}}
@php
    $nh = app(\App\Services\NovelHealth::class);
    $attention = \Illuminate\Support\Facades\Cache::remember('dashboard_attention', 900, fn() => $nh->needingAttention());
    $snoozed = $nh->snoozed();
@endphp
{{-- Needs attention (handoff §4): 2px warning left border, tinted header,
     count chip, title / reason / mono source per row. --}}
@if(count($attention) > 0)
    <section class="attention-panel mb-4" id="attentionPanel" aria-labelledby="attentionTitle">
        <div class="attention-header">
            <x-icon name="triangle-alert" :size="16" class="icon attention-icon" />
            <span class="attention-title" id="attentionTitle">Needs attention</span>
            <span class="chip-count" id="attentionCount">{{ count($attention) }}</span>
        </div>
        <div class="attention-list">
            @foreach($attention as $item)
                @php
                    $host = !empty($item['url']) ? parse_url($item['url'], PHP_URL_HOST) : null;
                    $host = $host ? preg_replace('/^www\./', '', $host) : null;
                @endphp
                <div class="attention-row">
                    <div class="attention-row-body">
                        <a href="{{ route('novels.show', $item['id']) }}" class="attention-row-title">{{ $item['name'] }}</a>
                        <span class="attention-row-reason">{{ $item['reason'] }}</span>
                        @if(!empty($item['note']))
                            <span class="attention-row-reason" data-rehome-note>{{ $item['note'] }}</span>
                        @endif
                        <span class="attention-row-source">{{ $host ?? 'no source url configured' }}</span>
                    </div>
                    <div class="attention-row-actions">
                        @if(!empty($item['url']))
                            <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="btn btn-outline-warning">Test source <x-icon name="external-link" :size="13" /></a>
                        @endif
                        <button type="button" class="btn btn-secondary snooze-btn" data-id="{{ $item['id'] }}" data-url="{{ route('novels.attention_snooze', $item['id']) }}" title="Hide from this panel for 7 days. Downloads keep running.">Snooze 7 days</button>
                    </div>
                </div>
            @endforeach
        </div>
        @include('partials.snoozed-note', ['snoozed' => $snoozed ?? collect()])
    </section>
@elseif(($snoozed ?? collect())->isNotEmpty())
    <div class="mb-4">@include('partials.snoozed-note', ['snoozed' => $snoozed])</div>
@endif

{{-- Download pace: the adaptive per-host pace (App\Scraping\HostPace). --}}
<div class="card mb-4" id="downloadPace">
    <div class="panel-head">
        <h2 class="panel-title">
            Download pace
            <span class="count-chip">{{ ($pace_adaptive ?? true) ? 'adaptive' : 'fixed' }}</span>
        </h2>
    </div>
    @if(count($host_pace ?? []))
        <div class="table-responsive">
            <table class="table align-middle table-responsive-cards">
                <caption class="visually-hidden">Delay between chapter requests per site</caption>
                <thead>
                    <tr>
                        <th>Site</th>
                        <th>Delay now</th>
                        <th>Fastest allowed</th>
                        <th>Learned floor</th>
                        <th>Last slowdown</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($host_pace as $row)
                        <tr>
                            <td class="mono-figure" data-label="Site">{{ \App\Services\DownloadLanes::label($row['host']) }}</td>
                            <td class="mono-figure" data-label="Delay now">{{ $row['range'][0] }}–{{ $row['range'][1] }} s</td>
                            <td class="mono-figure" data-label="Fastest allowed">{{ $row['adaptive'] ? rtrim(rtrim(number_format($row['fastest'], 1), '0'), '.') . ' s' : '—' }}</td>
                            <td class="mono-muted" data-label="Learned floor">
                                @if($row['floor'] !== null)
                                    {{ $row['floor'] }} s until {{ $row['floor_until']->format('j M H:i') }}
                                @else
                                    none
                                @endif
                            </td>
                            <td class="mono-muted" data-label="Last slowdown">
                                @if($row['last_slowdown_at'])
                                    {{ match ($row['last_slowdown_reason']) {
                                        'rate_limited' => 'rate limited (HTTP 429/503)',
                                        'cloudflare' => 'Cloudflare challenge',
                                        'fetch_failed' => 'failed fetch',
                                        default => $row['last_slowdown_reason'] ?? 'unknown',
                                    } }}, {{ $row['last_slowdown_at']->diffForHumans() }}
                                @else
                                    never
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="card-body">
            <p class="text-muted mb-0">No chapter downloads recorded yet — each site starts at the min delay from Settings.</p>
        </div>
    @endif
</div>

{{-- Chapters parked because the source lists them but does not serve them,
     and manga chapters set aside because no source has them (MangaFallback::unavailableNovels()). --}}
@if(($parked_novels ?? collect())->isNotEmpty())
    {{-- Per series: what the manga fallback (manga:fill-missing) is doing about it. --}}
    @php $fallbackNotes = \App\Scraping\MangaFallback::healthNotes($parked_novels->modelKeys()); @endphp
    <div class="card mb-4" id="parkedChapters">
        <div class="panel-head">
            <h2 class="panel-title">
                Not available on the source
                <span class="count-chip">{{ number_format($parked_novels->sum('parked_count')) }}</span>
            </h2>
        </div>
        <div class="table-responsive">
            <table class="table align-middle table-responsive-cards">
                <caption class="visually-hidden">Series with chapters the source lists but does not serve, or no source has</caption>
                <thead>
                    <tr>
                        <th>Series</th>
                        <th>Chapters</th>
                        <th>Source answers</th>
                        <th>Next re-check</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($parked_novels as $parked)
                        <tr>
                            <td data-label="Novel">
                                <a href="{{ route('novels.show', $parked->id) }}">{{ $parked->name }}</a>
                                @if(!empty($fallbackNotes[$parked->id]))
                                    <div class="text-muted small" data-fallback-note>{{ $fallbackNotes[$parked->id] }}</div>
                                @endif
                            </td>
                            <td class="mono-figure" data-label="Chapters">{{ number_format($parked->parked_count) }}</td>
                            @php $recheckAt = $parked->panel_recheck_at ?? $parked->source_recheck_at; @endphp
                            <td data-label="Source answers">{{ $parked->panel_reason ?? \App\Scraping\SourceUnavailable::reasonWords($parked->parked_reasons) }}</td>
                            <td class="mono-muted" data-label="Next re-check">{{ $recheckAt ? $recheckAt->format('j M Y H:i') : 'next run' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif

<div class="card">
    <div class="panel-head">
        <h2 class="panel-title">
            Failed jobs
            <span class="count-chip {{ $failed_jobs->count() ? 'is-danger' : '' }}">{{ number_format($failed_jobs->count()) }}</span>
        </h2>
        @if($failed_jobs->count())
            <div class="panel-tools">
                <button type="button" id="retryAll" class="btn btn-secondary btn-sm">Retry all</button>
                <button type="button" id="flushAll" class="btn btn-danger btn-sm">Delete all</button>
            </div>
        @endif
    </div>
    @if($failed_jobs->count())
        <div class="table-responsive">
            <table class="table table-hover align-middle table-responsive-cards">
                <caption class="visually-hidden">Failed queue jobs</caption>
                <thead>
                    <tr>
                        <th style="width: 130px;">Queue</th>
                        <th style="width: 150px;">Failed</th>
                        <th>Error</th>
                        <th style="width: 230px;"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($failed_jobs as $job)
                        <tr data-uuid="{{ $job->uuid }}">
                            <td class="mono-figure" data-label="Queue">{{ $job->queue }}</td>
                            <td class="mono-muted text-nowrap" data-label="Failed">{{ \Carbon\Carbon::parse($job->failed_at)->diffForHumans() }}</td>
                            <td class="cell-block" data-label="Error"><span class="job-error">{{ Str::limit($job->exception, 120) }}</span></td>
                            <td class="cell-actions">
                                <div class="job-actions">
                                    <button type="button" class="btn btn-secondary job-details" data-uuid="{{ $job->uuid }}">Details</button>
                                    <button type="button" class="btn btn-secondary job-retry" data-uuid="{{ $job->uuid }}">Retry</button>
                                    <button type="button" class="btn btn-danger job-forget" data-uuid="{{ $job->uuid }}">Delete</button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="card-body">
            <p class="text-muted mb-0">No failed jobs — everything the queue has picked up has completed.</p>
        </div>
    @endif
</div>

{{-- Failed job detail modal --}}
<div class="modal fade" id="jobModal" tabindex="-1" aria-hidden="true" aria-labelledby="jobModalTitle">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="jobModalTitle">Failed job</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <dl class="kv-grid mb-4">
                    <dt>Command</dt><dd id="jmCommand"></dd>
                    <dt>Params</dt><dd id="jmParams"></dd>
                    <dt>Queue</dt><dd id="jmQueue"></dd>
                    <dt>Failed</dt><dd id="jmFailed"></dd>
                </dl>
                <div class="label-caption mb-2">Exception</div>
                <pre id="jmException" class="trace-pane"></pre>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="jmRetry">Retry</button>
                <button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function(){

    const panel = document.getElementById('attentionPanel');
    const countChip = document.getElementById('attentionCount');

    // "Snooze 7 days" hides the row from the panel for a week. It never
    // pauses the novel — downloads keep running — and never navigates: the
    // row fades out in place and the count chip updates.
    document.querySelectorAll('.snooze-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            btn.disabled = true;

            try {
                const { ok, data } = await Novarr.api('POST', btn.dataset.url, { days: 7 });

                if (ok && data.success) {
                    const row = btn.closest('.attention-row');
                    const finish = () => {
                        row?.remove();
                        const left = panel ? panel.querySelectorAll('.attention-row').length : 0;
                        if (countChip) countChip.textContent = left;
                        if (!left) panel?.remove();
                    };
                    if (row && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                        row.classList.add('is-leaving');
                        row.addEventListener('transitionend', finish, { once: true });
                        setTimeout(finish, 400); // fallback if transitionend never fires
                    } else {
                        finish();
                    }

                    Novarr.showToast(data.message || 'Snoozed for 7 days.', 'success');
                } else {
                    btn.disabled = false;
                    Novarr.showToast(data.message || 'Could not snooze this novel.', 'danger');
                }
            } catch (err) {
                btn.disabled = false;
                Novarr.showToast('Error: ' + err.message, 'danger');
            }
        });
    });

})();
</script>
<script>
(() => {
    // A write on the failed jobs: whether it worked, with a toast when it did not.
    const post = async (url) => {
        try {
            const { ok, status, data } = await Novarr.api('POST', url);
            if (!ok) Novarr.showToast(data.message || `That did not work (${status}).`, 'danger');
            return ok;
        } catch (err) {
            Novarr.showToast('Error: ' + err.message, 'danger');
            return false;
        }
    };

    // Details modal — instantiate lazily (window.bootstrap is set by the
    // deferred module, which runs after this inline script on first load).
    let modalUuid = null;
    const modalEl = document.getElementById('jobModal');
    const getModal = () => window.bootstrap.Modal.getOrCreateInstance(modalEl);

    document.querySelectorAll('.job-details').forEach(b => b.addEventListener('click', async () => {
        try {
            const data = await fetch(`/health/job/${b.dataset.uuid}`, { headers: { 'Accept': 'application/json' } }).then(r => r.json());
            if (!data.success) { Novarr.showToast('Could not load job.', 'danger'); return; }
            modalUuid = data.uuid;
            document.getElementById('jmCommand').textContent = data.command || '—';
            document.getElementById('jmParams').textContent = data.params || '—';
            document.getElementById('jmQueue').textContent = data.queue;
            document.getElementById('jmFailed').textContent = data.failed_at;
            document.getElementById('jmException').textContent = data.exception;
            getModal().show();
        } catch (err) {
            Novarr.showToast('Error: ' + err.message, 'danger');
        }
    }));

    document.getElementById('jmRetry')?.addEventListener('click', async () => {
        if (!modalUuid) return;
        if (!await post(`/health/retry/${modalUuid}`)) return;
        Novarr.showToast('Job re-queued.', 'success');
        getModal().hide();
        document.querySelector(`tr[data-uuid="${modalUuid}"]`)?.remove();
    });

    document.querySelectorAll('.job-retry').forEach(b => b.addEventListener('click', async () => {
        if (!await post(`/health/retry/${b.dataset.uuid}`)) return;
        Novarr.showToast('Job re-queued.', 'success');
        b.closest('tr').remove();
    }));
    document.querySelectorAll('.job-forget').forEach(b => b.addEventListener('click', async () => {
        if (!await post(`/health/forget/${b.dataset.uuid}`)) return;
        b.closest('tr').remove();
    }));
    document.getElementById('retryAll')?.addEventListener('click', async () => {
        if (!await Novarr.confirmDialog('Re-queue every failed job?', { title: 'Retry all failed jobs', confirmText: 'Retry all' })) return;
        if (!await post('{{ route('health.retry_all') }}')) return;
        Novarr.showToast('All failed jobs re-queued.', 'success');
        setTimeout(() => location.reload(), 800);
    });
    document.getElementById('flushAll')?.addEventListener('click', async () => {
        if (!await Novarr.confirmDialog('Delete all failed job records?', { title: 'Flush failed jobs', confirmText: 'Delete', danger: true })) return;
        if (!await post('{{ route('health.flush') }}')) return;
        setTimeout(() => location.reload(), 500);
    });

    // Async FlareSolverr check (reuses the settings test endpoint). A plain
    // fetch: it runs while the page loads, so its token is fresh, and before
    // the module that sets window.Novarr.
    fetch('{{ route('settings.test_flaresolverr') }}', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
    }).then(r => r.json()).then(data => {
        document.getElementById('flareValue').textContent = data.success ? 'OK' : 'DOWN';
        document.getElementById('flareValue').className = 'dash-stat-value ' + (data.success ? 'value-success' : 'value-danger');
        document.getElementById('flareMsg').textContent = data.message;
    }).catch(() => {
        document.getElementById('flareValue').textContent = 'DOWN';
        document.getElementById('flareValue').className = 'dash-stat-value value-danger';
        document.getElementById('flareMsg').textContent = 'Check failed';
    });
})();
</script>
@endpush
