{{--
    Upload comic files (owner): resources/js/comic-upload.js sends each file
    in chunks into the comics inbox (App\Comics\ComicUploads); its scan is
    queued at once. Bound to $novel when given ("Upload issues" on its page:
    each name is checked against the series first); otherwise the importer
    makes or joins the series by name.

    @include('comics._upload', ['novel' => ?Novel, 'config' => ComicUploadController::config(), 'uploads' => recent ComicUpload rows])
--}}
@php
    $cuFormats = implode(', ', array_map(fn ($e) => '.' . $e, $config['formats']));
    $cuId = 'comicUpload' . ($novel?->id ?? '');
@endphp
<div class="abu cu" data-comic-upload data-config='@json($config)' id="{{ $cuId }}">
    <div class="abu-drop" data-cu-drop>
        <x-icon name="upload" :size="22" />
        <p class="abu-drop-title mb-1">{{ $novel ? 'Drag this series’ issues here' : 'Drag comic files here' }}</p>
        <p class="form-text mb-2">
            {{ $cuFormats }} files, up to {{ \App\Audiobooks\AudiobookUploads::human($config['max_file']) }} each, several at once.
            @if($novel)
                They go into <strong>{{ $novel->name }}</strong> and fill its missing issues by number.
            @else
                Each joins the series of its name (or starts a new one), as a file dropped into the comics inbox does.
            @endif
        </p>
        <label class="btn btn-secondary btn-sm mb-0">
            Choose files
            <input type="file" class="visually-hidden" multiple data-cu-files
                   accept="{{ implode(',', array_map(fn ($e) => '.' . $e, $config['formats'])) }}">
        </label>
    </div>
    <p class="abu-status" data-cu-note role="status" aria-live="polite"></p>
    <ol class="abu-files cu-files" data-cu-list aria-label="Files to upload"></ol>
    <div class="abu-actions">
        <button type="button" class="btn btn-primary" data-cu-start hidden>Upload</button>
    </div>

    @if($uploads->isNotEmpty())
        <h3 class="cu-recent-title">Uploaded</h3>
        <ul class="ab-list cu-recent" data-cu-recent>
            @foreach($uploads as $u)
                <li class="ab-row" data-comic-upload-row="{{ $u->id }}">
                    <div class="ab-row-body">
                        <span class="ab-row-title">{{ $u->file_name }}</span>
                        <span class="ab-row-meta {{ $u->status === \App\ComicUpload::STATUS_FAILED ? 'cu-failed' : '' }}">{{ $u->statusLine() }} · {{ $u->updated_at?->diffForHumans() }}</span>
                    </div>
                    @if($u->status === \App\ComicUpload::STATUS_IMPORTED && $u->imported_novel_id && !$novel)
                        <a class="btn btn-sm btn-secondary" href="{{ route('novels.show', $u->imported_novel_id) }}">Open</a>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
