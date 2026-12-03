<?php

namespace Tests\Feature;

use App\AudiobookUpload;
use App\Novel;
use App\Support\CurrentReader;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\EpubBuilder;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Text that says what the owner will do is for readers only: the owner (and,
 * with sign-in off, everyone) is told what happens for them instead
 * (CurrentReader::isOwner(), Blade @owner). Each place, for both viewers.
 */
class OwnerWordingTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private User $owner;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->enableSignIn();
        $this->reader = $this->makeReader();
    }

    private function asOwner(): static
    {
        return $this->asSignedIn($this->owner);
    }

    private function asReader(): static
    {
        return $this->asSignedIn($this->reader);
    }

    public function test_the_helper_knows_the_owner_and_sign_in_off_makes_everyone_the_owner(): void
    {
        $this->assertTrue(CurrentReader::for($this->owner)->isOwner());
        $this->assertFalse(CurrentReader::for($this->reader)->isOwner());
        $this->assertFalse(CurrentReader::guest()->isOwner());

        \App\Support\AuthMode::store(false);
        $this->asNobody()->get(route('books.upload'))->assertOk()->assertDontSee('Send to the owner');
    }

    public function test_upload_a_book(): void
    {
        $this->asOwner()->get(route('books.upload'))->assertOk()
            ->assertSee('Add an ePub you have. You then check it')
            ->assertSee('is fine: you match it next.')
            ->assertSee('data-busy-label="Uploading…">Upload</button>', false)
            ->assertDontSee('Send to the owner')->assertDontSee('Note for the owner')->assertDontSee('The owner checks');

        $this->asReader()->get(route('books.upload'))->assertOk()
            ->assertSee('The owner checks it is the right book')
            ->assertSee('is fine: the owner matches it.')
            ->assertSee('>Send to the owner</button>', false)
            ->assertSee('Note for the owner');
    }

    public function test_the_owner_uploading_away_from_home_is_not_thanked_for_sending_to_the_owner(): void
    {
        $host = 'http://read.example.com';
        config(['novarr.public_hosts' => ['read.example.com']]);
        $this->asSignedIn($this->owner, $host)->post($host . '/books/upload', [
            'epub' => new UploadedFile(EpubBuilder::epub2(), 'b.epub', 'application/epub+zip', null, true),
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn($m) => str_contains($m, 'under Requests › To review') && !str_contains($m, 'the owner'));
    }

    public function test_upload_an_audiobook(): void
    {
        $book = Novel::create(['name' => 'Dune', 'author' => 'Frank Herbert', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/dune']);
        \App\Audiobook::create(['title' => 'Dune', 'novel_id' => $book->id, 'author' => 'Frank Herbert', 'fingerprint' => sha1('dune'),
            'status' => \App\Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now()]);

        $owner = $this->asOwner()->get(route('audiobooks.upload', ['novel_id' => $book->id]))->assertOk();
        $owner->assertSee('Add the audiobook of')->assertSee('you listen to a sample, match it to its book')
            ->assertSee('you choose which when you review it')
            ->assertDontSee('The owner listens')->assertDontSee('the owner decides')->assertDontSee('Note for the owner')
            ->assertSee('data-abu-done-link', false);
        $this->assertTrue($owner->viewData('config')['owner']);
        $this->assertSame(url('/audiobooks/uploads/{id}'), $owner->viewData('config')['review_url']);

        $reader = $this->asReader()->get(route('audiobooks.upload', ['novel_id' => $book->id]))->assertOk();
        $reader->assertSee('The owner listens to a sample')->assertSee('(the owner decides)')->assertSee('Note for the owner')
            ->assertSee('See it under My requests');
        $this->assertFalse($reader->viewData('config')['owner']);
        $this->assertNull($reader->viewData('config')['review_url']);
    }

    public function test_requests_page_and_its_dialogs(): void
    {
        $this->asOwner()->get(route('requests.index'))->assertOk()
            ->assertSee('You decide on every request under To review.')->assertDontSee('The owner decides')
            ->assertSee('data-viewer-owner="1"', false)
            ->assertSee('for="reqNoteText">Note <span', false)->assertDontSee('Note for the owner')
            ->assertSee('It is kept as text, never opened.');

        $this->asReader()->get(route('requests.index'))->assertOk()
            ->assertSee('The owner decides; you’ll see here', false)
            ->assertSee('data-viewer-owner="0"', false)
            ->assertSee('for="reqNoteText">Note for the owner <span', false)
            ->assertSee('The owner sees it as text');
    }

    public function test_empty_shelves(): void
    {
        $this->asOwner()->get(route('audiobooks.index'))->assertOk()->assertSee('Audiobooks you add show here')->assertDontSee('the owner adds');
        $this->asReader()->get(route('audiobooks.index'))->assertOk()->assertSee('Audiobooks the owner adds show here');

        $this->asOwner()->get(route('novels.index', ['medium' => 'book']))->assertOk()->assertSee('You then match it')->assertDontSee('The owner matches it');
        $this->asReader()->get(route('novels.index', ['medium' => 'book']))->assertOk()->assertSee('The owner matches it');

        $this->asOwner()->get(route('novels.index', ['medium' => 'comic']))->assertOk()->assertSee('you upload there.')->assertDontSee('dropped in by the owner');
        $this->asReader()->get(route('novels.index', ['medium' => 'comic']))->assertOk()->assertSee('dropped in by the owner');
    }

    public function test_a_book_without_an_audiobook(): void
    {
        $book = Novel::create(['name' => 'Dune', 'author' => 'Frank Herbert', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/dune']);

        $this->asOwner()->get(route('novels.show', $book->id))->assertOk()
            ->assertSee('id="askAudiobook"', false)->assertSee('Upload it.')->assertDontSee('Send it to the owner');
        $this->asReader()->get(route('novels.show', $book->id))->assertOk()->assertSee('Send it to the owner.');
    }

    public function test_an_audiobook_upload_waiting_is_the_owner_s_own_review(): void
    {
        $up = new AudiobookUpload(['status' => AudiobookUpload::STATUS_PENDING]);
        $this->assertSame('Waiting for the owner', $up->statusLabel());
        $this->assertSame('Waiting for your review', $up->statusLabel(true));
    }
}
