{{-- A foreign-language audiobook's badge ("German"): $language, the audiobook's
     ISO 639-1 code. Nothing for one in the library's language or unknown
     (App\Audiobooks\AudiobookLanguage). --}}
@if($abLanguage = \App\Audiobooks\AudiobookLanguage::foreignCode($language ?? null))
    <span class="ab-lang" data-ab-language="{{ $abLanguage }}" title="Not in the library's language: it answers no request">{{ \App\Audiobooks\AudiobookLanguage::name($abLanguage) }}</span>
@endif
