<?php

namespace Tests\Feature;

use App\Downloads\PackedEpub;
use App\Support\ArchiveTool;
use App\Support\ShellArchiveTool;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeArchiveTool;
use Tests\TestCase;

/**
 * A download whose ePub is packed (App\Downloads\PackedEpub): zips built
 * here with ZipArchive, RAR sets through a fake tool (no RAR tool in CI),
 * and one real unar / 7z run on a tiny 7z fixture when the server has one.
 * The download itself is never written to.
 */
class PackedEpubTest extends TestCase
{
    private string $tmp;

    private string $download;

    private FakeArchiveTool $tool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/novarr-packed-' . uniqid();
        $this->download = $this->tmp . '/inbox/Some.Release-GRP';
        File::ensureDirectoryExists($this->download);
        File::deleteDirectory(PackedEpub::root());
        $this->tool = new FakeArchiveTool();
        $this->tool->epub = $this->file('fake.epub', str_repeat('e', 3000));
        $this->app->instance(ArchiveTool::class, $this->tool);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        File::deleteDirectory(PackedEpub::root());
        parent::tearDown();
    }

    /** A file outside the download, for the fake tool or a zip to use. */
    private function file(string $name, string $bytes): string
    {
        File::ensureDirectoryExists($this->tmp . '/src');
        file_put_contents($this->tmp . '/src/' . $name, $bytes);

        return $this->tmp . '/src/' . $name;
    }

    /** A real zip at $path holding $members (name => bytes). */
    private function zip(string $path, array $members): string
    {
        File::ensureDirectoryExists(dirname($path));
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($members as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();

        return $path;
    }

    /** One fake volume of a split RAR (a RAR header, then filler). */
    private static function volume(int $size = 500): string
    {
        return "Rar!\x1A\x07\x00" . str_repeat('v', $size);
    }

    private function packed(): PackedEpub
    {
        return app(PackedEpub::class);
    }

    /** name => [size, mtime] of everything in the download. */
    private function snapshot(): array
    {
        clearstatcache();
        $out = [];
        foreach (File::allFiles($this->download, true) as $file) {
            $out[$file->getRelativePathname()] = [$file->getSize(), $file->getMTime()];
        }
        ksort($out);

        return $out;
    }

    public function test_a_download_without_archives_is_not_packed(): void
    {
        file_put_contents($this->download . '/book.pdf', '%PDF-1.4');
        file_put_contents($this->download . '/fake.zip', 'not really a zip');

        $this->assertNull($this->packed()->find($this->download));
        $this->assertSame([], glob(PackedEpub::root() . '/*') ?: [], 'no work folder made');
    }

    public function test_an_epub_in_a_zip_is_found_and_the_work_folder_removed_afterwards(): void
    {
        $this->zip($this->download . '/Book.zip', ['Book/book.epub' => str_repeat('b', 2000), 'book.nfo' => 'nfo']);
        $before = $this->snapshot();

        $found = $this->packed()->find($this->download);

        $this->assertNull($found['problem']);
        $this->assertSame('Book.zip', $found['from']);
        $this->assertSame('book.epub', basename($found['epub']));
        $this->assertStringStartsWith($found['workdir'] . '/', $found['epub']);
        $this->assertStringStartsWith(PackedEpub::root() . '/', $found['workdir']);
        $this->assertSame($before, $this->snapshot(), 'the download is untouched');

        $this->packed()->discard($found['workdir']);
        $this->assertDirectoryDoesNotExist($found['workdir']);
    }

    public function test_a_single_zip_file_download_works_too(): void
    {
        $zip = $this->zip($this->tmp . '/inbox/Book.zip', ['book.epub' => 'epub']);

        $found = $this->packed()->find($zip);

        $this->assertSame('book.epub', basename($found['epub']));
        $this->assertSame('Book.zip', $found['from']);
        $this->packed()->discard($found['workdir']);
    }

    public function test_zip_members_are_written_by_their_bare_name_only(): void
    {
        $this->zip($this->download . '/Book.zip', [
            'deep/folder/book.epub' => str_repeat('b', 4000),
            '../../evil.epub' => 'evil',
            '.hidden.epub' => str_repeat('h', 9000),
        ]);

        $found = $this->packed()->find($this->download);

        $this->assertSame($found['workdir'] . '/volumes/book.epub', $found['epub'], 'the largest, from a subfolder, by its bare name');
        $this->assertFileExists($found['workdir'] . '/volumes/evil.epub', 'the climbing name is written inside the work folder');
        $this->assertFileDoesNotExist(dirname($found['workdir'], 2) . '/evil.epub');
        $this->assertFileDoesNotExist(dirname($found['workdir'], 3) . '/evil.epub');
        $this->assertFileDoesNotExist($this->tmp . '/evil.epub');
        $this->assertFileDoesNotExist($found['workdir'] . '/volumes/.hidden.epub', 'dot-files skipped');
        $this->packed()->discard($found['workdir']);
    }

    public function test_a_zip_without_an_epub_says_what_it_holds(): void
    {
        $this->zip($this->download . '/Book.zip', ['notes.txt' => 'hello', 'cover.jpg' => 'jpg']);

        $found = $this->packed()->find($this->download);

        $this->assertNull($found['epub']);
        $this->assertSame('The archives in this download hold no ePub (they have notes.txt, cover.jpg).', $found['problem']);
        $this->packed()->discard($found['workdir']);
    }

    public function test_more_than_the_size_limit_is_not_unpacked(): void
    {
        $this->zip($this->download . '/Book.zip', ['book.epub' => str_repeat('b', 5000)]);
        $small = new class(app(ArchiveTool::class)) extends PackedEpub {
            protected function maxBytes(): int
            {
                return 1000;
            }
        };

        $found = $small->find($this->download);

        $this->assertNull($found['epub']);
        $this->assertSame('The archives in this download unpack to more than 2 GB: not an ebook.', $found['problem']);
        $this->assertFileDoesNotExist($found['workdir'] . '/volumes/book.epub', 'nothing written: the zip directory said so first');
        $small->discard($found['workdir']);
    }

    public function test_a_tool_that_unpacks_more_than_the_limit_is_too_large(): void
    {
        $this->zip($this->download . '/x.zip', ['x.rar' => self::volume(10)]);
        $small = new class(app(ArchiveTool::class)) extends PackedEpub {
            protected function maxBytes(): int
            {
                return 1000;
            }
        };

        $found = $small->find($this->download);

        $this->assertSame(PackedEpub::TOO_LARGE, $found['problem'], 'the fake ePub is 3000 bytes');
        $small->discard($found['workdir']);
    }

    public function test_an_encrypted_epub_in_a_zip_is_skipped(): void
    {
        $path = $this->zip($this->download . '/Book.zip', ['book.epub' => 'secret']);
        $zip = new \ZipArchive();
        $zip->open($path);
        if (!$zip->setEncryptionName('book.epub', \ZipArchive::EM_AES_256, 'pw')) {
            $this->markTestSkipped('This libzip cannot encrypt.');
        }
        $zip->close();

        $found = $this->packed()->find($this->download);

        $this->assertNull($found['epub']);
        $this->assertSame(PackedEpub::PASSWORD, $found['problem']);
        $this->packed()->discard($found['workdir']);
    }

    public function test_zips_of_a_split_rar_are_unpacked_from_the_first_volume(): void
    {
        // As scene releases do: each zip holds an nfo, a diz and one volume, not in zip order.
        $this->zip($this->download . '/xa.zip', ['x.nfo' => 'nfo', 'file_id.diz' => 'diz', 'x.r01' => self::volume()]);
        $this->zip($this->download . '/xb.zip', ['x.nfo' => 'nfo', 'file_id.diz' => 'diz', 'x.rar' => self::volume()]);
        $this->zip($this->download . '/xc.zip', ['x.nfo' => 'nfo', 'file_id.diz' => 'diz', 'x.r00' => self::volume()]);
        file_put_contents($this->download . '/x.nfo', 'nfo');
        $before = $this->snapshot();

        $found = $this->packed()->find($this->download);

        $this->assertCount(1, $this->tool->calls, 'one run, for the whole set');
        $call = $this->tool->calls[0];
        $this->assertSame('x.rar', basename($call['file']));
        $this->assertSame(ArchiveTool::RAR, $call['kind']);
        $this->assertEqualsCanonicalizing(['x.rar', 'x.r00', 'x.r01'], $call['beside'], 'every volume beside the first, nothing else');
        $this->assertStringStartsWith($found['workdir'] . '/out/', $call['directory']);
        $this->assertSame('x1.epub', basename($found['epub']));
        $this->assertSame('3 zip files, then a RAR archive (x.rar)', $found['from']);
        $this->assertNull($found['problem']);
        $this->assertSame($before, $this->snapshot(), 'the download is untouched');
        $this->packed()->discard($found['workdir']);
    }

    public function test_part_named_volumes_start_from_part_one(): void
    {
        $this->zip($this->download . '/a.zip', ['x.part02.rar' => self::volume()]);
        $this->zip($this->download . '/b.zip', ['x.part01.rar' => self::volume()]);

        $found = $this->packed()->find($this->download);

        $this->assertSame('x.part01.rar', basename($this->tool->calls[0]['file']));
        $this->assertSame('2 zip files, then a RAR archive (x.part01.rar)', $found['from']);
        $this->packed()->discard($found['workdir']);
    }

    public function test_volumes_loose_in_the_download_are_linked_not_written_into_it(): void
    {
        foreach (['x.rar', 'x.r00', 'x.r01'] as $name) {
            file_put_contents($this->download . '/' . $name, self::volume());
        }
        touch($this->download . '/x.rar', time() - 3600);
        $before = $this->snapshot();

        $found = $this->packed()->find($this->download);

        $call = $this->tool->calls[0];
        $this->assertSame($found['workdir'] . '/volumes/x.rar', $call['file'], 'run in the work folder, not the download');
        $this->assertEqualsCanonicalizing(['x.rar', 'x.r00', 'x.r01'], $call['beside']);
        $this->assertSame('x.rar', $found['from']);
        $this->assertSame('x1.epub', basename($found['epub']));
        $this->assertSame($before, $this->snapshot(), 'the download is untouched');
        $this->assertSame(['x.r00', 'x.r01', 'x.rar'], array_values(array_diff(scandir($this->download), ['.', '..'])));

        $this->packed()->discard($found['workdir']);
        $this->assertSame($before, $this->snapshot(), 'removing the work folder removed only the links');
    }

    public function test_a_set_split_between_the_download_and_a_zip_is_whole_for_the_tool(): void
    {
        file_put_contents($this->download . '/x.rar', self::volume());
        $this->zip($this->download . '/rest.zip', ['x.r00' => self::volume()]);

        $found = $this->packed()->find($this->download);

        $this->assertEqualsCanonicalizing(['x.rar', 'x.r00'], $this->tool->calls[0]['beside']);
        $this->assertSame('rest.zip, then a RAR archive (x.rar)', $found['from']);
        $this->packed()->discard($found['workdir']);
    }

    public function test_without_a_tool_it_says_so(): void
    {
        $this->tool->available = false;
        $this->zip($this->download . '/x.zip', ['x.rar' => self::volume()]);

        $found = $this->packed()->find($this->download);

        $this->assertNull($found['epub']);
        $this->assertSame('The ePub is packed in a RAR or 7z archive, and neither unar nor 7z is on the server (NOVARR_UNAR, NOVARR_7Z).', $found['problem']);
        $this->assertSame([], $this->tool->calls);
        $this->packed()->discard($found['workdir']);
    }

    public function test_a_tool_failure_gives_its_first_line(): void
    {
        $this->tool->failure = "\nx.rar: Corrupt header\nsecond line";
        $this->zip($this->download . '/x.zip', ['x.rar' => self::volume()]);

        $found = $this->packed()->find($this->download);

        $this->assertSame('The archive in this download could not be unpacked (x.rar: Corrupt header).', $found['problem']);
        $this->packed()->discard($found['workdir']);
    }

    public function test_a_password_is_said_plainly(): void
    {
        $this->tool->failure = 'This archive requires a password to unpack.';
        $this->zip($this->download . '/x.zip', ['x.rar' => self::volume()]);

        $found = $this->packed()->find($this->download);

        $this->assertSame('The archive in this download is password-protected.', $found['problem']);
        $this->packed()->discard($found['workdir']);
    }

    public function test_volumes_without_their_first_are_incomplete(): void
    {
        $this->zip($this->download . '/a.zip', ['x.r00' => self::volume()]);
        $this->zip($this->download . '/b.zip', ['x.r01' => self::volume()]);

        $found = $this->packed()->find($this->download);

        $this->assertSame('The archive in this download is incomplete (its first volume is missing).', $found['problem']);
        $this->assertSame([], $this->tool->calls);
        $this->packed()->discard($found['workdir']);
    }

    public function test_a_zip_inside_a_zip_is_not_followed(): void
    {
        $inner = $this->zip($this->tmp . '/src/inner.zip', ['book.epub' => 'epub']);
        $this->zip($this->download . '/outer.zip', ['inner.zip' => file_get_contents($inner)]);

        $found = $this->packed()->find($this->download);

        $this->assertNull($found['epub']);
        $this->assertSame('The archives in this download hold no ePub (they have inner.zip).', $found['problem']);
        $this->packed()->discard($found['workdir']);
    }

    public function test_discard_only_removes_work_folders(): void
    {
        $this->packed()->discard($this->download);
        $this->packed()->discard(PackedEpub::root());

        $this->assertDirectoryExists($this->download);
    }

    public function test_a_real_7z_is_unpacked_by_unar_or_7z(): void
    {
        $this->app->instance(ArchiveTool::class, $real = new ShellArchiveTool());
        if (!$real->available(ArchiveTool::SEVENZIP)) {
            $this->markTestSkipped('Neither unar nor 7z is installed.');
        }
        $fixture = base_path('tests/fixtures/packed-epub/book.7z');
        $this->zip($this->download . '/Book.zip', ['book.7z' => file_get_contents($fixture)]);
        copy($fixture, $this->tmp . '/inbox/loose.7z');

        $zipped = $this->packed()->find($this->download);
        $loose = $this->packed()->find($this->tmp . '/inbox/loose.7z');

        $this->assertNull($zipped['problem']);
        $this->assertSame('book1.epub', basename($zipped['epub']));
        $this->assertSame('Book.zip, then a 7z archive (book.7z)', $zipped['from']);
        $this->assertSame('book1.epub', basename($loose['epub']));
        $this->assertSame('loose.7z', $loose['from']);
        $this->packed()->discard($zipped['workdir']);
        $this->packed()->discard($loose['workdir']);
    }
}
