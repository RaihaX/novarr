<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Bookmark;
use App\ChapterPage;
use App\ChapterText;
use App\Console\Commands\ChapterScraper;
use App\File as CoverFile;
use App\Jobs\PurgeDeletedSeries;
use App\Novel;
use App\NovelChapter;
use App\Services\SeriesTrash;
use App\Support\PublicAddress;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * System → Trash (App\Services\SeriesTrash): deleted series listed, restored
 * with the chapters deleted with them, removed for good with their rows and
 * files; `novel:purge-deleted` and its schedule, off by default.
 */
class TrashTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-31 12:00:00');
        $this->storage = sys_get_temp_dir() . '/novarr-trash-test-' . bin2hex(random_bytes(5));
        File::makeDirectory($this->storage . '/app/ePub', 0755, true);
        $this->app->useStoragePath($this->storage);
        Storage::fake('manga');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------

    private function series(string $name, int $chapters = 3, array $attributes = []): Novel
    {
        $novel = Novel::create($attributes + ['name' => $name, 'author' => 'Author', 'status' => 0, 'group_id' => 2,
            'no_of_chapters' => $chapters, 'medium' => Novel::MEDIUM_NOVEL,
            'translator_url' => 'https://example.test/' . \Illuminate\Support\Str::slug($name)]);
        for ($n = 1; $n <= $chapters; $n++) {
            $chapter = NovelChapter::create(['novel_id' => $novel->id, 'chapter' => $n, 'book' => 0, 'label' => "Chapter {$n}",
                'url' => "https://example.test/{$novel->id}/{$n}", 'status' => 1]);
            ChapterText::create(['novel_chapter_id' => $chapter->id, 'content' => "<p>Text {$n}</p>"]);
        }

        return $novel;
    }

    /** Deleted the way the owner deletes it. */
    private function trashed(string $name, int $chapters = 3, array $attributes = []): Novel
    {
        $novel = $this->series($name, $chapters, $attributes);
        $this->deleteJson(route('novels.destroy', $novel->id))->assertOk();

        return $novel;
    }

    private function live(Novel $novel): int
    {
        return NovelChapter::where('novel_id', $novel->id)->count();
    }

    // ---- access -------------------------------------------------------------------------

    public function test_a_reader_and_the_public_address_are_refused(): void
    {
        $novel = $this->trashed('Gone');
        $this->enableSignIn();
        $this->asSignedIn($this->makeReader());
        $this->get(route('trash.index'))->assertStatus(403);
        $this->post(route('trash.restore', $novel->id))->assertStatus(403);
        $this->delete(route('trash.destroy', $novel->id))->assertStatus(403);
        $this->assertSoftDeleted($novel);

        // The owner, on the public address (as cloudflared forwards it).
        config(['novarr.public_hosts' => ['read.example.com'], 'novarr.public_url' => null]);
        $tunnel = fn($t) => $t->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '203.0.113.7']);
        $this->asSignedIn($this->owner(), 'http://read.example.com', $tunnel);
        foreach (['GET' => '/trash', 'POST' => "/trash/{$novel->id}/restore", 'DELETE' => "/trash/{$novel->id}"] as $method => $path) {
            $this->json($method, 'http://read.example.com' . $path)->assertStatus(403)
                ->assertExactJson(['message' => PublicAddress::ADMIN_MESSAGE, 'code' => 'forbidden']);
        }
        $this->assertSoftDeleted($novel);
    }

    // ---- the list -----------------------------------------------------------------------

    public function test_the_page_lists_deleted_series_only(): void
    {
        $this->get(route('trash.index'))->assertOk()->assertSee('The Trash is empty');

        $kept = $this->series('Still Here');
        $gone = $this->trashed('Thrown Away', 4);
        DB::table('storage_usage')->insert(['scope' => 'series', 'key' => (string) $gone->id, 'novel_id' => $gone->id,
            'medium' => 'novel', 'bytes' => 3 * 1048576, 'files' => 0, 'chapters' => 4, 'meta' => '{}', 'measured_at' => now()]);

        $this->get(route('trash.index'))->assertOk()
            ->assertSee('Thrown Away')->assertDontSee('Still Here')
            ->assertSee('data-trash="' . $gone->id . '"', false)
            ->assertDontSee('data-trash="' . $kept->id . '"', false)
            ->assertSee('data-label="Chapters">4<', false)
            ->assertSee('data-label="Size">' . \App\Support\Bytes::human(3 * 1048576) . '<', false)
            ->assertSee('This cannot be undone.')
            ->assertSee('They stay here until you delete them permanently.');
        $this->get(route('health.storage'))->assertOk()->assertSee('id="trashLink"', false);
    }

    // ---- restore ------------------------------------------------------------------------

    public function test_restore_brings_back_the_series_with_the_chapters_deleted_with_it(): void
    {
        $novel = $this->series('Come Back', 4);
        // A duplicate chapter removed on its own, long before.
        $duplicate = NovelChapter::where('novel_id', $novel->id)->where('chapter', 2)->first();
        $duplicate->delete();
        Carbon::setTestNow(now()->addDay());
        $this->deleteJson(route('novels.destroy', $novel->id))->assertOk();
        $this->assertSame(0, $this->live($novel));
        Carbon::setTestNow(now()->addDays(3));

        $this->get(route('trash.index'))->assertSee('data-label="Chapters">3<', false);
        $this->post(route('trash.restore', $novel->id))->assertRedirect(route('trash.index'))->assertSessionHas('success');

        $this->assertNotSoftDeleted($novel);
        $this->assertSame(3, $this->live($novel));
        $this->assertSoftDeleted($duplicate);
        $this->assertSame(4, ChapterText::count());
        $this->get(route('novels.index', ['medium' => 'novel']))->assertOk()->assertSee('Come Back');
        $this->get(route('novels.show', $novel->id))->assertOk();
        $this->get(route('trash.index'))->assertSee('The Trash is empty');
        // Again (a second tab): nothing there.
        $this->post(route('trash.restore', $novel->id))->assertRedirect()->assertSessionHas('error');
    }

    public function test_a_series_without_chapters_left_does_not_get_an_old_duplicate_back(): void
    {
        $novel = $this->series('Empty', 1);
        NovelChapter::where('novel_id', $novel->id)->delete();
        Carbon::setTestNow(now()->addDay());
        $this->deleteJson(route('novels.destroy', $novel->id))->assertOk();

        $this->post(route('trash.restore', $novel->id))->assertSessionHas('success');
        $this->assertNotSoftDeleted($novel);
        $this->assertSame(0, $this->live($novel));
    }

    public function test_a_bulk_delete_is_restored_one_series_at_a_time(): void
    {
        $a = $this->series('Bulk A', 2);
        $b = $this->series('Bulk B', 5);
        $this->postJson(route('novels.bulk'), ['action' => 'delete', 'ids' => [$a->id, $b->id]])->assertOk();

        $this->post(route('trash.restore', $b->id))->assertSessionHas('success');
        $this->assertSame(5, $this->live($b));
        $this->assertSame(0, $this->live($a));
        $this->assertSoftDeleted($a);
    }

    public function test_restore_is_refused_when_the_same_source_was_added_again(): void
    {
        $old = $this->trashed('Twice', 2);
        $new = $this->series('Twice Again', 1, ['translator_url' => $old->translator_url]);

        $this->post(route('trash.restore', $old->id))->assertRedirect()
            ->assertSessionHas('error', fn($m) => str_contains($m, 'was not restored') && str_contains($m, 'Twice Again'));
        $this->assertSoftDeleted($old);
        $this->assertSame(0, $this->live($old));

        // The same page, written differently.
        $new->forceFill(['translator_url' => $old->translator_url . '/'])->save();
        $this->post(route('trash.restore', $old->id))->assertSessionHas('error');
        $this->assertSoftDeleted($old);

        // Only the title is the same: allowed, and said.
        $new->forceFill(['name' => 'Twice', 'translator_url' => 'https://elsewhere.test/twice'])->save();
        $this->post(route('trash.restore', $old->id))->assertSessionHas('success', fn($m) => str_contains($m, 'another series with that title'));
        $this->assertNotSoftDeleted($old);
    }

    // ---- delete permanently -------------------------------------------------------------

    public function test_delete_permanently_removes_rows_and_files_and_nothing_else(): void
    {
        $manga = $this->series('Pages', 2, ['medium' => Novel::MEDIUM_MANGA]);
        $other = $this->series('Pages', 2, ['translator_url' => 'https://example.test/other']);
        $chapters = NovelChapter::where('novel_id', $manga->id)->get();
        foreach ($chapters as $chapter) {
            $path = "{$manga->id}/{$chapter->id}/001.jpg";
            Storage::disk('manga')->put($path, 'x');
            ChapterPage::forceCreate(['novel_chapter_id' => $chapter->id, 'page' => 1, 'path' => $path, 'mime' => 'image/jpeg', 'width' => 1, 'height' => 1, 'bytes' => 1]);
        }
        foreach ([[$manga, 'mine'], [$manga, 'shared'], [$other, 'shared'], [$other, 'theirs']] as [$novel, $name]) {
            Storage::disk('public')->put("{$name}.jpg", 'x');
            Storage::disk('public')->put("covers/sm/{$name}.jpg", 'x');
            $novel->file()->save(new CoverFile(['file_name' => $name, 'file_path' => "public/{$name}.jpg"]));
        }
        foreach ([$manga, $other] as $novel) {
            $chapter = NovelChapter::where('novel_id', $novel->id)->first();
            Bookmark::create(['user_id' => $this->owner()->id, 'novel_id' => $novel->id, 'novel_chapter_id' => $chapter->id, 'excerpt' => 'x']);
        }
        $audiobook = Audiobook::create(['title' => 'Tape', 'novel_id' => $manga->id, 'status' => Audiobook::STATUS_UNMATCHED, 'dir' => 'x', 'fingerprint' => 'fp']);
        // Both series have the same name and author: one ePub file name, the other's too.
        $epub = \App\Console\Commands\GenerateePub::epubPath($manga);
        file_put_contents($epub, 'epub');
        $this->deleteJson(route('novels.destroy', $manga->id))->assertOk();
        $this->assertTrue(Storage::disk('manga')->exists((string) $manga->id));

        $this->delete(route('trash.destroy', $manga->id))->assertRedirect(route('trash.index'))->assertSessionHas('success');

        $this->assertDatabaseMissing('novels', ['id' => $manga->id]);
        $this->assertDatabaseMissing('novel_chapters', ['novel_id' => $manga->id]);
        $this->assertSame(0, ChapterText::whereIn('novel_chapter_id', $chapters->pluck('id'))->count());
        $this->assertSame(0, ChapterPage::count());
        $this->assertFalse(Storage::disk('manga')->exists((string) $manga->id));
        $this->assertSame(0, Bookmark::where('novel_id', $manga->id)->count());
        Storage::disk('public')->assertMissing(['mine.jpg', 'covers/sm/mine.jpg']);
        $this->assertNull($audiobook->fresh()->novel_id);

        Storage::disk('public')->assertExists(['shared.jpg', 'covers/sm/shared.jpg', 'theirs.jpg']);
        $this->assertFileExists($epub);
        $this->assertSame(2, $this->live($other));
        $this->assertSame(2, ChapterText::count());
        $this->assertSame(1, Bookmark::count());

        // The last series of that name takes the ePub with it.
        $this->deleteJson(route('novels.destroy', $other->id))->assertOk();
        $this->delete(route('trash.destroy', $other->id))->assertSessionHas('success');
        $this->assertFileDoesNotExist($epub);
    }

    public function test_more_chapters_than_one_chunk_are_all_removed(): void
    {
        $novel = $this->series('Long', 0);
        $rows = array_map(fn($n) => ['novel_id' => $novel->id, 'chapter' => $n, 'label' => "Chapter {$n}", 'url' => "u{$n}"], range(1, SeriesTrash::CHUNK + 3));
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('novel_chapters')->insert($chunk);
        }
        $this->deleteJson(route('novels.destroy', $novel->id))->assertOk();
        $this->delete(route('trash.destroy', $novel->id))->assertSessionHas('success');
        $this->assertSame(0, DB::table('novel_chapters')->count());
    }

    public function test_a_series_in_the_library_is_never_removed(): void
    {
        $novel = $this->series('Kept');
        $this->delete(route('trash.destroy', $novel->id))->assertRedirect()->assertSessionHas('error');
        $novel->forceFill(['purge_requested_at' => now()])->save();
        (new PurgeDeletedSeries((int) $novel->id))->handle(app(SeriesTrash::class));
        $this->assertNotSoftDeleted($novel);
        $this->assertSame(3, $this->live($novel));
    }

    public function test_while_being_removed_it_cannot_be_restored_and_a_failed_removal_can_be_retried(): void
    {
        Queue::fake();
        $novel = $this->trashed('Leaving');
        $this->delete(route('trash.destroy', $novel->id))->assertSessionHas('success');
        Queue::assertPushedOn('commands', PurgeDeletedSeries::class, fn($job) => $job->novelId === (int) $novel->id);

        $this->get(route('trash.index'))->assertSee('Being removed')
            ->assertDontSee(route('trash.restore', $novel->id), false)
            ->assertDontSee('data-confirm-title="Delete permanently?"', false);
        $this->post(route('trash.restore', $novel->id))->assertSessionHas('error');
        $this->delete(route('trash.destroy', $novel->id))->assertSessionHas('info');
        Queue::assertPushed(PurgeDeletedSeries::class, 1);
        $this->assertSoftDeleted($novel);

        (new PurgeDeletedSeries((int) $novel->id))->failed(new \RuntimeException('boom'));
        $this->get(route('trash.index'))->assertSee('Not fully removed')->assertSee('Try again')
            ->assertDontSee(route('trash.restore', $novel->id), false);
        $this->delete(route('trash.destroy', $novel->id))->assertSessionHas('success');
        Queue::assertPushed(PurgeDeletedSeries::class, 2);
    }

    // ---- novel:purge-deleted ------------------------------------------------------------

    public function test_the_purge_command_does_nothing_by_default(): void
    {
        $this->assertSame(0, config('novarr.trash_purge_days'));
        $novel = $this->trashed('Ancient');
        Carbon::setTestNow(now()->addYears(5));

        $this->artisan('novel:purge-deleted')->expectsOutputToContain('nothing done')->assertExitCode(0);
        $this->artisan('novel:purge-deleted', ['--days' => '0'])->expectsOutputToContain('nothing done')->assertExitCode(0);
        $this->artisan('novel:purge-deleted', ['--days' => '-1'])->assertExitCode(1);
        $this->artisan('novel:purge-deleted', ['--days' => 'soon'])->assertExitCode(1);
        $this->assertSoftDeleted($novel);
    }

    public function test_the_purge_command_removes_only_older_ones(): void
    {
        $old = $this->trashed('Old');
        $busy = $this->trashed('Busy');
        $live = $this->series('Live');
        Carbon::setTestNow(now()->addDays(25));
        $recent = $this->trashed('Recent');
        Carbon::setTestNow(now()->addDays(6));

        $this->artisan('novel:purge-deleted', ['--days' => '30', '--dry-run' => true])
            ->expectsOutputToContain('Would remove 2 deleted series')->assertExitCode(0);
        $this->assertSoftDeleted($old);
        $this->assertNull($old->fresh()->purge_requested_at);

        // One is still being downloaded: left for the next run, and reported.
        $lock = ChapterScraper::novelLock((int) $busy->id);
        $this->assertTrue($lock->get());
        config(['novarr.trash_purge_days' => 30]);
        $this->artisan('novel:purge-deleted')->expectsOutputToContain('still being downloaded')->assertExitCode(1);
        $this->assertDatabaseMissing('novels', ['id' => $old->id]);
        $this->assertDatabaseMissing('novel_chapters', ['novel_id' => $old->id]);
        $this->assertSoftDeleted($busy);
        $this->assertSoftDeleted($recent);
        $this->assertSame(3, $this->live($live));

        $lock->release();
        $this->artisan('novel:purge-deleted')->assertExitCode(0);
        $this->assertDatabaseMissing('novels', ['id' => $busy->id]);
        $this->assertSoftDeleted($recent);
    }

    public function test_the_daily_purge_is_scheduled_only_with_the_setting(): void
    {
        $this->app->make(Kernel::class)->all();
        $event = collect($this->app->make(Schedule::class)->events())->first(fn($e) => $e->description === 'purge_deleted_series');
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertFalse($event->filtersPass($this->app));
        config(['novarr.trash_purge_days' => 30]);
        $this->assertTrue($event->filtersPass($this->app));
    }
}
