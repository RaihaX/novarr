{{--
    The Find panel's templates (cloned and filled by resources/js/requests-find.js)
    and its two dialogs: request a result (an optional note; Book and / or
    Audiobook for a book) and request by title. Included once by each page
    that has the Find panel (requests/_find).
--}}
@php
    // The owner's note is their own: not "for the owner" (CurrentReader::isOwner()).
    $noteLabel = app(\App\Support\CurrentReader::class)->isOwner() ? 'Note' : 'Note for the owner';
@endphp
{{-- A search result: the Discover card, with its one action below. --}}
<template id="reqResultTpl">
    <li class="disc-card req-card">
        <div class="disc-cover-wrap">
            <x-cover :novel="['name' => 'Title', 'author' => 'Author']" decorative />
        </div>
        <span class="disc-title req-card-title"></span>
        <div class="disc-meta"><span class="disc-author"></span></div>
        <p class="req-series" hidden></p>
        <p class="req-sources"></p>
        <p class="disc-synopsis"></p>
        <div class="req-card-action"></div>
    </li>
</template>

{{-- A shelf card: cover, title, author, one muted line, the action. No synopsis
     (the request dialog shows it). --}}
<template id="reqShelfTpl">
    <li class="disc-card req-card req-shelf-card">
        <div class="disc-cover-wrap req-shelf-cover">
            <x-cover :novel="['name' => 'Title', 'author' => 'Author']" decorative />
        </div>
        <span class="disc-title req-card-title"></span>
        <div class="disc-meta"><span class="disc-author"></span></div>
        <p class="req-shelf-meta"></p>
        <div class="req-card-action"></div>
    </li>
</template>

{{-- Request a search result or a shelf card: an optional note. A shelf card
     also shows its synopsis and meta line (the card has no room for them). --}}
<div class="modal fade" id="reqNoteDialog" tabindex="-1" aria-hidden="true" aria-labelledby="reqNoteTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="reqNoteForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="reqNoteTitle">Request</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                {{-- An error not about one field (requests-dom.js makeDialog()); a field's sits under it. --}}
                <div class="alert alert-danger form-errors-summary req-dialog-error" role="alert" tabindex="-1" hidden></div>
                <p class="req-dialog-subject" id="reqNoteSubject"></p>
                <p class="req-dialog-meta" id="reqNoteMeta" hidden></p>
                <p class="req-dialog-synopsis" id="reqNoteSynopsis" hidden></p>
                {{-- A book, when audiobooks can be asked for: Book and / or Audiobook (requests.js fills it;
                     one request per format, a box that cannot be asked for disabled with why). --}}
                <fieldset class="mb-3" id="reqNoteFormats" hidden>
                    <legend class="form-label">Ask for</legend>
                    <div class="req-radio-row" id="reqNoteFormatList"></div>
                </fieldset>
                <label class="form-label" for="reqNoteText">{{ $noteLabel }} <span class="text-muted">(optional)</span></label>
                <textarea class="form-control" id="reqNoteText" name="note" rows="3" maxlength="500" aria-describedby="reqNoteCount"></textarea>
                <div class="form-text" id="reqNoteCount">0 / 500</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Request</button>
            </div>
        </form>
    </div>
</div>

{{-- Request by title (free text). --}}
<div class="modal fade" id="reqFreeDialog" tabindex="-1" aria-hidden="true" aria-labelledby="reqFreeTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="reqFreeForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="reqFreeTitle">Request by title</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                {{-- An error not about one field (requests-dom.js makeDialog()); a field's sits under it. --}}
                <div class="alert alert-danger form-errors-summary req-dialog-error" role="alert" tabindex="-1" hidden></div>
                <div class="mb-3">
                    <label class="form-label" for="reqFreeName">Title</label>
                    <input type="text" class="form-control" id="reqFreeName" name="title" maxlength="255" required autocomplete="off">
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label">Kind</legend>
                    <div class="req-radio-row">
                        <label class="req-radio"><input type="radio" name="medium" value="book" checked> Book</label>
                        <label class="req-radio"><input type="radio" name="medium" value="novel"> Web Novel</label>
                        <label class="req-radio"><input type="radio" name="medium" value="manga"> Manga</label>
                        <label class="req-radio"><input type="radio" name="medium" value="comic"> Comic</label>
                        <label class="req-radio"><input type="radio" name="medium" value="audiobook"> Audiobook</label>
                    </div>
                </fieldset>
                <div class="mb-3">
                    <label class="form-label" for="reqFreeLink">Link <span class="text-muted">(optional)</span></label>
                    <input type="url" class="form-control" id="reqFreeLink" name="link" maxlength="2048" inputmode="url" placeholder="https://" aria-describedby="reqFreeLinkHelp">
                    <div class="form-text" id="reqFreeLinkHelp">Where you read about it. @owner It is kept as text, never opened. @else The owner sees it as text; it is never opened for you. @endowner</div>
                </div>
                <label class="form-label" for="reqFreeNote">{{ $noteLabel }} <span class="text-muted">(optional)</span></label>
                <textarea class="form-control" id="reqFreeNote" name="note" rows="3" maxlength="500" aria-describedby="reqFreeCount"></textarea>
                <div class="form-text" id="reqFreeCount">0 / 500</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Request</button>
            </div>
        </form>
    </div>
</div>
