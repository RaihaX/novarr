<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\AudiobookChapter;
use App\Books\AppleBooks;
use App\Books\BookLookup;
use App\Books\CatalogueHttp;
use App\Services\CoverThumbnails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * What an audiobook's files leave out, from the catalogues
 * (novarr.audiobooks.sources):
 *
 *   audible  the stored ASIN when it has one; else the Audible catalogue
 *            search (App\Audiobooks\Audible), with the author and then
 *            without, for each of up to 6 titles in turn (candidates()):
 *            its own (the title asked for, the stored title, original_title),
 *            then repaired ones (those without a track number, "02
 *            Farilane" / "Skyward 01"; the linked book's name; the inbox
 *            file or folder name and its " - " pieces). The author searched
 *            is searchAuthor()'s: no bracketed note, and none at all for a
 *            placeholder or publisher ("Various Artists", "GraphicAudio"),
 *            then the linked book's author. The first product with the same
 *            title and author (Audible::best()) and a length within ±3 % of
 *            the files' wins; without a usable author both lengths must be
 *            known and within ±1 % (Audible::LOOSE_TOLERANCE). When none
 *            does, the loose rule over everything the searches returned:
 *            the same author, the lengths within ±1 %, and every significant
 *            word of one of its own titles in Audible's title or subtitle,
 *            one at least in the title ("The Rise and Fall, Book 1 - Nolyn"
 *            is "Nolyn"). Then
 *            Audnexus' record and chapters for that ASIN. It repairs two
 *            things: the TITLE becomes Audible's when it was found by a
 *            repaired title or the loose rule (the old one kept as
 *            original_title; not when another audiobook by the author has
 *            it already, and by the loose rule not when its own title is
 *            Audible's in short: "Star Wars: Lost Stars"), and an AUTHOR that was a placeholder or carried a
 *            bracketed note becomes Audible's (without translators and the
 *            like). Fills, never overwriting what the files said:
 *              asin, series + number (when it has none), narrator (when
 *              missing), description (when missing), year (when missing);
 *              the cover when it has none (or $options['cover'] = the
 *              owner chose Audible's);
 *              CHAPTERS only when its own are placeholders ("Part 1", one
 *              per file, "Chapter 3" / "Track 03" numbering) AND Audible's
 *              runtime is within ±2 % (CHAPTER_TOLERANCE) of the files':
 *              Audible's names and offsets as they are (nothing scaled),
 *              the last chapter ending at the end of the files. Real
 *              embedded chapters are never replaced.
 *   itunes   Apple Books' audiobook search: a 1200 px cover for one that
 *            still has none.
 *
 * Runs after an import (AudiobookImporter), from "Look up on Audible" on
 * the manage page and from `audiobooks:enrich`. Every failure is logged
 * and skipped; enriched_at is set when the catalogues answered (match or
 * not), left as it was when none could be asked.
 */
class AudiobookEnricher
{
    /** Largest runtime difference (fraction) for Audible's chapters to be used. */
    public const CHAPTER_TOLERANCE = 0.02;

    /** Chapter titles that only number the parts ("Part 1", "Chapter 03", "Track 3", "CD 2", "01"). */
    public const PLACEHOLDER_TITLE = '/^\s*(?:(?:part|chapter|track|cd|disc|disk|file|kapitel|chapitre)\s*[-_#.]?\s*)?\d{1,4}\s*$/iu';

    /** At most this many titles are searched for one audiobook (candidates()). */
    public const MAX_CANDIDATES = 6;

    /** Words the loose rule does not need to find in Audible's title (besides pure numbers). */
    public const LOOSE_STOP_WORDS = ['the', 'a', 'an', 'of', 'and', 'by', 'to', 'in', 'book', 'bk', 'vol', 'volume', 'part',
        'novella', 'episode', 'no', 'unabridged'];

    /** "Authors" that are not a person: placeholders and publishers (searchAuthor()). */
    public const NOT_AUTHORS = [
        'various', 'various artists', 'various authors', 'unknown', 'unknown artist', 'unknown author', 'n/a', 'none',
        'graphicaudio', 'graphic audio', 'recorded books', 'audible', 'audible studios', 'full cast', 'full cast audio',
        'blackstone audio', 'blackstone publishing', 'tantor audio', 'tantor media', 'podium audio', 'brilliance audio',
        'harperaudio', 'harper audio', 'penguin audio', 'macmillan audio', 'hachette audio', 'random house audio',
        'simon & schuster audio', 'soundbooth theater', 'bbc audio', 'audiobook', 'audiobooks',
    ];

    public function __construct(private Audible $audible, private AppleBooks $apple, private CoverThumbnails $thumbnails)
    {
    }

    /** @return list<string> */
    public static function sources(): array
    {
        $sources = config('novarr.audiobooks.sources', ['audible', 'itunes']);
        if (is_string($sources)) {
            $sources = explode(',', $sources);
        }

        return array_values(array_intersect(['audible', 'itunes'], array_map(fn($s) => strtolower(trim((string) $s)), (array) $sources)));
    }

    public static function enabled(string $source = 'audible'): bool
    {
        return in_array($source, static::sources(), true);
    }

    /**
     * Look $audiobook up and fill what it lacks (see the class comment).
     *
     * @param  array{cover?: bool, title?: ?string, author?: ?string}  $options  cover: use Audible's cover even
     *         when it has one; title / author: what to search for (the import's raw tags)
     * @return array{asked: bool, matched: bool, asin: ?string, changed: list<string>, product: ?array, how: ?string}
     *         how: 'asin' (by the stored ASIN), 'exact' (by one of its own titles), 'found' (by a repaired
     *         title), 'loose' (by the loose rule) or null (no match)
     */
    public function enrich(Audiobook $audiobook, array $options = []): array
    {
        $result = ['asked' => false, 'matched' => false, 'asin' => $audiobook->asin, 'changed' => [], 'product' => null, 'how' => null];
        if (static::sources() === []) {
            return $result;
        }

        $title = trim((string) ($options['title'] ?? '')) ?: (string) $audiobook->title;
        $author = trim((string) ($options['author'] ?? '')) ?: ($audiobook->author !== null ? (string) $audiobook->author : null);
        $changes = [];

        if (static::enabled('audible')) {
            try {
                [$product, $asked, $how] = $this->lookup($audiobook, $title, $author);
            } catch (\Throwable $e) {
                Log::info("Audiobook {$audiobook->id}: the Audible lookup failed: " . $e->getMessage());
                [$product, $asked, $how] = [null, false, null];
            }
            $result['asked'] = $asked;
            if ($product !== null) {
                $result['matched'] = true;
                $result['asin'] = $product['asin'];
                $result['product'] = $product;
                $result['how'] = $how;
                $changes = $this->apply($audiobook, $product, (bool) ($options['cover'] ?? false), $how);
            }
        }

        // Still no cover: Apple Books' (1200 px).
        if ($audiobook->cover_path === null && static::enabled('itunes')) {
            try {
                $url = $this->apple->coverFor($title, $author, 'audiobook');
                $result['asked'] = true;
                if ($url !== null && $this->storeCover($audiobook, $url, 'itunes')) {
                    $changes[] = 'cover';
                    $audiobook->metadata_source ??= 'itunes';
                }
            } catch (\Throwable $e) {
                Log::info("Audiobook {$audiobook->id}: the Apple Books lookup failed: " . $e->getMessage());
            }
        }

        if ($result['asked']) {
            $audiobook->enriched_at = now();
        }
        if ($audiobook->isDirty()) {
            $audiobook->save();
        }
        $result['changed'] = array_values(array_unique($changes));

        // Its language, now with Audible's for the product found (never over
        // the owner's); a foreign one re-opens what it was wanted for.
        if ($audiobook->exists) {
            $foreign = app(ForeignAudiobooks::class);
            if ($foreign->remember($audiobook, [], $result['product']['language'] ?? null) !== null) {
                $foreign->consequences($audiobook);
            }
        }

        return $result;
    }

    /**
     * The Audible product: by the stored ASIN, else by the searches of
     * candidates() (the first strict hit), else by the loose rule over
     * every product those searches returned. [product or null, whether
     * Audible answered the first search, how it was found: 'asin', 'exact'
     * (one of the audiobook's own titles), 'found' (a repaired title),
     * 'loose' (the loose rule) or null].
     *
     * @return array{0: ?array, 1: bool, 2: ?string}
     */
    private function lookup(Audiobook $audiobook, string $title, ?string $author): array
    {
        if ($audiobook->asin && Audible::validAsin((string) $audiobook->asin)) {
            $details = $this->audible->details((string) $audiobook->asin);

            return [$details, $details !== null, $details !== null ? 'asin' : null];
        }

        $duration = (int) $audiobook->duration_ms > 0 ? (int) $audiobook->duration_ms : null;
        $novel = $audiobook->novel_id !== null ? $audiobook->novel : null;
        $searchAuthor = static::searchAuthor($author) ?? ($novel !== null ? static::searchAuthor($novel->author) : null);

        $product = null;
        $how = null;
        $seen = [];
        $first = true;
        foreach ($this->candidates($audiobook, $title, $author) as [$candidate, $own]) {
            [$found, $asked, $products] = $this->search($candidate, $searchAuthor, $duration);
            if ($first && !$asked) {
                return [null, false, null];
            }
            $first = false;
            array_push($seen, ...$products);
            if ($found !== null) {
                [$product, $how] = [$found, $own ? 'exact' : 'found'];
                break;
            }
        }
        if ($product === null) {
            $product = $this->looseMatch($seen, $this->ownTitles($audiobook, $title), $searchAuthor, $duration);
            $how = $product !== null ? 'loose' : null;
        }
        if ($product === null) {
            return [null, true, null];
        }

        // Audnexus' record is fuller (the full-size image, the primary series).
        $details = $this->audible->details($product['asin']);
        if ($details !== null) {
            foreach ($details as $field => $value) {
                if ($value !== null && $value !== [] && $value !== '') {
                    $product[$field] = $value;
                }
            }
        }

        return [$product, true, $how];
    }

    /**
     * Audible's best product for this title (and author: searched with it,
     * then without it), by Audible::best()'s rules; without a usable author
     * the runtimes must be known and within Audible::LOOSE_TOLERANCE.
     * [product or null, whether Audible answered the first search, every
     * product the searches returned].
     *
     * @return array{0: ?array, 1: bool, 2: list<array>}
     */
    private function search(string $title, ?string $author, ?int $duration): array
    {
        $clean = AudiobookMatcher::cleanTitle($title);
        $products = $this->audible->search($clean, $author);
        if ($products === null) {
            return [null, false, []];
        }
        $tolerance = $author === null ? Audible::LOOSE_TOLERANCE : null;
        $product = Audible::best($products, $clean, $author, $duration, $tolerance);
        if ($product === null && $author !== null) {
            $more = $this->audible->search($clean) ?? [];
            $products = [...$products, ...$more];
            $product = Audible::best($more, $clean, $author, $duration, $tolerance);
        }

        return [$product, true, $products];
    }

    /**
     * The titles to search, in order, each with whether it is one of the
     * audiobook's own (true) or a repaired one (false); the same cleaned
     * title once, at most MAX_CANDIDATES:
     *
     *   own       the title asked for, the stored title, original_title
     *   repaired  each of those without a leading track number ("02
     *             Farilane", "01 - The Black Prism") or a trailing bare
     *             number ("Skyward 01"); the linked book's name; the inbox
     *             file / folder name without its audio extension, whole and
     *             then its " - " pieces (the last first), leaving out the
     *             author and pieces of fewer than 3 letters
     *
     * @return list<array{0: string, 1: bool}>
     */
    private function candidates(Audiobook $audiobook, string $title, ?string $author): array
    {
        $own = $this->ownTitles($audiobook, $title);
        $repaired = [];
        foreach ($own as $t) {
            $repaired[] = static::repairTitle($t);
        }
        if ($audiobook->novel_id !== null) {
            $repaired[] = $audiobook->novel?->name;
        }
        $source = trim((string) $audiobook->source_name);
        if ($source !== '') {
            $source = AudiobookMatcher::cleanTitle(preg_replace('/\.(?:m4b|m4a|mp4|mp3|aac|ogg|opus|flac)$/iu', '', $source) ?? $source);
            $pieces = array_reverse(preg_split('/\s+[-–—]\s+/u', $source) ?: []);
            $authorKeys = array_filter([static::nameKey((string) $author), static::nameKey((string) static::searchAuthor($author))]);
            foreach (count($pieces) > 1 ? [$source, ...$pieces] : [$source] as $piece) {
                $piece = trim($piece);
                if (preg_match_all('/\p{L}/u', $piece) >= 3 && !in_array(static::nameKey($piece), $authorKeys, true)) {
                    $repaired[] = $piece;
                }
            }
        }

        $out = [];
        $keys = [];
        foreach ([...array_map(fn($t) => [$t, true], $own), ...array_map(fn($t) => [$t, false], $repaired)] as [$t, $isOwn]) {
            $t = trim((string) $t);
            $key = mb_strtolower(AudiobookMatcher::cleanTitle($t));
            if ($key === '' || isset($keys[$key])) {
                continue;
            }
            $keys[$key] = true;
            $out[] = [$t, $isOwn];
            if (count($out) >= self::MAX_CANDIDATES) {
                break;
            }
        }

        return $out;
    }

    /**
     * The audiobook's own titles: the one asked for, the stored title and
     * original_title (each once, non-empty).
     *
     * @return list<string>
     */
    private function ownTitles(Audiobook $audiobook, string $title): array
    {
        $titles = array_map('trim', [$title, (string) $audiobook->title, (string) $audiobook->original_title]);

        return array_values(array_unique(array_filter($titles, fn($t) => $t !== '')));
    }

    /**
     * $title without a leading track number ("02 Farilane", "01 - The Black
     * Prism") and a trailing bare number ("Skyward 01"); null when nothing
     * was removed or fewer than two letters are left.
     */
    public static function repairTitle(string $title): ?string
    {
        $clean = AudiobookMatcher::cleanTitle($title);
        $repaired = preg_replace('/^\d{1,3}(?:\s*[-–—.:)])?\s+/u', '', $clean) ?? $clean;
        $repaired = trim(preg_replace('/\s+\d{1,3}$/u', '', $repaired) ?? $repaired);
        if ($repaired === $clean || preg_match_all('/\p{L}/u', $repaired) < 2) {
            return null;
        }

        return $repaired;
    }

    /**
     * The loose rule, over the products the searches returned (in order):
     * the first whose author agrees with ours (both naming someone), whose
     * runtime is within Audible::LOOSE_TOLERANCE of the files' (both
     * known), and whose words (title and subtitle, not the series) include
     * every significant word of one of our own titles, at least one of them
     * in the title itself.
     *
     * @param  list<array>  $products
     * @param  list<string>  $ownTitles
     */
    private function looseMatch(array $products, array $ownTitles, ?string $author, ?int $duration): ?array
    {
        if ($author === null || $duration === null) {
            return null;
        }
        $ours = array_values(array_filter(array_map('trim', preg_split('/\s*(?:,|&|;| and )\s*/u', $author) ?: []), fn($a) => $a !== ''));
        $wanted = [];
        foreach ($ownTitles as $t) {
            $words = static::significantWords(AudiobookMatcher::cleanTitle($t));
            if ($words !== []) {
                $wanted[] = $words;
            }
        }
        if ($ours === [] || $wanted === []) {
            return null;
        }
        foreach ($products as $p) {
            if ($p['authors'] === [] || !BookLookup::sameAuthor($ours, $p['authors'])) {
                continue;
            }
            if ($p['runtime_ms'] === null || abs($p['runtime_ms'] - $duration) > $duration * Audible::LOOSE_TOLERANCE) {
                continue;
            }
            // The series name is left out: "Queen's Thief bk 4" is not any book of The Queen's Thief.
            $inTitle = static::words((string) $p['title']);
            $theirs = [...$inTitle, ...static::words((string) $p['subtitle'])];
            foreach ($wanted as $words) {
                if (array_diff($words, $theirs) === [] && array_intersect($words, $inTitle) !== []) {
                    return $p;
                }
            }
        }

        return null;
    }

    /** @return list<string> a title's words: ASCII, lower case, apostrophes removed ("Queen's" → "queens") */
    private static function words(string $text): array
    {
        $text = mb_strtolower(Str::ascii($text));
        $text = str_replace(["'", '`'], '', $text);

        return array_values(array_filter(preg_split('/[^a-z0-9]+/', $text) ?: [], fn($w) => $w !== ''));
    }

    /** @return list<string> words() without LOOSE_STOP_WORDS and pure numbers */
    private static function significantWords(string $text): array
    {
        return array_values(array_unique(array_filter(static::words($text),
            fn($w) => !in_array($w, self::LOOSE_STOP_WORDS, true) && !ctype_digit($w))));
    }

    /**
     * The author to search and compare with: trimmed, trailing bracketed
     * notes removed ("Michael J. Sullivan (Rise and Fall)" → "Michael J.
     * Sullivan"); null when nothing is left or it is a placeholder or a
     * publisher (NOT_AUTHORS: "Various Artists", "GraphicAudio"), compared
     * case-insensitively with punctuation and spaces ignored.
     */
    public static function searchAuthor(?string $author): ?string
    {
        $author = trim((string) $author);
        do {
            $before = $author;
            $author = trim(preg_replace('/\s*(?:\([^()]*\)|\[[^\[\]]*\])\s*$/u', '', $author) ?? $author);
        } while ($author !== $before && $author !== '');
        $key = static::nameKey($author);
        if ($key === '') {
            return null;
        }
        foreach (self::NOT_AUTHORS as $placeholder) {
            if (static::nameKey($placeholder) === $key) {
                return null;
            }
        }

        return $author;
    }

    /** A name compared case-insensitively, punctuation and spaces ignored. */
    private static function nameKey(string $name): string
    {
        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower(Str::ascii($name))) ?? '';
    }

    /**
     * What a match repairs and fills: the title (only when it was 'found'
     * or 'loose', not by the ASIN or one of its own titles; by the loose
     * rule not when the stored title is Audible's in short) and an author that was a
     * placeholder or carried a bracketed note; everything else only when
     * missing.
     *
     * @return list<string> the fields changed
     */
    private function apply(Audiobook $audiobook, array $product, bool $forceCover, ?string $how = null): array
    {
        $changed = [];
        if ($audiobook->asin !== $product['asin']) {
            $audiobook->asin = $product['asin'];
            $changed[] = 'asin';
        }
        $audiobook->metadata_source = 'audible';

        // The author first, so the title is checked against the right one.
        $stored = trim((string) $audiobook->author);
        if ($stored !== '' && static::searchAuthor($stored) !== $stored) {
            $authors = array_slice(array_values(array_filter($product['authors'] ?? [], fn($name) => !preg_match('/\s-\s\S/u', (string) $name))), 0, 3);
            $author = $authors !== [] ? implode(', ', $authors) : static::searchAuthor($stored);
            if ($author !== null && $author !== $stored) {
                $audiobook->author = mb_substr($author, 0, 255);
                $changed[] = 'author';
            }
        }
        if ($how === 'found' || $how === 'loose') {
            $title = trim(mb_substr((string) $product['title'], 0, 255));
            $old = (string) $audiobook->title;
            // By the loose rule a title that is Audible's in short stays ("Star Wars: Lost Stars"
            // for "Journey to Star Wars: The Force Awakens: Lost Stars"): only a garbled one is replaced.
            $short = $how === 'loose' && ($words = static::significantWords(AudiobookMatcher::cleanTitle($old))) !== []
                && array_diff($words, static::words($title)) === [];
            if ($title !== '' && $title !== trim($old) && !$short && !app(AudiobookNaming::class)->titleTaken($audiobook, $title)) {
                $audiobook->original_title ??= $old;
                $audiobook->title = $title;
                $changed[] = 'title';
            }
        }

        if (trim((string) $audiobook->narrator) === '' && $product['narrators'] !== []) {
            $audiobook->narrator = mb_substr(implode(', ', $product['narrators']), 0, 255);
            $changed[] = 'narrator';
        }
        if (trim((string) $audiobook->description) === '' && !empty($product['description'])) {
            $audiobook->description = $product['description'];
            $changed[] = 'description';
        }
        if ($audiobook->year === null && !empty($product['year'])) {
            $audiobook->year = (int) $product['year'];
            $changed[] = 'year';
        }
        if (trim((string) $audiobook->series) === '' && !empty($product['series'])) {
            $audiobook->series = mb_substr((string) $product['series'], 0, 255);
            $audiobook->series_index = $product['series_index'];
            $changed[] = 'series';
        }
        if (($audiobook->cover_path === null || $forceCover) && !empty($product['cover_url'])
            && $this->storeCover($audiobook, (string) $product['cover_url'], 'audible')) {
            $changed[] = 'cover';
        }
        if ($this->applyChapters($audiobook, $product['asin'])) {
            $changed[] = 'chapters';
        }

        return $changed;
    }

    /**
     * Audnexus' chapters in place of placeholder ones, when the runtimes
     * agree within CHAPTER_TOLERANCE. True when replaced.
     */
    public function applyChapters(Audiobook $audiobook, string $asin): bool
    {
        if (!static::placeholderChapters($audiobook)) {
            return false;
        }
        $duration = (int) $audiobook->duration_ms;
        if ($duration <= 0) {
            return false;
        }
        $answer = $this->audible->chapters($asin);
        if ($answer === null || abs($answer['runtime_ms'] - $duration) > $duration * self::CHAPTER_TOLERANCE) {
            return false;
        }

        // Audible's offsets as they are; a chapter past the end of the files is dropped, the last ends with them.
        $chapters = array_values(array_filter($answer['chapters'], fn($c) => $c['start_ms'] < $duration));
        if (count($chapters) < 1) {
            return false;
        }
        for ($i = 0; $i < count($chapters); $i++) {
            $chapters[$i]['end_ms'] = $i + 1 < count($chapters) ? $chapters[$i + 1]['start_ms'] : $duration;
        }
        $chapters[0]['start_ms'] = 0;
        $chapters = array_values(array_filter($chapters, fn($c) => $c['end_ms'] > $c['start_ms']));

        DB::transaction(function () use ($audiobook, $chapters) {
            AudiobookChapter::where('audiobook_id', $audiobook->id)->delete();
            foreach ($chapters as $idx => $c) {
                AudiobookChapter::create(['audiobook_id' => $audiobook->id, 'idx' => $idx] + $c);
            }
        });
        $audiobook->chapters_source = 'audible';
        $audiobook->unsetRelation('chapters');

        return true;
    }

    /**
     * Whether $audiobook's chapters are placeholders Audible's may replace:
     * recorded so at import ('files'), or (imported before that was
     * recorded) none, one "Part 1", one per file, or titles that only
     * number ("Chapter 3", "Track 03").
     */
    public static function placeholderChapters(Audiobook $audiobook): bool
    {
        if ($audiobook->chapters_source === 'embedded' || $audiobook->chapters_source === 'audible') {
            return false;
        }
        if ($audiobook->chapters_source === 'files') {
            return true;
        }
        $chapters = AudiobookChapter::where('audiobook_id', $audiobook->id)->orderBy('idx')->get(['title', 'start_ms']);
        if ($chapters->isEmpty()) {
            return true;
        }
        if ($chapters->every(fn($c) => preg_match(self::PLACEHOLDER_TITLE, (string) $c->title))) {
            return true;
        }
        // One chapter per file, starting where each file starts.
        $starts = DB::table('audiobook_parts')->where('audiobook_id', $audiobook->id)->orderBy('idx')->pluck('start_ms')->map(fn($v) => (int) $v)->all();

        return count($starts) > 1 && $chapters->pluck('start_ms')->map(fn($v) => (int) $v)->all() === $starts;
    }

    /** Download a cover and make it the audiobook's (thumbnails, the old one removed). */
    private function storeCover(Audiobook $audiobook, string $url, string $source): bool
    {
        $image = CatalogueHttp::image($url);
        if ($image === null) {
            return false;
        }
        $name = 'ab' . md5($audiobook->id . '|' . $url . '|' . microtime(true)) . '.' . $image['ext'];
        try {
            Storage::disk('public')->put($name, $image['bytes']);
            $this->thumbnails->generate($name);
        } catch (\Throwable $e) {
            Log::warning("Audiobook {$audiobook->id}: the {$source} cover could not be stored: " . $e->getMessage());

            return false;
        }
        $old = $audiobook->cover_path;
        $audiobook->cover_path = $name;
        $audiobook->cover_source = $source;
        if ($old !== null && $old !== $name) {
            try {
                $this->thumbnails->delete($old);
            } catch (\Throwable) {
            }
            Storage::disk('public')->delete($old);
        }

        return true;
    }
}
