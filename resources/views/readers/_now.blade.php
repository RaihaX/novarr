{{-- Readers → Reading now (App\Services\ReaderActivity::readingNow() and
     listeningNow()): a reading position or audiobook position written in
     the last few minutes, one of each per reader. Rendered on the page and
     by GET /readers/now for the 30-second refresh, so both always look the
     same. $names: accounts keyed by id; $listening (optional): who is
     listening; $medium (optional): the page's medium view. --}}
@php
    use App\Services\ReaderActivity;
    $minutes = ReaderActivity::NOW_MINUTES;
    $listening = $listening ?? collect();
    $medium = $medium ?? null;
    $audioOnly = $medium === ReaderActivity::AUDIOBOOK;
    $nobody = $now->isEmpty() && $listening->isEmpty();
@endphp
<div class="dash-panel-head">
    <h2 class="dash-panel-title" id="nowTitle">{{ $audioOnly ? 'Listening now' : 'Reading now' }}</h2>
    <div class="dash-panel-tools">
        @unless($audioOnly)
            <span class="chip-mono {{ $now->isNotEmpty() ? 'chip-mono-success' : '' }}" title="Readers with a position in the last {{ $minutes }} minutes">{{ number_format($now->count()) }} READING</span>
        @endunless
        @if($audioOnly || $listening->isNotEmpty())
            <span class="chip-mono {{ $listening->isNotEmpty() ? 'chip-mono-success' : '' }}" title="Readers with an audiobook position in the last {{ $minutes }} minutes">{{ number_format($listening->count()) }} LISTENING</span>
        @endif
    </div>
</div>
@if($nobody)
    <p class="dash-panel-empty mb-0" data-reading-now-empty>{{ $audioOnly ? 'Nobody is listening right now.' : 'Nobody is reading right now.' }}</p>
@else
    <ul class="reader-now-list" data-reading-now>
        @foreach($now as $item)
            @php
                $who = $names[$item->user_id] ?? null;
                $deviceLabel = $item->device_name ?? $item->client;
                $clientTitle = $item->device_name && $item->client && $item->client !== $item->device_name ? $item->client : null;
                $noun = ReaderActivity::unit($item->medium ?? 'novel', 1);
            @endphp
            <li class="reader-now">
                <a href="{{ route('novels.show', $item->novel->id) }}" class="reader-now-cover" tabindex="-1" aria-hidden="true">
                    <x-cover :novel="$item->novel" size="sm" decorative />
                </a>
                <div class="reader-now-main">
                    <span class="reader-now-who">
                        @if($who)
                            <a href="{{ route('readers.show', $who->id) }}">{{ $who->name }}</a>
                        @else
                            Deleted account
                        @endif
                        <span class="badge badge-muted reader-medium-badge">{{ ReaderActivity::mediumLabel($item->medium ?? 'novel') }}</span>
                    </span>
                    <a href="{{ route('novels.show', $item->novel->id) }}" class="reader-now-series">{{ $item->novel->name }}</a>
                    <span class="reader-now-chapter" @if($item->chapter->label) title="{{ $item->chapter->label }}" @endif>{{ $item->number !== '' ? ucfirst($noun) . ' ' . $item->number : ($item->chapter->label ?: 'A ' . $noun) }}</span>
                    @if($item->progress !== null)
                        <div class="progress progress-reading reader-now-progress" role="progressbar" aria-label="Progress in this {{ $noun }}" aria-valuenow="{{ $item->progress }}" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar" style="width: {{ $item->progress }}%"></div>
                        </div>
                    @endif
                    <span class="reader-now-meta mono-muted">
                        @if($item->progress !== null){{ $item->progress }}% · @endif
                        @if($deviceLabel)<span class="reader-device-name" @if($clientTitle) title="{{ $clientTitle }}" @endif>{{ $deviceLabel }}</span> · @endif
                        @if($item->ip)<span class="reader-ip">{{ $item->ip }}</span> · @endif
                        <time datetime="{{ $item->at->toIso8601String() }}">{{ $item->minutes < 1 ? 'just now' : $item->minutes . ' min ago' }}</time>
                    </span>
                    @if($item->public)
                        <span class="reader-now-flags"><span class="chip-mono chip-mono-pending reader-chip-public">Public address</span></span>
                    @endif
                </div>
            </li>
        @endforeach
        @foreach($listening as $item)
            @php
                $who = $names[$item->user_id] ?? null;
                $deviceLabel = $item->device_name ?? $item->client;
                $clientTitle = $item->device_name && $item->client && $item->client !== $item->device_name ? $item->client : null;
                $cover = $item->audiobook->coverUrl('sm');
            @endphp
            <li class="reader-now is-listening" data-listening-now="{{ $item->user_id }}">
                <a href="{{ route('audiobooks.show', $item->audiobook->id) }}" class="reader-now-cover" tabindex="-1" aria-hidden="true">
                    <x-cover :novel="['name' => $item->title, 'author' => $item->audiobook->displayAuthor(), 'cover' => $cover]" size="sm" decorative />
                </a>
                <div class="reader-now-main">
                    <span class="reader-now-who">
                        @if($who)
                            <a href="{{ route('readers.show', $who->id) }}">{{ $who->name }}</a>
                        @else
                            Deleted account
                        @endif
                        <span class="badge badge-accent reader-medium-badge"><x-icon name="headphones" :size="11" /> Listening</span>
                    </span>
                    <a href="{{ route('audiobooks.show', $item->audiobook->id) }}" class="reader-now-series">{{ $item->title }}</a>
                    <span class="reader-now-chapter">Audiobook · at {{ \App\Support\StatsMath::duration(intdiv($item->position_ms, 1000)) }}</span>
                    @if($item->progress !== null)
                        <div class="progress progress-reading reader-now-progress" role="progressbar" aria-label="Progress in this audiobook" aria-valuenow="{{ $item->progress }}" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar" style="width: {{ $item->progress }}%"></div>
                        </div>
                    @endif
                    <span class="reader-now-meta mono-muted">
                        @if($item->progress !== null){{ $item->progress }}% · @endif
                        @if($deviceLabel)<span class="reader-device-name" @if($clientTitle) title="{{ $clientTitle }}" @endif>{{ $deviceLabel }}</span> · @endif
                        @if($item->ip)<span class="reader-ip">{{ $item->ip }}</span> · @endif
                        <time datetime="{{ $item->at->toIso8601String() }}">{{ $item->minutes < 1 ? 'just now' : $item->minutes . ' min ago' }}</time>
                    </span>
                </div>
            </li>
        @endforeach
    </ul>
@endif
