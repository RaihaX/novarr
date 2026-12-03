{{-- Import a finished (or failed) download by hand (DownloadController::import()):
     an ebook into a book a reader asked for (request_id), chosen by title;
     an audiobook into a book, a comic into a comic series (novel_id). --}}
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
    @else
        {{-- Books and comic series can run to thousands: no list here (yet); the number picks another. --}}
        <span class="dl-import-label">Import as</span>
        <span class="dl-import-current">{{ $grab->novel?->name ?? ($grab->kind === 'comic' ? 'the series the next scan matches' : 'the book the next scan matches') }}</span>
        <input type="number" min="1" class="form-control form-control-sm" name="novel_id" value="{{ $grab->novel_id }}"
               aria-label="Or another {{ $kindNoun }}, by its number" placeholder="{{ $grab->kind === 'comic' ? 'Series #' : 'Book #' }}">
    @endif
    <button type="submit" class="btn btn-sm btn-secondary">Import</button>
</form>
