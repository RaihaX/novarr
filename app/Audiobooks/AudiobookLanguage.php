<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\Downloads\ReleaseRanking;
use Illuminate\Database\Eloquent\Builder;

/**
 * An audiobook's language (audiobooks.language, ISO 639-1, and
 * language_source). Null is unknown, and unknown everywhere counts as the
 * library's language (wanted(): novarr.downloads.language, "en" by
 * default). An audiobook in another language (isForeign()) stays in the
 * library and on its book, but answers nothing: it fulfils no audiobook
 * request (App\Services\Requests\Requests), and the book's audiobook is
 * still wanted (App\Downloads\WantedList, App\Audiobooks\ForeignAudiobooks).
 *
 * detect() reads what is known of an audiobook, strongest first:
 *   1. what a catalogue or the files say outright: Audible's language for
 *      the product its ASIN names (source audible), else a language tag in
 *      the files (source tags; "und" is none). An ENGLISH tag is taken only
 *      after 2 and 3 found nothing: tools stamp "eng" on files of any
 *      language, while a foreign tag is always deliberate;
 *   2. a marker in its title, original title or source (release) name
 *      (ReleaseRanking::languageMarkers(), the downloads' own list:
 *      "ungekürzt", "Hörbuch", "lu par"…), a word of the work's own title
 *      never counting ("The German Girl"); source name;
 *   3. the words of its chapter titles and description: a stop-word vote
 *      (TEXT_WORDS), taken only when one language CLEARLY wins: at least
 *      TEXT_MIN_VOTES votes in all, the winner with at least TEXT_SHARE of
 *      them and twice as many as the next; source text.
 * Pure (no queries): factsFor() gathers the facts of a stored audiobook.
 *
 * tagCode() / tag() are the one rule for the language tag an audiobook
 * shows (web and API): its language when foreign, the library's when its
 * book also has one in another language, else none. They read the cached
 * set of such books (AudiobookLibrary) unless given it.
 */
final class AudiobookLanguage
{
    public const SOURCE_TAGS = 'tags';
    public const SOURCE_NAME = 'name';
    public const SOURCE_TEXT = 'text';
    public const SOURCE_AUDIBLE = 'audible';
    public const SOURCE_MANUAL = 'manual';

    /** The owner's choices on an audiobook's page, after Unknown: the usual ones first. */
    public const CHOICES = ['en', 'de', 'fr', 'es', 'it', 'nl', 'pt', 'ru', 'pl', 'sv', 'da', 'no', 'fi', 'ja', 'zh', 'ko', 'hu', 'cs', 'tr'];

    /** The text vote: votes needed in all, and the winner's share of them. */
    public const TEXT_MIN_VOTES = 8;
    public const TEXT_SHARE = 0.6;

    /**
     * Words that vote for a language in chapter titles and descriptions
     * (words() form: lower case, no accents). Only words that belong to
     * one of these languages alone ("la", "que", "des", "non" are in
     * several, so none of them is here).
     */
    public const TEXT_WORDS = [
        'en' => ['the', 'and', 'of', 'chapter', 'with', 'was', 'his', 'her', 'that', 'is', 'you', 'this', 'from', 'they'],
        'de' => ['der', 'die', 'das', 'und', 'nicht', 'ist', 'ein', 'eine', 'mit', 'sich', 'auf', 'dem', 'kapitel', 'teil', 'ich', 'sie', 'wird', 'auch'],
        'fr' => ['le', 'les', 'et', 'du', 'une', 'est', 'dans', 'pour', 'qui', 'pas', 'chapitre', 'au', 'sur', 'avec', 'elle'],
        'es' => ['el', 'los', 'las', 'del', 'y', 'por', 'con', 'capitulo', 'es', 'su', 'lo', 'pero', 'como'],
        'it' => ['il', 'gli', 'della', 'che', 'per', 'capitolo', 'sono', 'di', 'nel', 'alla', 'anche', 'questo'],
        'nl' => ['het', 'een', 'niet', 'zijn', 'hoofdstuk', 'ook', 'deze', 'wordt', 'maar', 'heeft'],
    ];

    /** The library's language (novarr.downloads.language): what an unknown one counts as. */
    public static function wanted(): string
    {
        return strtolower(trim((string) config('novarr.downloads.language', 'en'))) ?: 'en';
    }

    /** Is it known, and another language than the library's? */
    public static function isForeign(Audiobook $audiobook): bool
    {
        return self::foreignCode($audiobook->language) !== null;
    }

    /** $code when it is a known language other than the library's, else null. */
    public static function foreignCode(?string $code): ?string
    {
        $code = strtolower(trim((string) $code));

        return $code !== '' && $code !== self::wanted() ? $code : null;
    }

    /**
     * The language tag an audiobook shows (the web's .ab-lang chip, the
     * API's foreign_language), as a code:
     *  - its own language when that is another than the library's ("de");
     *  - else the library's language ("en") when its book ($novelId) also
     *    has an audiobook, not trashed, in another known language: with a
     *    German and an English one side by side, both say which they are
     *    (an unknown language counts as the library's here too);
     *  - else null: a book with audiobooks in the library's language only
     *    shows no tag, as before.
     *
     * $foreignBooks: novel_id => true for every book that has an audiobook in
     * another language; by default the cached map (AudiobookLibrary::
     * booksWithForeignAudiobook(), no query once warm). Pure when given.
     *
     * @param  array<int, true>|null  $foreignBooks
     */
    public static function tagCode(?string $language, ?int $novelId, ?array $foreignBooks = null): ?string
    {
        if (($foreign = self::foreignCode($language)) !== null) {
            return $foreign;
        }
        if ($novelId === null) {
            return null;
        }
        $foreignBooks ??= AudiobookLibrary::booksWithForeignAudiobook();

        return isset($foreignBooks[$novelId]) ? self::wanted() : null;
    }

    /**
     * tagCode() as the name shown ("German", "English"), or null.
     *
     * @param  array<int, true>|null  $foreignBooks
     */
    public static function tag(?string $language, ?int $novelId, ?array $foreignBooks = null): ?string
    {
        return self::name(self::tagCode($language, $novelId, $foreignBooks));
    }

    /** Audiobooks in the library's language (or unknown): those that answer for a book or a request. */
    public static function inLibraryLanguage(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();

        return $query->where(fn($q) => $q->whereNull("{$table}.language")->orWhere("{$table}.language", self::wanted()));
    }

    /** "German", from "de" (ReleaseRanking::languageName()); null for none. */
    public static function name(?string $code): ?string
    {
        $code = strtolower(trim((string) $code));

        return $code === '' ? null : ReleaseRanking::languageName($code);
    }

    /**
     * An ISO 639-1 code from what a tag or a catalogue writes: "de", "ger",
     * "deu", "de-DE", "German", "Deutsch". Null for none or "und".
     */
    public static function code(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));
        if ($value === '' || in_array($value, ['und', 'mis', 'mul', 'zxx', 'unknown'], true)) {
            return null;
        }
        $words = ReleaseRanking::words($value);
        if (count($words) === 1 && isset(ReleaseRanking::LANGUAGE_WORDS[$words[0]])) {
            return ReleaseRanking::LANGUAGE_WORDS[$words[0]];
        }
        $three = ['nor' => 'no', 'nob' => 'no', 'nno' => 'no', 'swe' => 'sv', 'dan' => 'da', 'fin' => 'fi', 'pol' => 'pl',
            'hun' => 'hu', 'cze' => 'cs', 'ces' => 'cs', 'tur' => 'tr'];
        $primary = preg_split('/[-_]/', $value)[0];

        return $three[$primary] ?? \App\Books\Epub::languageCode($value);
    }

    /**
     * The language these facts say, strongest first (see the class
     * comment), or null when they say none clearly.
     *
     * @param  array{title?: ?string, original_title?: ?string, source_name?: ?string, work_title?: ?string,
     *               tags?: array<string, mixed>, chapters?: list<string>, description?: ?string, audible?: ?string}  $facts
     *         work_title: the work's own title (its book's name), whose words are never markers;
     *         tags: the files' tags (lower-case keys); audible: the language of its Audible product
     * @return ?array{language: string, source: string}
     */
    public static function detect(array $facts): ?array
    {
        // 1. Said outright.
        if (($audible = self::code($facts['audible'] ?? null)) !== null) {
            return ['language' => $audible, 'source' => self::SOURCE_AUDIBLE];
        }
        $tag = null;
        foreach (['language', 'lang', 'tlan'] as $key) {
            $value = $facts['tags'][$key] ?? null;
            if (is_string($value) && ($tag = self::code($value)) !== null) {
                break;
            }
        }
        if ($tag !== null && $tag !== 'en') {
            return ['language' => $tag, 'source' => self::SOURCE_TAGS];
        }

        // 2. A marker in a name. The work's own title words never count: the
        // book's name when known, else the title without its brackets.
        $title = (string) ($facts['title'] ?? '');
        $workTitle = trim((string) ($facts['work_title'] ?? '')) !== ''
            ? (string) $facts['work_title']
            : (preg_replace('/\s*[(\[][^)\]]*[)\]]\s*/u', ' ', $title) ?? $title);
        $titleWords = ReleaseRanking::words($workTitle);
        $marked = [];
        foreach (['title', 'original_title', 'source_name'] as $key) {
            $marked += ReleaseRanking::languageMarkers(ReleaseRanking::words((string) ($facts[$key] ?? '')), $titleWords);
        }
        if ($marked !== []) {
            // Another language than English wins over an "English" beside it.
            $foreign = array_values(array_diff(array_keys($marked), ['en']));

            return ['language' => $foreign[0] ?? 'en', 'source' => self::SOURCE_NAME];
        }

        // 3. The text's words.
        $text = implode(' ', array_merge((array) ($facts['chapters'] ?? []), [(string) ($facts['description'] ?? '')]));
        if (($voted = self::vote(ReleaseRanking::words($text))) !== null) {
            return ['language' => $voted, 'source' => self::SOURCE_TEXT];
        }

        return $tag !== null ? ['language' => $tag, 'source' => self::SOURCE_TAGS] : null;
    }

    /**
     * The stop-word vote over $words: the clear winner (see the class
     * comment), or null.
     *
     * @param  list<string>  $words
     */
    public static function vote(array $words): ?string
    {
        $votes = [];
        foreach ($words as $w) {
            foreach (self::TEXT_WORDS as $code => $list) {
                if (in_array($w, $list, true)) {
                    $votes[$code] = ($votes[$code] ?? 0) + 1;
                }
            }
        }
        $total = array_sum($votes);
        if ($total < self::TEXT_MIN_VOTES) {
            return null;
        }
        arsort($votes);
        $codes = array_keys($votes);
        $first = $votes[$codes[0]];
        $second = isset($codes[1]) ? $votes[$codes[1]] : 0;

        return $first >= $total * self::TEXT_SHARE && $first >= 2 * $second ? $codes[0] : null;
    }

    /**
     * The facts of a stored audiobook for detect(): its names, its book's
     * name, its chapter titles and description; $tags and $audible when the
     * caller has them (the import's probe, a lookup's product).
     */
    public static function factsFor(Audiobook $audiobook, array $tags = [], ?string $audible = null): array
    {
        return [
            'title' => $audiobook->title,
            'original_title' => $audiobook->original_title,
            'source_name' => $audiobook->source_name,
            'work_title' => $audiobook->novel_id !== null ? \App\Novel::whereKey($audiobook->novel_id)->value('name') : null,
            'tags' => $tags,
            'chapters' => $audiobook->exists ? \App\AudiobookChapter::where('audiobook_id', $audiobook->id)->orderBy('idx')->pluck('title')->map(fn($t) => (string) $t)->all() : [],
            'description' => $audiobook->description,
            'audible' => $audible,
        ];
    }
}
