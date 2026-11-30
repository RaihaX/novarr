{{-- Readers → By medium (App\Services\ReaderActivity::overview()['media']):
     one row per medium, always all five in order, each figure in the
     medium's unit (chapters, issues for comics, time listened for
     audiobooks). A medium nobody used shows muted zeros, never a missing row.
       $media       [medium => {today, week, month, total, readers}]
       $windowDays  the window (30)
       $mediumLink  fn(string $medium): string — where each medium's name links
       $showReaders false on one reader's page (default true)
       $caption     the table's (visually hidden) caption --}}
@php
    use App\Services\ReaderActivity;
    $showReaders = $showReaders ?? true;
@endphp
<div class="card mb-4" id="byMedium">
    <div class="panel-head">
        <h2 class="panel-title">By medium</h2>
        <span class="chart-note">Chapters, issues for comics, time for audiobooks</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle table-responsive-cards reader-media-table mb-0">
            <caption class="visually-hidden">{{ $caption }}</caption>
            <thead>
                <tr>
                    <th>Medium</th>
                    <th class="text-end">Today</th>
                    <th class="text-end">7 days</th>
                    <th class="text-end">{{ $windowDays }} days</th>
                    <th class="text-end">All-time</th>
                    @if($showReaders)<th class="text-end">Readers</th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach(ReaderActivity::MEDIA as $m)
                    @php
                        $row = $media[$m] ?? ['today' => 0, 'week' => 0, 'month' => 0, 'total' => 0, 'readers' => 0];
                        $used = $row['total'] > 0 || $row['month'] > 0;
                        $cell = function (int $v) use ($m) {
                            return $m === ReaderActivity::AUDIOBOOK
                                ? e(ReaderActivity::figure($m, $v))
                                : e(number_format($v)) . ' <span class="reader-unit">' . e(ReaderActivity::unit($m, $v)) . '</span>';
                        };
                    @endphp
                    <tr data-medium="{{ $m }}" class="{{ $used ? '' : 'is-unused' }}">
                        <td class="cell-primary">
                            <span class="legend-dot {{ ReaderActivity::mediumTone($m) }}" aria-hidden="true"></span>
                            <a href="{{ $mediumLink($m) }}">{{ ReaderActivity::mediumLabel($m) }}</a>
                        </td>
                        @foreach(['today' => 'Today', 'week' => '7 days', 'month' => $windowDays . ' days', 'total' => 'All-time'] as $key => $label)
                            <td class="text-end" data-label="{{ $label }}"><span class="mono-figure {{ $row[$key] > 0 ? '' : 'text-muted' }}" data-figure="{{ $key }}">{!! $cell($row[$key]) !!}</span></td>
                        @endforeach
                        @if($showReaders)
                            <td class="text-end" data-label="Readers"><span class="mono-figure {{ $row['readers'] > 0 ? '' : 'text-muted' }}" data-figure="readers">{{ number_format($row['readers']) }}</span></td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
