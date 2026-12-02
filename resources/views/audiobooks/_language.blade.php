{{-- An audiobook's language tag (App\Audiobooks\AudiobookLanguage::tagCode(), the API's
     foreign_language): $language, the audiobook's ISO 639-1 code (null: unknown, counts as the
     library's); $novelId, its book (null: none). "German" for one in another language than the
     library's; "English" for one in the library's language whose book also has one in another
     language (so the two are told apart); nothing otherwise. --}}
@if($abLanguage = \App\Audiobooks\AudiobookLanguage::tagCode($language ?? null, isset($novelId) && $novelId !== null ? (int) $novelId : null))
    @if(\App\Audiobooks\AudiobookLanguage::foreignCode($language ?? null) !== null)
        <span class="ab-lang" data-ab-language="{{ $abLanguage }}" title="Not in the library's language: it answers no request">{{ \App\Audiobooks\AudiobookLanguage::name($abLanguage) }}</span>
    @else
        <span class="ab-lang" data-ab-language="{{ $abLanguage }}" data-ab-language-library title="This book also has an audiobook in another language">{{ \App\Audiobooks\AudiobookLanguage::name($abLanguage) }}</span>
    @endif
@endif
