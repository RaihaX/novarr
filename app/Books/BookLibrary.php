<?php

namespace App\Books;

use App\Http\Helpers\CacheHelper;
use App\Jobs\RunNovelCommand;
use App\Novel;
use App\NovelChapter;
use App\Services\DuplicateSeries;
use App\Tag;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Books uploaded as ePubs: one novels row (medium 'book') per file, its
 * chapters cut from the ePub's contents and stored like downloaded chapter
 * text, so the reader, progress, search, the apps and KOReader read it as
 * they read a web novel.
 *
 * The original file is kept at storage/app/books/{id}.epub: it is what
 * "Download ePub", Send to Kindle and OPDS hand out (GenerateePub::epubPath)
 * and it is never rebuilt. A book arrives complete (status 1), so the TOC
 * and chapter sweeps never look at it.
 *
 * Identity is the file: book://library/{sha1}. The same file twice is the
 * same book; another file with the same title is a duplicate unless forced.
 */
class BookLibrary
{
    public const URL_PREFIX = 'book://library/';

    public const CREATED = 'created';
    public const EXISTING = 'existing';
    public const DUPLICATE = 'duplicate';

    private const LOCK = 'book_import_lock';

    /** At most this many tags from the ePub's own subjects. */
    private const MAX_SUBJECT_TAGS = 8;

    /**
     * Normalised titles of the library's books => the books under that
     * title ([id, author], oldest first), built once per instance (a bulk
     * import adds thousands: rebuilding the whole-library duplicate index
     * per book would be quadratic), kept current by import().
     *
     * @var ?array<string, list<array{0: int, 1: ?string}>>
     */
    private ?array $bookTitles = null;

    public function __construct(private DuplicateSeries $duplicates)
    {
    }

    /**
     * The library book an import under this title and author would
     * duplicate, or null: the same title (DuplicateSeries::normalize) by an
     * author who does not contradict this one (AuthorNames::compatible(), as
     * the requests' own check: DuplicateSeries::match()). Two books can share
     * a title: Brandon Sanderson's "Defiant" is not Mike Shepherd's, so it
     * is added without "add it anyway". A side that names no author still
     * counts as that title.
     */
    private function bookWithTitle(string $title, ?string $author): ?Novel
    {
        $key = DuplicateSeries::normalize($title);
        if ($key === '') {
            return null;
        }
        if ($this->bookTitles === null) {
            $this->bookTitles = [];
            foreach (Novel::books()->orderBy('id')->get(['id', 'name', 'author']) as $book) {
                $this->bookTitles[DuplicateSeries::normalize((string) $book->name)][] = [(int) $book->id, $book->author];
            }
        }
        foreach ($this->bookTitles[$key] ?? [] as [$id, $theirs]) {
            if (AuthorNames::compatible($author, $theirs)) {
                return Novel::find($id);
            }
        }

        return null;
    }

    /**
     * The book already in the library that this title (and author) names,
     * if any: the same normalised title among the books (and books moved to
     * Novels as web novels), "Star Wars - Thrawn" = "Star Wars: Thrawn", or
     * one of their alternative titles (a renamed book's old name, naming()). When
     * both sides name an author they must share one (surnames compared), so
     * two different books that happen to share a title are not mixed up.
     */
    public static function existing(?string $title, ?string $author = null): ?Novel
    {
        $key = DuplicateSeries::normalize((string) $title);
        if ($key === '') {
            return null;
        }
        $wanted = self::surnames($author);

        $candidates = Novel::query()
            ->where(fn($q) => $q->where('medium', Novel::MEDIUM_BOOK)->orWhere('translator_url', 'like', self::URL_PREFIX . '%'))
            ->orderBy('id')
            ->get(['id', 'name', 'author', 'medium', 'translator_url', 'source_ref', 'alternative_titles']);
        foreach ($candidates as $book) {
            $names = array_map(fn($t) => DuplicateSeries::normalize((string) $t), [$book->name, ...(array) ($book->alternative_titles ?? [])]);
            if (!in_array($key, $names, true)) {
                continue;
            }
            $theirs = self::surnames($book->author);
            if ($wanted === [] || $theirs === [] || array_intersect($wanted, $theirs) !== []) {
                return Novel::with('file')->find($book->id);
            }
        }

        return null;
    }

    /**
     * Do two author lists name the same author? Both must name one, and
     * they share a word (surnames compared as existing() does): "Sanderson,
     * Brandon" and "Brandon Sanderson" do.
     */
    public static function authorsAgree(?string $a, ?string $b): bool
    {
        $mine = self::surnames($a);
        $theirs = self::surnames($b);

        return $mine !== [] && $theirs !== [] && array_intersect($mine, $theirs) !== [];
    }

    /**
     * The words of an author list, each normalised ("Timothy Zahn, Albert
     * Agut" → [timothy, zahn, albert, agut]), names of 3+ letters only. Two
     * author lists agree when they share one: "Sanderson, Brandon" and
     * "Brandon Sanderson" do, "Ada Wren" and "Bo Lark" do not.
     */
    private static function surnames(?string $authors): array
    {
        $out = [];
        foreach (preg_split('/[\s,;&.]+/u', (string) $authors) ?: [] as $word) {
            $word = DuplicateSeries::normalize($word);
            if (mb_strlen($word) >= 3 && !in_array($word, ['and', 'the', 'with', 'translated', 'translator', 'editor'], true)) {
                $out[] = $word;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * A book's name and series named the library's way (TitleNaming): what
     * an import of a file or a catalogue stores, and what `library:titles`
     * makes of the books already here.
     *
     *   - name: the plain title ("Evershore" of "Evershore: Skyward Flight:
     *     Novella 3"); the old name joins alternative_titles (no duplicates)
     *     so the search and the duplicate checks still find it by it;
     *   - no series, or only a guess (inferred): the series the title named,
     *     with its number, series_source 'title';
     *   - a series from a stronger source (the ePub, Calibre, Hardcover…):
     *     kept; its missing number is taken from the title when the title's
     *     series agrees (TitleNaming::seriesAgree()) or it named only a number;
     *   - the owner's series (manual; $locked, by default for 'manual'):
     *     untouched; the title loses only a note that names that very series
     *     (or names none at all). An import passes false: the series it is
     *     given (a download's catalogue series) is kept like a file's.
     * Only a known series (not a guess) is passed to TitleNaming::split().
     *
     * @param  string[]  $alternatives  the book's alternative titles so far
     * @param  ?bool  $locked  null: locked when $source is 'manual'
     * @return array{name: string, alternative_titles: string[], series: ?string, series_index: ?float, series_source: ?string}
     *         series_source null: the series is not to be changed
     */
    public static function naming(string $name, ?string $series, $index, ?string $source, array $alternatives = [], ?bool $locked = null): array
    {
        $series = trim((string) $series) !== '' ? trim((string) $series) : null;
        $guess = $source === null || $source === '' || $source === BookSeries::INFERRED;
        $locked ??= $source === BookSeries::MANUAL;
        $split = TitleNaming::split($name, $guess ? null : $series);
        $out = ['name' => $name, 'alternative_titles' => array_values($alternatives), 'series' => null, 'series_index' => null, 'series_source' => null];

        $agrees = $split['series'] === null || ($series !== null && TitleNaming::seriesAgree($split['series'], $series));
        if ($locked && !($agrees && ($split['series'] !== null || $split['series_index'] === null))) {
            // The owner's series, and a note that names another one (or a number only): left alone.
            return $out;
        }
        if ($split['title'] !== $name) {
            $out['name'] = mb_substr($split['title'], 0, 250);
            if (!in_array($name, $out['alternative_titles'], true)) {
                $out['alternative_titles'][] = $name;
            }
        }
        if ($locked) {
            return $out;
        }
        $number = BookSeries::index($split['series_index']);
        if (($series === null || $guess) && $split['series'] !== null) {
            $out = ['series' => mb_substr($split['series'], 0, 255), 'series_index' => $number, 'series_source' => BookSeries::TITLE] + $out;
        } elseif ($series !== null && $number !== null && BookSeries::index($index) === null && $agrees) {
            $out = ['series' => $series, 'series_index' => $number, 'series_source' => $source] + $out;
        }

        return $out;
    }

    /**
     * Has another book by $author the plain title $plain already
     * (TitleNaming::collides())? A book that also goes by $long (its name or
     * an alternative title) is this very book coming in again, not another
     * one: the import's duplicate check deals with it.
     */
    public static function plainTitleTaken(string $plain, string $long, ?string $author): bool
    {
        $long = DuplicateSeries::normalize($long);

        return Novel::books()
            ->whereRaw('LOWER(TRIM(name)) = ?', [TitleNaming::titleKey($plain)])
            ->get(['id', 'name', 'author', 'alternative_titles'])
            ->contains(fn(Novel $book) => TitleNaming::collides($plain, $author, (string) $book->name, $book->author)
                && !in_array($long, array_map(fn($t) => DuplicateSeries::normalize((string) $t), (array) ($book->alternative_titles ?? [])), true));
    }

    /** source_ref of a book imported from Calibre-Web: "calibre:{uuid}". */
    public const CALIBRE_REF = 'calibre:';

    /**
     * Where a book's original ePub is kept: uploads under books.path (in the
     * backups: it is the only copy), Calibre imports under
     * books.calibre_path when set (Calibre has them too).
     */
    public static function path(Novel $novel): string
    {
        $calibre = str_starts_with((string) $novel->source_ref, self::CALIBRE_REF) && config('novarr.books.calibre_path');
        $root = rtrim((string) ($calibre
            ? config('novarr.books.calibre_path')
            : (config('novarr.books.path') ?: storage_path('app/books'))), '/');

        return "{$root}/" . (int) $novel->id . '.epub';
    }

    public static function urlFor(string $sha1): string
    {
        return self::URL_PREFIX . $sha1;
    }

    /**
     * Add an ePub to the library.
     *
     * @param  string  $file          the uploaded (temporary) file; it is copied, not moved
     * @param  string  $originalName  the name it was uploaded under (a title when the ePub has none)
     * @param  bool    $lookup        fill gaps from the catalogues afterwards (off when the owner already matched it)
     * @param  array   $details       the owner's choice, over the file's own metadata, each key optional:
     *                                title, author, description (null clears), genres (string[], replaces
     *                                the file's subjects), cover_url (a catalogue cover, over the file's),
     *                                file_cover (false: never the file's own cover), cover_bytes (an
     *                                image to use as the cover, over everything), source_ref (stored on
     *                                the book: "calibre:{uuid}"), series + series_index (over the
     *                                file's own series when non-empty) with series_source (who chose
     *                                it: BookSeries::CALIBRE, BookSeries::TITLE, else BookSeries::MANUAL),
     *                                keep_title (true: the title is the owner's, stored as typed; else it
     *                                is named the library's way, see naming()), alternative_titles (other
     *                                names it goes by: the long form the owner shortened)
     * @return array{result: string, novel: Novel}  result: created | existing | duplicate
     *
     * @throws EpubException  the file cannot be read as an ePub or has no text
     */
    public function import(string $file, string $originalName, bool $force = false, bool $lookup = true, array $details = []): array
    {
        $epub = Epub::open($file);
        try {
            $metadata = $epub->metadata();
            $chapters = $epub->chapters();
            $cover = $epub->cover();
        } finally {
            $epub->close();
        }

        if ($chapters === []) {
            throw new EpubException('This ePub has no text to read (only images, or nothing in its spine).');
        }

        if (trim((string) ($details['title'] ?? '')) !== '') {
            $metadata['title'] = trim((string) $details['title']);
        }
        if (array_key_exists('author', $details)) {
            $author = trim((string) $details['author']);
            $metadata['authors'] = $author !== '' ? [$author] : [];
        }
        if (array_key_exists('description', $details)) {
            $description = trim((string) $details['description']);
            $metadata['description'] = $description !== '' ? $description : null;
        }

        $metadata['source_ref'] = $details['source_ref'] ?? null;

        // Series: the caller's (Calibre, the owner), else the file's own; a
        // book without one may get a guess below (BookSeries::inferFor).
        $metadata['series_source'] = null;
        if (trim((string) ($details['series'] ?? '')) !== '') {
            $metadata['series'] = trim((string) $details['series']);
            $metadata['series_index'] = $details['series_index'] ?? null;
            $metadata['series_source'] = in_array($details['series_source'] ?? null, [BookSeries::CALIBRE, BookSeries::TITLE], true)
                ? $details['series_source'] : BookSeries::MANUAL;
        } elseif (trim((string) ($metadata['series'] ?? '')) !== '') {
            $metadata['series'] = trim((string) $metadata['series']);
            $metadata['series_source'] = BookSeries::EPUB;
        }
        $title = $metadata['title'] ?: self::titleFromFilename($originalName);
        // A file's or a catalogue's title, named the library's way: the plain
        // title, the series it named in the series fields, the old name kept.
        $metadata['alternative_titles'] = array_values(array_filter((array) ($details['alternative_titles'] ?? []), fn($t) => is_string($t) && trim($t) !== '' && $t !== $title));
        if (empty($details['keep_title'])) {
            $named = self::naming($title, $metadata['series_source'] !== null ? $metadata['series'] : null,
                $metadata['series_index'] ?? null, $metadata['series_source'], $metadata['alternative_titles'], false);
            // Never two books by one author under one title: when another book
            // by the same author already has the plain title (volume 1 of
            // "Desire: A LitRPG Adventure (Volume 2)"), the long title is kept
            // and nothing is renamed.
            if ($named['name'] !== $title && self::plainTitleTaken($named['name'], $title, implode(', ', (array) ($metadata['authors'] ?? [])))) {
                $named = ['name' => $title, 'alternative_titles' => $metadata['alternative_titles'], 'series_source' => null];
            }
            $title = $named['name'];
            $metadata['alternative_titles'] = $named['alternative_titles'];
            if ($named['series_source'] !== null) {
                $metadata['series'] = $named['series'];
                $metadata['series_index'] = $named['series_index'];
                $metadata['series_source'] = $named['series_source'];
            }
        }
        $url = self::urlFor(sha1_file($file));

        $outcome = Cache::lock(self::LOCK, 120)->block(30, function () use ($file, $url, $title, $metadata, $chapters, $force) {
            // The same file is the same book (any book, deleted ones included).
            $same = Novel::withTrashed()->where('translator_url', $url)->first();
            if ($same !== null && !$same->trashed()) {
                return ['result' => self::EXISTING, 'novel' => $same];
            }
            // The same title by the same author (or by nobody named): two
            // authors' books may share a title (bookWithTitle()).
            $titled = $this->bookWithTitle($title, implode(', ', (array) ($metadata['authors'] ?? [])));
            if ($titled !== null && !$force) {
                return ['result' => self::DUPLICATE, 'novel' => $titled];
            }

            $novel = $this->create($file, $url, $title, $metadata, $chapters);
            if ($this->bookTitles !== null && ($key = DuplicateSeries::normalize($title)) !== '') {
                $this->bookTitles[$key][] = [(int) $novel->id, $novel->author];
            }

            return ['result' => self::CREATED, 'novel' => $novel];
        });

        if ($outcome['result'] !== self::CREATED) {
            return $outcome;
        }

        /** @var Novel $novel */
        $novel = $outcome['novel'];
        if (array_key_exists('genres', $details)) {
            $this->applyTags($novel, array_map('strval', (array) $details['genres']));
        } else {
            $this->applyTags($novel, self::subjectTags($metadata['subjects']));
        }

        $covered = false;
        if (!empty($details['cover_bytes']) && ($info = @getimagesizefromstring((string) $details['cover_bytes']))) {
            $this->attachCover($novel, ['bytes' => (string) $details['cover_bytes'], 'type' => $info['mime'], 'name' => 'cover']);
            $covered = true;
        }
        if (!$covered && !empty($details['cover_url']) && ($downloaded = downloadCoverImage((string) $details['cover_url'], $novel->id))) {
            $novel->attachCover($downloaded['filename'], $downloaded['basename']);
            $covered = true;
        }
        if (!$covered && $cover !== null && ($details['file_cover'] ?? true)) {
            $this->attachCover($novel, $cover);
        }
        // A guess from its author's other books ("Vol. 2" joins "Vol. 1"):
        // one small query; never fails the import.
        try {
            if (BookSeries::inferFor($novel)['assigned'] > 0) {
                $row = DB::table('novels')->where('id', $novel->id)->first(['series', 'series_index', 'series_source']);
                $novel->forceFill((array) $row)->syncOriginalAttributes(['series', 'series_index', 'series_source']);
            }
        } catch (\Throwable $e) {
            Log::warning("Book {$novel->id}: series inference failed: " . $e->getMessage());
        }
        CacheHelper::clearNovelCache((int) $novel->id);

        Log::info('Book added', ['novel' => $novel->id, 'title' => $novel->name, 'chapters' => count($chapters)]);

        if ($lookup) {
            $this->queueLookup((int) $novel->id);
        }

        // Audiobooks still waiting for their book may be of this one: matched
        // with the usual confident rule. Never fails the import.
        try {
            $linked = app(\App\Audiobooks\AudiobookMatcher::class)->recheckFor($novel);
            if ($linked > 0) {
                Log::info("Book {$novel->id}: {$linked} unmatched " . ($linked === 1 ? 'audiobook' : 'audiobooks') . ' matched to it.');
            }
        } catch (\Throwable $e) {
            Log::warning("Book {$novel->id}: unmatched audiobooks were not checked against it: " . $e->getMessage());
        }

        return $outcome;
    }

    /**
     * The row, its chapters and the stored file, all or nothing: a failure
     * part way leaves no half-imported book behind.
     */
    private function create(string $file, string $url, string $title, array $metadata, array $chapters): Novel
    {
        $novel = DB::transaction(function () use ($url, $title, $metadata, $chapters) {
            $novel = new Novel();
            $novel->name = mb_substr($title, 0, 250);
            $novel->translator_url = $url;
            $novel->medium = Novel::MEDIUM_BOOK;
            $novel->group_id = 0;
            $novel->author = $metadata['authors'] !== [] ? mb_substr(implode(', ', $metadata['authors']), 0, 250) : null;
            $novel->description = $metadata['description'];
            $novel->no_of_chapters = count($chapters);
            $novel->origin_language = $metadata['language'];
            $novel->source_ref = $metadata['source_ref'] ?? null;
            // The file's own (Epub gives a valid one or null), whatever match the owner chose: its Details link.
            $novel->isbn = $metadata['isbn'];
            if (($metadata['alternative_titles'] ?? []) !== []) {
                $novel->alternative_titles = $metadata['alternative_titles'];
            }
            if (($metadata['series_source'] ?? null) !== null) {
                $novel->series = mb_substr((string) $metadata['series'], 0, 255);
                $novel->series_index = BookSeries::index($metadata['series_index'] ?? null);
                $novel->series_source = $metadata['series_source'];
            }
            // Complete on arrival: nothing will ever be added to it.
            $novel->status = 1;
            $novel->completed_at = now();
            $novel->save();

            foreach (array_values($chapters) as $index => $chapter) {
                $number = $index + 1;
                $row = new NovelChapter([
                    'novel_id' => $novel->id,
                    'chapter' => $number,
                    'number' => $number,
                    'sort_key' => $number,
                    // No volume: a book is one work (the chapter list and reader show no "Book 1").
                    'book' => 0,
                    'label' => mb_substr($chapter['label'], 0, 250),
                    'title' => mb_substr($chapter['label'], 0, 250),
                    'source_label' => mb_substr($chapter['label'], 0, 250),
                    'url' => $url . '/' . $number,
                ]);
                // Readable (status 1) but never "downloaded": no download_date,
                // so a whole book never shows as new chapters (home strip,
                // Activity, the daily email, the apps' updates, "new since you
                // last read"). The reader hears of it through its request instead.
                $row->status = 1;
                $row->description = $chapter['html'];
                $row->save();
            }

            return $novel;
        });

        $path = self::path($novel);
        try {
            File::ensureDirectoryExists(dirname($path), 0755);
            if (!File::copy($file, $path)) {
                throw new \RuntimeException("Could not store the ePub at {$path}");
            }
            // Its ePub is ready (and never stale: the chapters came from it).
            $novel->forceFill(['epub_generated' => now()])->saveQuietly();
        } catch (\Throwable $e) {
            // No file, no book: take the row and its chapters out again.
            $this->forget($novel);
            throw $e;
        }

        return $novel;
    }

    /** Remove a book entirely (row, chapters and their text, file). */
    public function forget(Novel $novel): void
    {
        DB::transaction(function () use ($novel) {
            $ids = NovelChapter::withTrashed()->where('novel_id', $novel->id)->pluck('id');
            foreach ($ids->chunk(500) as $chunk) {
                \App\ChapterText::whereIn('novel_chapter_id', $chunk)->delete();
                NovelChapter::withTrashed()->whereIn('id', $chunk)->forceDelete();
            }
            $novel->tags()->detach();
            $novel->forceDelete();
        });
        @unlink(self::path($novel));
    }

    /** Fill description, genres and cover from the catalogues, in the background. */
    public function queueLookup(int $novelId): void
    {
        try {
            Bus::dispatch((new RunNovelCommand('novel:metadata', ['novel' => $novelId], uniqid('cmd_', true)))->onQueue('commands'));
        } catch (\Throwable $e) {
            // The sync queue runs it here and rethrows; the book is there either way.
            Log::warning("Book lookup for {$novelId} failed: " . $e->getMessage());
        }
    }

    /** Longest tag kept (tags.name is 255; a real genre is far shorter). */
    public const MAX_TAG_LENGTH = 60;

    /** Most tags one book gets. */
    public const MAX_TAGS = 12;

    /**
     * Tags as given by a person or a catalogue, cleaned: "a;b, c" split,
     * trimmed, overlong ones dropped, title-cased, at most MAX_TAGS.
     *
     * @return string[]
     */
    public static function cleanTags(array $tags): array
    {
        $split = [];
        foreach ($tags as $tag) {
            foreach (preg_split('/\s*[;,|]\s*/u', (string) $tag) as $part) {
                $part = trim($part);
                if ($part !== '' && mb_strlen($part) <= self::MAX_TAG_LENGTH) {
                    $split[] = $part;
                }
            }
        }

        return array_slice(normalizeGenres($split), 0, self::MAX_TAGS);
    }

    /** @param string[] $tags */
    private function applyTags(Novel $novel, array $tags): void
    {
        $tags = self::cleanTags($tags);
        if ($tags === []) {
            return;
        }
        $ids = collect($tags)->map(fn($name) => Tag::firstOrCreate(['name' => $name])->id);
        $novel->tags()->syncWithoutDetaching($ids);
    }

    /**
     * The ePub's subjects as tags, when they read like genres ("Fantasy",
     * "Science fiction") rather than library headings ("England--Fiction").
     *
     * @return string[]
     */
    public static function subjectTags(array $subjects): array
    {
        $tags = [];
        foreach ($subjects as $subject) {
            $subject = trim(preg_replace('/\s*\([^)]*\)\s*/', ' ', (string) $subject) ?? '');
            if ($subject === '' || str_contains($subject, '--') || str_contains($subject, ',') || mb_strlen($subject) > 40) {
                continue;
            }
            $tags[] = $subject;
        }

        return array_slice(normalizeGenres($tags), 0, self::MAX_SUBJECT_TAGS);
    }

    /** @param array{bytes: string, type: string, name: string} $cover */
    private function attachCover(Novel $novel, array $cover): void
    {
        $extension = match ($cover['type']) {
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $name = md5($novel->id . microtime(true)) . '.' . $extension;

        try {
            Storage::disk('public')->put($name, $cover['bytes']);
            $novel->attachCover($name, $cover['name']);
        } catch (\Throwable $e) {
            Log::warning("Book {$novel->id}: the ePub's cover could not be stored: " . $e->getMessage());
        }
    }

    /** "the_left_hand-of darkness (v2).epub" → "The Left Hand of Darkness (v2)". */
    public static function titleFromFilename(string $name): string
    {
        $title = pathinfo($name, PATHINFO_FILENAME);
        $title = trim(preg_replace('/[_\s]+/', ' ', str_replace('-', ' ', $title)) ?? '');

        return $title !== '' ? \Illuminate\Support\Str::title($title) : 'Untitled book';
    }
}
