{{-- The owner sets an audiobook's language ($audiobook): AudiobookController::language().
     Another language than the library's fulfils no request and leaves its book's
     audiobook wanted; Unknown counts as the library's. --}}
<form method="POST" action="{{ route('audiobooks.manage.language', $audiobook->id) }}" class="ab-lang-form" id="audiobookLanguageForm">
    @csrf
    <label for="audiobookLanguage" class="ab-meta">Language</label>
    <select name="language" id="audiobookLanguage" class="form-select form-select-sm @error('language') is-invalid @enderror" @error('language') aria-describedby="audiobookLanguageError" @enderror>
        <option value="" @selected($audiobook->language === null)>Unknown</option>
        @foreach(\App\Audiobooks\AudiobookLanguage::CHOICES as $code)
            <option value="{{ $code }}" @selected($audiobook->language === $code)>{{ \App\Audiobooks\AudiobookLanguage::name($code) }}</option>
        @endforeach
    </select>
    <button type="submit" class="btn btn-sm btn-secondary">Save</button>
    @if($audiobook->language_source && $audiobook->language_source !== \App\Audiobooks\AudiobookLanguage::SOURCE_MANUAL)
        <span class="ab-meta">Found from its {{ ['tags' => 'files', 'name' => 'name', 'text' => 'chapter titles', 'audible' => 'Audible entry'][$audiobook->language_source] ?? $audiobook->language_source }}</span>
    @endif
    @error('language')<span class="invalid-feedback d-block" id="audiobookLanguageError">{{ $message }}</span>@enderror
</form>
