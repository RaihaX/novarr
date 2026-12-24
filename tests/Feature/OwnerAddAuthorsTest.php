<?php

namespace Tests\Feature;

use App\Jobs\RunNovelCommand;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\NovelRequestFollower;
use App\Services\Discover;
use App\Services\Requests\OwnerAdd;
use App\Services\Requests\Requests;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Two authors' books of one title are two books to the owner's Add
 * (OwnerAdd::openFor(), Requests::addWanted()), and adding many reads the
 * library once.
 */
class OwnerAddAuthorsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Bus::fake([SearchWanted::class, RunNovelCommand::class]);
        Cache::put('dashboard_attention', [], 900);
        config(['novarr.prowlarr.url' => 'http://prowlarr.test', 'novarr.prowlarr.api_key' => 'secret-key', 'novarr.downloads.auto_search' => true]);
    }

    private function openRequest(User $user, string $title, ?string $author, array $attrs = []): NovelRequest
    {
        return NovelRequest::create($attrs + [
            'user_id' => $user->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $title, 'author' => $author,
            'normalized_title' => Discover::normalizeName($title), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    private function add(string $title, ?string $author): array
    {
        return app(Requests::class)->addWanted($this->owner(), $title, $author);
    }

    // --- Open for whom -------------------------------------------------------------

    public function test_another_authors_open_request_is_not_this_book(): void
    {
        $this->openRequest($this->makeReader(), 'Exile', 'Xena Xu');
        $open = OwnerAdd::open();

        $this->assertNull(OwnerAdd::openFor($open, 'Exile', ['Yann Young']));
        $this->assertTrue(OwnerAdd::openFor($open, 'EXILE!', ['Xena Xu']));
        $this->assertTrue(OwnerAdd::openFor($open, 'Exile', ['Yann Young', 'Xena Xu']), 'one of its authors is enough');
        $this->assertTrue(OwnerAdd::openFor($open, 'Exile', []), 'nobody named: the title decides');
        $this->assertNull(OwnerAdd::openFor($open, 'Exile Returns', ['Xena Xu']));
    }

    public function test_a_request_without_an_author_is_anybodys(): void
    {
        $this->openRequest($this->makeReader(), 'Exile', null);
        $this->assertTrue(OwnerAdd::openFor(OwnerAdd::open(), 'Exile', ['Yann Young']));
        $this->assertFalse($this->add('Exile', 'Yann Young')['added']);
    }

    public function test_another_spelling_of_the_author_is_the_same_one(): void
    {
        $request = $this->openRequest($this->makeReader(), 'Exile', 'B. V. Larson');
        $this->assertTrue(OwnerAdd::openFor(OwnerAdd::open(), 'Exile', ['B.V. Larson']));

        $made = $this->add('Exile', 'B.V. Larson');
        $this->assertSame([false, (int) $request->id], [$made['added'], (int) $made['request']->id]);
    }

    public function test_an_upload_waiting_for_review_is_open_but_not_wanted(): void
    {
        $upload = ['upload_path' => 'x.epub', 'upload_meta' => ['sha1' => sha1('exile')]];
        $reader = $this->makeReader();
        $this->openRequest($reader, 'Exile', 'Xena Xu', $upload);
        $this->assertFalse(OwnerAdd::openFor(OwnerAdd::open(), 'Exile', ['Xena Xu']));

        // Another author's wanted book does not make it wanted; the same author's does.
        $this->openRequest($reader, 'Exile', 'Yann Young');
        $this->assertFalse(OwnerAdd::openFor(OwnerAdd::open(), 'Exile', ['Xena Xu']));
        $this->openRequest($reader, 'Exile', 'Xena Xu');
        $this->assertTrue(OwnerAdd::openFor(OwnerAdd::open(), 'Exile', ['Xena Xu']));
    }

    public function test_nothing_is_open_once_available_or_with_requests_off(): void
    {
        $reader = $this->makeReader();
        $this->openRequest($reader, 'Exile', 'Xena Xu', ['status' => NovelRequest::STATUS_APPROVED, 'available_at' => now()]);
        $this->assertSame([], OwnerAdd::open());
        $this->openRequest($reader, 'Exile', 'Xena Xu');
        config(['novarr.requests.enabled' => false]);
        $this->assertSame([], OwnerAdd::open());
    }

    // --- Adding --------------------------------------------------------------------

    public function test_another_authors_book_of_the_same_title_is_added(): void
    {
        $theirs = $this->openRequest($this->makeReader(), 'Exile', 'Xena Xu');

        $made = $this->add('Exile', 'Yann Young');
        $this->assertTrue($made['added']);
        $this->assertNotSame((int) $theirs->id, (int) $made['request']->id);
        $this->assertSame([(int) $this->owner()->id, 'Yann Young', true],
            [(int) $made['request']->user_id, $made['request']->author, $made['request']->isWanted()]);
        $this->assertSame(0, NovelRequestFollower::count(), 'nobody follows the other one');

        // The owner's own of another author does not stop a third; each is there once.
        $this->assertTrue($this->add('Exile', 'Zed Zane')['added']);
        $this->assertFalse($this->add('Exile', 'Yann Young')['added']);
        $this->assertFalse($this->add('Exile', 'Xena Xu')['added']);
        $this->assertSame(3, NovelRequest::count());
    }

    public function test_another_authors_available_request_does_not_stop_it(): void
    {
        $this->openRequest($this->makeReader(), 'Exile', 'Xena Xu', ['status' => NovelRequest::STATUS_APPROVED, 'available_at' => now()]);
        $this->assertTrue($this->add('Exile', 'Yann Young')['added']);
    }

    // --- Statements ----------------------------------------------------------------

    public function test_the_library_is_read_once_however_many_books_are_added(): void
    {
        // The library index's statement, by two columns only it asks for together.
        $reads = function (int $from, int $n): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $made = app(Requests::class)->addWantedMany($this->owner(), array_map(fn(int $i) => ['title' => "Book {$i}", 'author' => 'Ann Author'], range($from, $from + $n - 1)));
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertCount($n, $made['added']);

            return count(array_filter($log, fn(array $q) => str_contains($q['query'], 'translator_url') && str_contains($q['query'], 'alternative_titles')));
        };

        $this->assertSame([1, 1], [$reads(100, 5), $reads(200, 25)]);
    }

    public function test_the_library_is_read_again_for_the_next_lot(): void
    {
        $requests = app(Requests::class);
        $requests->addWantedMany($this->owner(), [['title' => 'Alpha', 'author' => 'Ann Author']]);
        Novel::create([
            'name' => 'Bravo', 'author' => 'Ann Author', 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => 'book://library/bravo',
        ]);
        $made = $requests->addWantedMany($this->owner(), [['title' => 'Bravo', 'author' => 'Ann Author'], ['title' => 'Charlie', 'author' => 'Ann Author']]);
        $this->assertSame(['in_library'], array_column($made['refused'], 'code'));
        $this->assertCount(1, $made['added']);
    }
}
