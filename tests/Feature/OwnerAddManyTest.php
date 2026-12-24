<?php

namespace Tests\Feature;

use App\Downloads\WantedList;
use App\DownloadWanted;
use App\Jobs\RunNovelCommand;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\Services\Discover;
use App\Services\DuplicateSeries;
use App\Services\Requests\OwnerAdd;
use App\Services\Requests\RequestRefused;
use App\Services\Requests\Requests;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Many books added at once (Requests::addWantedMany()): their first searches
 * are spaced out. What the owner is told (OwnerAdd::many()), and the apps'
 * Add of one book (POST /api/v1/wanted). Downloads are set up and searching
 * is automatic unless a test says otherwise.
 */
class OwnerAddManyTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const NOW = '2027-03-10 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::NOW));
        Mail::fake();
        Bus::fake([SearchWanted::class, RunNovelCommand::class]);
        Cache::put('dashboard_attention', [], 900);
        config([
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.downloads.auto_search' => true,
            'novarr.downloads.add_many_spacing_minutes' => 30,
            // A share of the day that lets one every 30 minutes through (WantedList::addManySpacing()).
            'novarr.downloads.searches_per_day' => 60,
            'novarr.downloads.add_many_share' => 1,
        ]);
    }

    // --- Helpers -----------------------------------------------------------------

    /** @return list<array{title: string}> */
    private function books(string ...$titles): array
    {
        return array_map(fn(string $title) => ['title' => $title, 'author' => 'Ann Author'], array_values($titles));
    }

    private function add(string ...$titles): array
    {
        return app(Requests::class)->addWantedMany($this->owner(), $this->books(...$titles));
    }

    private function many(string ...$titles): array
    {
        return app(OwnerAdd::class)->many($this->owner(), $this->books(...$titles), 'Saga');
    }

    private function row(string $title): DownloadWanted
    {
        return DownloadWanted::where('novel_request_id', NovelRequest::where('title', $title)->sole()->id)->sole();
    }

    /** The book's first search is due $minutes after NOW; only one due at once has a job. */
    private function assertDue(int $minutes, string $title): void
    {
        $row = $this->row($title);
        $this->assertSame(Carbon::parse(self::NOW)->addMinutes($minutes)->toDateTimeString(), $row->next_search_at->toDateTimeString(), $title);
        $jobs = Bus::dispatched(SearchWanted::class, fn(SearchWanted $job) => $job->wantedId === (int) $row->id)->count();
        $this->assertSame($minutes === 0 ? 1 : 0, $jobs, "{$title}: jobs");
    }

    private function libraryBook(string $title): Novel
    {
        return Novel::create([
            'name' => $title, 'author' => 'Ann Author', 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => 'book://library/' . sha1($title),
        ]);
    }

    private function openRequest(User $user, string $title, array $attrs = []): NovelRequest
    {
        return NovelRequest::create($attrs + [
            'user_id' => $user->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $title, 'normalized_title' => Discover::normalizeName($title),
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    private function assertRefused(int $status, string $code, \Closure $call): void
    {
        try {
            $call();
        } catch (RequestRefused $e) {
            $this->assertSame([$status, $code], [$e->status, $e->errorCode]);

            return;
        }
        $this->fail("It must be refused ({$code}).");
    }

    // --- Spacing -------------------------------------------------------------------

    public function test_many_books_are_searched_one_every_thirty_minutes(): void
    {
        $made = $this->add('Alpha', 'Bravo', 'Charlie', 'Delta');

        $this->assertSame(['Alpha', 'Bravo', 'Charlie', 'Delta'], array_map(fn(NovelRequest $r) => $r->title, $made['added']));
        $this->assertSame([[], [], 30], [$made['already'], $made['refused'], $made['spacing_minutes']]);
        $this->assertSame('2027-03-10 10:30:00', $made['last_search_at']->toDateTimeString());

        $this->assertSame(4, NovelRequest::where('user_id', $this->owner()->id)->where('medium', Novel::MEDIUM_BOOK)->where('status', NovelRequest::STATUS_PENDING)->count());
        $this->assertDue(0, 'Alpha');
        $this->assertDue(30, 'Bravo');
        $this->assertDue(60, 'Charlie');
        $this->assertDue(90, 'Delta');
        Bus::assertDispatchedTimes(SearchWanted::class, 1);
    }

    public function test_spacing_zero_searches_all_at_once(): void
    {
        $this->add('Early', 'Waiting');
        config(['novarr.downloads.add_many_spacing_minutes' => 0]);

        $made = $this->add('Alpha', 'Bravo', 'Charlie', 'Delta');
        $this->assertCount(4, $made['added']);
        $this->assertSame([0, null], [$made['spacing_minutes'], $made['last_search_at']]);
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta'] as $title) {
            // Not even behind the one still waiting.
            $this->assertDue(0, $title);
        }
    }

    public function test_books_wanted_already_or_in_the_library_take_no_place(): void
    {
        $skyward = $this->libraryBook('Skyward');
        $wanted = $this->openRequest($this->makeReader(), 'Bravo');
        Bus::fake([SearchWanted::class]);

        $made = $this->add('Skyward', 'Alpha', 'Bravo', 'Charlie', '!!!', 'Delta');

        $this->assertSame(['Alpha', 'Charlie', 'Delta'], array_map(fn(NovelRequest $r) => $r->title, $made['added']));
        $this->assertSame([(int) $wanted->id], array_map(fn(NovelRequest $r) => (int) $r->id, $made['already']));
        $this->assertSame(['title' => 'Skyward', 'message' => DuplicateSeries::message($skyward), 'code' => 'in_library'], $made['refused'][0]);
        $this->assertSame(['!!!', 'invalid_title'], [$made['refused'][1]['title'], $made['refused'][1]['code']]);
        $this->assertCount(2, $made['refused']);
        $this->assertDue(0, 'Alpha');
        $this->assertDue(30, 'Charlie');
        $this->assertDue(60, 'Delta');
        Bus::assertDispatchedTimes(SearchWanted::class, 1);
    }

    public function test_a_second_lot_queues_behind_the_first(): void
    {
        $this->add('Alpha', 'Bravo', 'Charlie');
        $made = $this->add('Delta', 'Echo');

        $this->assertDue(60, 'Charlie');
        $this->assertDue(90, 'Delta');
        $this->assertDue(120, 'Echo');
        $this->assertSame('2027-03-10 11:00:00', $made['last_search_at']->toDateTimeString());
        Bus::assertDispatchedTimes(SearchWanted::class, 1);
    }

    public function test_a_book_that_was_searched_before_is_not_part_of_the_queue(): void
    {
        $this->add('Alpha');
        // Searched, nothing found: its next search follows the backoff.
        $this->row('Alpha')->forceFill(['searches' => 1, 'last_searched_at' => now(), 'next_search_at' => now()->addHours(72)])->save();

        $this->add('Bravo', 'Charlie');
        $this->assertDue(0, 'Bravo');
        $this->assertDue(30, 'Charlie');
    }

    public function test_a_book_held_for_its_release_day_does_not_push_the_queue_out(): void
    {
        $this->openRequest($this->makeReader(), 'Next Year', ['release_date' => '2028-02-01']);
        $this->assertSame('2028-02-01', $this->row('Next Year')->next_search_at->toDateString());

        $this->add('Alpha', 'Bravo');
        $this->assertDue(0, 'Alpha');
        $this->assertDue(30, 'Bravo');

        // Nor hides the end of the queue behind it.
        $this->add('Charlie');
        $this->assertDue(60, 'Charlie');
    }

    public function test_the_release_day_wins_over_a_later_first_search(): void
    {
        $request = new NovelRequest([
            'user_id' => $this->owner()->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => 'Next Year', 'normalized_title' => 'next year',
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [], 'release_date' => '2028-02-01',
        ]);
        $request->searchAt = now()->addMinutes(30);
        $request->save();

        $this->assertSame('2028-02-01', $this->row('Next Year')->next_search_at->toDateString());
        Bus::assertNotDispatched(SearchWanted::class);
    }

    public function test_a_spaced_book_is_due_once_its_time_has_come(): void
    {
        $this->add('Alpha', 'Bravo', 'Charlie');
        $due = fn() => app(WantedList::class)->due(10)->map(fn(DownloadWanted $r) => $r->title())->all();

        $this->assertSame(['Alpha'], $due());
        $this->travelTo(Carbon::parse(self::NOW)->addMinutes(29));
        $this->assertSame(['Alpha'], $due());
        $this->travelTo(Carbon::parse(self::NOW)->addMinutes(30));
        $this->assertSame(['Alpha', 'Bravo'], $due());
        $this->travelTo(Carbon::parse(self::NOW)->addMinutes(60));
        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], $due());
    }

    // --- Refusals ------------------------------------------------------------------

    public function test_only_the_owner_and_at_most_two_hundred(): void
    {
        $reader = $this->makeReader();
        $this->assertRefused(403, 'forbidden', fn() => app(Requests::class)->addWantedMany($reader, $this->books('Alpha')));
        // Also with nothing to add.
        $this->assertRefused(403, 'forbidden', fn() => app(Requests::class)->addWantedMany($reader, []));

        $titles = array_map(fn(int $n) => "Book {$n}", range(1, Requests::ADD_MANY_MAX + 1));
        $this->assertRefused(422, 'too_many', fn() => $this->add(...$titles));
        $this->assertSame([0, 0], [NovelRequest::count(), DownloadWanted::count()]);
    }

    // --- What the owner is told ------------------------------------------------------

    public function test_the_words_say_how_the_books_are_searched(): void
    {
        $this->assertSame([
            'added' => 2, 'already' => 0, 'refused' => [],
            'message' => 'Added 2 books of “Saga” to the wanted list. They are searched one every 30 minutes, the last in about 30 minutes.',
            'last_search_at' => Carbon::parse(self::NOW)->addMinutes(30)->toIso8601String(),
        ], $this->many('Alpha', 'Bravo'));

        // Behind those: +60 … +180.
        $this->assertSame(
            'Added 5 books of “Saga” to the wanted list. They are searched one every 30 minutes, the last in about 3 hours.',
            $this->many('Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf')['message'],
        );

        // +1620 (27 hours), +3060 (51 hours).
        config(['novarr.downloads.add_many_spacing_minutes' => 1440]);
        $this->assertStringEndsWith('one every 1,440 minutes, the last in about 2 days.', $this->many('Hotel', 'India')['message']);
    }

    public function test_the_words_for_one_book_and_for_no_spacing_leave_the_spacing_out(): void
    {
        $one = $this->many('Alpha');
        $this->assertSame(['Added 1 book of “Saga” to the wanted list.', null], [$one['message'], $one['last_search_at']]);

        config(['novarr.downloads.add_many_spacing_minutes' => 0]);
        $this->assertSame('Added 2 books of “Saga” to the wanted list.', $this->many('Bravo', 'Charlie')['message']);
    }

    public function test_the_words_when_books_are_wanted_already_or_refused(): void
    {
        $refusal = DuplicateSeries::message($this->libraryBook('Skyward'));
        $this->many('Alpha', 'Bravo');

        $all = $this->many('Alpha', 'Bravo');
        $this->assertSame([0, 2, [], 'Every book of “Saga” is on the wanted list already.', null],
            [$all['added'], $all['already'], $all['refused'], $all['message'], $all['last_search_at']]);

        $mixed = $this->many('Alpha', 'Skyward', 'Charlie', '!!!');
        $this->assertSame([1, 1, 2], [$mixed['added'], $mixed['already'], count($mixed['refused'])]);
        $this->assertSame('Added 1 book of “Saga” to the wanted list. 1 was on the list already. 2 could not be added: ' . $refusal, $mixed['message']);

        $this->assertSame('No book of “Saga” was added to the wanted list. 2 were on the list already. 1 could not be added: ' . $refusal,
            $this->many('Alpha', 'Bravo', 'Skyward')['message']);
    }

    public function test_the_words_when_downloads_are_not_set_up(): void
    {
        config(['novarr.prowlarr.url' => '', 'novarr.prowlarr.api_key' => '']);

        $this->assertSame('Added 2 books of “Saga” to the wanted list. Downloads are not set up, so they wait on the Requests page.', $this->many('Alpha', 'Bravo')['message']);
        $this->assertSame([2, 0], [NovelRequest::count(), DownloadWanted::count()]);
    }

    public function test_the_words_when_automatic_searching_is_off(): void
    {
        config(['novarr.downloads.auto_search' => false]);

        $this->assertSame('Added 2 books of “Saga” to the wanted list. Automatic searching is off, so they wait for Search now on the Downloads page.', $this->many('Alpha', 'Bravo')['message']);
        Bus::assertNotDispatched(SearchWanted::class);
    }

    // --- POST /api/v1/wanted -----------------------------------------------------------

    public function test_the_api_adds_a_book_for_the_owner(): void
    {
        $token = $this->tokenFor($this->enableSignIn());
        $cover = 'https://covers.example.test/alpha.jpg';

        $response = $this->asToken($token)->postJson('/api/v1/wanted', ['title' => 'Alpha', 'author' => 'Ann Author', 'cover_url' => $cover])->assertOk();
        $request = NovelRequest::sole();
        $response->assertExactJson([
            'state' => 'added', 'message' => '“Alpha” is on the wanted list: the search has started.',
            'label' => 'On the wanted list', 'request_id' => (int) $request->id,
        ]);
        $this->assertSame([(int) $this->owner()->id, 'Alpha', 'Ann Author', $cover, true],
            [(int) $request->user_id, $request->title, $request->author, $request->cover_url, $request->isPending()]);
        $this->assertDue(0, 'Alpha');

        $this->postJson('/api/v1/wanted', ['title' => 'Alpha'])->assertOk()
            ->assertJsonPath('state', 'already')->assertJsonPath('request_id', (int) $request->id);
        $this->assertSame(1, NovelRequest::count());
    }

    public function test_the_api_refuses(): void
    {
        $book = $this->libraryBook('Skyward');
        $owner = $this->tokenFor($this->enableSignIn());

        $this->asToken($this->tokenFor($this->makeReader()))->postJson('/api/v1/wanted', ['title' => 'Alpha'])->assertForbidden();

        $this->asToken($owner)->postJson('/api/v1/wanted', ['title' => ' '])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->postJson('/api/v1/wanted', ['title' => 'Skyward', 'author' => 'Ann Author'])->assertStatus(409)
            ->assertJsonPath('code', 'in_library')->assertJsonPath('novel_id', (int) $book->id);

        config(['novarr.requests.enabled' => false]);
        $this->postJson('/api/v1/wanted', ['title' => 'Alpha'])->assertNotFound()->assertJsonPath('code', 'requests_disabled');
        $this->assertSame(0, NovelRequest::count());
    }
}
