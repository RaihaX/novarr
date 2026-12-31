<?php

namespace Tests\Feature;

use App\ChapterPage;
use App\Http\Controllers\Api\V1\MangaCbzController;
use App\Novel;
use App\NovelChapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use App\Support\CbzCache;
use Tests\Support\UsesAccounts;
use Tests\TestCase;
use ZipArchive;

/**
 * GET /api/v1/chapters/{id}/cbz (Api\V1\MangaCbzController): a manga
 * chapter's pages as a stored (uncompressed) CBZ for the KOReader plugin,
 * optionally scaled down and greyed for e-ink, cached on disk.
 */
class MangaCbzApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private Novel $manga;
    private NovelChapter $chapter;
    private NovelChapter $pending;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('manga');
        $this->clearCache();

        $this->manga = Novel::create(['name' => 'A Manga', 'group_id' => 1, 'translator_url' => 'https://mangadex.org/title/9bb2d279-a8d1-4c01-9ee5-b2b0674f0ae2']);
        $this->manga->forceFill(['medium' => 'manga'])->save();
        $this->chapter = NovelChapter::create(['novel_id' => $this->manga->id, 'chapter' => 7, 'label' => 'Chapter 7', 'url' => 'https://mangadex.org/chapter/00000000-0000-4000-8000-000000000007']);
        $this->chapter->forceFill(['status' => 1, 'page_count' => 3, 'download_date' => now()])->save();
        $this->pending = NovelChapter::create(['novel_id' => $this->manga->id, 'chapter' => 8, 'label' => 'Chapter 8', 'url' => 'https://mangadex.org/chapter/00000000-0000-4000-8000-000000000008']);
        // Out of order on purpose: the archive follows the page numbers.
        $this->page(2, 'png');
        $this->page(1, 'jpg');
        $this->page(3, 'webp');
    }

    protected function tearDown(): void
    {
        $this->clearCache();
        parent::tearDown();
    }

    private function clearCache(): void
    {
        foreach (glob(storage_path('app/cbz-cache') . '/*') ?: [] as $file) {
            @unlink($file);
        }
    }

    /** @return string[] the chapter's cached archives */
    private function cached(): array
    {
        return glob(storage_path('app/cbz-cache') . "/{$this->chapter->id}-*.cbz") ?: [];
    }

    private function cbzUrl(string $query = ''): string
    {
        return "/api/v1/chapters/{$this->chapter->id}/cbz{$query}";
    }

    /** A cached archive of another chapter, $kb big and last used $age seconds ago. */
    private function oldArchive(string $name, int $kb, int $age): string
    {
        $file = CbzCache::directory() . "/{$name}.cbz";
        file_put_contents($file, str_repeat('x', $kb * 1024));
        touch($file, time() - $age);

        return $file;
    }

    private function page(int $n, string $ext): void
    {
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext];
        $path = "{$this->manga->id}/{$this->chapter->id}/" . ChapterPage::fileName($n, $ext);
        Storage::disk('manga')->put($path, file_get_contents(base_path("tests/fixtures/mangadex/page.{$ext}")));
        ChapterPage::create(['novel_chapter_id' => $this->chapter->id, 'page' => $n, 'path' => $path, 'mime' => $mime, 'bytes' => Storage::disk('manga')->size($path)]);
    }

    /** @return array{0: ZipArchive, 1: string} the opened archive and its temp path */
    private function zipOf($response): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cbz');
        file_put_contents($tmp, $response->baseResponse->getFile()->getContent());
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp) === true, 'a valid zip');

        return [$zip, $tmp];
    }

    public function test_meta_advertises_the_cbz_endpoint(): void
    {
        $this->getJson('/api/v1/meta')->assertOk()->assertJsonPath('manga_cbz', true);
    }

    public function test_the_pages_in_order_stored_with_comic_info(): void
    {
        $response = $this->get("/api/v1/chapters/{$this->chapter->id}/cbz")->assertOk();
        $this->assertSame('application/vnd.comicbook+zip', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('A Manga - Chapter 7.cbz', (string) $response->headers->get('Content-Disposition'));

        [$zip, $tmp] = $this->zipOf($response);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $names[] = $stat['name'];
            $this->assertSame(ZipArchive::CM_STORE, $stat['comp_method'], $stat['name'] . ' is stored');
        }
        // No options: JPEG and PNG unchanged; WebP re-encoded as JPEG when GD reads it.
        $third = function_exists('imagecreatefromwebp') ? '003.jpg' : '003.webp';
        $this->assertSame(['001.jpg', '002.png', $third, 'ComicInfo.xml'], $names);
        $this->assertSame(file_get_contents(base_path('tests/fixtures/mangadex/page.jpg')), $zip->getFromName('001.jpg'));
        $this->assertSame(file_get_contents(base_path('tests/fixtures/mangadex/page.png')), $zip->getFromName('002.png'));
        $info = $zip->getFromName('ComicInfo.xml');
        $this->assertStringContainsString('<Series>A Manga</Series>', $info);
        $this->assertStringContainsString('<Number>7</Number>', $info);
        $this->assertStringContainsString('<Title>Chapter 7</Title>', $info);
        $this->assertStringContainsString('<PageCount>3</PageCount>', $info);
        $this->assertStringContainsString('<Manga>Yes</Manga>', $info);
        $zip->close();
        @unlink($tmp);
    }

    public function test_max_width_and_gray_reencode_as_jpeg(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed');
        }
        $response = $this->get("/api/v1/chapters/{$this->chapter->id}/cbz?max_width=200&gray=1")->assertOk();
        [$zip, $tmp] = $this->zipOf($response);
        $this->assertNotFalse($zip->locateName('001.jpg'));
        $this->assertNotFalse($zip->locateName('002.jpg'), 'the PNG became a JPEG');
        $size = getimagesizefromstring($zip->getFromName('002.jpg'));
        $this->assertLessThanOrEqual(200, $size[0]);
        $zip->close();
        @unlink($tmp);
    }

    public function test_built_archives_are_cached_and_rebuilt_when_pages_change(): void
    {
        $this->get("/api/v1/chapters/{$this->chapter->id}/cbz")->assertOk();
        $files = glob(storage_path('app/cbz-cache') . "/{$this->chapter->id}-*.cbz");
        $this->assertCount(1, $files);
        $this->get("/api/v1/chapters/{$this->chapter->id}/cbz")->assertOk();
        $this->assertCount(1, glob(storage_path('app/cbz-cache') . "/{$this->chapter->id}-*.cbz"), 'served from the cache');

        ChapterPage::where('novel_chapter_id', $this->chapter->id)->where('page', 3)->delete();
        $response = $this->get("/api/v1/chapters/{$this->chapter->id}/cbz")->assertOk();
        $this->assertCount(2, glob(storage_path('app/cbz-cache') . "/{$this->chapter->id}-*.cbz"), 'a new key for new pages');
        [$zip, $tmp] = $this->zipOf($response);
        $this->assertSame(3, $zip->numFiles, 'two pages and ComicInfo.xml');
        $zip->close();
        @unlink($tmp);
    }

    public function test_max_width_goes_up_to_the_next_step(): void
    {
        $this->assertSame(600, MangaCbzController::snapWidth(200));
        $this->assertSame(1236, MangaCbzController::snapWidth(1073));
        $this->assertSame(1236, MangaCbzController::snapWidth(1236), 'a screen in the list gets its own width');
        $this->assertSame(1264, MangaCbzController::snapWidth(1237));
        $this->assertSame(4000, MangaCbzController::snapWidth(4000));

        $this->get($this->cbzUrl('?max_width=1100&gray=1'))->assertOk();
        $this->get($this->cbzUrl('?max_width=1236&gray=1'))->assertOk();
        $this->assertCount(1, $this->cached(), 'both widths are one archive');
        $this->get($this->cbzUrl('?max_width=1237&gray=1'))->assertOk();
        $this->assertCount(2, $this->cached());
    }

    public function test_a_wide_page_is_scaled_to_the_step_and_a_narrow_one_is_not_upscaled(): void
    {
        $png = function (int $width): string {
            ob_start();
            imagepng(imagecreatetruecolor($width, 20));

            return ob_get_clean();
        };
        $width = fn(array $prepared) => getimagesizefromstring($prepared[0])[0];
        $this->assertSame(600, $width(MangaCbzController::prepare($png(900), 'image/png', MangaCbzController::snapWidth(500), false)));
        $this->assertSame(300, $width(MangaCbzController::prepare($png(300), 'image/png', MangaCbzController::snapWidth(500), false)));
    }

    public function test_a_page_over_the_pixel_limit_goes_in_untouched(): void
    {
        $jpg = file_get_contents(base_path('tests/fixtures/mangadex/page.jpg'));
        [$w, $h] = getimagesizefromstring($jpg);
        config(['novarr.cbz.max_megapixels' => ($w * $h - 1) / 1_000_000]);
        $this->assertSame([$jpg, 'jpg'], MangaCbzController::prepare($jpg, 'image/jpeg', 600, true));
        config(['novarr.cbz.max_megapixels' => ($w * $h) / 1_000_000]);
        $this->assertNotSame($jpg, MangaCbzController::prepare($jpg, 'image/jpeg', 600, true)[0]);

        // A header that claims 50,000 × 50,000 pixels: never decoded at the default limit.
        config(['novarr.cbz.max_megapixels' => 60]);
        $ihdr = 'IHDR' . pack('NNCCCCC', 50000, 50000, 8, 2, 0, 0, 0);
        $bomb = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));
        $this->assertSame([$bomb, 'png'], MangaCbzController::prepare($bomb, 'image/png', 600, true));
    }

    public function test_a_reader_gets_so_many_builds_a_minute_and_cached_archives_are_not_counted(): void
    {
        config(['novarr.cbz.builds_per_minute' => 2]);
        $this->enableSignIn();
        $this->asToken($this->tokenFor($this->makeReader()));
        $this->get($this->cbzUrl('?max_width=600'))->assertOk();
        $this->get($this->cbzUrl('?max_width=758'))->assertOk();
        foreach (range(1, 5) as $i) {
            $this->get($this->cbzUrl('?max_width=600'))->assertOk();
        }
        $this->getJson($this->cbzUrl('?max_width=800'))->assertStatus(429)->assertJsonPath('code', 'throttled')->assertHeader('Retry-After');
        $this->get($this->cbzUrl('?max_width=758'))->assertOk();

        // Another reader has their own count.
        $this->asToken($this->tokenFor($this->makeReader('kim', 'Kim')));
        $this->get($this->cbzUrl('?max_width=800'))->assertOk();
    }

    public function test_the_same_archive_is_not_built_twice_at_once(): void
    {
        config(['novarr.cbz.build_wait_seconds' => 0]);
        $this->get($this->cbzUrl())->assertOk();
        [$file] = $this->cached();
        $key = substr(basename($file, '.cbz'), strlen($this->chapter->id . '-'));
        unlink($file);

        // Another request is building it (its lock is held): wait, then "come back".
        $other = CbzCache::lockArchive($key, microtime(true));
        $this->assertNotNull($other);
        $this->getJson($this->cbzUrl())->assertStatus(503)->assertJsonPath('code', 'busy')->assertHeader('Retry-After');
        $this->assertSame([], $this->cached());
        CbzCache::release($other);
        $this->get($this->cbzUrl())->assertOk();
        $this->assertCount(1, $this->cached());
    }

    public function test_a_request_that_waited_serves_the_archive_the_other_one_built(): void
    {
        $this->get($this->cbzUrl())->assertOk();
        [$file] = $this->cached();
        $key = substr(basename($file, '.cbz'), strlen($this->chapter->id . '-'));
        rename($file, $file . '.aside');
        file_put_contents($file . '.aside', 'built by the other request');

        // Another process holds the lock, "builds" the archive, then lets go.
        $lock = CbzCache::directory() . '/.lock-' . (crc32($key) % 64);
        $script = '$l = fopen($argv[1], "c"); flock($l, LOCK_EX); echo "held\n"; usleep(700000); rename($argv[2], $argv[3]); flock($l, LOCK_UN);';
        $process = proc_open([PHP_BINARY, '-r', $script, $lock, $file . '.aside', $file], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("held\n", fgets($pipes[1]));
        $response = $this->get($this->cbzUrl())->assertOk();
        proc_close($process);
        $this->assertSame('built by the other request', $response->baseResponse->getFile()->getContent());
    }

    public function test_only_so_many_archives_are_built_at_once(): void
    {
        config(['novarr.cbz.build_wait_seconds' => 0, 'novarr.cbz.builds_at_once' => 2]);
        $first = CbzCache::lockSlot(microtime(true));
        $this->get($this->cbzUrl('?max_width=600'))->assertOk();
        $second = CbzCache::lockSlot(microtime(true));
        $this->assertNotNull($second);
        $this->getJson($this->cbzUrl('?max_width=758'))->assertStatus(503)->assertJsonPath('code', 'busy')->assertHeader('Retry-After');
        $this->get($this->cbzUrl('?max_width=600'))->assertOk(); // cached: needs no slot
        CbzCache::release($first);
        $this->get($this->cbzUrl('?max_width=758'))->assertOk();
        CbzCache::release($second);
    }

    public function test_the_folder_is_kept_under_its_cap_least_recently_used_first(): void
    {
        config(['novarr.cbz.cache_max_mb' => 1]);
        $used = $this->oldArchive('900001-used', 400, 3600);
        $unused = $this->oldArchive('900002-unused', 400, 7200);
        $oldest = $this->oldArchive('900003-oldest', 400, 9000);
        $this->get($this->cbzUrl())->assertOk();
        $this->assertFileDoesNotExist($oldest);
        $this->assertFileExists($unused, 'under the cap again: the rest stay');
        $this->assertFileExists($used);
        $this->assertCount(1, $this->cached(), 'the new one stays');

        // Serving an archive makes it the most recently used.
        [$file] = $this->cached();
        touch($file, time() - 86400);
        $this->get($this->cbzUrl())->assertOk();
        clearstatcache();
        $this->assertGreaterThan(time() - 60, filemtime($file));

        // Unused for a week: gone whatever the size.
        touch($used, time() - 8 * 86400);
        $this->get($this->cbzUrl('?max_width=600'))->assertOk();
        $this->assertFileDoesNotExist($used);
        $this->assertFileExists($unused);
    }

    public function test_nothing_is_built_on_a_nearly_full_disk(): void
    {
        $this->get($this->cbzUrl())->assertOk();
        config(['novarr.cbz.min_free_mb' => 1_000_000_000_000]);
        $this->getJson($this->cbzUrl('?max_width=600'))->assertStatus(503)->assertJsonPath('code', 'disk_full')->assertHeader('Retry-After');
        $this->get($this->cbzUrl())->assertOk(); // already built
    }

    public function test_the_nightly_backup_leaves_the_cache_out(): void
    {
        $this->assertContains(CbzCache::directory(), config('backup.backup.source.files.exclude'));
    }

    public function test_refusals(): void
    {
        // Nothing downloaded yet.
        $this->getJson("/api/v1/chapters/{$this->pending->id}/cbz")->assertStatus(422)->assertJsonPath('code', 'no_pages');
        // Not a manga, unknown.
        $text = Novel::create(['name' => 'A Text Novel', 'group_id' => 1, 'translator_url' => 'https://novelping.com/novel/a-text-novel']);
        $tc = NovelChapter::create(['novel_id' => $text->id, 'chapter' => 1, 'label' => 'Chapter 1', 'url' => 'https://novelping.com/chapter/a/1']);
        $this->getJson("/api/v1/chapters/{$tc->id}/cbz")->assertNotFound();
        $this->getJson('/api/v1/chapters/999999/cbz')->assertNotFound();
        // Options out of range.
        $this->getJson("/api/v1/chapters/{$this->chapter->id}/cbz?max_width=50")->assertStatus(422);
        // Every page file gone: no empty archive.
        Storage::disk('manga')->deleteDirectory((string) $this->manga->id);
        $this->getJson("/api/v1/chapters/{$this->chapter->id}/cbz")->assertStatus(422)->assertJsonPath('code', 'no_pages');
    }

    public function test_file_name_is_ascii_safe(): void
    {
        $this->manga->forceFill(['name' => 'Ränge / Ō: "x"'])->save();
        $this->assertSame('Range  O x - Chapter 7.cbz', MangaCbzController::fileName($this->chapter->fresh('novel')));
    }
}
