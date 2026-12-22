<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\PackedAudiobook;
use App\DownloadBlock;
use App\DownloadGrab;
use App\Support\ArchiveTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeArchiveTool;
use Tests\Support\FakeAudioProbe;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Packed audiobooks in the inbox (App\Audiobooks\PackedAudiobook): a .rar,
 * a split RAR set, a .7z or .zip with the audiobook inside is unpacked and
 * imported on the scan, the archive then removed (a torrent's kept); one
 * that cannot be unpacked goes to _failed with the reason. The archive
 * tool is Tests\Support\FakeArchiveTool ("unpacks" a prepared file).
 */
class AudiobookArchivesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private FakeArchiveTool $tool;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::makeDirectory(AudiobookLibrary::inbox(), 0775, true);
        config(['novarr.audiobooks.settle_seconds' => 0]);

        $this->tmp = sys_get_temp_dir() . '/novarr-packed-' . bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->tmp);
        $this->tool = new FakeArchiveTool();
        $this->app->instance(ArchiveTool::class, $this->tool);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    /** What the fake tool "unpacks": an audiobook file named $name. */
    private function inside(string $name, array $tags = ['title' => 'Upping the Ante', 'artist' => 'RinoZ']): void
    {
        $this->tool->epub = $this->tmp . '/payload';
        file_put_contents($this->tool->epub, FakeAudioProbe::audioFile(3_600_000, $tags));
        $this->tool->epubName = $name;
    }

    /** An archive in the inbox: its first bytes are the kind's. */
    private function archive(string $relative, string $magic = "Rar!\x1A\x07\x01\x00"): string
    {
        $path = AudiobookLibrary::inbox() . '/' . $relative;
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $magic . str_repeat("\0", 64));

        return $path;
    }

    private function scan(): array
    {
        return app(AudiobookInbox::class)->scan();
    }

    private function workFolders(): array
    {
        return glob(AudiobookLibrary::root() . '/' . PackedAudiobook::WORK_PREFIX . '*') ?: [];
    }

    public function test_a_rar_with_an_m4b_inside_is_unpacked_imported_and_removed(): void
    {
        $rar = $this->archive('Chrysalis_02_-_Upping_the_Ante.rar');
        $this->inside('Upping the Ante Chrysalis, Book 2.m4b');

        $counts = $this->scan();

        $this->assertSame([1, 0], [$counts['imported'], $counts['failed']]);
        $audiobook = Audiobook::sole();
        $this->assertSame('Chrysalis_02_-_Upping_the_Ante', $audiobook->source_name);
        $this->assertFileExists(AudiobookLibrary::root() . "/{$audiobook->id}/part-001.m4b");
        $this->assertFileDoesNotExist($rar, 'its audio is in the library: the archive goes');
        $this->assertSame([], $this->workFolders());
        $this->assertSame(ArchiveTool::RAR, $this->tool->calls[0]['kind']);
        $this->assertSame($rar, $this->tool->calls[0]['file']);
        $this->assertSame([], app(AudiobookInbox::class)->failed());
    }

    public function test_a_split_rar_set_is_unpacked_once_from_its_first_volume(): void
    {
        $this->archive('Book/book.part1.rar');
        $this->archive('Book/book.part2.rar');
        $this->archive('Book/book.part3.rar');
        file_put_contents(AudiobookLibrary::inbox() . '/Book/book.nfo', 'release notes');
        $this->inside('book.m4b');

        $this->assertSame(1, $this->scan()['imported']);

        $this->assertCount(1, $this->tool->calls);
        $this->assertStringEndsWith('book.part1.rar', $this->tool->calls[0]['file']);
        $this->assertDirectoryDoesNotExist(AudiobookLibrary::inbox() . '/Book');
    }

    public function test_a_zip_is_unpacked_with_the_7z_order_of_tools(): void
    {
        $this->archive('Book.zip', "PK\x03\x04");
        $this->inside('Book.mp3');

        $this->assertSame(1, $this->scan()['imported']);
        $this->assertSame(ArchiveTool::SEVENZIP, $this->tool->calls[0]['kind']);
    }

    public function test_a_file_named_rar_that_is_not_one_is_not_unpacked(): void
    {
        $this->archive('fake.rar', 'just text');

        $this->assertSame(1, $this->scan()['failed']);
        $this->assertSame([], $this->tool->calls);
        $this->assertStringContainsString('not an audio file', file_get_contents(AudiobookLibrary::failedDir() . '/fake.rar.reason.txt'));
    }

    public function test_a_password_protected_archive_goes_to_failed_with_the_reason(): void
    {
        $this->archive('Locked.rar');
        $this->tool->failure = 'This archive requires a password to unpack.';

        $this->assertSame(1, $this->scan()['failed']);

        $this->assertSame(0, Audiobook::count());
        $this->assertFileExists(AudiobookLibrary::failedDir() . '/Locked.rar', 'never deleted when it fails');
        $this->assertStringContainsString(PackedAudiobook::PASSWORD, file_get_contents(AudiobookLibrary::failedDir() . '/Locked.rar.reason.txt'));
        $this->assertSame([], $this->workFolders());
    }

    public function test_an_archive_with_no_audio_says_what_it_held(): void
    {
        $this->archive('Pictures.rar');
        $this->inside('cover.jpg');

        $this->assertSame(1, $this->scan()['failed']);

        $reason = file_get_contents(AudiobookLibrary::failedDir() . '/Pictures.rar.reason.txt');
        $this->assertStringContainsString('holds no audio file', $reason);
        $this->assertStringContainsString('cover.jpg', $reason);
    }

    public function test_without_unar_or_7z_the_archive_goes_to_failed(): void
    {
        $this->archive('Book.rar');
        $this->tool->available = false;

        $this->assertSame(1, $this->scan()['failed']);
        $this->assertStringContainsString('neither unar nor 7z', file_get_contents(AudiobookLibrary::failedDir() . '/Book.rar.reason.txt'));
    }

    public function test_a_torrent_archive_is_unpacked_and_left_seeding(): void
    {
        $rar = $this->archive('Seeded.rar');
        $this->inside('Seeded.m4b');
        DownloadGrab::create([
            'kind' => 'audiobook', 'protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0',
            'title' => 'Seeded', 'size' => 1000, 'indexer' => 'X', 'status' => 'completed', 'guid' => 'g-1',
            'user_id' => $this->owner()->id, 'progress_at' => now(), 'completed_path' => 'Seeded.rar', 'completed_at' => now(),
        ]);

        $this->assertSame(1, $this->scan()['imported']);

        $this->assertFileExists($rar, 'the torrent keeps seeding its archive');
        $this->assertSame('imported', DownloadGrab::sole()->status);
        $this->assertSame([], $this->workFolders());
        // The next scan skips it (seeding), never unpacking it again.
        $this->assertSame([0, 0], array_values(array_intersect_key($this->scan(), ['imported' => 0, 'failed' => 0])));
        $this->assertCount(1, $this->tool->calls);
    }

    public function test_a_work_folder_left_by_a_scan_that_died_is_cleared(): void
    {
        $stale = AudiobookLibrary::root() . '/' . PackedAudiobook::WORK_PREFIX . 'dead';
        File::ensureDirectoryExists($stale . '/1/1');
        file_put_contents($stale . '/1/1/half.m4b', 'x');

        $this->scan();

        $this->assertDirectoryDoesNotExist($stale);
    }

    private function packedGrab(string $name): DownloadGrab
    {
        return DownloadGrab::create([
            'kind' => 'audiobook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '101',
            'title' => $name, 'size' => 1000, 'indexer' => 'X', 'status' => 'completed', 'guid' => 'g-' . $name,
            'user_id' => $this->owner()->id, 'progress_at' => now(), 'completed_path' => $name, 'completed_at' => now(),
        ]);
    }

    public function test_a_full_disk_or_a_missing_tool_does_not_blame_the_release(): void
    {
        $this->archive('Full.rar');
        $full = $this->packedGrab('Full.rar');
        $this->tool->failure = "Extracting book.m4b\nwrite error: No space left on device";
        $this->scan();
        $this->assertSame('Not imported: ' . PackedAudiobook::NOT_WRITTEN, $full->fresh()->error);

        $this->archive('Tool.rar');
        $tool = $this->packedGrab('Tool.rar');
        $this->tool->available = false;
        $this->scan();
        $this->assertSame('Not imported: ' . PackedAudiobook::NO_TOOL, $tool->fresh()->error);

        $this->assertSame(0, DownloadBlock::count());
    }

    public function test_a_bad_archive_is_the_releases_fault(): void
    {
        $this->archive('Locked.rar');
        $grab = $this->packedGrab('Locked.rar');
        $this->tool->failure = 'This archive requires a password to unpack.';

        $this->scan();

        $this->assertSame('Not imported: ' . PackedAudiobook::PASSWORD, $grab->fresh()->error);
        $this->assertSame('Locked.rar', DownloadBlock::sole()->title);
    }
}
