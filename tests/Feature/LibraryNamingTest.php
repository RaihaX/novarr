<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use App\Audiobooks\AudiobookNaming;
use App\Books\BookLibrary;
use App\Books\BookSeries;
use App\Books\CalibreImport;
use App\Books\CalibreWeb;
use App\Novel;
use App\NovelRequest;
use App\Services\DuplicateSeries;
use App\Services\Requests\Requests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EpubBuilder;
use Tests\Support\FakeAudioProbe;
use Tests\TestCase;

/**
 * The library's naming (App\Books\TitleNaming) where it is applied:
 * audiobooks (App\Audiobooks\AudiobookNaming on import, the matcher, the
 * requests index, the API search), books (BookLibrary::naming() on
 * automatic imports, the review page's prefill, the duplicate index),
 * `library:titles` and the one way lists print a series
 * (BookSeries::label()). Sign-in is off: every call is the owner.
 */
class LibraryNamingTest extends TestCase
{
    use RefreshDatabase;

    private const LONG = 'Evershore: Skyward Flight: Novella 3';

    private string $booksDir;

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        Bus::fake([\App\Jobs\RunNovelCommand::class]);
        $this->booksDir = sys_get_temp_dir() . '/novarr-books-' . uniqid();
        config([
            'novarr.books.path' => $this->booksDir . '/uploads',
            'novarr.books.calibre_path' => $this->booksDir . '/calibre',
            'novarr.audiobooks.settle_seconds' => 0,
            'novarr.audiobooks.sources' => [],
            'novarr.calibre_web.push' => false,
        ]);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::makeDirectory(AudiobookLibrary::inbox(), 0775, true);
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        File::deleteDirectory($this->booksDir);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    // --- Fixtures ----------------------------------------------------------------

    private function audiobook(string $title, array $attrs = []): Audiobook
    {
        return Audiobook::create($attrs + [
            'title' => $title, 'author' => 'Brandon Sanderson', 'fingerprint' => sha1($title . uniqid('', true)),
            'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 3_600_000, 'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    private function book(string $name, array $attrs = []): Novel
    {
        return Novel::create(array_merge([
            'name' => $name, 'author' => 'Brandon Sanderson', 'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => BookLibrary::urlFor(sha1($name . $this->nextId++)), 'group_id' => 0, 'status' => 1, 'no_of_chapters' => 3,
        ], $attrs));
    }

    // --- Audiobooks: AudiobookNaming ----------------------------------------------

    public function test_a_rename_keeps_the_files_title_once(): void
    {
        $audiobook = $this->audiobook(self::LONG);
        $naming = app(AudiobookNaming::class);

        $this->assertSame(['title', 'original_title', 'series', 'series_index'], $naming->apply($audiobook));
        $audiobook->refresh();
        $this->assertSame('Evershore', $audiobook->title);
        $this->assertSame(self::LONG, $audiobook->original_title);
        $this->assertSame('Skyward Flight', $audiobook->series);
        $this->assertSame(3.0, $audiobook->series_index);
        $this->assertSame([], $naming->apply($audiobook), 'a second run changes nothing');

        // A later rename never overwrites what the files said.
        $audiobook->forceFill(['title' => 'Evershore (Skyward Flight #3)'])->save();
        $this->assertSame(['title'], $naming->apply($audiobook));
        $this->assertSame('Evershore', $audiobook->fresh()->title);
        $this->assertSame(self::LONG, $audiobook->fresh()->original_title);
    }

    public function test_a_known_series_is_never_overwritten_and_its_number_only_filled_when_they_agree(): void
    {
        $naming = app(AudiobookNaming::class);

        $other = $this->audiobook(self::LONG, ['series' => 'Cosmere']);
        $naming->apply($other);
        $other->refresh();
        $this->assertSame('Evershore', $other->title);
        $this->assertSame('Cosmere', $other->series);
        $this->assertNull($other->series_index, 'another series: its number is not taken');

        $same = $this->audiobook('ReDawn: Skyward Flight, Book 2', ['series' => 'Skyward Flight']);
        $naming->apply($same);
        $this->assertSame(2.0, $same->fresh()->series_index);

        $numbered = $this->audiobook('Sunreach: Skyward Flight: Novella 1', ['series' => 'Skyward Flight', 'series_index' => 5]);
        $naming->apply($numbered);
        $this->assertSame(5.0, $numbered->fresh()->series_index, 'a number already set stays');

        // A bare number names no series: without one known, the title stays (no series invented).
        $bare = $this->audiobook('Return of the Thief (Book 6)');
        $this->assertSame([], $naming->apply($bare));
        $bare->refresh();
        $this->assertSame('Return of the Thief (Book 6)', $bare->title);
        $this->assertNull($bare->series);
        $this->assertNull($bare->series_index);

        // With a series, a bare number fills its missing number.
        $known = $this->audiobook('Return of the Thief (Book 6)', ['series' => "Queen's Thief"]);
        $naming->apply($known);
        $this->assertSame(6.0, $known->fresh()->series_index);

        // The parts of one recording stay in the title.
        $half = $this->audiobook('A Court of Thorns and Roses (1 of 2)');
        $this->assertSame([], $naming->apply($half));
    }

    public function test_an_import_is_named_on_arrival_and_still_matched_by_its_raw_title(): void
    {
        // A book not renamed yet: only the files' long title is its name.
        $book = $this->book(self::LONG);
        File::put(AudiobookLibrary::inbox() . '/evershore.m4b', FakeAudioProbe::audioFile(600000, ['title' => self::LONG, 'artist' => 'Brandon Sanderson']));
        app(AudiobookInbox::class)->scan();

        $audiobook = Audiobook::where('source_name', 'evershore.m4b')->sole();
        $this->assertSame('Evershore', $audiobook->title);
        $this->assertSame(self::LONG, $audiobook->original_title);
        $this->assertSame('Skyward Flight', $audiobook->series);
        $this->assertSame(3.0, $audiobook->series_index);
        $this->assertSame($book->id, $audiobook->novel_id);
        $this->assertSame(Audiobook::STATUS_READY, $audiobook->status);
    }

    public function test_the_matcher_tries_the_original_title_too(): void
    {
        $audiobook = $this->audiobook('Evershore', ['original_title' => self::LONG, 'series' => 'Skyward Flight']);
        $titles = array_column(app(AudiobookMatcher::class)->candidates($audiobook), 0);

        $this->assertSame(['Evershore', self::LONG], array_slice($titles, 0, 2));
    }

    public function test_a_request_for_the_long_form_still_finds_the_audiobook(): void
    {
        $audiobook = $this->audiobook('Evershore', ['original_title' => self::LONG]);

        $found = app(Requests::class)->audiobookInLibrary(['title' => self::LONG, 'author' => 'Brandon Sanderson']);
        $this->assertSame($audiobook->id, $found?->id);
        $this->assertSame($audiobook->id, app(Requests::class)->audiobookInLibrary(['title' => 'Evershore', 'author' => null])?->id);
    }

    public function test_the_api_search_matches_the_series_and_the_original_title(): void
    {
        $this->audiobook('Evershore', ['original_title' => self::LONG, 'series' => 'Skyward Flight', 'series_index' => 3]);
        $this->audiobook('Scion');

        $titles = fn(string $q) => array_column($this->getJson('/api/v1/audiobooks?search=' . urlencode($q))->assertOk()->json('audiobooks'), 'title');
        $this->assertSame(['Evershore'], $titles('Skyward'));
        $this->assertSame(['Evershore'], $titles('Flight: Novella'));
        $this->assertSame(['Scion'], $titles('Scion'));
    }

    // --- Books -------------------------------------------------------------------

    public function test_an_automatic_import_stores_the_plain_title_and_the_titles_series(): void
    {
        $outcome = app(BookLibrary::class)->import(EpubBuilder::epub3(['title' => self::LONG, 'series' => null]), 'e.epub', lookup: false);
        $book = $outcome['novel']->fresh();

        $this->assertSame('Evershore', $book->name);
        $this->assertSame(['Evershore: Skyward Flight: Novella 3'], $book->alternative_titles);
        $this->assertSame('Skyward Flight', $book->series);
        $this->assertSame(3.0, $book->series_index);
        $this->assertSame(BookSeries::TITLE, $book->series_source);

        // The inference (books:series) never clears it.
        $this->artisan('books:series')->assertSuccessful();
        $this->assertSame('Skyward Flight', $book->fresh()->series);
        $this->assertSame(BookSeries::TITLE, $book->fresh()->series_source);

        // The old name still finds it: the upload check and the duplicate index.
        $this->assertSame($book->id, BookLibrary::existing(self::LONG, 'Ada Wren')?->id);
        $this->assertSame($book->id, app(DuplicateSeries::class)->find(self::LONG, Novel::MEDIUM_BOOK)['novel']->id ?? null);
        // Books only: a web novel's alternative titles are not read for this.
        $this->assertNull(app(DuplicateSeries::class)->find(self::LONG, Novel::MEDIUM_NOVEL));
    }

    public function test_the_files_series_wins_over_the_titles(): void
    {
        // The ePub says "Orchard Cycle" #2.
        $book = app(BookLibrary::class)->import(EpubBuilder::epub3(['title' => self::LONG]), 'e.epub', lookup: false)['novel']->fresh();

        $this->assertSame('Evershore', $book->name);
        $this->assertSame('Orchard Cycle', $book->series);
        $this->assertSame(2.0, $book->series_index);
        $this->assertSame(BookSeries::EPUB, $book->series_source);
    }

    public function test_naming_rules_for_a_series_already_set(): void
    {
        // A file's series without a number: the title's number when the series agree.
        $named = BookLibrary::naming('Edgedancer (The Stormlight Archive #2.5)', 'Stormlight Archive', null, BookSeries::EPUB);
        $this->assertSame(['Edgedancer', 'Stormlight Archive', 2.5, BookSeries::EPUB], [$named['name'], $named['series'], $named['series_index'], $named['series_source']]);

        // Another series: kept, no number taken, the title still plain.
        $named = BookLibrary::naming('Edgedancer (Cosmere #7)', 'Stormlight Archive', null, BookSeries::CALIBRE);
        $this->assertSame(['Edgedancer', null], [$named['name'], $named['series_source']]);

        // A guess gives way to the title's series.
        $named = BookLibrary::naming(self::LONG, 'Evershore', null, BookSeries::INFERRED);
        $this->assertSame(['Skyward Flight', 3.0, BookSeries::TITLE], [$named['series'], $named['series_index'], $named['series_source']]);

        // The owner's series: untouched; the title loses only a note naming that very series.
        $named = BookLibrary::naming(self::LONG, 'Skyward Flight', null, BookSeries::MANUAL);
        $this->assertSame(['Evershore', null], [$named['name'], $named['series_source']]);
        $named = BookLibrary::naming(self::LONG, 'Cosmere', null, BookSeries::MANUAL);
        $this->assertSame([self::LONG, []], [$named['name'], $named['alternative_titles']]);
    }

    public function test_a_calibre_import_is_named_and_calibres_series_wins(): void
    {
        config(['novarr.calibre_web.url' => 'https://calibre.test', 'novarr.calibre_web.username' => 'n', 'novarr.calibre_web.password' => 'p', 'novarr.calibre_web.languages' => ['eng']]);
        $entry = "<entry><title>" . self::LONG . "</title><id>urn:uuid:uuid-9</id><updated>2026-11-20T00:00:00+00:00</updated><author><name>Brandon Sanderson</name></author>"
            . '<dcterms:language>eng</dcterms:language><content type="xhtml"><div xmlns="http://www.w3.org/1999/xhtml">SERIES: Cosmere [1.00]<br/><p>About.</p></div></content>'
            . '<link rel="http://opds-spec.org/acquisition" href="/opds/download/9/epub/" length="1" title="EPUB" type="application/epub+zip"/></entry>';
        $feed = '<?xml version="1.0" encoding="UTF-8"?><feed xmlns="http://www.w3.org/2005/Atom" xmlns:dcterms="http://purl.org/dc/terms/"><id>x</id>' . $entry . '</feed>';
        $epub = file_get_contents(EpubBuilder::epub3(['title' => 'File 9', 'series' => null]));
        Http::fake(fn($request) => match (true) {
            str_contains($request->url(), '/opds/new') => Http::response($feed),
            str_contains($request->url(), '/opds/download/9/epub/') => Http::response($epub),
            default => Http::response('', 404),
        });

        $outcome = app(CalibreImport::class)->import(app(CalibreWeb::class)->recent()['entries'][0]);
        $book = $outcome['novel']->fresh();

        $this->assertSame(CalibreImport::IMPORTED, $outcome['result']);
        $this->assertSame('Evershore', $book->name);
        $this->assertSame([self::LONG], $book->alternative_titles);
        $this->assertSame('Cosmere', $book->series);
        $this->assertSame(1.0, $book->series_index);
        $this->assertSame(BookSeries::CALIBRE, $book->series_source);
    }

    public function test_the_review_page_prefills_the_plain_title_and_keeps_what_the_owner_types(): void
    {
        Http::fake(['*' => Http::response([])]);
        $upload = fn() => $this->post('/books/upload', ['epub' => new UploadedFile(EpubBuilder::epub3(['title' => self::LONG, 'series' => null]), 'e.epub', 'application/epub+zip', null, true)]);

        $upload();
        $request = NovelRequest::where('medium', Novel::MEDIUM_BOOK)->latest('id')->firstOrFail();
        $this->get("/books/review/{$request->id}")->assertOk()
            ->assertSee('value="Evershore"', false)
            ->assertSee('Series from the title: <span>Skyward Flight #3</span>', false);

        // Kept as pre-filled: plain, with the title's series and the long form findable.
        $fields = ['match' => 'file', 'author' => 'Brandon Sanderson', 'description' => '', 'genres' => '', 'cover' => 'none'];
        $this->post("/books/review/{$request->id}/approve", $fields + ['title' => 'Evershore'])->assertRedirect();
        $book = Novel::books()->sole();
        $this->assertSame('Evershore', $book->name);
        $this->assertSame('Skyward Flight', $book->series);
        $this->assertSame(3.0, $book->series_index);
        $this->assertSame(BookSeries::TITLE, $book->series_source);
        $this->assertSame([self::LONG], $book->alternative_titles);

        // Typed by the owner: stored as typed, never named again.
        $book->forceDelete();
        $upload();
        $request = NovelRequest::where('medium', Novel::MEDIUM_BOOK)->latest('id')->firstOrFail();
        $this->post("/books/review/{$request->id}/approve", $fields + ['title' => self::LONG])->assertRedirect();
        $typed = Novel::books()->sole();
        $this->assertSame(self::LONG, $typed->name);
        $this->assertNull($typed->series);
        $this->assertNull($typed->alternative_titles);
    }

    // --- library:titles ------------------------------------------------------------

    /** @return array{audiobook: Audiobook, book: Novel, manual: Novel, novel: Novel} */
    private function untidyLibrary(): array
    {
        return [
            'audiobook' => $this->audiobook(self::LONG),
            'book' => $this->book("Return of the Thief (Queen's Thief Book 6)"),
            // The owner's series, and a note naming another one: untouched.
            'manual' => $this->book('The Final Empire (Mistborn #1)', ['series' => 'Cosmere', 'series_source' => BookSeries::MANUAL]),
            // Web novels keep their names.
            'novel' => Novel::create(['name' => 'Shadow Slave (Book 2)', 'medium' => Novel::MEDIUM_NOVEL, 'translator_url' => 'https://example.test/ss', 'group_id' => 0, 'status' => 0]),
        ];
    }

    public function test_library_titles_lists_without_writing_then_applies_once(): void
    {
        $rows = $this->untidyLibrary();
        $before = [DB::table('audiobooks')->get()->toArray(), DB::table('novels')->get()->toArray()];

        $this->artisan('library:titles')
            ->expectsOutputToContain('audiobook #' . $rows['audiobook']->id . ': ' . self::LONG . ' → Evershore · series Skyward Flight #3')
            ->expectsOutputToContain('book #' . $rows['book']->id . ": Return of the Thief (Queen's Thief Book 6) → Return of the Thief · series Queen's Thief #6")
            ->expectsOutputToContain('1 audiobook and 1 book would change. Nothing was written')
            ->assertSuccessful();
        $this->assertEquals($before, [DB::table('audiobooks')->get()->toArray(), DB::table('novels')->get()->toArray()], 'a dry run writes nothing');

        $this->artisan('library:titles --apply')->expectsOutputToContain('1 audiobook and 1 book renamed.')->assertSuccessful();
        $this->assertSame('Evershore', $rows['audiobook']->fresh()->title);
        $book = $rows['book']->fresh();
        $this->assertSame('Return of the Thief', $book->name);
        $this->assertSame(["Return of the Thief (Queen's Thief Book 6)"], $book->alternative_titles);
        $this->assertSame(["Queen's Thief", 6.0, BookSeries::TITLE], [$book->series, $book->series_index, $book->series_source]);
        $this->assertSame('The Final Empire (Mistborn #1)', $rows['manual']->fresh()->name);
        $this->assertSame('Cosmere', $rows['manual']->fresh()->series);
        $this->assertSame('Shadow Slave (Book 2)', $rows['novel']->fresh()->name);

        $this->artisan('library:titles --apply')->expectsOutputToContain('0 audiobooks and 0 books renamed.')->assertSuccessful();
    }

    public function test_library_titles_kind_limits_it(): void
    {
        $rows = $this->untidyLibrary();

        $this->artisan('library:titles --apply --kind=books')->expectsOutputToContain('0 audiobooks and 1 book renamed.')->assertSuccessful();
        $this->assertSame(self::LONG, $rows['audiobook']->fresh()->title);
        $this->assertSame('Return of the Thief', $rows['book']->fresh()->name);

        $this->artisan('library:titles --apply --kind=audiobooks')->expectsOutputToContain('1 audiobook and 0 books renamed.')->assertSuccessful();
        $this->assertSame('Evershore', $rows['audiobook']->fresh()->title);

        $this->artisan('library:titles --kind=comics')->assertFailed();
    }

    // --- Never two works by one author under one title ------------------------------

    public function test_library_titles_keeps_two_volumes_that_would_get_one_title(): void
    {
        $milan = ['author' => 'Cameron Milan', 'series' => 'Desire', 'series_source' => BookSeries::CALIBRE];
        $one = $this->book('Desire: A LitRPG Adventure (Volume 1)', $milan);
        $two = $this->book('Desire: A LitRPG Adventure (Volume 2)', $milan);
        // The same plain title by another author is no collision.
        $other = $this->book('Desire: A LitRPG Adventure (Volume 3)', ['author' => 'Ada Wren', 'series' => 'Desire', 'series_source' => BookSeries::CALIBRE]);
        // A book already called the plain title blocks the rename.
        $this->book('Exodus', ['author' => 'J.J. Green']);
        $exodus = $this->book('Exodus: Empires at War: Book 1', ['author' => 'J.J. Green', 'series' => 'Exodus: Empires at War', 'series_source' => BookSeries::CALIBRE]);
        // A known series shown on the line, so it can be judged by itself.
        $butcher = $this->book('Butcher & Blackbird: The Ruinous Love Trilogy', ['author' => 'Brynne Weaver', 'series' => 'The Ruinous Love Trilogy', 'series_index' => 1, 'series_source' => BookSeries::CALIBRE]);
        $before = DB::table('novels')->orderBy('id')->get()->toArray();

        $this->artisan('library:titles')
            ->expectsOutputToContain("book #{$one->id}: Desire: A LitRPG Adventure (Volume 1) kept: \"Desire: A LitRPG Adventure\" would be the title of 2 books by Cameron Milan")
            ->expectsOutputToContain("book #{$two->id}: Desire: A LitRPG Adventure (Volume 2) kept: \"Desire: A LitRPG Adventure\" would be the title of 2 books by Cameron Milan")
            ->expectsOutputToContain("book #{$exodus->id}: Exodus: Empires at War: Book 1 kept: \"Exodus\" would be the title of 2 books by J.J. Green")
            ->expectsOutputToContain("book #{$other->id}: Desire: A LitRPG Adventure (Volume 3) → Desire: A LitRPG Adventure · series Desire #3")
            ->expectsOutputToContain("book #{$butcher->id}: Butcher & Blackbird: The Ruinous Love Trilogy → Butcher & Blackbird · series The Ruinous Love Trilogy #1 (unchanged)")
            ->expectsOutputToContain('0 audiobooks and 2 books would change. Nothing was written: run with --apply to change them. 3 kept as they are: the new title would not be unique.')
            ->assertSuccessful();
        $this->assertEquals($before, DB::table('novels')->orderBy('id')->get()->toArray(), 'a dry run writes nothing');

        $this->artisan('library:titles --apply')
            ->expectsOutputToContain("book #{$one->id}: Desire: A LitRPG Adventure (Volume 1) kept:")
            ->expectsOutputToContain('0 audiobooks and 2 books renamed. 3 kept as they are: the new title would not be unique.')
            ->assertSuccessful();
        // A kept work: nothing written at all (its series number neither).
        foreach ([$one, $two, $exodus] as $book) {
            $this->assertEquals(collect($before)->firstWhere('id', $book->id), DB::table('novels')->where('id', $book->id)->first());
        }
        $this->assertSame('Desire: A LitRPG Adventure', $other->fresh()->name);
        $this->assertSame(3.0, $other->fresh()->series_index);
        $this->assertSame('Butcher & Blackbird', $butcher->fresh()->name);
    }

    public function test_a_book_with_no_author_collides_only_with_one_with_none(): void
    {
        $known = $this->book('Desire: A LitRPG Adventure (Volume 1)', ['author' => 'Cameron Milan', 'series' => 'Desire', 'series_source' => BookSeries::CALIBRE]);
        $none = $this->book('Desire: A LitRPG Adventure (Volume 2)', ['author' => null, 'series' => 'Desire', 'series_source' => BookSeries::CALIBRE]);

        $this->artisan('library:titles --apply')->expectsOutputToContain('0 audiobooks and 2 books renamed.')->assertSuccessful();
        $this->assertSame('Desire: A LitRPG Adventure', $known->fresh()->name);
        $this->assertSame('Desire: A LitRPG Adventure', $none->fresh()->name);

        $a = $this->book('Exodus: Empires at War: Book 1', ['author' => null, 'series' => 'Exodus: Empires at War', 'series_source' => BookSeries::CALIBRE]);
        $b = $this->book('Exodus: Empires at War: Book 2', ['author' => '', 'series' => 'Exodus: Empires at War', 'series_source' => BookSeries::CALIBRE]);
        $this->artisan('library:titles')
            ->expectsOutputToContain("book #{$a->id}: Exodus: Empires at War: Book 1 kept: \"Exodus\" would be the title of 2 books with no author")
            ->expectsOutputToContain('2 kept as they are: the new title would not be unique.')
            ->assertSuccessful();
    }

    public function test_library_titles_keeps_audiobooks_that_would_get_one_title(): void
    {
        $one = $this->audiobook('Desire: A LitRPG Adventure (Volume 1)', ['author' => 'Cameron Milan', 'series' => 'Desire']);
        $two = $this->audiobook('Desire: A LitRPG Adventure (Volume 2)', ['author' => 'Cameron Milan', 'series' => 'Desire']);
        $other = $this->audiobook('Desire: A LitRPG Adventure (Volume 3)', ['author' => 'Ada Wren', 'series' => 'Desire']);
        // A book with that title is no audiobook: books and audiobooks are checked apart.
        $this->book('Desire: A LitRPG Adventure', ['author' => 'Ada Wren']);

        $this->artisan('library:titles --apply --kind=audiobooks')
            ->expectsOutputToContain("audiobook #{$one->id}: Desire: A LitRPG Adventure (Volume 1) kept: \"Desire: A LitRPG Adventure\" would be the title of 2 audiobooks by Cameron Milan")
            ->expectsOutputToContain("audiobook #{$two->id}: Desire: A LitRPG Adventure (Volume 2) kept:")
            ->expectsOutputToContain('1 audiobook and 0 books renamed. 2 kept as they are: the new title would not be unique.')
            ->assertSuccessful();
        $this->assertSame('Desire: A LitRPG Adventure (Volume 1)', $one->fresh()->title);
        $this->assertNull($one->fresh()->original_title);
        $this->assertNull($one->fresh()->series_index, 'a kept work: nothing written');
        $this->assertSame('Desire: A LitRPG Adventure (Volume 2)', $two->fresh()->title);
        $this->assertSame('Desire: A LitRPG Adventure', $other->fresh()->title);
    }

    public function test_an_audiobook_keeps_its_long_title_when_another_by_its_author_has_the_plain_one(): void
    {
        $naming = app(AudiobookNaming::class);
        $this->audiobook('Desire: A LitRPG Adventure', ['author' => 'Cameron Milan', 'series' => 'Desire', 'series_index' => 1]);
        $two = $this->audiobook('Desire: A LitRPG Adventure (Volume 2)', ['author' => 'Cameron Milan', 'series' => 'Desire']);

        $this->assertSame([], $naming->apply($two));
        $this->assertSame('Desire: A LitRPG Adventure (Volume 2)', $two->fresh()->title);

        // Another author's: renamed.
        $wren = $this->audiobook('Desire: A LitRPG Adventure (Volume 2)', ['author' => 'Ada Wren', 'series' => 'Desire']);
        $this->assertContains('title', $naming->apply($wren));
        $this->assertSame('Desire: A LitRPG Adventure', $wren->fresh()->title);
    }

    public function test_an_import_keeps_the_long_title_when_another_book_by_its_author_has_the_plain_one(): void
    {
        // Volume 1, renamed already: it goes by its long title too.
        $first = $this->book('Desire: A LitRPG Adventure', ['author' => 'Cameron Milan']);
        $first->forceFill(['alternative_titles' => ['Desire: A LitRPG Adventure (Volume 1)']])->save();
        $library = app(BookLibrary::class);

        $two = $library->import(EpubBuilder::epub3(['title' => 'Desire: A LitRPG Adventure (Volume 2)', 'series' => 'Desire', 'author' => 'Cameron Milan']), 'd.epub', lookup: false);
        $this->assertSame(BookLibrary::CREATED, $two['result']);
        $this->assertSame('Desire: A LitRPG Adventure (Volume 2)', $two['novel']->fresh()->name);

        // The same book coming in again (it goes by the long title already): still the duplicate.
        $again = $library->import(EpubBuilder::epub3(['title' => 'Desire: A LitRPG Adventure (Volume 1)', 'series' => 'Desire', 'author' => 'Cameron Milan']), 'd1.epub', lookup: false);
        $this->assertSame(BookLibrary::DUPLICATE, $again['result']);
        $this->assertSame($first->id, $again['novel']->id);
    }

    // --- One way of printing a series --------------------------------------------------

    public function test_lists_print_a_half_as_hash_two_point_five(): void
    {
        $this->book('Edgedancer', ['series' => 'The Stormlight Archive', 'series_index' => 2.5, 'series_source' => BookSeries::EPUB]);
        $this->audiobook('Sunreach', ['series' => 'Skyward Flight', 'series_index' => 2.5]);

        $grid = $this->get(route('novels.index', ['medium' => 'book', 'view' => 'grid', 'search' => 'Edgedancer']))->assertOk()->getContent();
        $this->assertStringContainsString('The Stormlight Archive #2.5', $grid);
        $this->get(route('audiobooks.manage'))->assertOk()->assertSee('Skyward Flight #2.5');
        $this->assertSame('Skyward Flight #3', BookSeries::label('Skyward Flight', 3.0));
    }
}
