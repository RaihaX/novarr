<?php

namespace Tests\Feature;

use App\Audiobook;
use App\AudiobookBookmark;
use App\AudiobookUpload;
use App\Audiobooks\AudiobookImporter;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookRemoval;
use App\Audiobooks\AudiobookUploads;
use App\Audiobooks\ImportFailed;
use App\Audiobooks\ListeningTime;
use App\Jobs\ProcessAudiobookUpload;
use App\Mail\AdminAlertMail;
use App\Mail\AudiobookUploadAvailable;
use App\Mail\AudiobookUploadDeclined;
use App\Novel;
use App\Support\RouteAccess;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioProbe;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Readers upload audiobooks (App\Audiobooks\AudiobookUploads, the chunk API
 * /api/v1/audiobook-uploads, the owner's review /audiobooks/uploads/{id}):
 * chunk assembly, resume, idempotent and out-of-order chunks, every limit,
 * checksum and probe refusals, the queued check, approve / decline / use the
 * existing one, the duplicate guard, the admin-only sample stream, readers
 * kept to their own uploads, the nightly tidy-up and the pages.
 */
class AudiobookUploadsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        File::deleteDirectory(dirname(AudiobookLibrary::root()));
        File::makeDirectory(AudiobookLibrary::root(), 0775, true);
        File::makeDirectory(AudiobookLibrary::inbox(), 0775, true);
        AudiobookUploads::$freeSpaceUsing = fn() => 1e15;
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $this->owner()->forceFill(['email' => 'owner@example.test'])->save();
    }

    protected function tearDown(): void
    {
        AudiobookUploads::$freeSpaceUsing = null;
        File::deleteDirectory(dirname(AudiobookLibrary::root()));
        parent::tearDown();
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name = 'The Final Empire', ?string $author = 'Brandon Sanderson'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function audio(int $ms = 600000, array $tags = ['title' => 'The Final Empire', 'artist' => 'Brandon Sanderson', 'composer' => 'Michael Kramer'], string $salt = '', bool $cover = false): string
    {
        return FakeAudioProbe::audioFile($ms, $tags, [
            ['title' => 'Prologue', 'start_ms' => 0, 'end_ms' => 200000],
            ['title' => 'Chapter 1', 'start_ms' => 200000, 'end_ms' => $ms],
        ], $cover, $salt);
    }

    private function reader(string $username = 'sam', string $name = 'Sam'): User
    {
        $user = $this->makeReader($username, $name);
        $user->forceFill(['email' => "{$username}@example.test"])->save();

        return $user;
    }

    /** As $user with a bearer token (sign-in on). */
    private function asReaderToken(User $user): static
    {
        if (!\App\Support\AuthMode::required()) {
            $this->enableSignIn();
        }

        return $this->asToken($this->tokenFor($user));
    }

    private function sendChunk(int $id, int $index, int $n, string $bytes, array $headers = [])
    {
        return $this->call('PUT', "/api/v1/audiobook-uploads/{$id}/files/{$index}/chunks/{$n}", [], [], [],
            $this->transformHeadersToServerVars(['Content-Type' => 'application/octet-stream', 'Accept' => 'application/json'] + $headers), $bytes);
    }

    /** Create an upload of $contents (name => bytes) through the API and send every chunk. */
    private function uploadAll(array $contents, array $extra = []): array
    {
        $files = [];
        foreach ($contents as $name => $bytes) {
            $files[] = ['name' => $name, 'size' => strlen($bytes)];
        }
        $created = $this->postJson('/api/v1/audiobook-uploads', ['files' => $files] + $extra)->assertCreated()->json('upload');
        foreach (array_values($contents) as $index => $bytes) {
            foreach (str_split($bytes, $created['chunk_size']) as $n => $piece) {
                $this->sendChunk($created['id'], $index, $n, $piece)->assertNoContent();
            }
        }

        return $created;
    }

    /** A pending upload by $user (made through the service, as a reader would). */
    private function pendingUpload(User $user, array $contents, ?int $novelId = null, ?string $note = null): AudiobookUpload
    {
        $uploads = app(AudiobookUploads::class);
        $files = [];
        foreach ($contents as $name => $bytes) {
            $files[] = ['name' => $name, 'size' => strlen($bytes)];
        }
        $upload = $uploads->create($user, $files, $novelId, $note);
        foreach (array_values($contents) as $index => $bytes) {
            foreach (str_split($bytes, $upload->chunk_size) as $n => $piece) {
                $uploads->putChunk($upload->fresh(), $index, $n, $piece);
            }
        }
        $this->assertSame(AudiobookUpload::STATUS_PENDING, $uploads->complete($upload->fresh()));

        return $upload->fresh();
    }

    // --- Create: limits --------------------------------------------------------

    public function test_creating_an_upload_answers_its_id_chunk_size_and_files(): void
    {
        $response = $this->postJson('/api/v1/audiobook-uploads', [
            'files' => [['name' => 'Mistborn/CD2/01.mp3', 'size' => 20_000_000], ['name' => 'Mistborn/CD1/01.mp3', 'size' => 5]],
            'note' => 'The Kramer narration.',
        ])->assertCreated();

        $upload = $response->json('upload');
        $this->assertSame(8 * 1048576, $upload['chunk_size']);
        $this->assertSame('uploading', $upload['status']);
        $this->assertSame(20_000_005, $upload['total_bytes']);
        $this->assertSame(0, $upload['received_bytes']);
        $this->assertSame(['index' => 0, 'name' => 'Mistborn/CD2/01.mp3', 'size' => 20_000_000, 'chunks' => 3, 'received' => [], 'done' => false], $upload['files'][0]);
        $this->assertSame(1, $upload['files'][1]['chunks']);
        foreach (['id', 'status', 'status_label', 'title', 'novel_id', 'novel', 'note', 'chunk_size', 'total_bytes', 'received_bytes', 'files', 'error', 'decline_reason', 'audiobook_id', 'created_at', 'updated_at'] as $key) {
            $this->assertArrayHasKey($key, $upload);
        }

        // The folder is on the audiobooks drive, exactly {root}/_uploads/{id}.
        $row = AudiobookUpload::findOrFail($upload['id']);
        $this->assertSame("_uploads/{$row->id}", $row->dir);
        $this->assertDirectoryExists(AudiobookLibrary::root() . "/_uploads/{$row->id}/parts");
        // On disk the names are flattened and clean (the shared folder dropped).
        $this->assertSame(['CD2 - 01.mp3', 'CD1 - 01.mp3'], array_column($row->files, 'disk_name'));
    }

    public function test_every_limit_is_enforced_by_the_server(): void
    {
        config(['novarr.audiobooks.uploads.max_file_mb' => 10, 'novarr.audiobooks.uploads.max_total_mb' => 15, 'novarr.audiobooks.uploads.max_files' => 3]);
        $mb = 1048576;

        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'big.m4b', 'size' => 11 * $mb]]])
            ->assertStatus(422)->assertJsonPath('code', 'file_too_big');
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 9 * $mb], ['name' => 'b.mp3', 'size' => 9 * $mb]]])
            ->assertStatus(422)->assertJsonPath('code', 'too_big');
        $this->postJson('/api/v1/audiobook-uploads', ['files' => array_fill(0, 4, ['name' => 'a.mp3', 'size' => 10])])
            ->assertStatus(422)->assertJsonPath('code', 'too_many_files');
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'book.epub', 'size' => 10]]])
            ->assertStatus(422)->assertJsonPath('code', 'bad_type');
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'cover.jpg', 'size' => 10]]])
            ->assertStatus(422)->assertJsonPath('code', 'bad_type');
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => '../../etc/passwd', 'size' => 10]]])
            ->assertStatus(422)->assertJsonPath('code', 'bad_type');
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 0]]])->assertStatus(422);
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 10]], 'novel_id' => 999])
            ->assertStatus(422)->assertJsonPath('code', 'bad_book');

        // Free space: this upload + the margin (5 GB) must fit.
        AudiobookUploads::$freeSpaceUsing = fn() => 5.5 * 1073741824;
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 9 * $mb]]])->assertCreated();
        AudiobookUploads::$freeSpaceUsing = fn() => 5.0 * 1073741824 + 5 * $mb;
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 9 * $mb]]])
            ->assertStatus(507)->assertJsonPath('code', 'no_space');

        $this->assertSame(1, AudiobookUpload::count());
    }

    public function test_a_reader_has_at_most_five_open_uploads(): void
    {
        $sam = $this->reader();
        $this->asReaderToken($sam);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => "a{$i}.mp3", 'size' => 10]]])->assertCreated();
        }
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 10]]])
            ->assertStatus(422)->assertJsonPath('code', 'too_many_pending');

        // A decided one no longer counts.
        AudiobookUpload::where('user_id', $sam->id)->first()->forceFill(['status' => AudiobookUpload::STATUS_DECLINED])->save();
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 10]]])->assertCreated();
    }

    public function test_uploads_can_be_turned_off(): void
    {
        config(['novarr.audiobooks.uploads.enabled' => false]);
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 10]]])->assertNotFound()->assertJsonPath('code', 'uploads_off');
        $this->get('/audiobooks/upload')->assertNotFound();
    }

    // --- Chunks ------------------------------------------------------------------

    public function test_chunks_in_any_order_resent_and_resumed_assemble_the_file(): void
    {
        config(['novarr.audiobooks.uploads.chunk_mb' => 16 / 1048576]); // 16-byte chunks
        $bytes = $this->audio(600000, ['title' => 'The Final Empire', 'artist' => 'Brandon Sanderson']);
        $chunks = str_split($bytes, 16);
        $this->assertGreaterThan(5, count($chunks));

        $upload = $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'The Final Empire.m4b', 'size' => strlen($bytes)]]])->json('upload');
        $this->assertSame(16, $upload['chunk_size']);
        $last = count($chunks) - 1;

        // Out of order, the last one first, one sent twice.
        $this->sendChunk($upload['id'], 0, $last, $chunks[$last])->assertNoContent();
        $this->sendChunk($upload['id'], 0, 2, $chunks[2])->assertNoContent();
        $this->sendChunk($upload['id'], 0, 2, $chunks[2])->assertNoContent();
        $this->sendChunk($upload['id'], 0, 0, $chunks[0], ['Content-Range' => 'bytes 0-15/' . strlen($bytes)])->assertNoContent();

        // Resume: the server says what is in.
        $state = $this->getJson("/api/v1/audiobook-uploads/{$upload['id']}")->assertOk()->json('upload');
        $this->assertSame([0, 2, $last], $state['files'][0]['received']);
        $this->assertSame(32 + strlen($chunks[$last]), $state['received_bytes']);
        // Counted once although chunk 2 came twice.
        $this->assertSame(32 + strlen($chunks[$last]), AudiobookUpload::find($upload['id'])->received_bytes);

        // Completing too early names what is missing.
        $early = $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete")->assertStatus(422);
        $early->assertJsonPath('code', 'incomplete');
        $this->assertSame(array_values(array_diff(range(0, $last), [0, 2, $last])), $early->json('missing.0'));

        foreach ($chunks as $n => $piece) {
            if (!in_array($n, [0, 2, $last], true)) {
                $this->sendChunk($upload['id'], 0, $n, $piece)->assertNoContent();
            }
        }
        $done = $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete", ['files' => [['index' => 0, 'sha256' => hash('sha256', $bytes)]]]);
        $done->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('upload.status', 'pending');
        $done->assertJsonPath('upload.title', 'The Final Empire');
        $done->assertJsonPath('upload.files.0.done', true);

        $row = AudiobookUpload::find($upload['id']);
        $this->assertSame($bytes, file_get_contents($row->directory() . '/book/The Final Empire.m4b'));
        $this->assertSame(hash('sha256', $bytes), $row->files[0]['sha256']);
        $this->assertSame(600000, $row->probe['duration_ms']);
        $this->assertCount(2, $row->probe['chapters']);
        $this->assertDirectoryDoesNotExist($row->directory() . '/chunks');

        // Completing again is harmless; chunks are no longer taken.
        $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete")->assertOk()->assertJsonPath('status', 'pending');
        $this->sendChunk($upload['id'], 0, 0, $chunks[0])->assertStatus(409)->assertJsonPath('code', 'not_uploading');
    }

    public function test_a_chunk_of_the_wrong_size_or_place_is_refused(): void
    {
        config(['novarr.audiobooks.uploads.chunk_mb' => 10 / 1048576]);
        $upload = $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 25]]])->json('upload');

        $this->sendChunk($upload['id'], 0, 0, str_repeat('x', 9))->assertStatus(422)->assertJsonPath('code', 'chunk_size');
        $this->sendChunk($upload['id'], 0, 0, str_repeat('x', 11))->assertStatus(422)->assertJsonPath('code', 'chunk_size');
        $this->sendChunk($upload['id'], 0, 2, str_repeat('x', 10))->assertStatus(422)->assertJsonPath('code', 'chunk_size'); // the last is 5
        $this->sendChunk($upload['id'], 0, 3, 'x')->assertStatus(422)->assertJsonPath('code', 'bad_chunk');
        $this->sendChunk($upload['id'], 1, 0, 'x')->assertStatus(404);
        $this->sendChunk($upload['id'], 0, 1, str_repeat('x', 10), ['Content-Range' => 'bytes 0-9/25'])->assertStatus(422)->assertJsonPath('code', 'bad_range');
        $this->sendChunk($upload['id'], 0, 1, str_repeat('x', 10), ['Content-Range' => 'bytes 10-19/25'])->assertNoContent();
        $this->sendChunk($upload['id'], 0, 2, str_repeat('x', 5))->assertNoContent();

        $this->assertSame([1, 2], $this->getJson("/api/v1/audiobook-uploads/{$upload['id']}")->json('upload.files.0.received'));
    }

    public function test_a_file_whose_checksum_does_not_match_is_sent_again(): void
    {
        $bytes = $this->audio();
        $upload = $this->uploadAll(['The Final Empire.m4b' => $bytes]);

        $bad = $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete", ['files' => [['index' => 0, 'sha256' => str_repeat('a', 64)]]]);
        $bad->assertStatus(422)->assertJsonPath('code', 'checksum')->assertJsonPath('upload.status', 'uploading');
        $this->assertSame([0], $bad->json('missing.0'));
        $this->assertStringContainsString('arrived damaged', $bad->json('message'));

        $this->sendChunk($upload['id'], 0, 0, $bytes)->assertNoContent();
        $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete", ['files' => [['index' => 0, 'sha256' => hash('sha256', $bytes)]]])
            ->assertOk()->assertJsonPath('status', 'pending');
    }

    public function test_files_that_are_not_audio_are_refused_and_deleted(): void
    {
        $upload = $this->uploadAll(['01.mp3' => $this->audio(), '02.mp3' => 'not really audio at all']);

        $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete")
            ->assertStatus(422)->assertJsonPath('code', 'not_audio')->assertJsonPath('upload.status', 'failed');
        $row = AudiobookUpload::find($upload['id']);
        $this->assertSame(AudiobookUpload::STATUS_FAILED, $row->status);
        $this->assertStringContainsString('“02.mp3” is not audio', $row->error);
        $this->assertDirectoryDoesNotExist($row->directory());
        Mail::assertNothingSent();
    }

    public function test_an_mp4_is_taken_when_it_holds_sound_only_and_refused_when_it_is_a_video(): void
    {
        $sound = $this->uploadAll(['Skyward 01-60.mp4' => $this->audio(600000, ['title' => 'Skyward'], 'one')]);
        $this->postJson("/api/v1/audiobook-uploads/{$sound['id']}/complete")
            ->assertOk()->assertJsonPath('status', 'pending');

        $film = $this->uploadAll(['A Film.mp4' => FakeAudioProbe::audioFile(5400000, ['title' => 'A Film'], [], false, 'two', true)]);
        $this->postJson("/api/v1/audiobook-uploads/{$film['id']}/complete")
            ->assertStatus(422)->assertJsonPath('code', 'not_audio')->assertJsonPath('upload.status', 'failed');
        $this->assertStringContainsString('“A Film.mp4” is not audio Novarr can play: it is a video, not an audiobook', AudiobookUpload::find($film['id'])->error);
    }

    public function test_a_large_upload_is_checked_by_a_queued_job(): void
    {
        config(['novarr.audiobooks.uploads.inline_mb' => 0]);
        Bus::fake([ProcessAudiobookUpload::class]);
        $upload = $this->uploadAll(['The Final Empire.m4b' => $this->audio()]);

        $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete")
            ->assertStatus(202)->assertJsonPath('status', 'processing')->assertJsonPath('upload.status', 'processing');
        Bus::assertDispatched(ProcessAudiobookUpload::class, fn($job) => $job->uploadId === $upload['id']);
        // Polling meanwhile; completing again is harmless; it cannot be cancelled mid-check.
        $this->getJson("/api/v1/audiobook-uploads/{$upload['id']}")->assertJsonPath('upload.status', 'processing');
        $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete")->assertStatus(202);
        $this->deleteJson("/api/v1/audiobook-uploads/{$upload['id']}")->assertStatus(409);

        (new ProcessAudiobookUpload($upload['id']))->handle(app(AudiobookUploads::class));
        $this->getJson("/api/v1/audiobook-uploads/{$upload['id']}")->assertJsonPath('upload.status', 'pending');
    }

    // --- Readers and their own uploads -----------------------------------------------

    public function test_a_reader_sees_and_changes_only_their_own_uploads(): void
    {
        $sam = $this->reader();
        $kim = $this->reader('kim', 'Kim');
        $this->asReaderToken($sam);
        $upload = $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 4]]])->assertCreated()->json('upload');

        $this->asReaderToken($kim);
        $this->getJson("/api/v1/audiobook-uploads/{$upload['id']}")->assertNotFound();
        $this->sendChunk($upload['id'], 0, 0, 'abcd')->assertNotFound();
        $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete")->assertNotFound();
        $this->deleteJson("/api/v1/audiobook-uploads/{$upload['id']}")->assertNotFound();

        $this->asReaderToken($sam);
        $this->sendChunk($upload['id'], 0, 0, 'abcd')->assertNoContent();
        $this->deleteJson("/api/v1/audiobook-uploads/{$upload['id']}")->assertNoContent();
        $this->assertNull(AudiobookUpload::find($upload['id']));
        $this->assertDirectoryDoesNotExist(AudiobookLibrary::root() . "/_uploads/{$upload['id']}");

        // Signed out: nothing.
        $this->asNobody();
        $this->postJson('/api/v1/audiobook-uploads', ['files' => [['name' => 'a.mp3', 'size' => 4]]])->assertStatus(401);
    }

    public function test_the_routes_are_classified(): void
    {
        foreach (['audiobooks.upload', 'api.v1.audiobook_uploads.store', 'api.v1.audiobook_uploads.show', 'api.v1.audiobook_uploads.chunk', 'api.v1.audiobook_uploads.complete', 'api.v1.audiobook_uploads.destroy'] as $name) {
            $this->assertSame(RouteAccess::READER, RouteAccess::classify(Route::getRoutes()->getByName($name)), $name);
        }
        foreach (['audiobooks.uploads.review', 'audiobooks.uploads.approve', 'audiobooks.uploads.use_existing', 'audiobooks.uploads.decline', 'audiobooks.uploads.sample'] as $name) {
            $this->assertSame(RouteAccess::ADMIN, RouteAccess::classify(Route::getRoutes()->getByName($name)), $name);
            $this->assertTrue(RouteAccess::isListed($name), $name);
        }
    }

    // --- The owner ------------------------------------------------------------------

    public function test_a_finished_upload_tells_the_owner_and_waits_on_needs_you(): void
    {
        $sam = $this->reader();
        $book = $this->book();
        $this->asReaderToken($sam);
        $upload = $this->uploadAll(['The Final Empire.m4b' => $this->audio(600000, ['title' => 'The Final Empire', 'artist' => 'Brandon Sanderson', 'composer' => 'Michael Kramer'], '', true)], ['note' => 'Kramer!']);
        $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete")->assertOk();

        Mail::assertSent(AdminAlertMail::class, fn($m) => $m->hasTo('owner@example.test')
            && $m->subjectLine === 'Audiobook uploaded: The Final Empire'
            && $m->details['button'] === 'Review'
            && $m->details['title'] === 'The Final Empire'
            && str_contains((string) $m->details['cover'], '/storage/audiobook-uploads/')
            && str_ends_with((string) $m->url, "/audiobooks/uploads/{$upload['id']}"));
        // The suggestion: the library's book with this title and author.
        $this->assertSame($book->id, AudiobookUpload::find($upload['id'])->probe['suggested_novel_id']);

        \App\Support\AuthMode::store(false);
        $this->asNobody();
        $this->get('/downloads')->assertOk()->assertSee('Audiobooks to approve')->assertSee('The Final Empire')
            ->assertSee(route('audiobooks.uploads.review', $upload['id'], false));
        $this->assertSame(1, \App\Http\Controllers\DownloadController::attentionTotal());

        $page = $this->get("/audiobooks/uploads/{$upload['id']}")->assertOk();
        $page->assertSee('Uploaded by Sam')->assertSee('Kramer!')->assertSee('read by Michael Kramer')
            ->assertSee('Novarr suggests')->assertSee('id="uploadSample"', false)->assertSee('Prologue');
    }

    public function test_approving_imports_it_links_the_book_and_tells_the_reader(): void
    {
        $sam = $this->reader();
        $book = $this->book();
        // A folder of MP3s without chapters (one per file), given out of order, with its cover picture.
        $upload = $this->pendingUpload($sam, [
            'Mistborn/02.mp3' => FakeAudioProbe::audioFile(200000, ['album' => 'The Final Empire', 'artist' => 'Brandon Sanderson', 'title' => 'Two']),
            'Mistborn/01.mp3' => FakeAudioProbe::audioFile(300000, ['album' => 'The Final Empire', 'artist' => 'Brandon Sanderson', 'title' => 'One']),
            'Mistborn/cover.jpg' => FakeAudioProbe::jpeg(),
        ]);
        $dir = $upload->directory();

        $this->post("/audiobooks/uploads/{$upload->id}/approve", ['novel_id' => $book->id])->assertRedirect();

        $upload->refresh();
        $this->assertSame(AudiobookUpload::STATUS_APPROVED, $upload->status);
        $audiobook = Audiobook::findOrFail($upload->audiobook_id);
        $this->assertSame($book->id, $audiobook->novel_id);
        $this->assertSame(Audiobook::STATUS_READY, $audiobook->status);
        $this->assertSame(500000, $audiobook->duration_ms);
        $this->assertSame(['One', 'Two'], $audiobook->chapters->pluck('title')->all());
        $this->assertNotNull($audiobook->cover_path);
        $this->assertFileExists($audiobook->directory() . '/part-001.mp3');
        $this->assertFileExists($audiobook->directory() . '/part-002.mp3');
        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame($this->owner()->id, $upload->decided_by);

        Mail::assertSent(AudiobookUploadAvailable::class, fn($m) => $m->hasTo('sam@example.test')
            && $m->buttonText === 'Listen now' && str_ends_with($m->buttonUrl, "/audiobooks/{$audiobook->id}")
            && $m->subjectLine() === 'Your audiobook is in the library: The Final Empire');

        // The book page has it to listen to now.
        $this->get("/novels/{$book->id}")->assertOk()->assertSee('id="listenBtn"', false);
    }

    public function test_the_review_lists_each_book_once_and_marks_the_chosen_one(): void
    {
        $sam = $this->reader();
        $suggested = $this->book();
        $other = $this->book('The Well of Ascension');
        $this->book('The Hero of Ages');
        Audiobook::create(['title' => 'Well', 'novel_id' => $other->id, 'status' => Audiobook::STATUS_READY, 'dir' => 'w', 'duration_ms' => 1, 'fingerprint' => 'well']);
        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $this->audio()]);
        $url = "/audiobooks/uploads/{$upload->id}";
        // The page's rows, its chosen rows and its search form.
        $read = function (string $query = '') use ($url): array {
            $html = $this->get($url . $query)->assertOk()->getContent();
            preg_match('/<form[^>]*class="abu-search".*?<\/form>/s', $html, $form);

            return ['html' => $html, 'rows' => substr_count($html, 'data-match-row'), 'chosen' => substr_count($html, 'data-match-chosen'), 'search' => $form[0] ?? ''];
        };

        // As it opens: the suggestion alone, already chosen, nothing to carry through a search.
        $page = $read();
        $this->assertSame([1, 1], [$page['rows'], $page['chosen']]);
        $this->assertStringContainsString('Novarr suggests', $page['html']);
        $this->assertStringContainsString('id="approveBtn"', $page['html']);
        $this->assertStringNotContainsString('name="novel_id"', $page['search']);

        // Another book chosen from a search that also finds the suggestion: every book once,
        // the suggestion still on top and offering itself, the choice kept by the next search.
        $page = $read("?q=Sanderson&novel_id={$other->id}");
        $this->assertSame([3, 1], [$page['rows'], $page['chosen']]);
        $this->assertSame(1, substr_count($page['html'], 'Has an audiobook already'));
        $this->assertStringContainsString("novel_id={$suggested->id}&amp;q=Sanderson", $page['html']);
        $this->assertStringContainsString('name="novel_id" value="' . $other->id . '"', $page['search']);
        $this->assertStringContainsString('id="approveReplace"', $page['html']);

        // One list, under the search box: the suggestion first, then the chosen book, then the
        // books found (a series reads whole; nothing is set apart above the search).
        $this->assertSame(1, substr_count($page['html'], '<ul class="book-review-matches"'));
        $this->assertLessThan(strpos($page['html'], 'id="uploadBooks"'), strpos($page['html'], 'class="abu-search"'));
        $this->assertLessThan(strpos($page['html'], 'The Well of Ascension</a>'), strpos($page['html'], 'The Final Empire</a>'));

        // A search that does not find the chosen book keeps it in view, before the books found.
        $page = $read("?q=Hero&novel_id={$other->id}");
        $this->assertSame([3, 1], [$page['rows'], $page['chosen']]);
        $this->assertLessThan(strpos($page['html'], 'The Hero of Ages</a>'), strpos($page['html'], 'data-match-chosen'));

        // A search that finds only the books already listed says so; one that finds nothing says
        // that, and what to do when the library does not have the book.
        $this->get($url . '?q=Final+Empire')->assertOk()->assertSee('Nothing else in your library matches')->assertDontSee('id="uploadNoBook"', false);
        $this->get($url . '?q=zzzz')->assertOk()->assertSee('No ebook in your library matches')->assertSee('ask Novarr to find the ebook')
            ->assertDontSee('Nothing else in your library matches');
    }

    public function test_the_review_of_an_upload_with_no_book_in_the_library_says_what_is_searched(): void
    {
        $sam = $this->reader();
        $this->book('Elantris');
        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $this->audio()]);

        // Nothing suggested: why (the library has no such ebook) and what to do, with standalone the main way in.
        $this->get("/audiobooks/uploads/{$upload->id}")->assertOk()
            ->assertSee('id="uploadNoBook"', false)->assertSee('Your library has no ebook with this title and author')
            ->assertSee('Only ebooks in your library are listed')
            ->assertDontSee('data-match-row', false)->assertDontSee('id="uploadBooks"', false);
    }

    public function test_approving_standalone_or_onto_a_book_that_has_one(): void
    {
        $sam = $this->reader();
        $book = $this->book();
        $old = Audiobook::create(['title' => 'Old recording', 'novel_id' => $book->id, 'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1, 'fingerprint' => 'old']);
        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $this->audio()]);

        $this->get("/audiobooks/uploads/{$upload->id}")->assertOk()->assertSee('already has an audiobook')->assertSee('id="approveReplace"', false);
        $this->post("/audiobooks/uploads/{$upload->id}/approve", ['novel_id' => $book->id])->assertSessionHasErrors('approve');
        $this->assertSame(AudiobookUpload::STATUS_PENDING, $upload->fresh()->status);

        $this->post("/audiobooks/uploads/{$upload->id}/approve", ['novel_id' => $book->id, 'replace' => 1])->assertRedirect();
        $new = Audiobook::findOrFail($upload->fresh()->audiobook_id);
        $this->assertSame($book->id, $new->novel_id);
        $old = Audiobook::withTrashed()->find($old->id);
        $this->assertTrue($old->trashed());
        $this->assertNull($old->novel_id);

        // Standalone.
        $other = $this->pendingUpload($sam, ['Something Else.mp3' => $this->audio(1000, ['title' => 'Something Else'], 'b')]);
        $this->post("/audiobooks/uploads/{$other->id}/approve", ['standalone' => 1])->assertRedirect();
        $this->assertNull(Audiobook::find($other->fresh()->audiobook_id)->novel_id);
        $this->post("/audiobooks/uploads/{$other->id}/approve", ['standalone' => 1])->assertSessionHasErrors('approve');
    }

    public function test_approving_onto_a_book_that_has_audiobooks_needs_add_or_replace(): void
    {
        $sam = $this->reader();
        $uploads = app(AudiobookUploads::class);
        $book = $this->book('Skyward Flight: the Collection');
        $sunreach = Audiobook::create(['title' => 'Sunreach', 'novel_id' => $book->id, 'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1, 'fingerprint' => 'sunreach', 'series_index' => 1]);
        // A removed one still pointing at the book neither blocks nor is touched.
        $removed = Audiobook::create(['title' => 'Removed', 'novel_id' => $book->id, 'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1, 'fingerprint' => 'removed']);
        $removed->delete();
        $upload = $this->pendingUpload($sam, ['ReDawn.m4b' => $this->audio(600000, ['title' => 'ReDawn', 'artist' => 'Brandon Sanderson'], 'r')]);

        // Neither flag: refused, with the first one.
        try {
            $uploads->approve($upload, $this->owner(), $book->id);
            $this->fail('approved without add or replace');
        } catch (\App\Audiobooks\UploadRefused $e) {
            $this->assertSame([409, 'book_has_audiobook', ['audiobook_id' => $sunreach->id]], [$e->status, $e->errorCode, $e->extra]);
            $this->assertSame('“Skyward Flight: the Collection” already has an audiobook (“Sunreach”): use that one, replace it, or add this one as another part.', $e->getMessage());
        }

        // The review page offers adding it as another part beside replacing.
        $this->get("/audiobooks/uploads/{$upload->id}?novel_id={$book->id}")->assertOk()
            ->assertSee('id="approveReplace"', false)->assertSee('id="approveAdd"', false)->assertSee('Add as another part');

        // add: linked as another, nothing removed.
        $this->post("/audiobooks/uploads/{$upload->id}/approve", ['novel_id' => $book->id, 'add' => 1])->assertRedirect()
            ->assertSessionHas('success', fn($m) => str_contains($m, 'as one of the 2 audiobooks of “Skyward Flight: the Collection”.'));
        $redawn = Audiobook::findOrFail($upload->fresh()->audiobook_id);
        $this->assertSame([$book->id, $book->id], [$sunreach->fresh()->novel_id, $redawn->novel_id]);
        $this->assertFalse($sunreach->fresh()->trashed());
        $this->assertSame($book->id, Audiobook::withTrashed()->find($removed->id)->novel_id);

        // Two now: replace is refused, the message names the count.
        $third = $this->pendingUpload($sam, ['Evershore.m4b' => $this->audio(600000, ['title' => 'Evershore', 'artist' => 'Brandon Sanderson'], 'e')]);
        try {
            $uploads->approve($third, $this->owner(), $book->id, true);
            $this->fail('replaced one of several');
        } catch (\App\Audiobooks\UploadRefused $e) {
            $this->assertSame([422, 'book_has_audiobooks'], [$e->status, $e->errorCode]);
            $this->assertSame('“Skyward Flight: the Collection” has 2 audiobooks: add this one as another part, or remove one first.', $e->getMessage());
        }
        try {
            $uploads->approve($third, $this->owner(), $book->id);
            $this->fail('approved without add');
        } catch (\App\Audiobooks\UploadRefused $e) {
            $this->assertSame('“Skyward Flight: the Collection” already has 2 audiobooks: add this one as another part, or use one of them.', $e->getMessage());
        }
        $this->get("/audiobooks/uploads/{$third->id}?novel_id={$book->id}")->assertOk()
            ->assertDontSee('id="approveReplace"', false)->assertSee('id="approveAdd"', false);
        $this->assertSame(AudiobookUpload::STATUS_PENDING, $third->fresh()->status);
    }

    public function test_the_same_files_as_an_audiobook_in_the_library_are_flagged_and_can_be_closed_as_it(): void
    {
        $sam = $this->reader();
        $bytes = $this->audio();
        // Already imported from the inbox.
        file_put_contents(AudiobookLibrary::inbox() . '/The Final Empire.m4b', $bytes);
        config(['novarr.audiobooks.settle_seconds' => 0]);
        app(\App\Audiobooks\AudiobookInbox::class)->scan();
        $existing = Audiobook::sole();

        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $bytes]);
        $this->assertSame($existing->id, $upload->probe['duplicate_of']);
        $this->get("/audiobooks/uploads/{$upload->id}")->assertOk()->assertSee('id="uploadDuplicate"', false)->assertSee('Use the existing one');
        // Approving it would import it twice: refused with the importer's reason.
        $this->post("/audiobooks/uploads/{$upload->id}/approve", ['standalone' => 1])->assertSessionHasErrors('approve');

        $this->post("/audiobooks/uploads/{$upload->id}/use-existing", ['audiobook_id' => $existing->id])->assertRedirect();
        $upload->refresh();
        $this->assertSame(AudiobookUpload::STATUS_APPROVED, $upload->status);
        $this->assertSame($existing->id, $upload->audiobook_id);
        $this->assertDirectoryDoesNotExist($upload->directory());
        $this->assertSame(1, Audiobook::count());
        Mail::assertSent(AudiobookUploadAvailable::class, fn($m) => $m->hasTo('sam@example.test'));
    }

    /** An audiobook imported from $bytes through the inbox, then removed from the library (soft delete, as the owner's "Remove"). */
    private function removedAudiobook(string $bytes, ?Novel $book = null): Audiobook
    {
        file_put_contents(AudiobookLibrary::inbox() . '/The Final Empire.m4b', $bytes);
        config(['novarr.audiobooks.settle_seconds' => 0]);
        app(\App\Audiobooks\AudiobookInbox::class)->scan();
        $audiobook = Audiobook::sole();
        if ($book !== null) {
            $audiobook->forceFill(['novel_id' => $book->id])->save();
        }
        app(AudiobookRemoval::class)->remove($audiobook);

        return Audiobook::withTrashed()->findOrFail($audiobook->id);
    }

    public function test_the_same_files_as_a_removed_audiobook_are_put_back_when_approved(): void
    {
        $sam = $this->reader();
        $kim = $this->reader('kim', 'Kim');
        $old = $this->book('The Wrong Book');
        $book = $this->book();
        $bytes = $this->audio();
        $removed = $this->removedAudiobook($bytes, $old);
        $fingerprint = $removed->fingerprint;
        // Kim had started it: her place, a bookmark, an hour of listening.
        DB::table('audiobook_progress')->insert([
            'user_id' => $kim->id, 'audiobook_id' => $removed->id, 'position_ms' => 123000, 'speed' => 1, 'device' => 'Pixel', 'updated_at' => now(),
        ]);
        AudiobookBookmark::create(['user_id' => $kim->id, 'audiobook_id' => $removed->id, 'position_ms' => 456, 'note' => 'here']);
        DB::table(ListeningTime::TABLE)->insert([
            'user_id' => $kim->id, 'audiobook_id' => $removed->id, 'day' => '2026-12-01', 'hour' => 10, 'seconds' => 600, 'audio_seconds' => 600,
        ]);

        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $bytes]);
        $this->assertSame($removed->id, $upload->probe['duplicate_of']);

        // The review says so, offers no "use the existing one" and promises nothing untrue.
        $this->get("/audiobooks/uploads/{$upload->id}")->assertOk()
            ->assertSee('id="uploadDuplicate"', false)
            ->assertSee('Removed from the library before')
            ->assertSee('These are the same files as “' . $removed->title . '”, which was removed from the library on ' . $removed->deleted_at->format('j M Y') . '.')
            ->assertSee('Adding it puts it back, and anyone who had started it picks up where they left off.')
            ->assertDontSee('Use the existing one')
            ->assertDontSee('is told it is in the library')
            ->assertDontSee(route('audiobooks.show', $removed->id));

        Log::spy();
        $this->post("/audiobooks/uploads/{$upload->id}/approve", ['novel_id' => $book->id])->assertRedirect()->assertSessionHasNoErrors();

        $upload->refresh();
        $this->assertSame(AudiobookUpload::STATUS_APPROVED, $upload->status);
        $new = Audiobook::findOrFail($upload->audiobook_id);
        $this->assertNotSame($removed->id, $new->id);
        Log::shouldHaveReceived('info')->with("Removed audiobook #{$removed->id} put back by upload {$upload->id} (#{$new->id})")->once();
        $this->assertSame($book->id, $new->novel_id);
        $this->assertSame($fingerprint, $new->fingerprint);
        $this->assertFileExists($new->directory() . '/part-001.m4b');
        // The removed one stays removed, its fingerprint let go of.
        $removed = Audiobook::withTrashed()->findOrFail($removed->id);
        $this->assertTrue($removed->trashed());
        $this->assertSame(AudiobookImporter::releasedFingerprint($removed->id, $fingerprint), $removed->fingerprint);
        $this->assertStringStartsWith("readded:{$removed->id}:", $removed->fingerprint);
        // It fits the column (40 characters: MariaDB refuses more, SQLite does not check) and is no sha1.
        $this->assertSame(40, AudiobookImporter::FINGERPRINT_LENGTH);
        $this->assertLessThanOrEqual(40, strlen($removed->fingerprint));
        $this->assertSame(40, strlen(AudiobookImporter::releasedFingerprint(1234567, $fingerprint)));
        $this->assertDoesNotMatchRegularExpression('/^[0-9a-f]{40}$/', $removed->fingerprint);
        // Kim picks up where she left off.
        $this->assertSame([$new->id], DB::table('audiobook_progress')->where('user_id', $kim->id)->pluck('audiobook_id')->map(fn($v) => (int) $v)->all());
        $this->assertSame(123000, (int) DB::table('audiobook_progress')->where('user_id', $kim->id)->value('position_ms'));
        $this->assertSame([$new->id], AudiobookBookmark::where('user_id', $kim->id)->pluck('audiobook_id')->map(fn($v) => (int) $v)->all());
        $this->assertSame([$new->id], DB::table(ListeningTime::TABLE)->where('user_id', $kim->id)->pluck('audiobook_id')->map(fn($v) => (int) $v)->all());

        Mail::assertSent(AudiobookUploadAvailable::class, fn($m) => $m->hasTo('sam@example.test')
            && str_ends_with($m->buttonUrl, "/audiobooks/{$new->id}"));
    }

    public function test_an_audiobook_replaced_onto_the_wrong_book_can_be_uploaded_again_for_the_right_one(): void
    {
        $sam = $this->reader();
        $wrong = $this->book('The Wrong Book');
        $right = $this->book();
        $uploads = app(AudiobookUploads::class);
        $bytes = $this->audio();

        // A: added to the wrong book.
        $a = $this->pendingUpload($sam, ['The Final Empire.m4b' => $bytes]);
        $first = $uploads->approve($a, $this->owner(), $wrong->id);
        // B (other audio) replaces it there: A's audiobook is removed.
        $b = $this->pendingUpload($sam, ['The Wrong Book.m4b' => $this->audio(500000, ['title' => 'The Wrong Book'], 'b')]);
        $uploads->approve($b->fresh(), $this->owner(), $wrong->id, true);
        $this->assertTrue(Audiobook::withTrashed()->find($first->id)->trashed());

        // C: A's very files, for the right book.
        $c = $this->pendingUpload($sam, ['The Final Empire.m4b' => $bytes]);
        $this->assertSame($first->id, $c->probe['duplicate_of']);
        $this->post("/audiobooks/uploads/{$c->id}/approve", ['novel_id' => $right->id])->assertRedirect()->assertSessionHasNoErrors();

        $put = Audiobook::findOrFail($c->fresh()->audiobook_id);
        $this->assertSame($right->id, $put->novel_id);
        $this->assertSame($first->fingerprint, $put->fingerprint);
        // Upload A's "the audiobook to listen to" follows it too.
        $this->assertSame($put->id, $a->fresh()->audiobook_id);
        $this->assertSame(AudiobookUpload::STATUS_APPROVED, $c->fresh()->status);
    }

    public function test_only_an_approved_upload_puts_a_removed_audiobook_back(): void
    {
        $sam = $this->reader();
        $bytes = $this->audio();
        $removed = $this->removedAudiobook($bytes);
        $importer = app(AudiobookImporter::class);
        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $bytes]);
        $entry = app(AudiobookUploads::class)->entry($upload);

        // Without the option (the inbox, a grab): refused as before.
        try {
            $importer->import($entry, ['copy' => true, 'match' => false]);
            $this->fail('a removed audiobook came back by itself');
        } catch (ImportFailed $e) {
            $this->assertSame("These files were imported before as “{$removed->title}” (#{$removed->id}), which was removed from the library.", $e->getMessage());
        }
        $this->assertSame($removed->fingerprint, Audiobook::withTrashed()->find($removed->id)->fingerprint);

        // The import fails after the check (the database refuses the new row): the removed one keeps its fingerprint and its listener.
        $kim = $this->reader('kim', 'Kim');
        DB::table('audiobook_progress')->insert(['user_id' => $kim->id, 'audiobook_id' => $removed->id, 'position_ms' => 5, 'speed' => 1, 'updated_at' => now()]);
        Audiobook::creating(function () {
            throw new \RuntimeException('database down');
        });
        $this->post("/audiobooks/uploads/{$upload->id}/approve", ['standalone' => 1])->assertSessionHasErrors('approve');
        $this->assertSame(AudiobookUpload::STATUS_PENDING, $upload->fresh()->status);
        $this->assertSame($removed->fingerprint, Audiobook::withTrashed()->find($removed->id)->fingerprint);
        $this->assertSame($removed->id, (int) DB::table('audiobook_progress')->where('user_id', $kim->id)->value('audiobook_id'));
        $this->assertSame(1, Audiobook::withTrashed()->count());
    }

    public function test_a_live_audiobook_with_the_same_files_is_refused_even_with_the_option(): void
    {
        $bytes = $this->audio();
        file_put_contents(AudiobookLibrary::inbox() . '/The Final Empire.m4b', $bytes);
        config(['novarr.audiobooks.settle_seconds' => 0]);
        app(\App\Audiobooks\AudiobookInbox::class)->scan();
        $live = Audiobook::sole();
        $upload = $this->pendingUpload($this->reader(), ['The Final Empire.m4b' => $bytes]);

        try {
            app(AudiobookImporter::class)->import(app(AudiobookUploads::class)->entry($upload), ['copy' => true, 'match' => false, 'readd_removed' => true]);
            $this->fail('imported twice');
        } catch (ImportFailed $e) {
            $this->assertSame("This audiobook is already in the library as “{$live->title}” (#{$live->id}).", $e->getMessage());
        }
        $this->post("/audiobooks/uploads/{$upload->id}/approve", ['standalone' => 1])->assertSessionHasErrors('approve');
        $this->assertSame(1, Audiobook::withTrashed()->count());
    }

    public function test_declining_deletes_the_files_and_tells_the_reader_why(): void
    {
        $sam = $this->reader();
        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $this->audio(600000, ['title' => 'The Final Empire', 'artist' => 'Brandon Sanderson'], '', true)]);
        $cover = $upload->probe['cover_path'];
        Storage::disk('public')->assertExists($cover);

        $this->post("/audiobooks/uploads/{$upload->id}/decline", ['reason' => 'The sound is too poor.'])->assertRedirect();

        $upload->refresh();
        $this->assertSame(AudiobookUpload::STATUS_DECLINED, $upload->status);
        $this->assertSame('The sound is too poor.', $upload->decline_reason);
        $this->assertDirectoryDoesNotExist($upload->directory());
        Storage::disk('public')->assertMissing($cover);
        $this->assertSame(0, Audiobook::count());
        Mail::assertSent(AudiobookUploadDeclined::class, fn($m) => $m->hasTo('sam@example.test') && $m->quote === 'The sound is too poor.');
    }

    public function test_the_review_page_shows_errors_in_the_form_error_style(): void
    {
        $upload = $this->pendingUpload($this->reader(), ['The Final Empire.m4b' => $this->audio()]);
        $review = route('audiobooks.uploads.review', $upload->id);

        // A field's: under it, the field marked and pointing at it.
        $html = $this->from($review)->followingRedirects()
            ->post("/audiobooks/uploads/{$upload->id}/decline", ['reason' => str_repeat('x', 501)])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<textarea[^>]*id="declineReason"[^>]*class="[^"]*is-invalid[^"]*"[^>]*aria-invalid="true" aria-describedby="declineReason-error"#', $html);
        $this->assertMatchesRegularExpression('#<div class="invalid-feedback d-block[^"]*" id="declineReason-error">#', $html);
        $this->assertSame(AudiobookUpload::STATUS_PENDING, $upload->fresh()->status);

        // One about no field: the form-errors summary at the top, not the old block.
        $html = $this->from($review)->followingRedirects()
            ->post("/audiobooks/uploads/{$upload->id}/approve", [])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<div class="alert alert-danger form-errors-summary" role="alert" tabindex="-1" autofocus data-form-errors>\s*There is 1 problem with this form\.\s*<br>Choose the book it is the audiobook of, or add it standalone\.#', $html);
        $this->assertStringNotContainsString('<p class="mb-0">Choose the book', $html);
    }

    public function test_the_sample_streams_with_range_for_the_owner_only(): void
    {
        $sam = $this->reader();
        $bytes = $this->audio();
        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $bytes]);

        $whole = $this->get("/audiobooks/uploads/{$upload->id}/sample/0");
        $whole->assertOk();
        $this->assertSame('bytes', $whole->headers->get('Accept-Ranges'));
        $this->assertSame('audio/mp4', $whole->headers->get('Content-Type'));
        $range = $this->get("/audiobooks/uploads/{$upload->id}/sample/0", ['Range' => 'bytes=2-9']);
        $range->assertStatus(206);
        $this->assertSame(substr($bytes, 2, 8), $range->streamedContent());
        $this->get("/audiobooks/uploads/{$upload->id}/sample/5")->assertNotFound();

        // A reader (even the uploader) is refused the owner's pages.
        $this->enableSignIn();
        $this->asSignedIn($sam);
        $this->get("/audiobooks/uploads/{$upload->id}/sample/0")->assertForbidden();
        $this->get("/audiobooks/uploads/{$upload->id}")->assertForbidden();
        $this->post("/audiobooks/uploads/{$upload->id}/decline", [])->assertForbidden();
        $this->assertSame(AudiobookUpload::STATUS_PENDING, $upload->fresh()->status);
    }

    // --- Several books in one upload (App\Audiobooks\UploadBooks) -----------------------

    private const ECHO = 'Licanius Trilogy/An Echo of Things To Come [B074MJDNFC]/An Echo of Things To Come_ Licanius, Book 2 [B074MJDNFC].m4b';
    private const LIGHT = 'Licanius Trilogy/The Light of All That Falls [1774241676]/The Light of All That Falls_ Licanius, Book 3 [1774241676].m4b';
    private const SHADOW = 'Licanius Trilogy/The Shadow of What Was Lost [B00S5AAHLY]/The Shadow of What Was Lost_ Licanius, Book 1 [B00S5AAHLY].m4b';

    /** The reader's folder "Licanius Trilogy": three books' folders, a picture beside them and one in a book's folder. */
    private function trilogy(): array
    {
        $book = fn(string $title, int $hours) => FakeAudioProbe::audioFile($hours * 3600000, ['album' => $title, 'title' => $title, 'artist' => 'James Islington', 'composer' => 'Michael Kramer'], [], false, $title);

        return [
            self::ECHO => $book('An Echo of Things to Come', 29),
            self::LIGHT => $book('The Light of All That Falls', 32),
            'Licanius Trilogy/folder.jpg' => FakeAudioProbe::jpeg(40, 40),
            self::SHADOW => $book('The Shadow of What Was Lost', 21),
            'Licanius Trilogy/The Shadow of What Was Lost [B00S5AAHLY]/cover.jpg' => FakeAudioProbe::jpeg(),
        ];
    }

    /** The bundle's three uploads, the original first. */
    private function bundleRows(AudiobookUpload $upload): array
    {
        return array_map(fn($id) => AudiobookUpload::findOrFail($id), $upload->fresh()->probe['bundle']['ids']);
    }

    public function test_a_folder_of_three_books_becomes_three_uploads(): void
    {
        $sam = $this->reader();
        $chosen = $this->book();
        $shadowBook = $this->book('The Shadow of What Was Lost', 'James Islington');
        $this->asReaderToken($sam);
        $contents = $this->trilogy();
        $created = $this->uploadAll($contents, ['novel_id' => $chosen->id, 'note' => 'All three!']);
        Log::spy();

        $done = $this->postJson("/api/v1/audiobook-uploads/{$created['id']}/complete")->assertOk();
        $done->assertJsonPath('status', 'pending')->assertJsonPath('upload.title', 'An Echo of Things to Come');

        $this->assertSame(3, AudiobookUpload::count());
        [$echo, $light, $shadow] = $rows = $this->bundleRows(AudiobookUpload::findOrFail($created['id']));
        $ids = [$echo->id, $light->id, $shadow->id];
        $this->assertSame($created['id'], $echo->id);
        $done->assertJsonPath('upload.bundle', ['folder' => 'Licanius Trilogy', 'count' => 3, 'ids' => $ids]);
        Log::shouldHaveReceived('info')->with("Audiobook upload {$echo->id} held 3 books: split into uploads " . implode(', ', $ids))->once();

        $this->assertSame(['An Echo of Things to Come', 'The Light of All That Falls', 'The Shadow of What Was Lost'], array_map(fn($r) => $r->title, $rows));
        foreach ($rows as $row) {
            $this->assertSame(AudiobookUpload::STATUS_PENDING, $row->status);
            $this->assertSame(['folder' => 'Licanius Trilogy', 'ids' => $ids], $row->probe['bundle']);
            $this->assertSame($sam->id, $row->user_id);
            $this->assertSame('All three!', $row->note);
            $this->assertNull($row->novel_id, 'the chosen book cannot apply to three books');
            $this->assertSame("_uploads/{$row->id}", $row->dir);
            $this->assertSame(1, $row->probe['parts']);
            $this->assertSame((int) array_sum(array_column($row->files, 'size')), $row->total_bytes);
            $this->assertSame($row->total_bytes, $row->received_bytes);
            $this->assertSame(array_keys($row->files), range(0, count($row->files) - 1));
            foreach ($row->files as $file) {
                $this->assertFileExists($row->directory() . '/' . $file['path']);
                $this->assertTrue($file['done']);
                $this->assertSame(64, strlen($file['sha256']));
                $this->assertStringStartsNotWith('Licanius Trilogy/', $file['name']);
            }
        }
        $this->assertSame([29 * 3600000, 32 * 3600000, 21 * 3600000], array_map(fn($r) => $r->probe['duration_ms'], $rows));
        $this->assertCount(3, array_unique(array_map(fn($r) => $r->fingerprint, $rows)));

        // Each with its own files, named from its book's folder; the picture in a book's folder stays with it.
        $this->assertSame([substr(self::ECHO, strlen('Licanius Trilogy/'))], array_column($echo->files, 'name'));
        $this->assertSame([substr(self::LIGHT, strlen('Licanius Trilogy/'))], array_column($light->files, 'name'));
        $this->assertSame([substr(self::SHADOW, strlen('Licanius Trilogy/')), 'The Shadow of What Was Lost [B00S5AAHLY]/cover.jpg'], array_column($shadow->files, 'name'));
        $this->assertSame(strlen($contents[self::LIGHT]), $light->total_bytes);
        $this->assertSame($contents[self::SHADOW], file_get_contents($shadow->directory() . '/' . $shadow->files[0]['path']));
        $this->assertSame('The Shadow of What Was Lost [B00S5AAHLY]', app(AudiobookUploads::class)->entry($shadow)['name']);
        // The picture beside the book folders belongs to none of them: gone.
        foreach ($rows as $row) {
            $this->assertNotContains('folder.jpg', array_map('basename', array_column($row->files, 'name')));
            $this->assertSame([], glob($row->directory() . '/book/folder*'));
        }
        // Only the original's folder held the chunks; no other folder is left over.
        $this->assertSame(['book'], array_values(array_diff(scandir($light->directory()), ['.', '..'])));
        $this->assertSame(['book'], array_values(array_diff(scandir($echo->directory()), ['.', '..'])));

        // Each its own suggestion (by its title and author), the owner told of each.
        $this->assertSame($shadowBook->id, $shadow->probe['suggested_novel_id']);
        $this->assertNull($echo->probe['suggested_novel_id']);
        Mail::assertSent(AdminAlertMail::class, 3);
        foreach ($rows as $row) {
            Mail::assertSent(AdminAlertMail::class, fn($m) => str_ends_with((string) $m->url, "/audiobooks/uploads/{$row->id}") && $m->subjectLine === "Audiobook uploaded: {$row->title}");
        }

        // The reader sees each (the API, My requests); the payload says they came together.
        $this->getJson("/api/v1/audiobook-uploads/{$light->id}")->assertOk()
            ->assertJsonPath('upload.bundle', ['folder' => 'Licanius Trilogy', 'count' => 3, 'ids' => $ids])
            ->assertJsonPath('upload.files.0.name', $light->files[0]['name'])->assertJsonPath('upload.files.0.done', true);
        $this->enableSignIn();
        $this->asSignedIn($sam);
        $this->get('/requests')->assertOk()->assertSee('An Echo of Things to Come')->assertSee('The Light of All That Falls')->assertSee('The Shadow of What Was Lost');

        // The owner: three on Needs you; each review names the others.
        \App\Support\AuthMode::store(false);
        $this->asNobody();
        $this->assertSame(3, \App\Http\Controllers\DownloadController::attentionTotal());
        $this->get("/audiobooks/uploads/{$light->id}")->assertOk()->assertSee('id="uploadBundle"', false)
            ->assertSee('Uploaded together with 2 other audiobooks from “Licanius Trilogy”:')
            ->assertSee('href="' . route('audiobooks.uploads.review', $echo->id) . '"', false)
            ->assertSee('href="' . route('audiobooks.uploads.review', $shadow->id) . '"', false);
    }

    public function test_a_single_book_upload_has_no_bundle(): void
    {
        $upload = $this->uploadAll([
            'Mistborn/CD1/01.mp3' => FakeAudioProbe::audioFile(200000, ['album' => 'The Final Empire', 'title' => 'One'], [], false, '1'),
            'Mistborn/CD2/01.mp3' => FakeAudioProbe::audioFile(300000, ['album' => 'The Final Empire', 'title' => 'Two'], [], false, '2'),
        ]);
        $this->postJson("/api/v1/audiobook-uploads/{$upload['id']}/complete")->assertOk()
            ->assertJsonPath('status', 'pending')->assertJsonPath('upload.bundle', null)
            ->assertJsonPath('upload.files.0.name', 'Mistborn/CD1/01.mp3');

        $row = AudiobookUpload::sole();
        $this->assertArrayNotHasKey('bundle', $row->probe);
        $this->assertNull($row->bundle());
        $this->assertSame(2, $row->probe['parts']);
        $this->get("/audiobooks/uploads/{$row->id}")->assertOk()->assertDontSee('id="uploadBundle"', false);
    }

    public function test_deciding_one_book_of_a_bundle_leaves_the_others_alone(): void
    {
        $sam = $this->reader();
        $upload = $this->pendingUpload($sam, $this->trilogy());
        [$echo, $light, $shadow] = $this->bundleRows($upload);

        // Approved: one audiobook, the others still waiting with their files.
        $this->post("/audiobooks/uploads/{$light->id}/approve", ['standalone' => 1])->assertRedirect();
        $this->assertSame(1, Audiobook::count());
        $this->assertSame('The Light of All That Falls', Audiobook::sole()->title);
        $this->assertSame(AudiobookUpload::STATUS_APPROVED, $light->fresh()->status);
        $this->assertDirectoryDoesNotExist($light->directory());
        foreach ([$echo, $shadow] as $row) {
            $this->assertSame(AudiobookUpload::STATUS_PENDING, $row->fresh()->status);
            $this->assertFileExists($row->directory() . '/' . $row->files[0]['path']);
        }
        // The review of another names the approved one with how it ended.
        $this->get("/audiobooks/uploads/{$echo->id}")->assertOk()
            ->assertSee('The Light of All That Falls (in the library)')
            ->assertSee('href="' . route('audiobooks.uploads.review', $shadow->id) . '"', false)
            ->assertDontSee('href="' . route('audiobooks.uploads.review', $light->id) . '"', false);

        // Declined: its files go, the last one keeps its own.
        $this->post("/audiobooks/uploads/{$echo->id}/decline", ['reason' => 'Not this one.'])->assertRedirect();
        $this->assertDirectoryDoesNotExist($echo->directory());
        $this->assertFileExists($shadow->directory() . '/' . $shadow->files[0]['path']);
        $this->assertFileExists($shadow->directory() . '/' . $shadow->files[1]['path']);

        // The reader cancels the last: only its own folder goes; one left, nothing listed but the decided ones.
        $this->asReaderToken($sam);
        $this->deleteJson("/api/v1/audiobook-uploads/{$shadow->id}")->assertNoContent();
        $this->assertDirectoryDoesNotExist($shadow->directory());
        $this->assertSame([AudiobookUpload::STATUS_DECLINED, AudiobookUpload::STATUS_APPROVED], AudiobookUpload::orderBy('id')->pluck('status')->all());
        $this->assertSame(1, Audiobook::count());
    }

    public function test_the_readers_limit_of_open_uploads_does_not_stop_a_split(): void
    {
        config(['novarr.audiobooks.uploads.max_pending_per_reader' => 1]);
        $sam = $this->reader();
        $upload = $this->pendingUpload($sam, $this->trilogy());

        $this->assertSame(3, AudiobookUpload::where('user_id', $sam->id)->where('status', AudiobookUpload::STATUS_PENDING)->count());
        $this->assertCount(3, $upload->probe['bundle']['ids']);
    }

    public function test_an_upload_already_split_is_never_split_again(): void
    {
        $sam = $this->reader();
        $uploads = app(AudiobookUploads::class);
        $contents = [self::ECHO => $this->trilogy()[self::ECHO], self::LIGHT => $this->trilogy()[self::LIGHT]];
        $upload = $uploads->create($sam, [['name' => self::ECHO, 'size' => strlen($contents[self::ECHO])], ['name' => self::LIGHT, 'size' => strlen($contents[self::LIGHT])]]);
        foreach (array_values($contents) as $index => $bytes) {
            $uploads->putChunk($upload->fresh(), $index, 0, $bytes);
        }
        // Marked as one book of a bundle already.
        $upload->forceFill(['probe' => ['bundle' => ['folder' => null, 'ids' => [$upload->id]]]])->save();

        $this->assertSame(AudiobookUpload::STATUS_PENDING, $uploads->complete($upload->fresh()));
        $this->assertSame(1, AudiobookUpload::count());
        $this->assertSame(2, $upload->fresh()->probe['parts']);
        $this->assertSame(['folder' => null, 'ids' => [$upload->id]], $upload->fresh()->probe['bundle']);
    }

    public function test_a_split_interrupted_before_the_files_moved_is_finished_when_checked_again(): void
    {
        $sam = $this->reader();
        $upload = $this->pendingUpload($sam, $this->trilogy());
        [$echo, $light, $shadow] = $this->bundleRows($upload);
        Mail::fake();

        // As if the check stopped right after the split was recorded: every book still processing,
        // the other books' files still in the original's folder, their own folders not made yet.
        foreach ([$light, $shadow] as $row) {
            foreach ($row->files as $file) {
                rename($row->directory() . '/' . $file['path'], $echo->directory() . '/book/' . $file['disk_name']);
            }
            File::deleteDirectory($row->directory());
        }
        foreach ([$echo, $light, $shadow] as $row) {
            $row->forceFill(['status' => AudiobookUpload::STATUS_PROCESSING, 'title' => null, 'fingerprint' => null, 'probe' => ['bundle' => $row->probe['bundle']]])->save();
        }

        app(AudiobookUploads::class)->process($echo->fresh());

        $this->assertSame(3, AudiobookUpload::count());
        foreach ([$echo, $light, $shadow] as $row) {
            $row->refresh();
            $this->assertSame(AudiobookUpload::STATUS_PENDING, $row->status, $row->error ?? '');
            $this->assertNotNull($row->fingerprint);
            foreach ($row->files as $file) {
                $this->assertFileExists($row->directory() . '/' . $file['path']);
            }
        }
        $this->assertSame(['The Light of All That Falls', 'The Shadow of What Was Lost'], [$light->title, $shadow->title]);
        Mail::assertSent(AdminAlertMail::class, 3);
    }

    public function test_a_book_of_a_bundle_that_cannot_be_finished_fails_alone(): void
    {
        $sam = $this->reader();
        // While the split is recorded, the Light's file vanishes from the original's folder.
        AudiobookUpload::saved(function (AudiobookUpload $row) {
            $bundle = $row->probe['bundle'] ?? null;
            if ($bundle !== null && (int) $row->id === (int) $bundle['ids'][1] && $row->status === AudiobookUpload::STATUS_PROCESSING) {
                @unlink(AudiobookUpload::uploadsRoot() . '/' . $bundle['ids'][0] . '/book/' . $row->files[0]['disk_name']);
            }
        });
        $uploads = app(AudiobookUploads::class);
        $contents = $this->trilogy();
        $files = [];
        foreach ($contents as $name => $bytes) {
            $files[] = ['name' => $name, 'size' => strlen($bytes)];
        }
        $upload = $uploads->create($sam, $files);
        foreach (array_values($contents) as $index => $bytes) {
            $uploads->putChunk($upload->fresh(), $index, 0, $bytes);
        }

        $this->assertSame(AudiobookUpload::STATUS_PENDING, $uploads->complete($upload->fresh()));
        [$echo, $light, $shadow] = $this->bundleRows($upload);
        $this->assertSame(AudiobookUpload::STATUS_FAILED, $light->status);
        $this->assertStringContainsString('cannot move', $light->error);
        $this->assertDirectoryDoesNotExist($light->directory());
        $this->assertSame([AudiobookUpload::STATUS_PENDING, AudiobookUpload::STATUS_PENDING], [$echo->status, $shadow->status]);
        $this->assertFileExists($shadow->directory() . '/' . $shadow->files[0]['path']);
        Mail::assertSent(AdminAlertMail::class, 2);
    }

    public function test_a_split_that_cannot_be_recorded_leaves_one_failed_upload(): void
    {
        config(['novarr.audiobooks.uploads.inline_mb' => 0]);
        Bus::fake([ProcessAudiobookUpload::class]);
        $sam = $this->reader();
        $this->asReaderToken($sam);
        $created = $this->uploadAll($this->trilogy());
        $this->postJson("/api/v1/audiobook-uploads/{$created['id']}/complete")->assertStatus(202);

        // Recording the split fails half way (the new uploads made, the original not yet rewritten).
        AudiobookUpload::saved(function (AudiobookUpload $row) {
            if (!empty($row->probe['bundle']) && (int) $row->id === (int) $row->probe['bundle']['ids'][0] && $row->status === AudiobookUpload::STATUS_PROCESSING) {
                throw new \RuntimeException('the database went away');
            }
        });
        (new ProcessAudiobookUpload($created['id']))->handle(app(AudiobookUploads::class));
        AudiobookUpload::flushEventListeners();

        // All of it rolled back: one upload, failed with the reason, as before the split; nothing left processing.
        $row = AudiobookUpload::sole();
        $this->assertSame(AudiobookUpload::STATUS_FAILED, $row->status);
        $this->assertStringContainsString('the database went away', $row->error);
        $this->assertNull($row->bundle());
        $this->assertCount(5, $row->files);
        $this->assertDirectoryDoesNotExist($row->directory());
    }

    public function test_the_job_failing_after_a_split_fails_the_books_still_waiting(): void
    {
        $sam = $this->reader();
        $upload = $this->pendingUpload($sam, $this->trilogy());
        [$echo, $light, $shadow] = $this->bundleRows($upload);
        // As if the job died with the original and one other book still processing.
        $echo->forceFill(['status' => AudiobookUpload::STATUS_PROCESSING])->save();
        $shadow->forceFill(['status' => AudiobookUpload::STATUS_PROCESSING])->save();

        (new ProcessAudiobookUpload($echo->id))->failed(new \RuntimeException('timed out'));

        $this->assertSame(AudiobookUpload::STATUS_FAILED, $echo->fresh()->status);
        $this->assertSame(AudiobookUpload::STATUS_FAILED, $shadow->fresh()->status);
        $this->assertStringContainsString('timed out', $shadow->fresh()->error);
        $this->assertDirectoryDoesNotExist($shadow->directory());
        // A book already finished is not touched.
        $this->assertSame(AudiobookUpload::STATUS_PENDING, $light->fresh()->status);
        $this->assertFileExists($light->directory() . '/' . $light->files[0]['path']);
    }

    // --- Tidy-up --------------------------------------------------------------------

    public function test_the_nightly_tidy_up_deletes_abandoned_and_declined_uploads_never_pending_ones(): void
    {
        $sam = $this->reader();
        $uploads = app(AudiobookUploads::class);
        $abandoned = $uploads->create($sam, [['name' => 'a.mp3', 'size' => 10]]);
        $uploads->putChunk($abandoned, 0, 0, str_repeat('x', 10));
        $recent = $uploads->create($sam, [['name' => 'b.mp3', 'size' => 10]]);
        $pending = $this->pendingUpload($sam, ['c.mp3' => $this->audio()]);
        $declined = $this->pendingUpload($sam, ['d.mp3' => $this->audio(1000, [], 'd')]);
        $declined->forceFill(['status' => AudiobookUpload::STATUS_DECLINED])->save(); // its files left behind
        AudiobookUpload::whereKey([$abandoned->id, $pending->id])->update(['updated_at' => now()->subHours(49)]);
        File::makeDirectory(AudiobookUpload::uploadsRoot() . '/999', 0775, true);

        $dry = $uploads->tidy(true);
        $this->assertCount(3, $dry);
        $this->assertDirectoryExists($abandoned->directory());

        $this->artisan('downloads:tidy')->assertSuccessful();

        $this->assertNull(AudiobookUpload::find($abandoned->id));
        $this->assertDirectoryDoesNotExist($abandoned->directory());
        $this->assertDirectoryExists($recent->directory());
        $this->assertDirectoryExists($pending->directory());
        $this->assertSame(AudiobookUpload::STATUS_PENDING, $pending->fresh()->status);
        $this->assertFileExists($pending->directory() . '/book/c.mp3');
        $this->assertNotNull(AudiobookUpload::find($declined->id));
        $this->assertDirectoryDoesNotExist($declined->directory());
        $this->assertDirectoryDoesNotExist(AudiobookUpload::uploadsRoot() . '/999');
    }

    // --- Pages ----------------------------------------------------------------------

    public function test_the_upload_page_the_book_button_and_my_requests(): void
    {
        $sam = $this->reader();
        $book = $this->book();
        $this->enableSignIn();
        $this->asSignedIn($sam);

        $this->get('/audiobooks/upload?novel_id=' . $book->id)->assertOk()
            ->assertSee('Upload an audiobook')->assertSee('The Final Empire')->assertSee('id="audiobookUpload"', false)
            ->assertSee('webkitdirectory', false)->assertSee('"novel_id":' . $book->id, false);
        $this->get("/novels/{$book->id}")->assertOk()->assertSee('id="uploadAudiobookBtn"', false)
            ->assertSee(route('audiobooks.upload', ['novel_id' => $book->id], false), false);
        $this->get('/audiobooks')->assertOk()->assertSee('id="uploadAudiobookLink"', false);

        $upload = $this->pendingUpload($sam, ['The Final Empire.m4b' => $this->audio()]);
        $declined = $this->pendingUpload($sam, ['Other.m4b' => $this->audio(1000, ['title' => 'Other Book'], 'x')]);
        $declined->forceFill(['status' => AudiobookUpload::STATUS_DECLINED, 'decline_reason' => 'Wrong book.'])->save();

        $page = $this->get('/requests')->assertOk();
        $page->assertSee('Audiobooks you uploaded')->assertSee('Waiting for the owner')->assertSee('Declined')->assertSee('Reason: Wrong book.')
            ->assertSee('data-upload-cancel="' . $upload->id . '"', false);
    }
}
