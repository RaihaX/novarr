<?php

namespace App\Books;

use App\Http\Helpers\CacheHelper;
use App\Novel;
use App\Services\CoverThumbnails;
use App\Services\DuplicateSeries;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The best cover for each book of the Books library (`books:covers`,
 * nightly; "Find a better cover" on the book page).
 *
 * The current cover is a PLACEHOLDER (as good as none) when there is none,
 * it is under MIN_HEIGHT pixels tall, or it is a generated text card
 * (Calibre's default cover, FanFicFare / FicHub title pages: a flat
 * background with text; textCard()), a cover Calibre made and signed
 * (calibreGenerated(): whatever it looks like), or a blank page with a
 * little text (an ePub whose "cover" is its title page: blankPage()).
 *
 * Candidates come from every catalogue switched on (BookLookup): by the
 * book's ISBN (its ePub's) first, then by title and author; a catalogue's
 * book counts only when it is this book: the same ISBN, or the same title
 * (normalised, equal or one inside the other) AND an author word in common
 * (BookLibrary::authorsAgree()). Each candidate cover is downloaded, must
 * decode and be portrait (width / height MIN_ASPECT–MAX_ASPECT). Google's
 * thumbnail is also asked at zoom=0, Apple's at 1200 px. The chooser lists
 * all of these, largest (pixel area) first.
 *
 * The automatic choice (automaticBest()) is stricter. It takes only
 * candidates marked `auto`: autoVerdict() refuses box sets and companion
 * editions, other languages, and titles that differ once subtitles are
 * compared too. It refuses a picture another book of the same series
 * already wears. Of what is left, a cover of the book's own edition
 * (isbn_match) at least PREFERRED_ISBN_HEIGHT tall wins over a larger one
 * of another edition; else the largest wins.
 *
 * Replaced automatically when the current cover is a placeholder, or the
 * best is at least STRICT_UPGRADE_FACTOR × its area (UPGRADE_FACTOR × when
 * the best is the same edition by ISBN). Never a cover the owner chose
 * (novels.cover_source 'manual'). An
 * AI-painted cover (cover_source 'generated', App\Covers) counts as a
 * placeholder here: a real catalogue cover always replaces it (precedence
 * generated < catalogue < manual), and a book with one is checked again every
 * GENERATED_RECHECK_DAYS. The
 * new cover is attached like any other (Novel::attachCover(): new File row,
 * thumbnails); a book in Calibre is pushed to it (PushBookToCalibre).
 */
class BookCovers
{
    /** A cover shorter than this (pixels) is a placeholder. */
    public const MIN_HEIGHT = 300;

    /** Portrait only: width / height between these. */
    public const MIN_ASPECT = 0.55;
    public const MAX_ASPECT = 0.8;

    /** A cover of the same edition (by ISBN) replaces a real one at this many times its area… */
    public const UPGRADE_FACTOR = 1.5;

    /** …and any other cover at this many. */
    public const STRICT_UPGRADE_FACTOR = 2.0;

    /** A cover of the book's own edition at least this tall (pixels) is chosen over a larger one of another edition. */
    public const PREFERRED_ISBN_HEIGHT = 450;

    /** Why a candidate is not for the automatic choice (autoVerdict()). */
    public const REFUSED_TITLE = 'a different title';
    public const REFUSED_EDITION = 'a box set, collection or companion edition';
    public const REFUSED_LANGUAGE = 'another language';

    /**
     * Words in a catalogue title that name something other than the book
     * itself: several books in one, an adaptation, a book about the book.
     * Regular expressions, matched as whole words in any case.
     */
    public const EDITION_WORDS = [
        'box set', 'boxed set', 'boxset', 'collection', 'omnibus', 'trilogy', 'duology', 'quartet',
        'complete series', 'complete saga',
        'books? \d+\s*(?:-|–|to|&|and)\s*\d+',
        'volumes? \d+\s*(?:-|–|to|&|and)\s*\d+',
        '\d+[- ]books?',
        'bundle', 'graphic novel', 'screenplay', 'audiobook', 'movie tie-in', 'tie-in', 'colou?ring book',
        'study guide', 'sparknotes', 'summary', 'companion', 'tribute', 'cookbook', 'illustrated edition',
    ];

    /** Subtitles that say what kind of book it is or its place in a series, not which book (genericSubtitle()). */
    public const GENERIC_SUBTITLES = [
        '/^an? ([a-z]+ ){0,4}(novel|novella|thriller|mystery|romance|adventure|saga|story|tale|memoir|fantasy)$/',
        '/^(book|volume|vol|part|episode) [a-z0-9]+$/',
        '/ (book|volume|vol|part) [a-z0-9]+$/',
    ];

    /** Candidate covers downloaded per book. */
    public const MAX_DOWNLOADS = 10;

    /**
     * The text-card test (textCard()): the image is shrunk to SAMPLE ×
     * SAMPLE, each pixel's colour quantised to QUANT_BITS bits a channel.
     * A card is few colours (≤ FLAT_MAX_COLOURS), or one background colour
     * covering ≥ FLAT_BACKGROUND_SHARE of it with ≤ CARD_MAX_COLOURS
     * colours in all. A photo or an illustration has hundreds.
     */
    public const SAMPLE = 32;
    public const QUANT_BITS = 3;
    public const FLAT_MAX_COLOURS = 12;
    public const FLAT_BACKGROUND_SHARE = 0.55;
    public const CARD_MAX_COLOURS = 48;
    /**
     * A generated card is flat fills and a few lines of type: few sharp
     * neighbouring-pixel changes. Measured 2026-11-28: FanFicFare / Calibre
     * cards 0.05-0.07, real covers with flat, type-led designs (Yellowface,
     * The Atlas Six, Ana Huang's King of... books) 0.12-0.52. Without it the
     * CARD_MAX_COLOURS rule called those real covers placeholders.
     */
    public const CARD_MAX_EDGES = 0.09;
    /** A neighbouring-pixel difference (sum of R, G, B) that counts as an edge. */
    public const EDGE_STEP = 24;

    /**
     * What Calibre writes into every cover it generates for a book that has
     * none (its "Banner", "Half and Half", "Blocks" and "Ornamental" styles;
     * calibre/ebooks/covers.py sets the image text "Generated cover" to
     * "calibre <version>"): a JPEG comment "Generated cover: calibre 2.42.0",
     * a PNG text chunk "Generated cover". Read from the file, not the
     * picture, so no real cover can be mistaken for one. The styles with a
     * large bold title (the banner) have too many edges for the text-card
     * test (measured 2026-12-27: 0.12 against CARD_MAX_EDGES 0.09), and were
     * taken for real covers before this.
     */
    public const CALIBRE_MARK = 'Generated cover';

    /**
     * The blank-page test (blankPage()): at least BLANK_LIGHT_SHARE of the
     * SAMPLE × SAMPLE pixels near white (every channel ≥ BLANK_LIGHT_LEVEL)
     * and at most BLANK_COLOURED_SHARE coloured (channels BLANK_CHROMA
     * apart): black or grey text on white, nothing painted.
     */
    public const BLANK_LIGHT_LEVEL = 215;
    public const BLANK_LIGHT_SHARE = 0.8;
    public const BLANK_CHROMA = 60;
    public const BLANK_COLOURED_SHARE = 0.03;

    /** A book with an AI cover is asked of the catalogues again after this many days. */
    public const GENERATED_RECHECK_DAYS = 30;

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_CATALOGUE = 'catalogue';
    /** Painted by the AI cover pipeline (App\Covers\CoverGenerator): any real cover beats it. */
    public const SOURCE_GENERATED = 'generated';

    public function __construct(private BookLookup $lookup)
    {
    }

    /**
     * Whether image bytes are a generated text card (see the constants), or
     * a cover Calibre generated (calibreGenerated()).
     * Not decodable = not a card (the caller handles a broken image).
     */
    public static function textCard(string $bytes): bool
    {
        if (static::calibreGenerated($bytes)) {
            return true;
        }
        $stats = static::colourStats($bytes);
        if ($stats === null) {
            return false;
        }

        return ($stats['colours'] <= self::FLAT_MAX_COLOURS
                || ($stats['background_share'] >= self::FLAT_BACKGROUND_SHARE && $stats['colours'] <= self::CARD_MAX_COLOURS))
            && $stats['edges'] <= self::CARD_MAX_EDGES;
    }

    /** Whether Calibre generated this cover: the file says so (CALIBRE_MARK). */
    public static function calibreGenerated(string $bytes): bool
    {
        foreach (static::embeddedText($bytes) as $text) {
            if (preg_match('/^' . self::CALIBRE_MARK . '\b.{0,4}calibre\b/is', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text a JPEG (its comment segments) or a PNG (its text chunks, as
     * "keyword: text") carries before its pixels. Compressed PNG text is
     * left out; anything malformed ends the reading.
     *
     * @return list<string>
     */
    public static function embeddedText(string $bytes): array
    {
        $length = strlen($bytes);
        $texts = [];
        if (str_starts_with($bytes, "\xFF\xD8")) {
            $at = 2;
            while ($at + 4 <= $length && $bytes[$at] === "\xFF") {
                $marker = ord($bytes[$at + 1]);
                if ($marker === 0xFF) { // a fill byte
                    $at++;

                    continue;
                }
                if ($marker === 0xDA || $marker === 0xD9) { // the pixels start, or the end
                    break;
                }
                $size = (ord($bytes[$at + 2]) << 8) | ord($bytes[$at + 3]);
                if ($size < 2) {
                    break;
                }
                if ($marker === 0xFE) { // COM
                    $texts[] = substr($bytes, $at + 4, $size - 2);
                }
                $at += 2 + $size;
            }
        } elseif (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $at = 8;
            while ($at + 8 <= $length) {
                $size = unpack('N', substr($bytes, $at, 4))[1];
                $type = substr($bytes, $at + 4, 4);
                if ($type === 'IDAT' || $type === 'IEND') {
                    break;
                }
                if ($type === 'tEXt' || $type === 'iTXt') {
                    // keyword NUL text (iTXt: keyword NUL flags… text).
                    $texts[] = preg_replace('/\x00+/', ': ', substr($bytes, $at + 8, $size)) ?? '';
                }
                $at += 12 + $size;
            }
        }

        return $texts;
    }

    /**
     * Whether image bytes are a mostly blank page with a little dark text
     * (see the BLANK_ constants): a title or copyright page used as a cover.
     */
    public static function blankPage(string $bytes): bool
    {
        $stats = static::colourStats($bytes);

        return $stats !== null
            && $stats['light_share'] >= self::BLANK_LIGHT_SHARE
            && $stats['coloured_share'] <= self::BLANK_COLOURED_SHARE;
    }

    /** @return ?array{colours: int, background_share: float, light_share: float, coloured_share: float, edges: float} */
    public static function colourStats(string $bytes): ?array
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $n = self::SAMPLE;
        $small = imagecreatetruecolor($n, $n);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $n, $n, imagesx($image), imagesy($image));
        $shift = 8 - self::QUANT_BITS;
        $counts = [];
        $light = 0;
        $coloured = 0;
        for ($x = 0; $x < $n; $x++) {
            for ($y = 0; $y < $n; $y++) {
                $rgb = imagecolorat($small, $x, $y);
                [$r, $g, $b] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
                $key = ($r >> $shift) << (2 * self::QUANT_BITS) | ($g >> $shift) << self::QUANT_BITS | ($b >> $shift);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                $light += min($r, $g, $b) >= self::BLANK_LIGHT_LEVEL ? 1 : 0;
                $coloured += max($r, $g, $b) - min($r, $g, $b) >= self::BLANK_CHROMA ? 1 : 0;
            }
        }
        $total = $n * $n;

        // Edge density on a larger sample: how much fine detail (illustration,
        // texture, photo grain) there is, as opposed to flat fills and type.
        [$ew, $eh] = [96, 144];
        $edgeSample = imagecreatetruecolor($ew, $eh);
        imagecopyresampled($edgeSample, $image, 0, 0, 0, 0, $ew, $eh, imagesx($image), imagesy($image));
        $edges = 0;
        for ($y = 0; $y < $eh; $y++) {
            $prev = imagecolorat($edgeSample, 0, $y);
            for ($x = 1; $x < $ew; $x++) {
                $cur = imagecolorat($edgeSample, $x, $y);
                $step = abs((($cur >> 16) & 0xFF) - (($prev >> 16) & 0xFF))
                    + abs((($cur >> 8) & 0xFF) - (($prev >> 8) & 0xFF))
                    + abs(($cur & 0xFF) - ($prev & 0xFF));
                $edges += $step > self::EDGE_STEP ? 1 : 0;
                $prev = $cur;
            }
        }

        return [
            'colours' => count($counts), 'background_share' => max($counts) / $total, 'light_share' => $light / $total,
            'coloured_share' => $coloured / $total, 'edges' => $edges / (($ew - 1) * $eh),
        ];
    }

    /**
     * The current cover: its size and whether it is a placeholder.
     *
     * @return array{exists: bool, width: int, height: int, placeholder: bool, reason: ?string}
     */
    public function current(Novel $book): array
    {
        $file = $book->relationLoaded('file') ? $book->file : $book->file()->first();
        $relative = $file ? CoverThumbnails::relative((string) $file->file_path) : '';
        $bytes = null;
        try {
            $bytes = $relative !== '' && Storage::disk('public')->exists($relative) ? Storage::disk('public')->get($relative) : null;
        } catch (\Throwable) {
        }
        $image = $bytes !== null ? CatalogueHttp::describeImage((string) $bytes) : null;
        if ($image === null) {
            return ['exists' => false, 'width' => 0, 'height' => 0, 'placeholder' => true, 'reason' => 'no cover'];
        }
        $reason = match (true) {
            // First: a cover Calibre generated is one at any size.
            static::calibreGenerated($image['bytes']) => 'a generated text cover',
            $image['height'] < self::MIN_HEIGHT => 'too small (' . $image['width'] . '×' . $image['height'] . ')',
            static::blankPage($image['bytes']) => 'a blank page with a little text',
            static::textCard($image['bytes']) => 'a generated text cover',
            default => null,
        };

        return ['exists' => true, 'width' => $image['width'], 'height' => $image['height'], 'placeholder' => $reason !== null, 'reason' => $reason];
    }

    /**
     * The catalogue covers of this book, downloaded and measured, largest
     * first (portrait, decodable only).
     *
     * `title`, `language` and `languages` are the catalogue entry's; `auto`
     * says whether the automatic choice may use the cover, `auto_reason` why
     * not (autoVerdict()). A cover reached through several entries is `auto`
     * when one of them makes it so. `isbn_match`: the picture is of the
     * book's own edition. Never so for a cover from Open Library's search,
     * whose entries are works: the cover is that of any of their editions.
     *
     * @return list<array{url: string, source: string, source_name: string, isbn_match: bool, title: string,
     *               language: ?string, languages: list<string>, auto: bool, auto_reason: ?string,
     *               width: int, height: int, bytes: string, ext: string}>
     */
    public function candidates(Novel $book): array
    {
        $isbn = static::isbnOf($book);
        $language = static::languageOf($book);
        $urls = [];
        $add = function (string $url, string $source, bool $isbnMatch, array $entry = [], ?string $refused = null) use (&$urls) {
            $about = [
                'title' => (string) ($entry['title'] ?? ''),
                'language' => $entry['language'] ?? null,
                'languages' => array_values((array) ($entry['languages'] ?? [])),
                'auto' => $refused === null,
                'auto_reason' => $refused,
            ];
            $urls[$url] ??= ['url' => $url, 'source' => $source, 'source_name' => BookLookup::SOURCE_NAMES[$source] ?? $source, 'isbn_match' => $isbnMatch] + $about;
            $urls[$url]['isbn_match'] = $urls[$url]['isbn_match'] || $isbnMatch;
            if ($about['auto'] && !$urls[$url]['auto']) {
                $urls[$url] = $about + $urls[$url];
            }
        };

        if ($isbn !== null && BookLookup::sourceEnabled('openlibrary')) {
            $add(BookLookup::OPEN_LIBRARY_COVERS . "/isbn/{$isbn}-L.jpg?default=false", 'openlibrary', true);
        }
        $queries = [];
        if ($isbn !== null) {
            $queries[] = ['isbn' => $isbn, 'title' => (string) $book->name, 'author' => (string) $book->author];
        }
        $queries[] = ['title' => (string) $book->name, 'author' => (string) $book->author];

        foreach ($queries as $query) {
            foreach ($this->lookup->candidates($query, 15) as $c) {
                $isbnMatch = $isbn !== null && ($c['isbn'] === $isbn || in_array($isbn, (array) ($c['isbns'] ?? []), true));
                if (!$isbnMatch && !static::sameBook($book, (string) $c['title'], implode(', ', (array) $c['authors']))) {
                    continue;
                }
                // Open Library answers an ISBN with a work, and every result counts as that ISBN's: its title must agree too.
                $refused = static::autoVerdict($book, $c, $isbnMatch && $c['source'] !== 'openlibrary', $language);
                foreach ((array) ($c['covers'] ?? []) as $cover) {
                    $url = (string) ($cover['url'] ?? '');
                    if ($url === '') {
                        continue;
                    }
                    // Google's thumbnail, asked at its largest too.
                    if (($cover['source'] ?? '') === 'google' && str_contains($url, 'zoom=')) {
                        $add(preg_replace('/zoom=\d/', 'zoom=0', $url) ?? $url, 'google', $isbnMatch && $c['source'] === 'google', $c, $refused);
                    }
                    $ownEdition = $isbnMatch && ($cover['source'] ?? '') === $c['source'] && $c['source'] !== 'openlibrary';
                    $add($url, (string) ($cover['source'] ?? $c['source']), $ownEdition, $c, $refused);
                }
            }
        }

        // What the automatic choice may use is downloaded first.
        $ordered = array_merge(
            array_values(array_filter($urls, fn($c) => $c['auto'])),
            array_values(array_filter($urls, fn($c) => !$c['auto'])),
        );
        $measured = [];
        foreach (array_slice($ordered, 0, self::MAX_DOWNLOADS) as $candidate) {
            $image = CatalogueHttp::image($candidate['url']);
            if ($image === null) {
                continue;
            }
            $aspect = $image['width'] / max(1, $image['height']);
            if ($aspect < self::MIN_ASPECT || $aspect > self::MAX_ASPECT || $image['height'] < self::MIN_HEIGHT || static::textCard($image['bytes'])) {
                continue;
            }
            $measured[] = $candidate + ['width' => $image['width'], 'height' => $image['height'], 'bytes' => $image['bytes'], 'ext' => $image['ext']];
        }
        usort($measured, fn($a, $b) => [$b['width'] * $b['height'], $b['isbn_match']] <=> [$a['width'] * $a['height'], $a['isbn_match']]);

        // The same picture at two addresses (zoom=0 / zoom=1 answering the same size): once,
        // the book's own edition or fit for the automatic choice when either address is.
        $unique = [];
        foreach ($measured as $c) {
            $hash = sha1($c['bytes']);
            if (!isset($unique[$hash])) {
                $unique[$hash] = $c;

                continue;
            }
            $unique[$hash]['isbn_match'] = $unique[$hash]['isbn_match'] || $c['isbn_match'];
            if ($c['auto'] && !$unique[$hash]['auto']) {
                $unique[$hash] = array_intersect_key($c, array_flip(['title', 'language', 'languages', 'auto', 'auto_reason'])) + $unique[$hash];
            }
        }

        return array_values($unique);
    }

    /**
     * The candidate the nightly job may use, or null: `auto`, not worn by
     * another book of the series, then the largest of the book's own edition
     * when one is at least PREFERRED_ISBN_HEIGHT tall, else the largest.
     *
     * @param  list<array>  $candidates  candidates(), in any order
     */
    public function automaticBest(Novel $book, array $candidates): ?array
    {
        $left = array_filter($candidates, fn($c) => $c['auto']);
        if ($left === []) {
            return null;
        }
        $worn = static::siblingCoverHashes($book);
        $left = array_filter($left, fn($c) => !isset($worn[substr(sha1($c['bytes']), 0, 16)]));
        $own = array_filter($left, fn($c) => $c['isbn_match'] && $c['height'] >= self::PREFERRED_ISBN_HEIGHT);
        $left = array_values($own !== [] ? $own : $left);
        usort($left, fn($a, $b) => $b['width'] * $b['height'] <=> $a['width'] * $a['height']);

        return $left[0] ?? null;
    }

    /**
     * The covers the other books of the series wear, as the hash in the file
     * name apply() gives them. A cover under another name is left out: no
     * file is read.
     *
     * @return array<string, true>
     */
    private static function siblingCoverHashes(Novel $book): array
    {
        $series = (string) $book->series;
        if ($series === '') {
            return [];
        }
        $hashes = [];
        foreach (Novel::books()->where('series', $series)->where('id', '!=', $book->id)->with('file')->get() as $sibling) {
            // The database may compare without case; the series must be the same string.
            if ((string) $sibling->series === $series
                && preg_match('/^cover-\d+-([0-9a-f]{16})\./', basename((string) $sibling->file?->getAttribute('file_path')), $m) === 1) {
                $hashes[$m[1]] = true;
            }
        }

        return $hashes;
    }

    /**
     * Check one book: replace its cover when that is allowed (see the class
     * comment). $mode: 'all', 'missing' (placeholders only) or 'upgrade'
     * (real covers only).
     *
     * @return array{action: string, reason: string, current: array, best: ?array}
     *         action: replaced | kept | skipped
     */
    public function check(Novel $book, string $mode = 'all', bool $dryRun = false): array
    {
        $current = $this->current($book);
        // An AI cover is as good as none here: any real one of this book replaces it.
        if ($book->cover_source === self::SOURCE_GENERATED && !$current['placeholder']) {
            $current['placeholder'] = true;
            $current['reason'] = 'an AI-painted cover';
        }

        $out = fn(string $action, string $reason, ?array $best = null) => ['action' => $action, 'reason' => $reason, 'current' => $current, 'best' => $best !== null ? array_diff_key($best, ['bytes' => 1]) : null];

        if ($book->cover_source === self::SOURCE_MANUAL) {
            return $out('skipped', 'the owner chose this cover');
        }
        if ($mode === 'missing' && !$current['placeholder']) {
            return $out('skipped', 'it has a real cover');
        }
        if ($mode === 'upgrade' && $current['placeholder']) {
            return $out('skipped', 'it has no real cover');
        }

        $candidates = $this->candidates($book);
        $best = $this->automaticBest($book, $candidates);
        if ($best === null) {
            return $out('kept', $candidates === [] ? 'no catalogue cover of this book' : 'no catalogue cover sure to be this edition');
        }
        $area = $best['width'] * $best['height'];
        $currentArea = $current['width'] * $current['height'];
        if (!$current['placeholder']) {
            $factor = $best['isbn_match'] ? self::UPGRADE_FACTOR : self::STRICT_UPGRADE_FACTOR;
            if ($area < $currentArea * $factor) {
                return $out('kept', "the current cover is good enough ({$current['width']}×{$current['height']}, best {$best['width']}×{$best['height']})", $best);
            }
        }
        if (!$dryRun && !$this->apply($book, $best, self::SOURCE_CATALOGUE)) {
            return $out('kept', 'the new cover could not be stored', $best);
        }

        return $out('replaced', $current['placeholder'] ? ($current['reason'] ?? 'no cover') : 'a larger cover', $best);
    }

    /**
     * Make a downloaded cover the book's (attachCover(): File row,
     * thumbnails, the previous one removed), mark who chose it, and push
     * it to Calibre when the book is there.
     *
     * @param  array{bytes: string, ext: string, url?: string}  $image
     */
    public function apply(Novel $book, array $image, string $source): bool
    {
        $name = 'cover-' . $book->id . '-' . substr(sha1($image['bytes']), 0, 16) . '.' . $image['ext'];
        try {
            Storage::disk('public')->put($name, $image['bytes']);
            $book->attachCover($name, basename(parse_url((string) ($image['url'] ?? $name), PHP_URL_PATH) ?: $name));
        } catch (\Throwable $e) {
            Log::warning("Book {$book->id}: the new cover could not be stored: " . $e->getMessage());

            return false;
        }
        // No updated_at: a cover is no edit of the book's text.
        DB::table('novels')->where('id', $book->id)->update(['cover_source' => $source, 'cover_checked_at' => now(), 'cover_generated_at' => null]);
        $book->forceFill(['cover_source' => $source]);
        try {
            CacheHelper::clearNovelCache($book->id);
        } catch (\Throwable) {
        }
        \App\Jobs\PushBookToCalibre::for($book->fresh());

        return true;
    }

    /**
     * The books `books:covers` checks: never checked (or every one with
     * $recheck), or the given ids; oldest first.
     *
     * @param  list<int>  $ids
     * @return \Illuminate\Support\Collection<int, Novel>
     */
    public static function due(array $ids, bool $recheck, int $limit)
    {
        $query = Novel::books()->with('file')->orderBy('id');
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        } elseif (!$recheck) {
            // Never checked, or an AI cover not checked for a while.
            $query->where(fn($q) => $q->whereNull('cover_checked_at')
                ->orWhere(fn($g) => $g->where('cover_source', self::SOURCE_GENERATED)
                    ->where('cover_checked_at', '<', now()->subDays(self::GENERATED_RECHECK_DAYS))));
        }

        return $query->limit(max(1, $limit))->get();
    }

    public static function markChecked(Novel $book): void
    {
        DB::table('novels')->where('id', $book->id)->update(['cover_checked_at' => now()]);
    }

    /** The same book: title (normalised) equal or one inside the other, and an author word in common. */
    public static function sameBook(Novel $book, string $title, string $authors): bool
    {
        $ours = DuplicateSeries::normalize(BookLookup::cleanTitle((string) $book->name));
        $theirs = DuplicateSeries::normalize(BookLookup::cleanTitle($title));
        if ($ours === '' || $theirs === '' || mb_strlen($ours) < 3 || mb_strlen($theirs) < 3) {
            return false;
        }
        if ($ours !== $theirs && !str_contains($ours, $theirs) && !str_contains($theirs, $ours)) {
            return false;
        }

        return BookLibrary::authorsAgree((string) $book->author, $authors);
    }

    /**
     * Whether the automatic choice may use a catalogue entry's covers: null
     * when it may, else the reason (REFUSED_…). An entry matched by ISBN is
     * not asked for the same title, but is still refused as a box set or
     * another language. The author is sameBook()'s to check.
     *
     * @param  array{title?: ?string, language?: ?string, languages?: list<string>}  $entry  a BookLookup candidate
     */
    public static function autoVerdict(Novel $book, array $entry, bool $isbnMatch, ?string $bookLanguage): ?string
    {
        $ours = (string) $book->name;
        $theirs = (string) ($entry['title'] ?? '');

        foreach (self::EDITION_WORDS as $words) {
            $pattern = '/\b(?:' . $words . ')\b/iu';
            if (preg_match($pattern, $theirs) === 1 && preg_match($pattern, $ours) !== 1) {
                return self::REFUSED_EDITION;
            }
        }

        $languages = array_filter(array_merge([$entry['language'] ?? null], (array) ($entry['languages'] ?? [])));
        if ($bookLanguage !== null && $languages !== [] && !in_array($bookLanguage, $languages, true)) {
            return self::REFUSED_LANGUAGE;
        }
        $otherScript = '/[^\p{Latin}\p{Common}\p{Inherited}]/u';
        if (preg_match($otherScript, $theirs) === 1 && preg_match($otherScript, $ours) !== 1) {
            return self::REFUSED_LANGUAGE;
        }

        return $isbnMatch || static::sameFullTitle($book, $theirs) ? null : self::REFUSED_TITLE;
    }

    /**
     * The same title, subtitle included: the same words throughout, or equal
     * main titles and equal subtitles, a generic one (genericSubtitle())
     * counting as none.
     */
    private static function sameFullTitle(Novel $book, string $title): bool
    {
        [$ourMain, $ourSubtitle, $ourWords] = static::titleParts((string) $book->name);
        [$theirMain, $theirSubtitle, $theirWords] = static::titleParts($title);
        if ($ourMain === '') {
            return false;
        }
        // "Chapterhouse: Dune" and "Chapterhouse Dune": the same words, with or without the colon.
        $whole = fn(string $t) => DuplicateSeries::normalize(preg_replace('/\s*[\(\[][^\)\]]*[\)\]]\s*/u', ' ', $t) ?? $t);
        if ($whole((string) $book->name) === $whole($title)) {
            return true;
        }
        if ($ourMain !== $theirMain) {
            return false;
        }
        // A generic subtitle counts as none: "The Land: Founding" is not "The Land: Chaos Seeds, Book 8".
        $ourSubtitle = $ourSubtitle !== '' && static::genericSubtitle($book, $ourSubtitle, $ourWords) ? '' : $ourSubtitle;
        $theirSubtitle = $theirSubtitle !== '' && static::genericSubtitle($book, $theirSubtitle, $theirWords) ? '' : $theirSubtitle;

        return $ourSubtitle === $theirSubtitle;
    }

    /**
     * A title's main title and subtitle, normalised, without bracketed
     * notes; '' for one it lacks. Anything after a second ": " is ignored.
     * Third, the subtitle as lower-case words: the normal form has no
     * spaces, which GENERIC_SUBTITLES needs.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function titleParts(string $title): array
    {
        $title = preg_replace('/\s*[\(\[][^\)\]]*[\)\]]\s*/u', ' ', $title) ?? $title;
        $parts = array_values(array_filter(preg_split('/\s*:\s+/u', $title) ?: [], fn($part) => DuplicateSeries::normalize($part) !== ''));
        $subtitle = $parts[1] ?? '';

        return [
            DuplicateSeries::normalize($parts[0] ?? ''),
            DuplicateSeries::normalize($subtitle),
            trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($subtitle)) ?? ''),
        ];
    }

    /**
     * Whether a subtitle only names the kind of book (GENERIC_SUBTITLES, on
     * its $words) or the book's series (on its normal form, $subtitle).
     */
    private static function genericSubtitle(Novel $book, string $subtitle, string $words): bool
    {
        foreach (self::GENERIC_SUBTITLES as $pattern) {
            if (preg_match($pattern, $words) === 1) {
                return true;
            }
        }
        $series = DuplicateSeries::normalize((string) $book->series);

        return mb_strlen($series) >= 3 && str_contains($subtitle, $series);
    }

    /** The language code ("en") in the book's ePub, or null. */
    public static function languageOf(Novel $book): ?string
    {
        try {
            $path = BookLibrary::path($book);
            if (!is_file($path)) {
                return null;
            }
            $epub = Epub::open($path);
            $language = $epub->metadata()['language'] ?? null;
            $epub->close();
        } catch (\Throwable) {
            return null;
        }

        return Epub::languageCode($language);
    }

    /** The ISBN in the book's ePub, or null. */
    public static function isbnOf(Novel $book): ?string
    {
        try {
            $path = BookLibrary::path($book);
            if (!is_file($path)) {
                return null;
            }
            $epub = Epub::open($path);
            $isbn = $epub->metadata()['isbn'] ?? null;
            $epub->close();
        } catch (\Throwable) {
            return null;
        }
        $isbn = preg_replace('/[^0-9X]/', '', strtoupper((string) $isbn)) ?: null;

        return $isbn !== null && Epub::validIsbn($isbn) ? $isbn : null;
    }

    /**
     * The candidates for the book page's chooser, kept for an hour so the
     * owner's choice names one by its number (never a URL from the form).
     *
     * @return list<array>  candidates() without the bytes
     */
    public function chooserCandidates(Novel $book, bool $fresh = false): array
    {
        $key = 'book_cover_choices_v2_' . $book->id;
        if (!$fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }
        $list = array_map(fn($c) => array_diff_key($c, ['bytes' => 1]), $this->candidates($book));
        Cache::put($key, $list, now()->addHour());

        return $list;
    }
}
