{{-- Import a finished (or failed) download by hand (DownloadController::import()):
     an ebook into a book a reader asked for (request_id), chosen by title;
     an audiobook into a book, a comic into a comic series (novel_id), by
     title too unless the library has too many to list. --}}
@php
    $importId = 'importAs' . $grab->id;
    $kindNoun = $grab->kind === 'comic' ? 'comic series' : 'book';
@endphp
<form method="POST" action="{{ route('downloads.grabs.import', $grab->id) }}" class="dl-import">
    @csrf
    @if($grab->kind === 'ebook')
        <label class="dl-import-label" for="{{ $importId }}">Import as</label>
        <select class="form-select form-select-sm" id="{{ $importId }}" name="request_id">
            <option value="" @selected(!isset($importRequests[(int) $grab->novel_request_id]))>A new book to check and add</option>
            @foreach($importRequests as $requestId => $requestLabel)
                <option value="{{ $requestId }}" @selected($requestId === (int) $grab->novel_request_id)>{{ $requestLabel }}</option>
            @endforeach
        </select>
    @elseif(is_array($novelTargets = $grab->kind === 'comic' ? ($importComics ?? null) : ($importBooks ?? null)))
        <label class="dl-import-label" for="{{ $importId }}">Import as</label>
        <select class="form-select form-select-sm" id="{{ $importId }}" name="novel_id">
            <option value="" @selected(!isset($novelTargets[(int) $grab->novel_id]))>{{ $grab->kind === 'comic' ? 'The series the next scan matches' : 'The book the next scan matches' }}</option>
            @foreach($novelTargets as $novelId => $novelLabel)
                <option value="{{ $novelId }}" @selected($novelId === (int) $grab->novel_id)>{{ $novelLabel }}</option>
            @endforeach
        </select>
    @else
        {{-- More books or comic series than a list can hold (DownloadController::$importListMax): the number picks another. --}}
        <span class="dl-import-label">Import as</span>
        <span class="dl-import-current">{{ $grab->novel?->name ?? ($grab->kind === 'comic' ? 'the series the next scan matches' : 'the book the next scan matches') }}</span>
        <input type="number" min="1" class="form-control form-control-sm" name="novel_id" value="{{ $grab->novel_id }}"
               aria-label="Or another {{ $kindNoun }}, by its number" placeholder="{{ $grab->kind === 'comic' ? 'Series #' : 'Book #' }}">
    @endif
    <button type="submit" class="btn btn-sm btn-secondary">Import</button>
</form>
