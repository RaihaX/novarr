<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use App\DownloadGrab;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioProbe;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Many audiobooks per book (its parts): "Skyward Flight: the Collection"
 * (three novellas in one ePub) with "Sunreach", "ReDawn" and "Evershore".
 * The schema, listening order, the owner's links (match(), "Add as another
 * part", the collection suggested from the audiobook's series), what each
 * shows (its own title once the book has several), the novel summary's
 * `audiobooks`, the book page's rows, a grab for another part, and a book
 * deleted for good. Readers' uploads: AudiobookUploadsTest.
 */
class AudiobookPartsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::makeDirectory(AudiobookLibrary::inbox(), 0775, true);
        config(['novarr.audiobooks.settle_seconds' => 0]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name, ?string $author = 'Brandon Sanderson', array $attrs = []): Novel
    {
        return Novel::create($attrs + [
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function audiobook(string $title, ?int $novelId = null, array $attrs = []): Audiobook
    {
        return Audiobook::create($attrs + [
            'title' => $title, 'novel_id' => $novelId, 'author' => 'Brandon Sanderson', 'fingerprint' => sha1($title . uniqid('', true)),
            'status' => $novelId ? Audiobook::STATUS_READY : Audiobook::STATUS_UNMATCHED, 'dir' => 'x', 'duration_ms' => 3_600_000,
            'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    /** The collection and its three novellas, all linked: [book, Sunreach, ReDawn, Evershore]. */
    private function collection(): array
    {
        $book = $this->book('Skyward Flight: the Collection');
        $sunreach = $this->audiobook('Sunreach', $book->id, ['series' => 'Skyward Flight', 'series_index' => 1, 'narrator' => 'Suzy Jackson']);
        $redawn = $this->audiobook('ReDawn', $book->id, ['series' => 'Skyward Flight', 'series_index' => 2, 'duration_ms' => 7_200_000]);
        $evershore = $this->audiobook('Evershore', $book->id, ['series' => 'Skyward Flight', 'series_index' => 3]);

        return [$book, $sunreach, $redawn, $evershore];
    }

    // --- Schema and order -------------------------------------------------------

    public function test_a_book_can_have_two_audiobooks(): void
    {
        $book = $this->book('Skyward Flight: the Collection');
        $this->audiobook('Sunreach', $book->id);
        $this->audiobook('ReDawn', $book->id);

        $this->assertSame(2, Audiobook::where('novel_id', $book->id)->count());
        $this->assertTrue(Schema::hasIndex('audiobooks', 'idx_audiobooks_novel'));
        $this->assertFalse(Schema::hasIndex('audiobooks', 'uniq_audiobooks_novel'));
    }

    public function test_a_books_audiobooks_are_in_listening_order(): void
    {
        $book = $this->book('Omnibus');
        $loose = $this->audiobook('Zeta extras', $book->id);
        $second = $this->audiobook('Second', $book->id, ['series_index' => 2]);
        $alsoLoose = $this->audiobook('Alpha extras', $book->id);
        $first = $this->audiobook('First', $book->id, ['series_index' => 1]);
        $gone = $this->audiobook('Removed', $book->id, ['series_index' => 0.5]);
        $gone->delete();

        $ids = [$first->id, $second->id, $alsoLoose->id, $loose->id];
        $this->assertSame($ids, AudiobookLibrary::allForNovel($book->id)->pluck('id')->all());
        $this->assertSame($ids, $book->audiobooks->pluck('id')->all());
        $this->assertSame($ids, array_column(AudiobookLibrary::novelParts()[$book->id], 'id'));
        $this->assertSame($first->id, AudiobookLibrary::forNovel($book->id)->id);
        $this->assertSame(['id' => $first->id, 'duration_ms' => 3_600_000], AudiobookLibrary::novelMap()[$book->id]);
        $this->assertSame(['id' => $first->id, 'title' => 'First', 'duration_ms' => 3_600_000, 'series_index' => 1.0], AudiobookLibrary::novelParts()[$book->id][0]);
        $this->assertNull(AudiobookLibrary::novelParts()[$book->id][2]['series_index']);
    }

    // --- Matching ---------------------------------------------------------------

    public function test_the_owner_links_a_second_and_third_audiobook_to_a_book(): void
    {
        $matcher = app(AudiobookMatcher::class);
        $book = $this->book('Skyward Flight: the Collection');
        $sunreach = $this->audiobook('Sunreach', $book->id);
        $redawn = $this->audiobook('ReDawn');
        $evershore = $this->audiobook('Evershore');
        // A removed audiobook still pointing at the book is no blocker.
        $this->audiobook('Old removed', $book->id)->delete();

        $this->assertNull($matcher->match($redawn, $book->id));
        $this->assertNull($matcher->match($evershore, $book->id));

        $this->assertSame([$book->id, $book->id, $book->id], [$sunreach->fresh()->novel_id, $redawn->fresh()->novel_id, $evershore->fresh()->novel_id]);
        $this->assertSame(Audiobook::STATUS_READY, $evershore->fresh()->status);
        $this->assertCount(3, AudiobookLibrary::novelParts()[$book->id]);
        $this->assertSame('That is not a book in the library.', $matcher->match($redawn, Novel::create(['name' => 'A Web Novel', 'status' => 0, 'group_id' => 1])->id));
    }

    public function test_an_import_with_the_same_title_still_waits_for_the_owner(): void
    {
        $book = $this->book('The Final Empire');
        $this->audiobook('The Final Empire', $book->id);
        $second = $this->audiobook('The Final Empire');

        app(AudiobookMatcher::class)->autoMatch($second);

        $this->assertNull($second->fresh()->novel_id);
        $this->assertSame(Audiobook::STATUS_UNMATCHED, $second->fresh()->status);
        $this->assertSame(AudiobookMatcher::NOTE_ALREADY_LINKED, $second->fresh()->match_note);
    }

    public function test_a_grab_for_a_book_that_has_an_audiobook_is_linked_to_it_as_another(): void
    {
        $book = $this->book('Skyward Flight: the Collection');
        $sunreach = $this->audiobook('Sunreach', $book->id, ['series' => 'Skyward Flight', 'series_index' => 1]);
        // Grabbed from the book page's "Find another part of the audiobook".
        file_put_contents(AudiobookLibrary::inbox() . '/ReDawn.m4b', FakeAudioProbe::audioFile(600000, ['title' => 'ReDawn', 'artist' => 'Brandon Sanderson'], [], false, 'redawn'));
        DownloadGrab::create([
            'kind' => 'audiobook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '7', 'title' => 'ReDawn', 'size' => 1,
            'status' => 'completed', 'completed_at' => now(), 'completed_path' => 'ReDawn.m4b', 'novel_id' => $book->id, 'progress_at' => now(),
        ]);

        $this->assertSame(1, app(AudiobookInbox::class)->scan()['imported']);

        $redawn = Audiobook::where('title', 'ReDawn')->sole();
        $this->assertSame($book->id, $redawn->novel_id);
        $this->assertSame(Audiobook::STATUS_READY, $redawn->status);
        $this->assertSame($book->id, $sunreach->fresh()->novel_id);
        $this->assertSame([$sunreach->id, $redawn->id], array_column(AudiobookLibrary::novelParts()[$book->id], 'id'));
    }

    // --- Suggestions ------------------------------------------------------------

    public function test_the_collection_named_after_the_series_is_suggested(): void
    {
        $matcher = app(AudiobookMatcher::class);
        $collection = $this->book('Skyward Flight: the Collection');
        // A sibling volume of the series, merely in it: not suggested.
        $this->book('Skyward', 'Brandon Sanderson', ['series' => 'Skyward Flight', 'series_index' => 1]);
        // Starts with the series' letters, not its words.
        $this->book('Skyward Flighted Things');
        // Named after the series, by someone else.
        $this->book('Skyward Flight Companion', 'Ada Wren');
        // A web novel is not a book.
        Novel::create(['name' => 'Skyward Flight Web', 'author' => 'Brandon Sanderson', 'status' => 0, 'group_id' => 1]);

        $sunreach = $this->audiobook('Sunreach', null, ['series' => 'The Skyward Flight']);
        $this->assertSame([$collection->id], $matcher->suggestions($sunreach)->pluck('id')->all());
        $this->assertTrue($matcher->suggestions($sunreach)->first()->relationLoaded('file'));

        // An unknown author never contradicts. By name: "Skyward Flight Companion" first.
        $unknown = $this->audiobook('ReDawn', null, ['series' => 'Skyward Flight', 'author' => null]);
        $companion = Novel::where('name', 'Skyward Flight Companion')->value('id');
        $this->assertSame([$companion, $collection->id], $matcher->suggestions($unknown)->pluck('id')->all());
        $this->assertSame([$companion], $matcher->suggestions($unknown, 1)->pluck('id')->all());

        // No series, or one too short to tell: nothing.
        $this->assertTrue($matcher->suggestions($this->audiobook('Evershore'))->isEmpty());
        $this->book('Odd: the Collection');
        $this->assertTrue(app(AudiobookMatcher::class)->suggestions($this->audiobook('Short', null, ['series' => 'Odd']))->isEmpty());

        // The book that IS the audiobook (the same title) is not a "part of".
        $this->book('Mistborn');
        $whole = $this->audiobook('Mistborn (Unabridged)', null, ['series' => 'Mistborn']);
        $this->assertTrue(app(AudiobookMatcher::class)->suggestions($whole)->isEmpty());
    }

    // --- What each shows ----------------------------------------------------------

    public function test_an_audiobook_shows_its_own_title_once_its_book_has_two(): void
    {
        $book = $this->book('Skyward Flight: the Collection');
        $sunreach = $this->audiobook('Sunreach', $book->id);

        $this->assertSame('Skyward Flight: the Collection', $sunreach->fresh()->load('novel')->displayTitle());
        $this->getJson("/api/v1/audiobooks/{$sunreach->id}")->assertOk()->assertJsonPath('audiobook.title', 'Skyward Flight: the Collection');

        $redawn = $this->audiobook('ReDawn', $book->id);
        $this->assertSame('Sunreach', $sunreach->fresh()->load('novel')->displayTitle());
        $this->getJson("/api/v1/audiobooks/{$sunreach->id}")->assertJsonPath('audiobook.title', 'Sunreach')->assertJsonPath('audiobook.novel_id', $book->id);
        $titles = collect($this->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'))->pluck('title', 'id');
        $this->assertSame(['Sunreach', 'ReDawn'], [$titles[$sunreach->id], $titles[$redawn->id]]);
    }

    public function test_the_novel_summary_lists_every_audiobook_last(): void
    {
        [$book, $sunreach, $redawn, $evershore] = $this->collection();
        $plain = $this->book('No Audio Here');

        $novels = collect($this->getJson('/api/v1/novels?medium=book')->assertOk()->json('novels'))->keyBy('id');
        $summary = $novels[$book->id];
        $this->assertSame('audiobooks', array_key_last($summary));
        $this->assertSame(['id' => $sunreach->id, 'duration_ms' => 3_600_000], $summary['audiobook']);
        $this->assertSame([
            ['id' => $sunreach->id, 'duration_ms' => 3_600_000, 'title' => 'Sunreach', 'series_index' => 1],
            ['id' => $redawn->id, 'duration_ms' => 7_200_000, 'title' => 'ReDawn', 'series_index' => 2],
            ['id' => $evershore->id, 'duration_ms' => 3_600_000, 'title' => 'Evershore', 'series_index' => 3],
        ], $summary['audiobooks']);
        $this->assertNull($novels[$plain->id]['audiobook']);
        $this->assertSame([], $novels[$plain->id]['audiobooks']);

        // One novel: the same, before the detail's own keys.
        $this->getJson("/api/v1/novels/{$book->id}")->assertOk()
            ->assertJsonPath('novel.audiobook.id', $sunreach->id)
            ->assertJsonPath('novel.audiobooks.2.title', 'Evershore');
    }

    // --- The owner's page ---------------------------------------------------------

    public function test_the_manage_page_suggests_the_collection_and_adds_parts(): void
    {
        $book = $this->book('Skyward Flight: the Collection');
        $sunreach = $this->audiobook('Sunreach', null, ['series' => 'Skyward Flight', 'series_index' => 1]);

        // Unmatched: the first suggestion with its one-click button.
        $this->get(route('audiobooks.manage'))->assertOk()
            ->assertSee('Looks like part of “Skyward Flight: the Collection”', false)
            ->assertSee('Add it to that book')
            ->assertSee('data-suggested-book="' . $book->id . '"', false);
        $this->get(route('audiobooks.manage', ['for' => $sunreach->id]))->assertOk()
            ->assertSee('id="matchSuggestions"', false)->assertSee('Add it to that book');

        // The first one: "the audiobook of".
        $this->post(route('audiobooks.manage.match', $sunreach->id), ['novel_id' => $book->id])->assertRedirect(route('audiobooks.manage'))
            ->assertSessionHas('success', '“Sunreach” is now the audiobook of “Skyward Flight: the Collection”.');

        // The search: the book has one already, so another is added as a part.
        $redawn = $this->audiobook('ReDawn', null, ['series_index' => 2]);
        $this->get(route('audiobooks.manage', ['for' => $redawn->id, 'q' => 'Skyward']))->assertOk()
            ->assertSee('Has 1 audiobook: Sunreach')
            ->assertSee('Add as another part')
            ->assertDontSee('It’s this one', false);
        $this->post(route('audiobooks.manage.match', $redawn->id), ['novel_id' => $book->id])->assertRedirect(route('audiobooks.manage'))
            ->assertSessionHas('success', '“ReDawn” is now one of the 2 audiobooks of “Skyward Flight: the Collection”.');
        $this->assertSame($book->id, $redawn->fresh()->novel_id);

        // Its own book reads "Matched"; the recent rows say which of how many.
        $this->get(route('audiobooks.manage', ['for' => $redawn->id, 'q' => 'Skyward']))->assertSee('Matched');
        $this->get(route('audiobooks.manage'))->assertOk()->assertSee('One of 2 audiobooks of');
    }

    // --- The book page --------------------------------------------------------------

    public function test_a_book_with_one_audiobook_renders_as_before(): void
    {
        $book = $this->book('The Final Empire');
        $this->audiobook('The Final Empire', $book->id, ['narrator' => 'Michael Kramer']);

        $this->get(route('novels.show', $book->id))->assertOk()
            ->assertSee('id="listenPanel"', false)->assertSee('id="listenBtn"', false)
            ->assertSee('read by Michael Kramer')->assertDontSee('nv-listen-parts')->assertDontSee('data-audiobook=', false);
    }

    public function test_a_book_with_three_parts_lists_them_in_order(): void
    {
        config(['novarr.prowlarr.url' => 'http://prowlarr.test', 'novarr.prowlarr.api_key' => 'secret-key']);
        [$book, $sunreach, $redawn, $evershore] = $this->collection();
        $owner = $this->enableSignIn();

        $page = $this->asSignedIn($owner)->get(route('novels.show', $book->id))->assertOk()
            ->assertSee('id="listenPanel"', false)
            ->assertSee('Audiobook · 3 parts · 4 h')
            ->assertSee('read by Suzy Jackson')
            ->assertSeeInOrder(['data-audiobook="' . $sunreach->id . '"', 'data-audiobook="' . $redawn->id . '"', 'data-audiobook="' . $evershore->id . '"'], false)
            ->assertSeeInOrder(['Sunreach', 'ReDawn', 'Evershore'])
            ->assertSee('id="findAudiobookPart"', false)
            ->assertSee('Find another part of the audiobook')
            // "the book has no audiobook" things stay away.
            ->assertDontSee('id="findAudiobook"', false)->assertDontSee('id="audiobookMonitorBtn"', false)->assertDontSee('id="listenBtn"', false);
        $this->assertSame(1, substr_count($page->getContent(), 'btn btn-primary btn-sm ms-auto" data-audiobook='));

        // A reader: the rows, no finder.
        $reader = $this->makeReader();
        $this->asSignedIn($reader)->get(route('novels.show', $book->id))->assertOk()
            ->assertSee('data-audiobook="' . $evershore->id . '"', false)
            ->assertDontSee('id="findAudiobookPart"', false)
            ->assertDontSee('id="askAudiobookBtn"', false);
    }

    public function test_the_first_unfinished_part_is_the_primary_button(): void
    {
        [$book, $sunreach, $redawn] = $this->collection();
        $this->putJson("/api/v1/audiobooks/{$sunreach->id}/progress", ['position_ms' => 3_600_000, 'speed' => 1, 'finished' => true])->assertOk();
        $this->putJson("/api/v1/audiobooks/{$redawn->id}/progress", ['position_ms' => 3_600_000, 'speed' => 1])->assertOk();

        $html = $this->get(route('novels.show', $book->id))->assertOk()->assertSee('50% listened, 1 h left')->assertSee('Continue listening')->getContent();
        $this->assertStringContainsString('btn btn-secondary btn-sm ms-auto" data-audiobook="' . $sunreach->id . '"', $html);
        $this->assertStringContainsString('btn btn-primary btn-sm ms-auto" data-audiobook="' . $redawn->id . '"', $html);
    }

    // --- A book deleted for good -------------------------------------------------------

    public function test_a_book_deleted_for_good_leaves_all_its_audiobooks_standalone(): void
    {
        [$book, $sunreach, $redawn, $evershore] = $this->collection();
        $evershore->delete();

        $book->forceDelete();

        $this->assertSame([null, null], [$sunreach->fresh()->novel_id, $redawn->fresh()->novel_id]);
        $this->assertNull(Audiobook::withTrashed()->find($evershore->id)->novel_id);
        $this->assertArrayNotHasKey($book->id, AudiobookLibrary::novelParts());
        $this->assertSame('Sunreach', $sunreach->fresh()->load('novel')->displayTitle());
    }
}
