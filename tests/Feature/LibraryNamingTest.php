<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use App\Audiobooks\AudiobookNaming;
use App\Audiobooks\AudiobookShelf;
use App\Books\BookLibrary;
use App\Books\BookSeries;
use App\Books\CalibreImport;
use App\Books\CalibreWeb;
use App\BookSeriesInfo;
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

    /** A stored reading order for $name: [position, title] pairs. */
    private function storedOrder(string $name, array $entries): BookSeriesInfo
    {
        return BookSeriesInfo::create([
            'key' => BookSeriesInfo::keyOf($name), 'name' => $name, 'source' => BookSeriesInfo::SOURCE_HARDCOVER, 'checked_at' => now(),
            'entries' => array_map(fn(array $e) => ['position' => $e[0], 'title' => $e[1], 'authors' => ['Brandon Sanderson'], 'year' => null, 'cover_url' => null], $entries),
        ]);
    }

    public function test_a_title_naming_a_series_the_library_has_joins_it_with_the_lists_number(): void
    {
        // The library's Stormlight: a book in it, and its stored reading order.
        $this->book('The Way of Kings', ['series' => 'The Stormlight Archive', 'series_index' => 1]);
        $this->storedOrder('The Stormlight Archive', [[1, 'The Way of Kings'], [3, 'Oathbringer'], [3.5, 'Dawnshard'], [4, 'Rhythm of War']]);
        $naming = app(AudiobookNaming::class);

        // No number in the title, an author Audible does not know: the series is the library's, the number the list's.
        $long = 'Dawnshard : The Stormlight Archive';
        $dawnshard = $this->audiobook($long, ['author' => 'GraphicAudio']);
        $this->assertSame(['title', 'original_title', 'series', 'series_index'], $naming->apply($dawnshard));
        $dawnshard->refresh();
        $this->assertSame(['Dawnshard', $long, 'The Stormlight Archive', 3.5], [$dawnshard->title, $dawnshard->original_title, $dawnshard->series, $dawnshard->series_index]);
        $this->assertSame([], $naming->apply($dawnshard), 'a second run changes nothing');

        // Spelled the library's way (the shelf groups by the name as spelled); not on the list: no number.
        $novella = $this->audiobook('Edgedancer - Stormlight Archive');
        $naming->apply($novella);
        $novella->refresh();
        $this->assertSame(['Edgedancer', 'The Stormlight Archive', null], [$novella->title, $novella->series, $novella->series_index]);

        // In brackets too, numbered by the list.
        $bracketed = $this->audiobook('Oathbringer (The Stormlight Archive)');
        $naming->apply($bracketed);
        $this->assertSame(['Oathbringer', 'The Stormlight Archive', 3.0], [$bracketed->fresh()->title, $bracketed->fresh()->series, $bracketed->fresh()->series_index]);
    }

    public function test_a_series_only_another_audiobook_or_a_stored_list_has_is_recognised_too(): void
    {
        $this->audiobook('Skyward', ['series' => 'Skyward', 'series_index' => 1]);
        $this->audiobook('Sunreach', ['series' => 'Skyward Flight', 'series_index' => 1]);
        $this->storedOrder('The Queen\'s Thief', [[2, 'The Queen of Attolia']]);
        $naming = app(AudiobookNaming::class);

        // The longest name the title holds: Skyward Flight, not Skyward.
        $redawn = $this->audiobook('ReDawn: Skyward Flight');
        $naming->apply($redawn);
        $this->assertSame(['ReDawn', 'Skyward Flight', null], [$redawn->fresh()->title, $redawn->fresh()->series, $redawn->fresh()->series_index]);

        $queen = $this->audiobook('The Queen of Attolia: Queen\'s Thief', ['author' => 'Megan Whalen Turner']);
        $naming->apply($queen);
        $this->assertSame(['The Queen of Attolia', 'The Queen\'s Thief', 2.0], [$queen->fresh()->title, $queen->fresh()->series, $queen->fresh()->series_index]);
    }

    public function test_a_title_is_left_alone_when_the_library_has_no_such_series_or_it_is_part_of_the_title(): void
    {
        $this->book('Dune', ['series' => 'Dune', 'series_index' => 1, 'author' => 'Frank Herbert']);
        $this->book('The Final Empire', ['series' => 'Mistborn', 'series_index' => 1]);
        $this->book('Thrawn', ['series' => 'Star Wars: Thrawn', 'series_index' => 1, 'author' => 'Timothy Zahn']);
        // A web novel's series is no book series.
        Novel::create(['name' => 'Shadow Slave', 'series' => 'The Nightmare Spell', 'medium' => Novel::MEDIUM_NOVEL, 'translator_url' => 'https://example.test/ss', 'group_id' => 0, 'status' => 0]);
        $naming = app(AudiobookNaming::class);

        foreach ([
            'Dawnshard : The Stormlight Archive',   // a series the library does not have
            'Chapterhouse: Dune',                   // a one-word series after a colon is a title
            'Mistborn: Secret History',             // a title that begins with its series
            'Star Wars: Thrawn',                    // the series' own name
            'The Final Empire',                     // no place for a note
            'First Shadow: The Nightmare Spell',    // a web novel's series
        ] as $title) {
            $audiobook = $this->audiobook($title);
            $this->assertSame([], $naming->plan($audiobook), $title);
        }

        // Its own series (Audible's, the tags') is never replaced by the library's.
        $own = $this->audiobook('The Hero of Ages: Mistborn Saga', ['series' => 'The Cosmere']);
        $this->assertArrayNotHasKey('series', $naming->plan($own));
    }

    public function test_a_series_is_taken_from_the_title_only_when_the_library_backs_it_up(): void
    {
        // Another author's series that a title happens to end with.
        $this->book('Tarnished Knight', ['series' => 'The Lost Stars', 'series_index' => 1, 'author' => 'Jack Campbell']);
        $this->storedOrder('The Lost Stars', [[1, 'Tarnished Knight'], [2, 'Perilous Shield']]);
        $naming = app(AudiobookNaming::class);

        // Not on its list, not by its author: "Star Wars" of The Lost Stars would be wrong.
        $stars = $this->audiobook('Star Wars: Lost Stars', ['author' => 'Claudia Gray']);
        $this->assertSame([], $naming->plan($stars));
        // Nor with no author at all.
        $this->assertSame([], $naming->plan($this->audiobook('Star Wars: Lost Stars', ['author' => null])));

        // By the series' author: taken, though the list does not have it.
        $campbell = $this->audiobook('Imperfect Sword: The Lost Stars', ['author' => 'Jack Campbell']);
        $this->assertSame(['Imperfect Sword', 'The Lost Stars', null], array_values(array_intersect_key($naming->plan($campbell), array_flip(['title', 'series', 'series_index']))));

        // On the series' list: taken with its number, whoever the files credit.
        $listed = $this->audiobook('Perilous Shield (Lost Stars)', ['author' => 'GraphicAudio']);
        $this->assertSame(['Perilous Shield', 'The Lost Stars', 2.0], array_values(array_intersect_key($naming->plan($listed), array_flip(['title', 'series', 'series_index']))));

        // An audiobook whose book is in a series can only be in that one.
        $book = $this->book('Lost Stars', ['series' => 'Journey to Star Wars', 'series_index' => 1, 'author' => 'Jack Campbell']);
        $linked = $this->audiobook('Star Wars: The Lost Stars', ['author' => 'Jack Campbell', 'novel_id' => $book->id, 'matched_by' => 'manual', 'matched_at' => now()]);
        $this->assertSame([], $naming->plan($linked));
        $own = $this->audiobook('Lost Stars: Journey to Star Wars', ['author' => 'Claudia Gray', 'novel_id' => $book->id, 'matched_by' => 'manual', 'matched_at' => now()]);
        $this->assertSame(['Lost Stars', 'Journey to Star Wars'], [$naming->plan($own)['title'] ?? null, $naming->plan($own)['series'] ?? null]);
    }

    /** [title, series, series_index] of $audiobook once named. */
    private function named(Audiobook $audiobook): array
    {
        app(AudiobookNaming::class)->apply($audiobook);
        $audiobook->refresh();
        $this->assertSame([], app(AudiobookNaming::class)->plan($audiobook), 'a second run changes nothing');

        return [$audiobook->title, $audiobook->series, $audiobook->series_index];
    }

    /** The series tiles of the owner's shelf: name => how many audiobooks. */
    private function tiles(): array
    {
        $entries = AudiobookShelf::entries((new AudiobookShelf())->list(1, [], true));

        return array_map('count', array_column(array_filter($entries, 'is_array'), 'ids', 'series'));
    }

    public function test_audibles_spelling_of_a_series_becomes_the_librarys(): void
    {
        $rowling = ['author' => 'J.K. Rowling'];
        $corey = ['author' => 'James S. A. Corey'];
        $stone = $this->book("Harry Potter and the Philosopher's Stone", $rowling + ['series' => 'Harry Potter', 'series_index' => 1]);
        $wakes = $this->book('Leviathan Wakes', $corey + ['series' => 'Expanse', 'series_index' => 1]);
        $this->audiobook("Harry Potter and the Philosopher's Stone", $rowling + ['novel_id' => $stone->id]);
        $this->audiobook('Leviathan Wakes', $corey + ['novel_id' => $wakes->id]);

        $goblet = $this->audiobook('Harry Potter and the Goblet of Fire', ['author' => 'J. K. Rowling', 'series' => 'Harry Potter (Narrated by Stephen Fry)', 'series_index' => 4]);
        $this->assertSame(['Harry Potter and the Goblet of Fire', 'Harry Potter', 4.0], $this->named($goblet));
        $caliban = $this->audiobook("Caliban's War", ['author' => 'James S.A. Corey', 'series' => 'The Expanse', 'series_index' => 2]);
        $this->assertSame(["Caliban's War", 'Expanse', 2.0], $this->named($caliban));
        // A publisher names no author: the one series of that name.
        $gate = $this->audiobook("Abaddon's Gate", ['author' => 'GraphicAudio', 'series' => 'The Expanse', 'series_index' => 3]);
        $this->assertSame('Expanse', $this->named($gate)[1]);

        $this->assertEquals(['Harry Potter' => 2, 'Expanse' => 3], $this->tiles());
    }

    public function test_audiobooks_without_books_settle_on_one_spelling(): void
    {
        $one = $this->audiobook('Leviathan Wakes', ['author' => 'James S. A. Corey', 'series' => 'The Expanse', 'series_index' => 1]);
        $two = $this->audiobook("Caliban's War", ['author' => 'James S. A. Corey', 'series' => 'Expanse', 'series_index' => 2]);

        // Both planned at once: they never swap.
        $this->artisan('library:titles --apply --kind=audiobooks')
            ->expectsOutputToContain("audiobook #{$two->id}: Caliban's War · series The Expanse #2")
            ->assertSuccessful();
        $this->assertSame(['The Expanse', 'The Expanse'], [$one->fresh()->series, $two->fresh()->series]);
        $this->assertSame(['The Expanse' => 2], $this->tiles());
    }

    public function test_different_series_stay_apart(): void
    {
        $this->book('Theft of Swords', ['author' => 'Michael J. Sullivan', 'series' => 'The Riyria Revelations', 'series_index' => 1]);
        $this->book('Thrawn', ['author' => 'Timothy Zahn', 'series' => 'Star Wars: Thrawn', 'series_index' => 1]);
        $this->book('Legacy', ['author' => 'Ada Wren', 'series' => 'Legacy', 'series_index' => 1]);
        $this->book('Origins', ['author' => 'Bo Finch', 'series' => 'Echo', 'series_index' => 1]);
        $this->book('Sounds', ['author' => 'Cy Heron', 'series' => 'Echo', 'series_index' => 1]);

        foreach ([
            ['The Crown Tower', 'Michael J. Sullivan', 'The Riyria Chronicles'],
            ['Heir to the Empire', 'Timothy Zahn', 'Star Wars: The Thrawn Trilogy'],
            ['Inheritance', 'Dee Marsh', 'The Legacy'],     // the same name, another author's
            ['Whispers', 'GraphicAudio', 'The Echo'],       // nobody's name, and two authors have the series
            ['Skyward', 'Brandon Sanderson', 'Skyward (UK)'], // a note that is not about the recording
        ] as [$title, $author, $series]) {
            $audiobook = $this->audiobook($title, ['author' => $author, 'series' => $series, 'series_index' => 1]);
            $this->assertSame([], app(AudiobookNaming::class)->plan($audiobook), $series);
        }
    }

    public function test_an_audiobook_shown_under_its_books_series_keeps_its_own_name_for_it(): void
    {
        $book = $this->book('Leviathan Wakes', ['author' => 'James S. A. Corey', 'series' => 'Expanse', 'series_index' => 1]);
        $audiobook = $this->audiobook('Leviathan Wakes', ['author' => 'James S. A. Corey', 'series' => 'The Expanse', 'series_index' => 1, 'novel_id' => $book->id]);
        $this->assertSame([], app(AudiobookNaming::class)->plan($audiobook));
    }

    public function test_a_series_is_respelled_even_when_the_plain_title_is_taken(): void
    {
        $this->book('Desire', ['author' => 'Cameron Milan', 'series' => 'Desire']);
        $this->audiobook('Desire: A LitRPG Adventure', ['author' => 'Cameron Milan', 'series' => 'Desire', 'series_index' => 1]);
        $two = $this->audiobook('Desire: A LitRPG Adventure (Volume 2)', ['author' => 'Cameron Milan', 'series' => 'The Desire']);
        $this->assertSame(['series' => 'Desire'], app(AudiobookNaming::class)->plan($two));
    }

    public function test_initials_and_a_number_join_a_series_only_when_the_library_backs_it_up(): void
    {
        $this->book("Harry Potter and the Philosopher's Stone", ['author' => 'J.K. Rowling', 'series' => 'Harry Potter', 'series_index' => 1]);
        $title = 'HP 02 Harry Potter and the Chamber of Secrets';
        $rowling = ['author' => 'J. K. Rowling'];

        $this->assertSame(['Harry Potter and the Chamber of Secrets', 'Harry Potter', 2.0], $this->named($this->audiobook($title, $rowling)));

        $naming = app(AudiobookNaming::class);
        $this->assertSame([], $naming->plan($this->audiobook($title, ['author' => null])), 'no author');
        $this->assertSame([], $naming->plan($this->audiobook($title, ['author' => 'Ada Wren'])), 'another author');
        $this->assertSame([], $naming->plan($this->audiobook('HP 02 The Casual Vacancy', $rowling)), 'nothing says it is in the series');
        $this->assertSame([], $naming->plan($this->audiobook("HP 02 Harry Potter and the Philosopher's Stone", $rowling)), 'the library has it as number 1');
        $this->assertSame([], $naming->plan($this->audiobook('XY 02 Harry Potter and the Goblet of Fire', $rowling)), 'other initials');
    }

    public function test_a_release_name_with_the_series_and_number_in_brackets_joins_the_series(): void
    {
        $this->book('Fourth Wing', ['author' => 'Rebecca Yarros', 'series' => 'The Empyrean', 'series_index' => 1]);
        $title = 'Onyx Storm (Empyrean 03) by Rebecca Yarros 2025 m4b';

        $onyx = $this->audiobook($title, ['author' => null]);
        $this->assertSame(['Onyx Storm', 'The Empyrean', 3.0], $this->named($onyx));
        $this->assertSame($title, $onyx->original_title);
        $this->assertSame(['Iron Flame', 'The Empyrean', 2.0], $this->named($this->audiobook('Iron Flame (Empyrean 02)', ['author' => 'Rebecca Yarros'])));

        $naming = app(AudiobookNaming::class);
        foreach ([
            ['Onyx Storm (Empyrean 03) by Ada Wren 2025 m4b', null],               // another author's
            ['Onyx Storm (Empyrean 03) by Rebecca Yarros 2025 m4b', 'Ada Wren'],   // the two contradict
            ['Onyx Storm (Empyrean 03)', null],                                    // nobody to check
            ['Onyx Storm (Empyrean 03) sampler', 'Rebecca Yarros'],                // more than a release's tail
            ['The Set (Empyrean 1-3) by Rebecca Yarros', null],                    // a bundle
            ['Onyx Storm (Skyfall 03) by Rebecca Yarros 2025 m4b', null],          // no such series here
        ] as [$other, $author]) {
            $this->assertSame([], $naming->plan($this->audiobook($other, ['author' => $author])), $other);
        }
    }

    public function test_a_publishers_recording_that_leads_with_the_series_and_number_joins_it(): void
    {
        $this->book('A Court of Mist and Fury', ['author' => 'Sarah J. Maas', 'series' => 'A Court of Thorns and Roses', 'series_index' => 2]);
        $title = 'A Court of Thorns and Roses 4: A Court of Silver Flames 2 of 2';

        $this->assertSame(['A Court of Silver Flames 2 of 2', 'A Court of Thorns and Roses', 4.0],
            $this->named($this->audiobook($title, ['author' => 'Graphic Audio LLC.'])));

        // A named author who is not the series'.
        $this->assertSame([], app(AudiobookNaming::class)->plan($this->audiobook($title, ['author' => 'Ada Wren'])));
        // A series name two authors have: nobody can tell which.
        $this->book('Winter', ['author' => 'Ada Wren', 'series' => 'A Court of Thorns and Roses', 'series_index' => 1]);
        $this->assertSame([], app(AudiobookNaming::class)->plan($this->audiobook($title, ['author' => 'Graphic Audio LLC.'])));
    }

    public function test_the_shelf_groups_an_audiobook_named_after_its_series_and_library_titles_lists_it(): void
    {
        $kings = $this->book('The Way of Kings', ['series' => 'The Stormlight Archive', 'series_index' => 1]);
        $this->audiobook('The Way of Kings', ['novel_id' => $kings->id, 'matched_by' => 'manual', 'matched_at' => now()]);
        $this->audiobook('Oathbringer', ['series' => 'The Stormlight Archive', 'series_index' => 3]);
        $this->storedOrder('The Stormlight Archive', [[3.5, 'Dawnshard']]);
        $dawnshard = $this->audiobook('Dawnshard : The Stormlight Archive', ['author' => 'GraphicAudio']);

        $grid = $this->get(route('audiobooks.index', ['view' => 'grid']))->assertOk()->getContent();
        $this->assertStringContainsString('2 audiobooks ·', $grid);
        $this->assertStringContainsString('audiobooks/' . $dawnshard->id . '"', $grid, 'outside the series before it is named');

        $this->artisan('library:titles --kind=audiobooks')
            ->expectsOutputToContain('audiobook #' . $dawnshard->id . ': Dawnshard : The Stormlight Archive → Dawnshard · series The Stormlight Archive #3.5')
            ->assertSuccessful();
        $this->artisan('library:titles --kind=audiobooks --apply')->assertSuccessful();

        $grid = $this->get(route('audiobooks.index', ['view' => 'grid']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($grid, 'class="ab-item ab-item-series"'));
        $this->assertStringContainsString('3 audiobooks ·', $grid);
        $this->assertStringNotContainsString('audiobooks/' . $dawnshard->id . '"', $grid);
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
        $this->get(route('audiobooks.index'))->assertOk()->assertSee('Skyward Flight #2.5');
        $this->assertSame('Skyward Flight #3', BookSeries::label('Skyward Flight', 3.0));
    }
}
