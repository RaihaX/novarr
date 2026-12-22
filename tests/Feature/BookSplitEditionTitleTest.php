<?php

namespace Tests\Feature;

use App\Books\BookLookup;
use App\Downloads\BookDownloads;
use App\Novel;
use App\NovelRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EpubBuilder;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * A whole book never takes the title of one part of it. The live case: an
 * ePub of "Harry Potter and the Philosopher's Stone" uploaded for a request
 * made for a split edition ("…: Part One") went into the library as "… [2/2]",
 * the title Open Library gives its record of every edition of the book.
 * BookLookup::withoutPartMark() / wholeTitle(), the merged entry's title,
 * the order of the matches, the review form and the automatic approval.
 */
class BookSplitEditionTitleTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const STONE = "Harry Potter and the Philosopher's Stone";
    private const ISBN = '9781408855652';

    private string $booksDir;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Bus::fake([\App\Jobs\RunNovelCommand::class]);
        Mail::fake();
        $this->booksDir = sys_get_temp_dir() . '/novarr-books-' . uniqid();
        config([
            'novarr.books.path' => $this->booksDir,
            'novarr.books.sources' => ['openlibrary', 'hardcover'],
            'novarr.books.hardcover_token' => 'Bearer test-token',
            'novarr.books.hardcover_interval_ms' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        File::deleteDirectory($this->booksDir);
        parent::tearDown();
    }

    /** Open Library's and Hardcover's answers, as they were for the live case. */
    private function fakeCatalogues(): void
    {
        Http::fake([
            'openlibrary.org/*' => Http::response(['docs' => [
                // The record of every edition, titled as a part; joined by Hardcover's book through its ISBN.
                ['key' => '/works/OL17937118W', 'title' => self::STONE . ' [2/2]', 'author_name' => ['J. K. Rowling'], 'cover_i' => 1, 'isbn' => [self::ISBN], 'language' => ['kor', 'eng']],
                ['key' => '/works/OL82563W', 'title' => self::STONE, 'author_name' => ['J. K. Rowling'], 'isbn' => ['9789573317241'], 'language' => ['eng']],
                // A split volume of its own.
                ['key' => '/works/OL16817116W', 'title' => self::STONE . ' [1/2]', 'author_name' => ['J. K. Rowling'], 'isbn' => ['9788983920683'], 'language' => ['kor', 'eng']],
            ]]),
            'api.hardcover.app/*' => Http::response(['data' => ['search' => ['results' => ['found' => 1, 'hits' => [['document' => [
                'id' => 328491, 'title' => self::STONE, 'subtitle' => 'The Illustrated Edition', 'author_names' => ['J.K. Rowling'], 'release_year' => 1997,
                'description' => '<p>The boy who lived.</p>', 'image' => ['url' => 'https://assets.hardcover.app/edition/stone.jpg'],
                'isbns' => [self::ISBN], 'featured_series' => ['position' => 1, 'series' => ['name' => 'Harry Potter', 'books_count' => 7]],
                'genres' => ['Fantasy'], 'rating' => 4.28, 'ratings_count' => 11774, 'users_count' => 19707, 'slug' => 'harry-potter-and-the-philosophers-stone',
            ]]]]]]]),
        ]);
    }

    public function test_a_part_mark_at_the_end_of_a_title_is_recognised(): void
    {
        foreach ([
            self::STONE . ' [2/2]' => self::STONE,
            self::STONE . ': Part One' => self::STONE,
            'The Way of Kings, Part 1' => 'The Way of Kings',
            'Dune (1 of 2)' => 'Dune',
            'Dune: 1 of 2' => 'Dune',
            'Dune (Part 2 of 3)' => 'Dune',
            'To Green Angel Tower - Pt. II' => 'To Green Angel Tower',
        ] as $title => $whole) {
            $this->assertSame($whole, BookLookup::withoutPartMark($title), $title);
        }
        foreach ([self::STONE, 'Part Two of the Story', 'Part One', '1 of 2', 'Catch-22', 'Ready Player Two', 'Apollo 13', 'Dungeon Defense, Vol. 2',
            'Counterpart', 'The Fifth Season: Every Age Must Come to an End'] as $title) {
            $this->assertNull(BookLookup::withoutPartMark($title), $title);
        }
    }

    public function test_a_whole_books_file_keeps_its_title_over_a_part_titled_match(): void
    {
        $this->assertSame(self::STONE, BookLookup::wholeTitle(self::STONE . ' [2/2]', self::STONE));
        // Case and punctuation aside, the file's spelling.
        $this->assertSame("HARRY POTTER and the Philosopher's Stone.", BookLookup::wholeTitle(self::STONE . ': Part One', "HARRY POTTER and the Philosopher's Stone."));
        // The file is that part, another book, or says nothing: the match's title.
        $this->assertSame(self::STONE . ' [2/2]', BookLookup::wholeTitle(self::STONE . ' [2/2]', self::STONE . ' (2 of 2)'));
        $this->assertSame('The Way of Kings, Part 1', BookLookup::wholeTitle('The Way of Kings, Part 1', 'Words of Radiance'));
        $this->assertSame(self::STONE . ' [2/2]', BookLookup::wholeTitle(self::STONE . ' [2/2]', null));
        $this->assertSame(self::STONE, BookLookup::wholeTitle(self::STONE, 'anything'));
    }

    public function test_a_merged_entry_is_titled_as_the_whole_book_when_another_catalogue_says_so(): void
    {
        $part = BookLookup::shape(['source' => 'openlibrary', 'key' => 'openlibrary:/works/OL1W', 'title' => self::STONE . ' [2/2]', 'authors' => ['J. K. Rowling'], 'isbn' => self::ISBN]);
        // Hardcover's book of those ISBNs, with the subtitle it has there.
        $whole = BookLookup::shape(['source' => 'hardcover', 'key' => 'hardcover:1', 'title' => self::STONE . ': The Illustrated Edition', 'authors' => ['J.K. Rowling'], 'isbn' => self::ISBN, 'users_count' => 19707, 'series' => 'Harry Potter', 'series_index' => 1.0]);

        $merged = BookLookup::merge([$part, $whole]);
        $this->assertCount(1, $merged);
        $this->assertSame(self::STONE, $merged[0]['title']);
        $this->assertSame('openlibrary', $merged[0]['source'], 'the entry is still the first catalogue\'s');
        $this->assertSame(['Harry Potter', 1.0, 19707], [$merged[0]['series'], $merged[0]['series_index'], $merged[0]['users_count']]);

        // Nobody else names the whole book, the other names a part too, or another title: as it was.
        $this->assertSame(self::STONE . ' [2/2]', BookLookup::merge([$part])[0]['title']);
        $alsoPart = BookLookup::shape(['source' => 'hardcover', 'key' => 'hardcover:3', 'title' => self::STONE . ': Part One', 'authors' => ['J.K. Rowling'], 'isbn' => self::ISBN]);
        $this->assertSame(self::STONE . ' [2/2]', BookLookup::merge([$part, $alsoPart])[0]['title']);
        $other = BookLookup::shape(['source' => 'hardcover', 'key' => 'hardcover:2', 'title' => "Harry Potter and the Sorcerer's Stone", 'authors' => ['J.K. Rowling'], 'isbn' => self::ISBN]);
        $this->assertSame(self::STONE . ' [2/2]', BookLookup::merge([$part, $other])[0]['title']);
    }

    public function test_a_part_comes_after_the_whole_book_unless_a_part_is_looked_for(): void
    {
        $this->fakeCatalogues();
        $lookup = app(BookLookup::class);

        // The whole book: the entry Hardcover joined (now titled whole), the plain record, the split volume last.
        $titles = array_column($lookup->candidates(['title' => self::STONE, 'author' => 'J.K. Rowling', 'language' => 'en']), 'title');
        $this->assertSame([self::STONE, self::STONE, self::STONE . ' [1/2]'], $titles);

        // Asked for as a part, with a whole book's file: the same.
        $list = $lookup->candidates(['title' => self::STONE . ': Part One', 'author' => 'J.K. Rowling', 'language' => 'en', 'file_title' => self::STONE]);
        $this->assertSame([self::STONE, self::STONE, self::STONE . ' [1/2]'], array_column($list, 'title'));
        $this->assertSame(19707, $list[0]['users_count']);

        // The file is a part, or a part is searched with no file: the parts are not put last.
        foreach ([['file_title' => self::STONE . ' [1/2]'], []] as $extra) {
            $titles = array_column($lookup->candidates(['title' => self::STONE . ' [1/2]', 'author' => 'J.K. Rowling'] + $extra), 'title');
            $this->assertSame(self::STONE . ' [1/2]', $titles[0], json_encode($extra));
        }
    }

    public function test_a_whole_book_uploaded_for_a_split_edition_request_is_added_under_its_own_title(): void
    {
        $this->fakeCatalogues();
        $owner = $this->enableSignIn();
        $request = NovelRequest::create([
            'user_id' => $this->makeReader()->id,
            'medium' => Novel::MEDIUM_BOOK,
            'title' => self::STONE . ': Part One',
            'normalized_title' => \App\Services\DuplicateSeries::normalize(self::STONE . ': Part One'),
            'author' => 'J.K. Rowling, Kim Hyewon',
            'status' => NovelRequest::STATUS_PENDING,
        ]);
        $this->assertTrue($request->isWantedBook());

        $this->asSignedIn($owner)->post(route('books.review.upload', $request->id), [
            'epub' => new UploadedFile(EpubBuilder::epub3(['title' => self::STONE, 'author' => 'J.K. Rowling', 'isbn' => null]), 'stone.epub', 'application/epub+zip', null, true),
        ])->assertRedirect(route('books.review', [$request->id, 'match' => 0]));

        $request->refresh();
        $first = $request->candidateList()[0];
        $this->assertSame(self::STONE, $first['title'], 'the first match is the whole book');
        $this->assertSame(19707, $first['users_count']);

        // The form opens on the first match with the whole book's title.
        $this->asSignedIn($owner)->get(route('books.review', [$request->id, 'match' => 0]))
            ->assertOk()
            ->assertSee('maxlength="250" value="' . e(self::STONE) . '"', false)
            ->assertDontSee('[2/2]');

        $this->asSignedIn($owner)->post(route('books.review.approve', $request->id), [
            'match' => '0', 'title' => self::STONE, 'author' => 'J.K. Rowling', 'cover' => 'none',
        ])->assertRedirect();
        $this->assertSame(self::STONE, Novel::where('medium', Novel::MEDIUM_BOOK)->sole()->name);
    }

    public function test_a_part_titled_match_chosen_for_a_whole_books_file_starts_with_the_files_title(): void
    {
        $meta = ['title' => self::STONE, 'authors' => ['J.K. Rowling']];
        $request = new NovelRequest(['title' => self::STONE . ': Part One']);
        $chosen = ['title' => self::STONE . ' [2/2]', 'series' => 'Harry Potter', 'series_index' => 1.0];

        $this->assertSame(self::STONE, \App\Http\Controllers\BookReviewController::named($chosen, $meta, $request)['title']);
        // A file that is that part keeps the match's title.
        $this->assertSame(self::STONE . ' [2/2]', \App\Http\Controllers\BookReviewController::named($chosen, ['title' => self::STONE . ' [2/2]'], $request)['title']);
        // No match chosen: the file's.
        $this->assertSame(self::STONE, \App\Http\Controllers\BookReviewController::named(null, $meta, $request)['title']);
    }

    public function test_an_automatic_approval_uses_the_files_title_too(): void
    {
        $request = new NovelRequest([
            'title' => self::STONE,
            'author' => 'J.K. Rowling',
            'upload_meta' => ['title' => self::STONE, 'authors' => ['J.K. Rowling']],
            'candidates' => [BookLookup::shape(['source' => 'openlibrary', 'key' => 'openlibrary:/works/OL1W', 'title' => self::STONE . ' [2/2]', 'authors' => ['J. K. Rowling']])],
        ]);

        $this->assertSame(self::STONE, BookDownloads::details($request)['title']);
    }
}
