<?php

namespace Tests\Feature;

use App\ComicUpload;
use App\Comics\ComicInbox;
use App\Comics\ComicLibrary;
use App\Comics\ComicUploads;
use App\Jobs\ScanComics;
use App\Novel;
use App\NovelChapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\UsesAccounts;
use Tests\TestCase;
use ZipArchive;

/**
 * The owner uploads his own comic files (App\Comics\ComicUploads): chunked
 * into the comics inbox, its scan queued at once; bound to a series from
 * its page ("Upload issues") or not ("Upload a comic"); the name check;
 * size and type refused; readers 403; what became of each upload.
 */
class ComicUploadTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('manga');
        Storage::fake('public');
        Http::fake(fn() => Http::response(['items' => [], 'docs' => []]));
        File::deleteDirectory(dirname(ComicLibrary::inbox()));
        File::ensureDirectoryExists(ComicLibrary::inbox());
        config(['novarr.comics.settle_seconds' => 120, 'novarr.audiobooks.uploads.chunk_mb' => 0.001]); // 1,049-byte chunks
        ComicUploads::$freeSpaceUsing = null;
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(ComicLibrary::inbox()));
        ComicUploads::$freeSpaceUsing = null;
        parent::tearDown();
    }

    /** A real CBZ's bytes: $pages JPEG pages. */
    private function cbzBytes(int $pages = 2): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cbz');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $page = (string) file_get_contents(base_path('tests/fixtures/mangadex/page.jpg'));
        for ($i = 1; $i <= $pages; $i++) {
            $zip->addFromString(sprintf('%03d.jpg', $i), $page);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    private function series(string $name, int $year = 1985): Novel
    {
        $novel = Novel::create(['name' => $name, 'group_id' => 0, 'status' => 1, 'medium' => Novel::MEDIUM_COMIC, 'translator_url' => ComicLibrary::newUrl($name)]);
        $novel->forceFill(['start_year' => $year])->save();

        return $novel->fresh();
    }

    private function pending(Novel $novel, int $n): NovelChapter
    {
        return NovelChapter::create(['novel_id' => $novel->id, 'chapter' => (string) $n, 'label' => "#{$n}", 'url' => "https://comics.test/{$novel->id}/{$n}", 'unique_id' => "site:{$novel->id}:{$n}"]);
    }

    private function chunk(int $id, int $n, string $bytes, ?string $range = null): TestResponse
    {
        return $this->call('PUT', "/comics/uploads/{$id}/chunks/{$n}", [], [], [], array_filter([
            'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json', 'HTTP_CONTENT_RANGE' => $range,
        ]), $bytes);
    }

    /** Create, send every chunk (the last first: any order), complete. */
    private function upload(string $name, string $bytes, ?int $novelId = null): TestResponse
    {
        $upload = $this->postJson(route('comics.uploads.store'), ['name' => $name, 'size' => strlen($bytes), 'novel_id' => $novelId])->assertCreated()->json('upload');
        $size = (int) $upload['chunk_size'];
        $chunks = array_reverse(str_split($bytes, $size), true);
        foreach ($chunks as $n => $part) {
            $from = $n * $size;
            $this->chunk($upload['id'], $n, $part, 'bytes ' . $from . '-' . ($from + strlen($part) - 1) . '/' . strlen($bytes))->assertNoContent();
        }
        $this->chunk($upload['id'], 0, $chunks[0])->assertNoContent(); // sent twice: counted once

        return $this->postJson(route('comics.uploads.complete', $upload['id']));
    }

    public function test_an_upload_bound_to_a_series_fills_its_pending_issue(): void
    {
        $dune = $this->series('Dune');
        $one = $this->pending($dune, 1);
        $bytes = $this->cbzBytes();
        $this->assertGreaterThan(1, (int) ceil(strlen($bytes) / 1049), 'several chunks');

        $upload = $this->upload('Dune 001 (1985).cbz', $bytes, $dune->id)->assertOk()->json('upload');
        $row = ComicUpload::findOrFail($upload['id']);
        $this->assertSame(ComicUpload::STATUS_IMPORTED, $row->status, 'the scan ran at once (sync queue) without waiting to settle');
        $this->assertSame((int) $dune->id, (int) $row->imported_novel_id);
        $this->assertSame(strlen($bytes), (int) $row->received_bytes);
        $this->assertStringContainsString('of Dune', (string) $row->result);
        $one->refresh();
        $this->assertSame(1, (int) $one->status, 'the pending #1 filled, as a grab bound to the series');
        $this->assertSame(ComicUploads::ORIGIN, $one->filled_from);
        $this->assertSame(1, Novel::where('medium', 'comic')->count(), 'no new series from the file name');
        $this->assertFileDoesNotExist(ComicLibrary::inbox() . '/Dune 001 (1985).cbz');
        $this->assertSame([], glob(ComicLibrary::inbox() . '/' . ComicUpload::PARTS_DIR . '/*') ?: []);

        $this->getJson(route('comics.uploads.show', $upload['id']))->assertOk()
            ->assertJsonPath('upload.status', 'imported')->assertJsonPath('upload.status_line', 'Imported: ' . $row->result);
        $this->get(route('novels.show', $dune->id))->assertOk()->assertSee('id="uploadIssues"', false)->assertSee('Upload issues')
            ->assertSee('Dune 001 (1985).cbz')->assertSee('Imported: #1 of Dune');

        // A name that says nothing: the next issue, as the check said.
        $this->assertSame('unknown', ComicUploads::checkName($dune->fresh(), 'scan_final.cbz')['verdict']);
        $this->upload('scan_final.cbz', $this->cbzBytes(), $dune->id)->assertOk();
        $this->assertSame([1.0, 2.0], NovelChapter::where('novel_id', $dune->id)->orderBy('chapter')->pluck('chapter')->map(fn($n) => (float) $n)->all());
    }

    public function test_an_unbound_upload_joins_the_series_of_its_name(): void
    {
        $this->get(route('comics.upload'))->assertOk()->assertSee('Upload a comic')->assertSee('data-comic-upload', false)
            ->assertSee('.cbz, .cbr, .cb7, .cbt, .pdf')->assertSee('2 GB');
        Bus::fake([ScanComics::class]);
        $upload = $this->upload('../../Saga 001 (2012).cbz', $this->cbzBytes())->assertOk()->json('upload');
        $this->assertSame('waiting', $upload['status']);
        $this->assertSame('Uploaded: waiting for the comics scan', $upload['status_line']);
        $row = ComicUpload::findOrFail($upload['id']);
        $this->assertSame('Saga 001 (2012).cbz', $row->entry_name, 'the name cleaned: nothing escapes the inbox');
        $this->assertFileExists(ComicLibrary::inbox() . '/Saga 001 (2012).cbz');
        Bus::assertDispatched(ScanComics::class, fn($job) => $job->path === 'Saga 001 (2012).cbz');
        $this->assertSame(['novel_id' => null, 'origin' => 'Upload'], ComicUploads::options('Saga 001 (2012).cbz'));

        // Settled at once: the next scan takes it although settle_seconds is 120.
        app(ComicInbox::class)->scan('Saga 001 (2012).cbz');
        $row->refresh();
        $this->assertSame(ComicUpload::STATUS_IMPORTED, $row->status);
        $saga = Novel::where('medium', 'comic')->sole();
        $this->assertSame('Saga', $saga->name);
        $this->assertSame((int) $saga->id, (int) $row->imported_novel_id);
        $this->get(route('comics.upload'))->assertOk()->assertSee('Saga 001 (2012).cbz')->assertSee('Imported: #1 of Saga');

        // A second upload of the same name is renamed, never over the first.
        Bus::fake([ScanComics::class]);
        File::put(ComicLibrary::inbox() . '/Saga 002.cbz', 'someone else’s');
        $second = $this->upload('Saga 002.cbz', $this->cbzBytes())->assertOk()->json('upload');
        $this->assertNotSame('Saga 002.cbz', ComicUpload::find($second['id'])->entry_name);
        $this->assertSame('someone else’s', File::get(ComicLibrary::inbox() . '/Saga 002.cbz'));
    }

    public function test_a_failed_import_shows_its_reason(): void
    {
        $dune = $this->series('Dune');
        $this->pending($dune, 1);
        $done = $this->series('Saga');
        NovelChapter::create(['novel_id' => $done->id, 'chapter' => '1', 'label' => '#1', 'url' => 'x', 'unique_id' => 'comic:i:1'])->forceFill(['status' => 1])->save();

        $upload = $this->upload('Saga 001 (1985).cbz', $this->cbzBytes(), $done->id)->assertOk()->json('upload');
        $this->assertSame('failed', $upload['status'], 'in the inbox, then not imported (the scan ran at once): 200, with why');
        $row = ComicUpload::findOrFail($upload['id']);
        $this->assertSame(ComicUpload::STATUS_FAILED, $row->status);
        $this->assertStringContainsString('Already in the library', (string) $row->error);
        $this->getJson(route('comics.uploads.show', $row->id))->assertJsonPath('upload.status', 'failed')
            ->assertJsonPath('upload.status_line', 'Not imported: ' . $row->error);
        $this->assertFileExists(ComicLibrary::inbox() . '/' . ComicInbox::FAILED_DIR . '/Saga 001 (1985).cbz', 'in _failed with its reason, as any entry');

        // Retry from Manage comics: back in the inbox, still bound (the upload follows its name).
        $this->assertSame(['novel_id' => (int) $done->id, 'origin' => 'Upload'], ComicUploads::options('Saga 001 (1985).cbz'));
    }

    public function test_size_type_and_content_are_refused(): void
    {
        $dune = $this->series('Dune');
        config(['novarr.comics.upload_max_mb' => 1]);
        $this->postJson(route('comics.uploads.store'), ['name' => 'Dune 001.cbz', 'size' => 1048577])->assertStatus(422)->assertJsonPath('code', 'file_too_big');
        $this->postJson(route('comics.uploads.store'), ['name' => 'Dune 001.epub', 'size' => 10])->assertStatus(422)->assertJsonPath('code', 'bad_type');
        $this->postJson(route('comics.uploads.store'), ['name' => '.cbz', 'size' => 10])->assertStatus(422);
        $this->postJson(route('comics.uploads.store'), ['name' => 'Dune 001.cbz', 'size' => 10, 'novel_id' => 999])->assertStatus(422)->assertJsonPath('code', 'bad_series');
        $novel = Novel::create(['name' => 'A Novel', 'group_id' => 1, 'status' => 1, 'medium' => 'novel', 'translator_url' => 'https://novels.test/a']);
        $this->postJson(route('comics.uploads.store'), ['name' => 'Dune 001.cbz', 'size' => 10, 'novel_id' => $novel->id])->assertStatus(422)->assertJsonPath('code', 'bad_series');
        ComicUploads::$freeSpaceUsing = fn() => 100.0;
        $this->postJson(route('comics.uploads.store'), ['name' => 'Dune 001.cbz', 'size' => 10])->assertStatus(507)->assertJsonPath('code', 'no_space');
        ComicUploads::$freeSpaceUsing = null;

        // A .cbz that is not an archive: refused at the end, its bytes gone, the reason kept.
        Bus::fake([ScanComics::class]);
        $res = $this->upload('Dune 001.cbz', str_repeat('not a zip ', 50), $dune->id)->assertStatus(422);
        $this->assertSame('failed', $res->json('upload.status'));
        $this->assertStringContainsString('not a comic archive', $res->json('upload.status_line'));
        $this->assertFileDoesNotExist(ComicLibrary::inbox() . '/Dune 001.cbz');
        Bus::assertNotDispatched(ScanComics::class);

        // A chunk out of range, a wrong length, completing early.
        $id = $this->postJson(route('comics.uploads.store'), ['name' => 'Dune 002.cbz', 'size' => 3000])->json('upload.id');
        $this->chunk($id, 9, 'x')->assertStatus(422)->assertJsonPath('code', 'bad_chunk');
        $this->chunk($id, 0, 'short')->assertStatus(422);
        $this->postJson(route('comics.uploads.complete', $id))->assertStatus(422)->assertJsonPath('code', 'incomplete');
        // Cancel: its bytes and row go.
        $this->chunk($id, 0, str_repeat('a', 1049))->assertNoContent();
        $this->deleteJson(route('comics.uploads.destroy', $id))->assertNoContent();
        $this->assertNull(ComicUpload::find($id));
        $this->assertFileDoesNotExist(ComicLibrary::inbox() . '/' . ComicUpload::PARTS_DIR . "/{$id}.part");
    }

    public function test_the_name_check_before_a_series_upload(): void
    {
        $dune = $this->series('Dune');
        $dune->forceFill(['comicvine_issues' => 3])->save();
        $this->pending($dune, 1);
        $this->pending($dune, 5);
        NovelChapter::create(['novel_id' => $dune->id, 'chapter' => '2', 'label' => '#2', 'url' => 'y', 'unique_id' => 'comic:i:2'])->forceFill(['status' => 1])->save();

        $files = collect($this->postJson(route('comics.uploads.check', $dune->id), ['names' => [
            'Dune 001 (1985).cbz',
            'Dune House Atreides 001 (2020).cbz',
            'Dune - The Graphic Novel (Volumes 1-3).cbz',
            'Dune 002 (1985).cbz',
            'Dune v01.cbz',
            'scan_final.cbz',
            '003.cbz',
            'Dune 005 (1985).cbz',
            'Dune 001-003 (1985).cbz',
            'cover.jpg',
        ]])->assertOk()->json('files'))->keyBy('name');

        $this->assertSame(['ok', 'Fills Issue #1'], [$files['Dune 001 (1985).cbz']['verdict'], $files['Dune 001 (1985).cbz']['text']]);
        $this->assertSame('wrong', $files['Dune House Atreides 001 (2020).cbz']['verdict']);
        $this->assertStringStartsWith('Looks like a different comic', $files['Dune House Atreides 001 (2020).cbz']['text']);
        $this->assertSame('wrong', $files['Dune - The Graphic Novel (Volumes 1-3).cbz']['verdict']);
        $this->assertSame(['wrong', 'Issue #2 is in the library already: it would be skipped'], [$files['Dune 002 (1985).cbz']['verdict'], $files['Dune 002 (1985).cbz']['text']]);
        $this->assertSame('wrong', $files['Dune v01.cbz']['verdict']);
        $this->assertStringContainsString('this series is in issues', $files['Dune v01.cbz']['text']);
        $this->assertSame('unknown', $files['scan_final.cbz']['verdict']);
        $this->assertStringContainsString('Cannot tell from the name: it becomes the next issue (#6)', $files['scan_final.cbz']['text']);
        $this->assertSame('ok', $files['003.cbz']['verdict'], 'only a number: an issue of this series');
        $this->assertSame(['ok', '#5: this run has 3 issues'], [$files['Dune 005 (1985).cbz']['verdict'], $files['Dune 005 (1985).cbz']['warning']]);
        $this->assertSame('wrong', $files['Dune 001-003 (1985).cbz']['verdict']);
        $this->assertStringStartsWith('Several issues in one file', $files['Dune 001-003 (1985).cbz']['text']);
        $this->assertSame('wrong', $files['cover.jpg']['verdict']);

        $this->postJson(route('comics.uploads.check', 999), ['names' => ['x.cbz']])->assertNotFound();
        $this->postJson(route('comics.uploads.check', $dune->id), ['names' => []])->assertStatus(422);
    }

    public function test_readers_cannot_upload_comics(): void
    {
        foreach (['comics.upload', 'comics.uploads.store', 'comics.uploads.show', 'comics.uploads.chunk', 'comics.uploads.complete', 'comics.uploads.destroy', 'comics.uploads.check'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertSame(\App\Support\RouteAccess::ADMIN, \App\Support\RouteAccess::classify($route), $name);
        }
        $dune = $this->series('Dune');
        $this->enableSignIn();
        $reader = $this->asSignedIn($this->makeReader());
        $reader->get(route('comics.upload'))->assertForbidden();
        $reader->postJson(route('comics.uploads.store'), ['name' => 'Dune 001.cbz', 'size' => 10])->assertForbidden();
        $reader->postJson(route('comics.uploads.check', $dune->id), ['names' => ['Dune 001.cbz']])->assertForbidden();
        $this->assertSame(0, ComicUpload::count());
        $reader->get(route('novels.show', $dune->id))->assertOk()->assertDontSee('id="uploadIssues"', false);
    }

    public function test_the_buttons_and_the_tidy_up_of_abandoned_uploads(): void
    {
        $this->get(route('comics.manage'))->assertOk()->assertSee('id="uploadComicBtn"', false);
        $this->get(route('novels.discover', ['medium' => 'comic']))->assertOk()->assertSee('id="discoverUploadComic"', false);

        $id = $this->postJson(route('comics.uploads.store'), ['name' => 'Old.cbz', 'size' => 3000])->json('upload.id');
        $this->chunk($id, 0, str_repeat('a', 1049))->assertNoContent();
        ComicUpload::whereKey($id)->update(['updated_at' => now()->subHours(49)]);
        $this->assertCount(1, app(ComicUploads::class)->tidy(true));
        $this->assertNotNull(ComicUpload::find($id), 'a dry run deletes nothing');
        app(\App\Downloads\InboxTidy::class)->run(false);
        $this->assertNull(ComicUpload::find($id));
        $this->assertFileDoesNotExist(ComicLibrary::inbox() . '/' . ComicUpload::PARTS_DIR . "/{$id}.part");
    }
}
