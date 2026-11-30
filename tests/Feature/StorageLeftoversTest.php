<?php

namespace Tests\Feature;

use App\Console\Commands\MeasureStorage;
use App\Novel;
use App\NovelChapter;
use App\Services\StorageCleanup;
use App\Services\StorageUsage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The manga disk on Health → Storage: only series folders and the download
 * scratch are manga (backups, a database directory, the book and audiobook
 * libraries on the same disk are named, not counted), its leftovers are
 * measured, and storage:prune-leftovers (App\Services\StorageCleanup)
 * removes exactly those, with its safety rules.
 */
class StorageLeftoversTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private string $tmp;

    private string $storage;

    private string $manga;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 05:10:00');

        $this->tmp = sys_get_temp_dir() . '/novarr-leftovers-test-' . bin2hex(random_bytes(5));
        $this->storage = $this->tmp . '/storage';
        $this->manga = $this->tmp . '/manga-mount';
        File::makeDirectory($this->storage . '/app/public', 0755, true);
        File::makeDirectory($this->manga, 0755, true);

        $this->app->useStoragePath($this->storage);
        config([
            'filesystems.disks.manga.root' => $this->manga,
            'filesystems.disks.public.root' => $this->storage . '/app/public',
            'filesystems.disks.local.root' => $this->storage . '/app/private',
            'novarr.snapshots.path' => $this->storage . '/app/snapshots',
            'backup.backup.name' => 'Novarr',
            'backup.backup.destination.disks' => ['local'],
            'novarr.storage.low_free_percent' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        // Folders a test made unreadable must be deletable again.
        foreach ([$this->manga, $this->manga . '/mysql'] as $dir) {
            if (is_dir($dir)) {
                @chmod($dir, 0755);
            }
        }
        File::deleteDirectory($this->tmp);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------

    private function putFile(string $path, int $bytes): void
    {
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, str_repeat('x', $bytes));
    }

    private function novel(string $name): Novel
    {
        return Novel::create(['name' => $name, 'author' => 'Author', 'status' => 0, 'group_id' => 2,
            'no_of_chapters' => 0, 'medium' => Novel::MEDIUM_MANGA]);
    }

    private function chapter(Novel $novel, int $n): NovelChapter
    {
        return NovelChapter::create(['novel_id' => $novel->id, 'chapter' => $n, 'book' => 0,
            'label' => "Chapter {$n}", 'url' => "https://example.test/{$novel->id}/{$n}"]);
    }

    /** An id no row has (ids are never assumed: past every existing one). */
    private function freeId(string $table, int $plus = 1000): int
    {
        return (int) DB::table($table)->max('id') + $plus;
    }

    /** Set an entry's mtime $hours before now() (lstat, so a folder's own time). */
    private function age(string $path, float $hours): void
    {
        touch($path, (int) (now()->getTimestamp() - $hours * 3600));
    }

    private function bucket(array $result, string $key): array
    {
        foreach ($result['rows'] as $row) {
            if ($row['scope'] === StorageUsage::SCOPE_BUCKET && $row['key'] === $key) {
                return $row;
            }
        }
        $this->fail("No bucket {$key}");
    }

    /**
     * A manga disk with everything on it; returns the paths by role.
     *
     * @return array<string, string>
     */
    private function disk(): array
    {
        $manga = $this->novel('Kept Manga');
        $kept = $this->chapter($manga, 1);
        $trashedChapter = $this->chapter($manga, 2);
        $trashedChapter->forceFill(['deleted_at' => now()])->saveQuietly();
        $this->putFile("{$this->manga}/{$manga->id}/{$kept->id}/001.jpg", 100);
        $this->putFile("{$this->manga}/{$manga->id}/{$trashedChapter->id}/001.jpg", 200);

        // A chapter folder with no row at all, inside a series in the library.
        $goneChapter = $this->freeId('novel_chapters');
        $this->putFile("{$this->manga}/{$manga->id}/{$goneChapter}/001.jpg", 300);
        $this->putFile("{$this->manga}/{$manga->id}/{$goneChapter}/002.jpg", 300);
        // Not a chapter folder: never a leftover, never removed.
        $this->putFile("{$this->manga}/{$manga->id}/extras/readme.txt", 5);

        // A series in the Trash: its folder is kept.
        $trashed = $this->novel('Trashed Manga');
        $tc = $this->chapter($trashed, 1);
        $this->putFile("{$this->manga}/{$trashed->id}/{$tc->id}/001.jpg", 400);
        $trashed->delete();

        // A series with no row at all.
        $goneSeries = $this->freeId('novels');
        $this->putFile("{$this->manga}/{$goneSeries}/1/001.jpg", 70);
        $this->putFile("{$this->manga}/{$goneSeries}/1/002.jpg", 30);

        // Download scratch: one unfinished two days ago, one still running.
        $this->putFile("{$this->manga}/.tmp/55-abc/page-1.part", 20);
        $this->age("{$this->manga}/.tmp/55-abc", 48);
        $this->putFile("{$this->manga}/.tmp/comic-def/x.jpg", 9);
        $this->age("{$this->manga}/.tmp/comic-def", 1);

        // Not manga, on the same disk.
        $this->putFile("{$this->manga}/backups/novarr/2026-11-20.zip", 5000);
        $this->putFile("{$this->manga}/mysql/ibdata1", 800);
        $this->putFile("{$this->manga}/novarr-books/a.epub", 600);
        $this->putFile("{$this->manga}/stray.txt", 3);

        return [
            'series' => "{$this->manga}/{$manga->id}",
            'kept_chapter' => "{$this->manga}/{$manga->id}/{$kept->id}",
            'trashed_chapter' => "{$this->manga}/{$manga->id}/{$trashedChapter->id}",
            'gone_chapter' => "{$this->manga}/{$manga->id}/{$goneChapter}",
            'extras' => "{$this->manga}/{$manga->id}/extras",
            'trashed_series' => "{$this->manga}/{$trashed->id}",
            'gone_series' => "{$this->manga}/{$goneSeries}",
            'stale_tmp' => "{$this->manga}/.tmp/55-abc",
            'young_tmp' => "{$this->manga}/.tmp/comic-def",
            'backups' => "{$this->manga}/backups",
            'mysql' => "{$this->manga}/mysql",
            'books' => "{$this->manga}/novarr-books",
            'stray' => "{$this->manga}/stray.txt",
        ];
    }

    // ---- measuring --------------------------------------------------------------------------

    public function test_only_series_folders_and_scratch_are_manga_and_other_folders_are_named(): void
    {
        $this->disk();
        // The backups destination is a symlink onto the manga disk (as in production).
        File::ensureDirectoryExists("{$this->storage}/app/private");
        symlink("{$this->manga}/backups/novarr", "{$this->storage}/app/private/Novarr");

        $result = app(StorageUsage::class)->measure();
        $pages = $this->bucket($result, 'manga_pages');

        // 100 + 200 + 600 + 5 (kept series) + 400 (trashed) + 100 (gone) + 29 (.tmp)
        $this->assertSame(1434, $pages['bytes']);
        $this->assertSame(['backups', 'mysql', 'novarr-books', 'stray.txt'], $pages['meta']['others']);
        $this->assertSame(4, $pages['meta']['others_count']);
        $this->assertSame(0, $pages['meta']['errors']);
        // The backups are counted once, in their own bucket, through the symlink.
        $this->assertSame(5000, $this->bucket($result, 'backups')['bytes']);
        $this->assertSame(0, $this->bucket($result, 'other')['bytes']);
    }

    public function test_an_unreadable_foreign_folder_is_not_an_error(): void
    {
        $this->disk();
        chmod("{$this->manga}/mysql", 0000);
        if (is_readable("{$this->manga}/mysql")) {
            $this->markTestSkipped('Running as root: nothing is unreadable.');
        }

        $pages = $this->bucket(app(StorageUsage::class)->measure(), 'manga_pages');

        $this->assertSame(0, $pages['meta']['errors']);
        $this->assertContains('mysql', $pages['meta']['others']);
    }

    public function test_the_three_kinds_of_leftovers_are_measured(): void
    {
        $this->disk();

        $leftovers = $this->bucket(app(StorageUsage::class)->measure(), 'manga_pages')['meta']['leftovers'];

        $this->assertSame(['bytes' => 100, 'files' => 2, 'count' => 1], $leftovers['series'], 'the series with no row; not the trashed one');
        $this->assertSame(['bytes' => 600, 'files' => 2, 'count' => 1], $leftovers['chapters'], 'the chapter with no row; not the trashed one');
        $this->assertSame(['bytes' => 20, 'files' => 1, 'count' => 1], $leftovers['tmp'], 'the scratch older than a day');
        $this->assertSame(['bytes' => 720, 'files' => 5, 'count' => 3], StorageUsage::leftoverTotal(['leftovers' => $leftovers]));
    }

    // ---- the clean-up ---------------------------------------------------------------------------

    public function test_the_clean_up_removes_exactly_the_leftovers_and_measures_again(): void
    {
        $p = $this->disk();
        Log::spy();

        $this->artisan('storage:prune-leftovers')
            ->expectsOutputToContain('Removed 3 leftover folders, 720 B')
            ->assertExitCode(0);

        foreach (['gone_series', 'gone_chapter', 'stale_tmp'] as $gone) {
            $this->assertFileDoesNotExist($p[$gone], $gone);
        }
        foreach (['kept_chapter', 'trashed_chapter', 'extras', 'trashed_series', 'young_tmp', 'backups', 'mysql', 'books', 'stray'] as $kept) {
            $this->assertFileExists($p[$kept], $kept);
        }
        $this->assertDirectoryExists("{$this->manga}/.tmp");
        $this->assertDirectoryExists($this->manga);

        Log::shouldHaveReceived('info')->withArgs(fn($m) => str_contains($m, $p['gone_chapter']) && str_contains($m, '600 bytes'))->once();

        // Measured again: no leftovers left.
        $report = app(StorageUsage::class)->report();
        $pages = collect($report['buckets'])->firstWhere('key', 'manga_pages');
        $this->assertSame(0, StorageUsage::leftoverTotal($pages['meta'])['count']);
    }

    public function test_a_dry_run_lists_and_removes_nothing(): void
    {
        $p = $this->disk();

        $this->artisan('storage:prune-leftovers', ['--dry-run' => true])
            ->expectsOutputToContain('Would remove ' . $p['gone_series'])
            ->expectsOutputToContain('Would remove ' . $p['gone_chapter'])
            ->expectsOutputToContain('Would remove ' . $p['stale_tmp'])
            ->expectsOutputToContain('Would remove 3 leftover folders, 720 B (dry run: nothing removed)')
            ->assertExitCode(0);

        foreach (['gone_series', 'gone_chapter', 'stale_tmp'] as $kept) {
            $this->assertFileExists($p[$kept], $kept);
        }
        $this->assertSame(0, DB::table('storage_usage')->count(), 'a dry run does not measure');
    }

    public function test_every_candidate_is_checked_again_against_the_database_right_before_deleting(): void
    {
        $p = $this->disk();
        $cleanup = app(StorageCleanup::class);
        $scan = $cleanup->candidates();
        $this->assertCount(3, $scan['candidates']);

        // Between the scan and the deletion the series and the chapter get rows
        // (the chapter soft-deleted: still never removed).
        $stale = new class($scan) extends StorageCleanup {
            public function __construct(private array $scan)
            {
                parent::__construct(app(StorageUsage::class));
            }

            public function candidates(): array
            {
                return $this->scan;
            }
        };
        $series = collect($scan['candidates'])->firstWhere('kind', StorageCleanup::KIND_SERIES);
        $chapter = collect($scan['candidates'])->firstWhere('kind', StorageCleanup::KIND_CHAPTER);
        $now = now();
        DB::table('novels')->insert(['id' => $series['id'], 'name' => 'Came back', 'author' => 'Author', 'status' => 0, 'no_of_chapters' => 0, 'group_id' => 2,
            'medium' => Novel::MEDIUM_MANGA, 'deleted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $owner = Novel::withTrashed()->where('name', 'Kept Manga')->sole();
        DB::table('novel_chapters')->insert(['id' => $chapter['id'], 'novel_id' => $owner->id, 'chapter' => 9, 'book' => 0,
            'label' => 'Chapter 9', 'url' => 'https://example.test/9', 'deleted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

        $result = $stale->prune();

        $this->assertFileExists($p['gone_series']);
        $this->assertFileExists($p['gone_chapter']);
        $this->assertFileDoesNotExist($p['stale_tmp']);
        $this->assertSame(['the series is in the library', 'the chapter is in the library'],
            array_column(array_slice($result['skipped'], 0, 2), 'reason'));
    }

    public function test_only_numbered_folders_under_the_root_and_scratch_entries_are_ever_removed(): void
    {
        $p = $this->disk();
        $outside = "{$this->tmp}/elsewhere/123456";
        $this->putFile("{$outside}/keep.jpg", 10);
        $named = "{$this->manga}/backups";
        $young = $p['young_tmp'];

        // Forged candidates, as a stale or wrong measurement could give them.
        $cleanup = new class(app(StorageUsage::class), [
            ['kind' => StorageCleanup::KIND_SERIES, 'path' => $outside, 'id' => 123456, 'bytes' => 10, 'files' => 1],
            ['kind' => StorageCleanup::KIND_SERIES, 'path' => $named, 'id' => 0, 'bytes' => 0, 'files' => 0],
            ['kind' => StorageCleanup::KIND_SERIES, 'path' => $this->manga, 'id' => 0, 'bytes' => 0, 'files' => 0],
            ['kind' => StorageCleanup::KIND_CHAPTER, 'path' => $p['extras'], 'id' => 0, 'bytes' => 0, 'files' => 0],
            ['kind' => StorageCleanup::KIND_TMP, 'path' => $young, 'id' => null, 'bytes' => 9, 'files' => 1],
            ['kind' => StorageCleanup::KIND_TMP, 'path' => $p['mysql'], 'id' => null, 'bytes' => 0, 'files' => 0],
        ]) extends StorageCleanup {
            public function __construct(StorageUsage $usage, private array $forged)
            {
                parent::__construct($usage);
            }

            public function candidates(): array
            {
                return ['status' => self::STATUS_OK, 'root' => config('filesystems.disks.manga.root'), 'candidates' => $this->forged];
            }
        };
        $this->age($p['mysql'], 72);

        $result = $cleanup->prune();

        $this->assertSame([], $result['removed']);
        $this->assertCount(6, $result['skipped']);
        foreach ([$outside, $named, $this->manga, $p['extras'], $young, $p['mysql']] as $path) {
            $this->assertFileExists($path);
        }
        $this->assertStringContainsString('24 hours', $result['skipped'][4]['reason']);
    }

    public function test_symlinks_are_never_followed_or_deleted_through(): void
    {
        $p = $this->disk();
        // A numbered symlink at the top (no series row) pointing at precious files.
        $precious = "{$this->tmp}/precious";
        $this->putFile("{$precious}/a.jpg", 10);
        $linkId = $this->freeId('novels', 5000);
        symlink($precious, "{$this->manga}/{$linkId}");
        // An old scratch symlink, and a symlink inside a leftover folder.
        symlink($precious, "{$this->manga}/.tmp/old-link");
        exec('touch -h -t ' . now()->subDays(3)->format('YmdHi') . ' ' . escapeshellarg("{$this->manga}/.tmp/old-link"));
        symlink($precious, "{$p['gone_series']}/1/inside");

        $this->artisan('storage:prune-leftovers')->assertExitCode(0);

        $this->assertTrue(is_link("{$this->manga}/{$linkId}"));
        $this->assertTrue(is_link("{$this->manga}/.tmp/old-link"));
        $this->assertFileExists("{$precious}/a.jpg");
        $this->assertFileDoesNotExist($p['gone_series']);

        // A symlinked candidate (a forged one) is skipped.
        $forged = new class(app(StorageUsage::class), "{$this->manga}/{$linkId}", $linkId) extends StorageCleanup {
            public function __construct(StorageUsage $usage, private string $path, private int $id)
            {
                parent::__construct($usage);
            }

            public function candidates(): array
            {
                return ['status' => self::STATUS_OK, 'root' => config('filesystems.disks.manga.root'),
                    'candidates' => [['kind' => self::KIND_SERIES, 'path' => $this->path, 'id' => $this->id, 'bytes' => 0, 'files' => 0]]];
            }
        };
        $this->assertSame('a symlink', $forged->prune()['skipped'][0]['reason']);
        $this->assertFileExists("{$precious}/a.jpg");
    }

    public function test_young_scratch_is_never_touched(): void
    {
        $p = $this->disk();
        $this->age($p['stale_tmp'], 23.5);

        $this->artisan('storage:prune-leftovers')->expectsOutputToContain('Removed 2 leftover folders')->assertExitCode(0);

        $this->assertFileExists($p['stale_tmp']);
        $this->assertFileExists($p['young_tmp']);
    }

    public function test_a_missing_or_unreadable_manga_folder_does_nothing_and_says_so(): void
    {
        config(['filesystems.disks.manga.root' => "{$this->tmp}/not-mounted"]);
        $this->artisan('storage:prune-leftovers')->expectsOutputToContain('is not there (not mounted?); nothing done')->assertExitCode(1);
        $this->assertSame(0, DB::table('storage_usage')->count());

        config(['filesystems.disks.manga.root' => $this->manga]);
        $p = $this->disk();
        chmod($this->manga, 0000);
        if (is_readable($this->manga)) {
            $this->markTestSkipped('Running as root: nothing is unreadable.');
        }
        $this->artisan('storage:prune-leftovers')->expectsOutputToContain('cannot be read; nothing done')->assertExitCode(1);
        chmod($this->manga, 0755);
        $this->assertFileExists($p['gone_series']);
    }

    public function test_it_refuses_without_the_database(): void
    {
        $p = $this->disk();
        $default = config('database.default');
        config(['database.connections.broken' => ['driver' => 'sqlite', 'database' => "{$this->tmp}/no/such/dir/db.sqlite", 'prefix' => ''],
            'database.default' => 'broken']);
        DB::purge('broken');

        $this->artisan('storage:prune-leftovers')->expectsOutputToContain('The database cannot be read')->assertExitCode(1);

        config(['database.default' => $default]);
        $this->assertFileExists($p['gone_series']);
        $this->assertFileExists($p['gone_chapter']);
        $this->assertFileExists($p['stale_tmp']);
    }

    public function test_it_never_runs_alongside_a_measurement_or_another_clean_up(): void
    {
        $p = $this->disk();
        $lock = Cache::lock(MeasureStorage::LOCK, 60);
        $this->assertTrue($lock->get());

        $this->artisan('storage:prune-leftovers')->expectsOutputToContain('already running; nothing done')->assertExitCode(0);
        $this->assertFileExists($p['gone_series']);

        $lock->release();
    }

    // ---- the page ---------------------------------------------------------------------------------

    public function test_the_page_shows_the_leftovers_line_and_clean_up_button_only_when_there_are_some(): void
    {
        $this->disk();
        $this->artisan('storage:measure')->assertExitCode(0);

        $this->get(route('health.storage'))->assertOk()
            ->assertSee('720 B in 3 leftover folders (series or chapters no longer in the library, unfinished downloads)')
            ->assertSee('id="pruneLeftovers"', false)
            ->assertSee('Also on this disk, not counted here: backups, mysql, novarr-books, stray.txt')
            ->assertDontSee('in folders of series no longer in the library');

        // Cleaned up through the Commands runner (the button), which measures again.
        $response = $this->postJson(route('commands.execute-async'), ['command' => 'storage_prune']);
        $response->assertOk()->assertJson(['success' => true]);
        $this->getJson(route('commands.status', $response->json('job_id')))
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('result.success', true);

        $this->get(route('health.storage'))->assertOk()
            ->assertDontSee('leftover folder')
            ->assertDontSee('id="pruneLeftovers"', false)
            ->assertSee('Also on this disk, not counted here:');
    }

    public function test_a_reader_cannot_start_the_clean_up(): void
    {
        $p = $this->disk();
        $this->enableSignIn();
        $token = $this->tokenFor($this->makeReader());
        $reader = \App\ApiToken::where('token_hash', hash('sha256', $token))->sole()->user;

        $this->asSignedIn($reader)->postJson(route('commands.execute-async'), ['command' => 'storage_prune'])->assertStatus(403);
        $this->assertFileExists($p['gone_series']);
    }
}
