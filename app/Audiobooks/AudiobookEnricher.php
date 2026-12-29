<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\AudiobookChapter;
use App\Books\AppleBooks;
use App\Books\AuthorNames;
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
 *            placeholder or publisher ("Various Artists", "GraphicAudio";
 *            but the person in its brackets, "GraphicAudio [Michael
 *            J.Sullivan]"),
 *            then the linked book's author. The first product with the same
 *            title and author (Audible::best()) and a length within ±3 % of
 *            the files' wins; without a usable author both lengths must be
 *            known and within ±1 % (Audible::LOOSE_TOLERANCE). When none
 *            does, the loose rule over everything the searches returned:
 *            the same author, the lengths within ±1 %, and every significant
 *            word of one of its own titles in Audible's title or subtitle,
 *            one at least in the title ("The Rise and Fall, Book 1 - Nolyn"
 *            is "Nolyn"). When the files name their narrator and the product
 *            found is read by somebody else, an edition of the same book by
 *            that narrator is taken instead (sameNarrator()). All of that in the home store (Audible::region()).
 *            When it finds no recording but knows the BOOK (workProduct():
 *            a product with the same title and author, both named, not an
 *            adaptation or a part, in the library's language or none), the
 *            other stores (Audible::fallbackRegions(), in order) are searched
 *            for the title that found it, by the strict rule with both
 *            lengths known and within ±1 % (another store's recording of the
 *            same book is easily 3 % away); the first hit is the recording, and its store is kept in audible_region with
 *            the ASIN (the home store's too; a stored ASIN is asked of its
 *            store). Then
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
 *            No store has the recording: the WORK FILL from the book's
 *            product (with Audnexus' record, home store) when the
 *            audiobook's language is unknown or the library's: series +
 *            number (when it has none), description (when missing), the
 *            title repair when a repaired title found it, the author repair.
 *            Never what belongs to a recording: asin, audible_region,
 *            narrator, year, cover, chapters, metadata_source, and the
 *            product's language is not taken ("The Death of Dulgath" 12.57 h
 *            is the 13.15 h one's book, not its recording).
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

    /**
     * Largest runtime difference (fraction of the files' length) for the
     * edition by the files' own narrator to be taken over one by another
     * narrator (sameNarrator()).
     */
    public const NARRATOR_TOLERANCE = 0.10;

    /** Chapter titles that only number the parts ("Part 1", "Chapter 03", "Track 3", "CD 2", "01"). */
    public const PLACEHOLDER_TITLE = '/^\s*(?:(?:part|chapter|track|cd|disc|disk|file|kapitel|chapitre)\s*[-_#.]?\s*)?\d{1,4}\s*$/iu';

    /** Products asked of Audible for a search by the title alone (10 with the author; Audible::search() caps at 25). */
    public const TITLE_ONLY_RESULTS = 25;

    /** At most this many titles are searched for one audiobook (candidates()). */
    public const MAX_CANDIDATES = 6;

    /** Words the loose rule does not need to find in Audible's title (besides pure numbers). */
    public const LOOSE_STOP_WORDS = ['the', 'a', 'an', 'of', 'and', 'by', 'to', 'in', 'book', 'bk', 'vol', 'volume', 'part',
        'novella', 'episode', 'no', 'unabridged', 'ungekurzt', 'gekurzt', 'ungekuerzt', 'gekuerzt'];

    /** A product that is not the book itself: an adaptation, or one part of a recording ("(1 of 3)"). */
    public const NOT_THE_WORK = '/dramati[sz]ed|adaptation|\b\d+\s+of\s+\d+\b/iu';

    /** A bracketed note that says what the release is, not who wrote it ("Dramatized Adaptation", "Full Cast"). */
    public const NOT_A_PERSON = '/dramati|adaptation|abridged|audio|cast|edition|version|series|trilogy|saga|chronicles|book|volume|part|retail|remaster/iu';

    /** "Authors" that are not a person: placeholders and publishers (searchAuthor()). */
    public const NOT_AUTHORS = [
        'various', 'various artists', 'various authors', 'unknown', 'unknown artist', 'unknown author', 'n/a', 'none',
        'graphicaudio', 'graphic audio', 'graphic audio llc', 'recorded books', 'audible', 'audible studios', 'full cast', 'full cast audio',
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
     * @return array{asked: bool, matched: bool, asin: ?string, changed: list<string>, product: ?array, how: ?string,
     *               recording: bool, region: ?string}
     *         how: 'asin' (by the stored ASIN), 'exact' (by one of its own titles), 'found' (by a repaired
     *         title), 'loose' (by the loose rule) or null (no match); recording: the product is the files'
     *         recording (every match); region: its store ('us', 'uk', …). A work fill (the book known, not
     *         the recording) is matched false, product null, asin unchanged, how 'exact' or 'found',
     *         recording false, region null, with what it filled in changed.
     */
    public function enrich(Audiobook $audiobook, array $options = []): array
    {
        $result = ['asked' => false, 'matched' => false, 'asin' => $audiobook->asin, 'changed' => [], 'product' => null, 'how' => null,
            'recording' => false, 'region' => null];
        if (static::sources() === []) {
            return $result;
        }

        $title = trim((string) ($options['title'] ?? '')) ?: (string) $audiobook->title;
        $author = trim((string) ($options['author'] ?? '')) ?: ($audiobook->author !== null ? (string) $audiobook->author : null);
        $changes = [];

        if (static::enabled('audible')) {
            try {
                [$product, $asked, $how, $region, $recording] = $this->lookup($audiobook, $title, $author);
            } catch (\Throwable $e) {
                Log::info("Audiobook {$audiobook->id}: the Audible lookup failed: " . $e->getMessage());
                [$product, $asked, $how, $region, $recording] = [null, false, null, null, false];
            }
            $result['asked'] = $asked;
            if ($product !== null && $recording) {
                $result['matched'] = true;
                $result['asin'] = $product['asin'];
                $result['product'] = $product;
                $result['how'] = $how;
                $result['recording'] = true;
                $result['region'] = $region;
                $changes = $this->apply($audiobook, $product, (bool) ($options['cover'] ?? false), $how, $region);
            } elseif ($product !== null) {
                // The book, in another recording: only what belongs to the book.
                $result['how'] = $how;
                $changes = $this->applyWork($audiobook, $product, $how);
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
     * The Audible product: by the stored ASIN (asked of its store), else by
     * the searches of candidates() in the home store (the first strict
     * hit), else by the loose rule over every product those searches
     * returned; else, when they returned the book (workProduct()), by the
     * other stores (Audible::fallbackRegions(), in order: the strict rule
     * on the title that returned it); else that book's product for the
     * work fill (not a recording; none for an audiobook in another
     * language). With Audnexus' record merged over a search's product.
     * [product or null, whether Audible answered the first search, how it
     * was found: 'asin', 'exact' (one of the audiobook's own titles), 'found'
     * (a repaired title), 'loose' (the loose rule) or null, the store of the
     * recording (null for a work fill), whether the product is the files'
     * recording].
     *
     * @return array{0: ?array, 1: bool, 2: ?string, 3: ?string, 4: bool}
     */
    private function lookup(Audiobook $audiobook, string $title, ?string $author): array
    {
        if ($audiobook->asin && Audible::validAsin((string) $audiobook->asin)) {
            $region = Audible::storeRegion($audiobook->audible_region);
            $details = $this->audible->details((string) $audiobook->asin, $region);

            return $details !== null ? [$details, true, 'asin', $region, true] : [null, false, null, null, false];
        }

        $duration = (int) $audiobook->duration_ms > 0 ? (int) $audiobook->duration_ms : null;
        $novel = $audiobook->novel_id !== null ? $audiobook->novel : null;
        $searchAuthor = static::searchAuthor($author) ?? ($novel !== null ? static::searchAuthor($novel->author) : null);

        $product = null;
        $how = null;
        $region = Audible::region();
        // Every product the searches returned, with the title that returned it: [product, title, own].
        $seen = [];
        $first = true;
        foreach ($this->candidates($audiobook, $title, $author) as [$candidate, $own]) {
            [$found, $asked, $products] = $this->search($candidate, $searchAuthor, $duration);
            if ($first && !$asked) {
                return [null, false, null, null, false];
            }
            $first = false;
            foreach ($products as $p) {
                $seen[] = [$p, $candidate, $own];
            }
            if ($found !== null) {
                [$product, $how] = [$found, $own ? 'exact' : 'found'];
                break;
            }
        }
        if ($product === null) {
            $product = $this->looseMatch(array_column($seen, 0), $this->ownTitles($audiobook, $title), $searchAuthor, $duration);
            $how = $product !== null ? 'loose' : null;
        }
        if ($product !== null) {
            $product = $this->sameNarrator($product, $seen, $audiobook->narrator, $searchAuthor, $duration);
        }
        if ($product === null) {
            // An audiobook in another language than the library's is not the book the
            // home store lists in the library's: no work product, so no other store either.
            $language = strtolower(trim((string) $audiobook->language));
            $foreign = $language !== '' && $language !== AudiobookLanguage::wanted();
            $work = $foreign ? null : $this->workProduct($seen, $searchAuthor);
            if ($work === null) {
                return [null, true, null, null, false];
            }
            [$book, $candidate, $own] = $work;
            $how = $own ? 'exact' : 'found';
            // The home store knows the book: the recording may be sold in another store.
            foreach (Audible::fallbackRegions() as $other) {
                [$found] = $this->search($candidate, $searchAuthor, $duration, $other);
                if ($found !== null) {
                    [$product, $region] = [$found, $other];
                    break;
                }
            }
            if ($product === null) {
                return [$this->withDetails($book, null), true, $how, null, false];
            }
        }

        return [$this->withDetails($product, $region), true, $how, $region, true];
    }

    /**
     * $product, or the edition the files' narrator reads when $product is
     * read by somebody else: a length close to another edition's says less
     * than a narrator who is named ("Fourth Wing" read by Rebecca Soler is
     * not the Italian edition, whose length happens to be nearer). Of the
     * products the searches returned: the same title (as the search that
     * returned it) and author, a narrator in common with the files' tags,
     * the length within NARRATOR_TOLERANCE when the files' is known; the
     * nearest length wins. With no such edition $product stays: the tag
     * read as the narrator is often the composer, who may be anybody.
     *
     * @param  list<array{0: array, 1: string, 2: bool}>  $seen
     */
    private function sameNarrator(array $product, array $seen, ?string $narrator, ?string $author, ?int $duration): array
    {
        $reads = fn(array $p): bool => AuthorNames::people(implode('; ', $p['narrators'])) !== []
            && AuthorNames::compatible($narrator, implode('; ', $p['narrators']));
        if (AuthorNames::people((string) $narrator) === [] || $product['narrators'] === [] || $reads($product)) {
            return $product;
        }
        $best = null;
        $nearest = null;
        foreach ($seen as [$p, $candidate]) {
            if (!$reads($p) || Audible::best([$p], AudiobookMatcher::cleanTitle($candidate), $author, $duration,
                $duration !== null ? self::NARRATOR_TOLERANCE : null) === null) {
                continue;
            }
            $off = $duration !== null ? abs($p['runtime_ms'] - $duration) : 0;
            if ($nearest === null || $off < $nearest) {
                [$best, $nearest] = [$p, $off];
            }
        }

        return $best ?? $product;
    }

    /** Audnexus' record (fuller: the full-size image, the primary series) merged over a search's product. */
    private function withDetails(array $product, ?string $region): array
    {
        $details = $this->audible->details($product['asin'], $region);
        if ($details !== null) {
            foreach ($details as $field => $value) {
                if ($value !== null && $value !== [] && $value !== '') {
                    $product[$field] = $value;
                }
            }
        }

        return $product;
    }

    /**
     * Audible's best product for this title (and author: searched with it,
     * then without it) in $region's store (null = the home store), by
     * Audible::best()'s rules; without a usable author the runtimes must be
     * known and within Audible::LOOSE_TOLERANCE, and so they must in
     * another store. [product or null, whether
     * Audible answered the first search, every product the searches
     * returned].
     *
     * @return array{0: ?array, 1: bool, 2: list<array>}
     */
    private function search(string $title, ?string $author, ?int $duration, ?string $region = null): array
    {
        $clean = AudiobookMatcher::cleanTitle($title);
        // By the title alone a common one returns many products ("Age of Myth": the dramatized
        // edition is past the tenth), so more are asked for than with the author.
        $products = $this->audible->search($clean, $author, $author === null ? self::TITLE_ONLY_RESULTS : 10, $region);
        if ($products === null) {
            return [null, false, []];
        }
        // Another store is asked for the files' recording only: there both lengths must be known and
        // within 1 % ("The Queen of Attolia", 9.07 h, is 3.0 % from the UK store's by another narrator).
        $tolerance = $author === null || $region !== null ? Audible::LOOSE_TOLERANCE : null;
        $product = Audible::best($products, $clean, $author, $duration, $tolerance);
        if ($product === null && $author !== null) {
            $more = $this->audible->search($clean, null, self::TITLE_ONLY_RESULTS, $region) ?? [];
            $products = [...$products, ...$more];
            $product = Audible::best($more, $clean, $author, $duration, $tolerance);
        }

        return [$product, true, $products];
    }

    /**
     * The book's product among what the home store's searches returned (in
     * order), whatever its length: the first with the same title (its own
     * or "title: subtitle", against the title that returned it, cleaned)
     * and the same author, both naming someone (no usable author of ours:
     * none); not an adaptation or a part (NOT_THE_WORK in its title or
     * subtitle); in the library's language or none named. [product, the
     * title that returned it, whether that is one of the audiobook's own],
     * or null.
     *
     * @param  list<array{0: array, 1: string, 2: bool}>  $seen
     * @return ?array{0: array, 1: string, 2: bool}
     */
    private function workProduct(array $seen, ?string $author): ?array
    {
        if ($author === null) {
            return null;
        }
        $ours = array_values(array_filter(array_map('trim', preg_split('/\s*(?:,|&|;| and )\s*/u', $author) ?: []), fn($a) => $a !== ''));
        if ($ours === []) {
            return null;
        }
        foreach ($seen as [$p, $candidate, $own]) {
            if ($p['authors'] === [] || !BookLookup::sameAuthor($ours, $p['authors'])) {
                continue;
            }
            if (preg_match(self::NOT_THE_WORK, (string) $p['title']) || preg_match(self::NOT_THE_WORK, (string) $p['subtitle'])) {
                continue;
            }
            $language = AudibleCatalogue::languageCode($p['language'] ?? null);
            if ($language !== null && $language !== AudiobookLanguage::wanted()) {
                continue;
            }
            $clean = AudiobookMatcher::cleanTitle($candidate);
            foreach (array_filter([$p['title'], $p['subtitle'] !== null ? $p['title'] . ': ' . $p['subtitle'] : null]) as $t) {
                if (BookLookup::sameTitleAndAuthor($clean, $ours, $t, $p['authors'])) {
                    return [$p, $candidate, $own];
                }
            }
        }

        return null;
    }

    /**
     * The titles to search, in order, each with whether it is one of the
     * audiobook's own (true) or a repaired one (false); the same cleaned
     * title once, at most MAX_CANDIDATES:
     *
     *   own       the title asked for, the stored title, original_title
     *   repaired  each of those without a leading track number ("02
     *             Farilane", "01 - The Black Prism") or a trailing bare
     *             number ("Skyward 01"); the linked book's name; the title
     *             after a bracketed number in the inbox name ("The Legends
     *             Of The First Empire [04] Age Of Legend [01]" → "Age Of
     *             Legend"); the inbox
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
        // "Series [04] Title [01]", as scene releases name a book of a series: the title after the number.
        if (preg_match('/\[\s*\d{1,3}(?:\.\d+)?\s*\]\s*([^\[\]()]+)/u', $source, $m) && preg_match_all('/\p{L}/u', $m[1]) >= 3) {
            $repaired[] = trim($m[1]);
        }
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
     * case-insensitively with punctuation and spaces ignored. A publisher
     * with the author in its brackets, as GraphicAudio's releases are
     * tagged ("GraphicAudio [Michael J.Sullivan]"), is that author: the
     * last bracket that names someone (two words or more of letters, not a
     * placeholder itself, not a note about the release: NOT_A_PERSON).
     */
    public static function searchAuthor(?string $author): ?string
    {
        $author = trim((string) $author);
        $notes = [];
        do {
            $before = $author;
            if (preg_match('/\s*(?:\(([^()]*)\)|\[([^\[\]]*)\])\s*$/u', $author, $m)) {
                $notes[] = trim(($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? ''));
                $author = trim(mb_substr($author, 0, mb_strlen($author) - mb_strlen($m[0])));
            }
        } while ($author !== $before && $author !== '');
        if (!static::isPlaceholder($author)) {
            return $author;
        }
        // Nobody outside the brackets: the person inside them, when there is one.
        foreach ($notes as $note) {
            if (!static::isPlaceholder($note) && !preg_match(self::NOT_A_PERSON, $note)
                && preg_match('/^\p{L}[\p{L}.\'’-]*(?:[\s.]+\p{L}[\p{L}.\'’-]*)+$/u', $note)) {
                return $note;
            }
        }

        return null;
    }

    /** No name at all, or one of NOT_AUTHORS (case, punctuation and spaces ignored). */
    private static function isPlaceholder(string $name): bool
    {
        $key = static::nameKey($name);
        if ($key === '') {
            return true;
        }
        foreach (self::NOT_AUTHORS as $placeholder) {
            if (static::nameKey($placeholder) === $key) {
                return true;
            }
        }

        return false;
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
     * missing. A search's match keeps the store it was found in ($region)
     * with the ASIN.
     *
     * @return list<string> the fields changed
     */
    private function apply(Audiobook $audiobook, array $product, bool $forceCover, ?string $how = null, ?string $region = null): array
    {
        $changed = [];
        if ($audiobook->asin !== $product['asin']) {
            $audiobook->asin = $product['asin'];
            $changed[] = 'asin';
        }
        if ($how !== 'asin' && $region !== null) {
            $audiobook->audible_region = $region;
        }
        $audiobook->metadata_source = 'audible';

        // The author first, so the title is checked against the right one.
        if ($this->repairAuthor($audiobook, $product)) {
            $changed[] = 'author';
        }
        if (($how === 'found' || $how === 'loose') && $this->takeTitle($audiobook, $product, $how)) {
            $changed[] = 'title';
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
        if ($this->fillSeries($audiobook, $product)) {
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
     * The work fill: the book's product, not the files' recording. Only the
     * book's: the author repair, the title repair when a repaired title
     * found it ($how 'found'; never for one of its own titles), series +
     * number when it has none, the description when it has none. Never the
     * ASIN, its store, narrator, year, cover, chapters or metadata_source.
     *
     * @return list<string> the fields changed
     */
    private function applyWork(Audiobook $audiobook, array $product, ?string $how): array
    {
        $changed = [];
        if ($this->repairAuthor($audiobook, $product)) {
            $changed[] = 'author';
        }
        if ($how === 'found' && $this->takeTitle($audiobook, $product, $how)) {
            $changed[] = 'title';
        }
        if ($this->fillSeries($audiobook, $product)) {
            $changed[] = 'series';
        }
        if (trim((string) $audiobook->description) === '' && !empty($product['description'])) {
            $audiobook->description = $product['description'];
            $changed[] = 'description';
        }

        return $changed;
    }

    /**
     * A placeholder author or one with a bracketed note becomes Audible's
     * (up to three, without translators and the like; else the stored one
     * without its note). True when changed.
     */
    private function repairAuthor(Audiobook $audiobook, array $product): bool
    {
        $stored = trim((string) $audiobook->author);
        if ($stored === '' || static::searchAuthor($stored) === $stored) {
            return false;
        }
        $authors = array_slice(array_values(array_filter($product['authors'] ?? [], fn($name) => !preg_match('/\s-\s\S/u', (string) $name))), 0, 3);
        $author = $authors !== [] ? implode(', ', $authors) : static::searchAuthor($stored);
        if ($author === null || $author === $stored) {
            return false;
        }
        $audiobook->author = mb_substr($author, 0, 255);

        return true;
    }

    /**
     * Audible's title for one found by a repaired title or the loose rule
     * (the old one kept as original_title); not when another audiobook by
     * the author has it, and by the loose rule not when the stored title is
     * Audible's in short. True when changed.
     */
    private function takeTitle(Audiobook $audiobook, array $product, string $how): bool
    {
        $title = trim(mb_substr((string) $product['title'], 0, 255));
        $old = (string) $audiobook->title;
        // By the loose rule a title that is Audible's in short stays ("Star Wars: Lost Stars"
        // for "Journey to Star Wars: The Force Awakens: Lost Stars"): only a garbled one is replaced.
        $short = $how === 'loose' && ($words = static::significantWords(AudiobookMatcher::cleanTitle($old))) !== []
            && array_diff($words, static::words($title)) === [];
        if ($title === '' || $title === trim($old) || $short || app(AudiobookNaming::class)->titleTaken($audiobook, $title)) {
            return false;
        }
        $audiobook->original_title ??= $old;
        $audiobook->title = $title;

        return true;
    }

    /** Audible's series and number for an audiobook without a series. True when filled. */
    private function fillSeries(Audiobook $audiobook, array $product): bool
    {
        if (trim((string) $audiobook->series) !== '' || empty($product['series'])) {
            return false;
        }
        $audiobook->series = mb_substr((string) $product['series'], 0, 255);
        $audiobook->series_index = $product['series_index'];

        return true;
    }

    /**
     * Audnexus' chapters in place of placeholder ones, when the runtimes
     * agree within CHAPTER_TOLERANCE; asked of the store the audiobook's
     * ASIN is from (audible_region; null = the home store). True when
     * replaced.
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
        $answer = $this->audible->chapters($asin, $audiobook->audible_region);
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
