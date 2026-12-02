<?php

namespace Tests\Feature;

use App\Audiobook;
use App\AudiobookBookmark;
use App\AudiobookUpload;
use App\Audiobooks\AudiobookDuplicates;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookRemoval;
use App\Audiobooks\ListeningTime;
use App\Audiobooks\RemovalRefused;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Novel;
use App\NovelRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Duplicate copies (App\Audiobooks\AudiobookDuplicates) and removing an
 * audiobook (AudiobookRemoval): Manage's Duplicate copies, the audiobook
 * page's "Remove from the library", the route and `audiobooks:duplicates`.
 * The production case: "Starsight" #12 (downloaded) and #13 (the owner's
 * own files), one ASIN, 49 parts each, a second apart in length.
 */
class AudiobookDuplicatesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Bus::fake([\App\Jobs\SearchWanted::class]);
        $this->root = sys_get_temp_dir() . '/novarr-dup-test-' . uniqid();
        config([
            'novarr.downloads.language' => 'en', 'novarr.audiobooks.sources' => '', 'novarr.downloads.auto_search' => false,
            'novarr.audiobooks.path' => $this->root,
        ]);
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    // --- Fixtures ------------------------------------------------------------------------

    private function book(string $name = 'Starsight'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => 'Brandon Sanderson', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name . uniqid('', true)),
        ]);
    }

    /** An audiobook with a folder of $parts files ($bytes each) under the library root. */
    private function audiobook(string $title, array $extra = [], int $parts = 2, int $bytes = 1000): Audiobook
    {
        $a = tap(new Audiobook(), fn(Audiobook $a) => $a->forceFill($extra + [
            'title' => $title, 'author' => 'Brandon Sanderson', 'fingerprint' => sha1($title . uniqid('', true)),
            'status' => Audiobook::STATUS_READY, 'dir' => '', 'duration_ms' => 51_907_390, 'size_bytes' => $parts * $bytes,
            'added_at' => now(), 'source_name' => $title . '.m4b',
        ])->save());
        if (!array_key_exists('dir', $extra)) {
            $a->forceFill(['dir' => (string) $a->id])->save();
            File::ensureDirectoryExists($a->directory());
            for ($i = 0; $i < $parts; $i++) {
                $name = sprintf('part-%03d.m4b', $i + 1);
                file_put_contents($a->directory() . '/' . $name, str_repeat('a', $bytes));
                $a->parts()->create(['idx' => $i, 'path' => $name, 'mime' => 'audio/mp4', 'duration_ms' => 1000, 'size_bytes' => $bytes, 'start_ms' => $i * 1000]);
            }
        }

        return $a->fresh();
    }

    /** The production case: #12 downloaded, #13 the owner's own copy, one ASIN, a second apart. */
    private function starsight(): array
    {
        $book = $this->book();
        $downloaded = $this->audiobook('Starsight', ['novel_id' => $book->id, 'asin' => 'B07VYMVXK6', 'language' => 'en', 'duration_ms' => 51_907_390, 'added_at' => now()->subDays(3)]);
        $own = $this->audiobook('Starsight', ['novel_id' => $book->id, 'asin' => 'B07VYMVXK6', 'language' => 'en', 'duration_ms' => 51_908_258, 'added_at' => now()->setDate(now()->year, 12, 3)]);
        DownloadGrab::create([
            'kind' => 'audiobook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '7', 'title' => 'Brandon Sanderson - Starsight',
            'indexer' => 'NZBgeek', 'size' => 1, 'status' => DownloadGrab::STATUS_IMPORTED,
            'imported_type' => DownloadGrab::IMPORTED_AUDIOBOOK, 'imported_id' => $downloaded->id,
        ]);

        return [$book, $downloaded, $own];
    }

    private function progress(int $userId, int $audiobookId, int $position, ?string $finished = null, string $at = '2026-12-01 10:00:00', string $device = 'Pixel'): void
    {
        DB::table('audiobook_progress')->insert([
            'user_id' => $userId, 'audiobook_id' => $audiobookId, 'position_ms' => $position, 'speed' => 1,
            'finished_at' => $finished, 'device' => $device, 'updated_at' => $at,
        ]);
    }

    private function activity(int $userId, int $audiobookId, string $day, int $hour, int $seconds): void
    {
        DB::table(ListeningTime::TABLE)->insert([
            'user_id' => $userId, 'audiobook_id' => $audiobookId, 'day' => $day, 'hour' => $hour, 'seconds' => $seconds, 'audio_seconds' => $seconds * 2,
        ]);
    }

    private function ids(array $groups): array
    {
        return array_map(fn(array $g) => array_map(fn(Audiobook $a) => $a->id, $g), $groups);
    }

    // --- Finding ---------------------------------------------------------------------------

    public function test_copies_are_grouped_by_asin_or_by_book_and_length_in_one_language(): void
    {
        [$book, $downloaded, $own] = $this->starsight();
        // Same ASIN, no book, the language unknown on one (= the library's).
        $a1 = $this->audiobook('Abhorsen', ['asin' => 'B00ABC', 'language' => null, 'duration_ms' => 1]);
        $a2 = $this->audiobook('Abhorsen (Unabridged)', ['asin' => 'b00abc ', 'language' => 'en', 'duration_ms' => 999_999]);
        // Same book, no ASIN, lengths 0.5% apart.
        $sky = $this->book('Skyward');
        $s1 = $this->audiobook('Skyward', ['novel_id' => $sky->id, 'duration_ms' => 40_000_000]);
        $s2 = $this->audiobook('Skyward', ['novel_id' => $sky->id, 'duration_ms' => 40_200_000]);
        // Not copies: the German edition of Starsight (same ASIN even), the parts of a split
        // book (other lengths), a length unknown, a trashed copy.
        $this->audiobook('Starsight (ungekürzt)', ['novel_id' => $book->id, 'asin' => 'B07VYMVXK6', 'language' => 'de', 'duration_ms' => 51_907_390]);
        $split = $this->book('Words of Radiance');
        $this->audiobook('Words of Radiance (1 of 2)', ['novel_id' => $split->id, 'duration_ms' => 90_000_000]);
        $this->audiobook('Words of Radiance (2 of 2)', ['novel_id' => $split->id, 'duration_ms' => 87_000_000]);
        $this->audiobook('Skyward (sample)', ['novel_id' => $sky->id, 'duration_ms' => 0]);
        $trashed = $this->audiobook('Skyward', ['novel_id' => $sky->id, 'duration_ms' => 40_000_000]);
        $trashed->delete();

        $groups = app(AudiobookDuplicates::class)->groups();
        // By title (the first copy's), copies oldest first.
        $this->assertSame([[$a1->id, $a2->id], [$s1->id, $s2->id], [$downloaded->id, $own->id]], $this->ids($groups));
        $this->assertSame($downloaded->id, app(AudiobookDuplicates::class)->keeperFor($own)->id);
        $this->assertSame($own->id, app(AudiobookDuplicates::class)->keeperFor($downloaded)->id, 'the oldest one removed: the next is kept');
        $this->assertNull(app(AudiobookDuplicates::class)->groupOf($trashed));

        $this->assertTrue(AudiobookDuplicates::sameLength(51_907_390, 51_908_258));
        $this->assertTrue(AudiobookDuplicates::sameLength(100, 101));
        $this->assertFalse(AudiobookDuplicates::sameLength(100, 102));
        $this->assertFalse(AudiobookDuplicates::sameLength(0, 0));

        $details = AudiobookDuplicates::details([$downloaded, $own]);
        $this->assertSame('downloaded', $details[$downloaded->id]['source']);
        $this->assertSame('from the inbox', $details[$own->id]['source']);
    }

    public function test_an_uploaded_copy_says_who_uploaded_it(): void
    {
        [, $downloaded, $own] = $this->starsight();
        $reader = $this->makeReader('sam', 'Sam');
        AudiobookUpload::create(['user_id' => $reader->id, 'status' => AudiobookUpload::STATUS_APPROVED, 'chunk_size' => 1, 'fingerprint' => $own->fingerprint, 'audiobook_id' => $own->id]);
        // "Use the existing one" names an audiobook without being it (other files).
        AudiobookUpload::create(['user_id' => $reader->id, 'status' => AudiobookUpload::STATUS_APPROVED, 'chunk_size' => 1, 'fingerprint' => 'other', 'audiobook_id' => $downloaded->id]);

        $details = AudiobookDuplicates::details([$downloaded, $own]);
        $this->assertSame(['downloaded', 'uploaded by Sam'], [$details[$downloaded->id]['source'], $details[$own->id]['source']]);
    }

    // --- Removing a copy ---------------------------------------------------------------------

    public function test_removing_a_copy_moves_everything_to_the_one_kept(): void
    {
        [$book, $keep, $copy] = $this->starsight();
        Storage::disk('public')->put('abcopy.jpg', 'cover');
        Storage::disk('public')->put('abshared.jpg', 'cover');
        DB::table('audiobooks')->where('id', $copy->id)->update(['cover_path' => 'abcopy.jpg']);
        DB::table('audiobooks')->where('id', $keep->id)->update(['cover_path' => 'abshared.jpg']);
        $copy->refresh();
        $readers = collect(range(1, 4))->map(fn($i) => $this->makeReader("r{$i}", "Reader {$i}"));
        [$r1, $r2, $r3, $r4] = $readers->all();

        // r1: only on the removed copy (moves). r2: further on the removed one and finished there.
        // r3: further on the kept one (stays). r4: only on the kept one (untouched).
        $this->progress($r1->id, $copy->id, 5_000_000);
        $this->progress($r2->id, $keep->id, 1_000_000, null, '2026-12-01 09:00:00', 'Kept phone');
        $this->progress($r2->id, $copy->id, 9_000_000, '2026-12-02 10:00:00', '2026-12-02 10:00:00', 'Copy phone');
        $this->progress($r3->id, $keep->id, 8_000_000, '2026-11-30 10:00:00', '2026-11-30 10:00:00', 'Kept phone');
        $this->progress($r3->id, $copy->id, 2_000_000, null, '2026-12-01 10:00:00', 'Copy phone');
        $this->progress($r4->id, $keep->id, 3_000_000);
        AudiobookBookmark::create(['user_id' => $r1->id, 'audiobook_id' => $copy->id, 'position_ms' => 123, 'note' => 'here']);
        AudiobookBookmark::create(['user_id' => $r2->id, 'audiobook_id' => $keep->id, 'position_ms' => 456]);
        // Listening: an hour both have (summed), one only the copy has (moved).
        $this->activity($r2->id, $keep->id, '2026-12-01', 10, 600);
        $this->activity($r2->id, $copy->id, '2026-12-01', 10, 900);
        $this->activity($r2->id, $copy->id, '2026-12-01', 11, 300);
        $this->activity($r1->id, $copy->id, '2026-12-02', 8, 1200);
        $before = DB::table(ListeningTime::TABLE)->groupBy('user_id')->selectRaw('user_id, SUM(seconds) s, SUM(audio_seconds) a')->get()->keyBy('user_id');
        // A request it fulfilled and an upload that became it point at it.
        $request = NovelRequest::create([
            'user_id' => $r1->id, 'medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'title' => 'Starsight', 'normalized_title' => 'starsight',
            'status' => NovelRequest::STATUS_APPROVED, 'candidates' => [], 'audiobook_id' => $copy->id,
        ]);
        $upload = AudiobookUpload::create(['user_id' => $r1->id, 'status' => AudiobookUpload::STATUS_APPROVED, 'chunk_size' => 1, 'audiobook_id' => $copy->id]);
        $this->assertCount(2, AudiobookLibrary::novelParts()[$book->id], 'warm map');
        $folder = $copy->directory();

        $report = app(AudiobookRemoval::class)->remove($copy, $keep);

        // Progress: per listener the further place, finished when either is.
        $rows = DB::table('audiobook_progress')->get()->groupBy('user_id');
        $this->assertSame(0, DB::table('audiobook_progress')->where('audiobook_id', $copy->id)->count());
        $this->assertSame([[$keep->id, 5_000_000, null]], $rows[$r1->id]->map(fn($r) => [(int) $r->audiobook_id, (int) $r->position_ms, $r->finished_at])->all());
        $r2row = $rows[$r2->id]->sole();
        $this->assertSame([$keep->id, 9_000_000, 'Copy phone'], [(int) $r2row->audiobook_id, (int) $r2row->position_ms, $r2row->device]);
        $this->assertStringStartsWith('2026-12-02 10:00:00', (string) $r2row->finished_at);
        $this->assertStringStartsWith('2026-12-02 10:00:00', (string) $r2row->updated_at);
        $r3row = $rows[$r3->id]->sole();
        $this->assertSame([$keep->id, 8_000_000, 'Kept phone'], [(int) $r3row->audiobook_id, (int) $r3row->position_ms, $r3row->device]);
        $this->assertStringStartsWith('2026-11-30 10:00:00', (string) $r3row->finished_at);
        $this->assertStringStartsWith('2026-12-01 10:00:00', (string) $r3row->updated_at, 'the later write');
        $this->assertSame(3_000_000, (int) $rows[$r4->id]->sole()->position_ms);

        // Bookmarks moved; listening time neither lost nor doubled.
        $this->assertSame([$keep->id, $keep->id], AudiobookBookmark::orderBy('id')->pluck('audiobook_id')->map(fn($v) => (int) $v)->all());
        $this->assertSame(0, DB::table(ListeningTime::TABLE)->where('audiobook_id', $copy->id)->count());
        $after = DB::table(ListeningTime::TABLE)->groupBy('user_id')->selectRaw('user_id, SUM(seconds) s, SUM(audio_seconds) a')->get()->keyBy('user_id');
        $this->assertEquals($before, $after);
        $this->assertSame(1500, (int) DB::table(ListeningTime::TABLE)->where(['user_id' => $r2->id, 'audiobook_id' => $keep->id, 'hour' => 10])->value('seconds'));
        $this->assertSame(3000, (int) DB::table(ListeningTime::TABLE)->where(['user_id' => $r2->id, 'audiobook_id' => $keep->id, 'hour' => 10])->value('audio_seconds'));
        $this->assertSame(3, DB::table(ListeningTime::TABLE)->count());

        // Readers' links: to the copy kept. The download's history: left.
        $this->assertSame($keep->id, $request->fresh()->audiobook_id);
        $this->assertSame($keep->id, $upload->fresh()->audiobook_id);
        $this->assertSame($keep->id, (int) DownloadGrab::sole()->imported_id);

        // Soft-deleted (never forced: parts and chapters stay), files and its own cover gone.
        $this->assertTrue(Audiobook::withTrashed()->find($copy->id)->trashed());
        $this->assertSame(2, DB::table('audiobook_parts')->where('audiobook_id', $copy->id)->count());
        $this->assertDirectoryDoesNotExist($folder);
        $this->assertSame([], glob($this->root . '/' . AudiobookRemoval::STAGING_PREFIX . '*'), 'nothing left aside');
        $this->assertDirectoryExists($keep->directory());
        Storage::disk('public')->assertMissing('abcopy.jpg');
        Storage::disk('public')->assertExists('abshared.jpg');
        $this->assertNull(Audiobook::withTrashed()->find($copy->id)->cover_path);
        // The map follows.
        $this->assertSame([$keep->id], array_column(AudiobookLibrary::novelParts()[$book->id], 'id'));

        $this->assertSame(2000 + strlen('cover'), $report['bytes_freed']);
        $this->assertSame(
            ['listeners_moved' => 3, 'progress_moved' => 1, 'progress_merged' => 2, 'bookmarks_moved' => 1, 'activity_moved' => 2, 'activity_merged' => 1, 'requests_moved' => 1, 'uploads_moved' => 1],
            array_intersect_key($report, array_flip(['listeners_moved', 'progress_moved', 'progress_merged', 'bookmarks_moved', 'activity_moved', 'activity_merged', 'requests_moved', 'uploads_moved'])),
        );
        $this->assertTrue($report['files_deleted']);
        $this->assertNull($report['files_left']);
    }

    public function test_a_cover_another_audiobook_shows_is_kept(): void
    {
        [, $keep, $copy] = $this->starsight();
        Storage::disk('public')->put('abshared.jpg', 'cover');
        DB::table('audiobooks')->whereIn('id', [$keep->id, $copy->id])->update(['cover_path' => 'abshared.jpg']);

        $report = app(AudiobookRemoval::class)->remove($copy->fresh(), $keep);

        $this->assertFalse($report['cover_deleted']);
        Storage::disk('public')->assertExists('abshared.jpg');
        $this->assertSame('abshared.jpg', Audiobook::withTrashed()->find($copy->id)->cover_path);
    }

    public function test_a_copy_kept_that_is_not_in_the_group_is_refused(): void
    {
        [, , $copy] = $this->starsight();
        $other = $this->audiobook('Skyward', ['novel_id' => $this->book('Skyward')->id]);
        $reader = $this->makeReader();
        $this->progress($reader->id, $copy->id, 100);

        foreach ([$other, $copy] as $keep) {
            try {
                app(AudiobookRemoval::class)->remove($copy, $keep);
                $this->fail('refused');
            } catch (RemovalRefused $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertFalse($copy->fresh()->trashed());
        $this->assertDirectoryExists($copy->directory());
        $this->assertSame($copy->id, (int) DB::table('audiobook_progress')->value('audiobook_id'));
    }

    public function test_a_folder_already_gone_is_no_error_and_a_failed_change_puts_the_folder_back(): void
    {
        [, $keep, $copy] = $this->starsight();
        File::deleteDirectory($copy->directory());
        $report = app(AudiobookRemoval::class)->remove($copy, $keep);
        $this->assertTrue($copy->fresh()->trashed());
        $this->assertSame([true, 0], [$report['files_deleted'], $report['bytes_freed']]);

        // The database refuses (a listener's row cannot move): nothing is removed, the folder is back.
        $copy2 = $this->audiobook('Starsight', ['novel_id' => $keep->novel_id, 'asin' => 'B07VYMVXK6', 'language' => 'en']);
        $reader = $this->makeReader();
        $this->progress($reader->id, $copy2->id, 100);
        Audiobook::deleting(function () {
            throw new \RuntimeException('database down');
        });
        try {
            app(AudiobookRemoval::class)->remove($copy2, $keep);
            $this->fail('the error is rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('database down', $e->getMessage());
        }
        $this->assertFalse($copy2->fresh()->trashed());
        $this->assertDirectoryExists($copy2->directory());
        $this->assertSame(2, count(glob($copy2->directory() . '/*.m4b')));
        $this->assertSame($copy2->id, (int) DB::table('audiobook_progress')->where('user_id', $reader->id)->value('audiobook_id'), 'the transaction rolled back');
        $this->assertSame([], glob($this->root . '/' . AudiobookRemoval::STAGING_PREFIX . '*'));
    }

    public function test_a_folder_outside_the_library_is_refused(): void
    {
        $outside = $this->audiobook('Elsewhere', ['dir' => '../escape']);
        $this->expectException(RemovalRefused::class);
        app(AudiobookRemoval::class)->remove($outside);
    }

    // --- Removing from the library (no copy kept) ----------------------------------------------

    public function test_removing_without_a_copy_kept_leaves_the_listeners_history(): void
    {
        $book = $this->book('Skyward');
        $audiobook = $this->audiobook('Skyward', ['novel_id' => $book->id]);
        $reader = $this->makeReader();
        $this->progress($reader->id, $audiobook->id, 100, '2026-12-01 10:00:00');
        $this->activity($reader->id, $audiobook->id, '2026-12-01', 10, 600);
        AudiobookBookmark::create(['user_id' => $reader->id, 'audiobook_id' => $audiobook->id, 'position_ms' => 1]);
        $this->assertNotNull(AudiobookLibrary::novelMap()[$book->id] ?? null);

        $report = app(AudiobookRemoval::class)->remove($audiobook);

        $this->assertNull($report['kept_id']);
        $this->assertTrue($audiobook->fresh()->trashed());
        $this->assertDirectoryDoesNotExist($audiobook->directory());
        $this->assertSame(1, DB::table('audiobook_progress')->where('audiobook_id', $audiobook->id)->count());
        $this->assertSame(1, DB::table(ListeningTime::TABLE)->where('audiobook_id', $audiobook->id)->count());
        $this->assertSame(1, AudiobookBookmark::where('audiobook_id', $audiobook->id)->count());
        // The book simply has none: not wanted again.
        $this->assertArrayNotHasKey($book->id, AudiobookLibrary::novelMap());
        $this->assertSame(0, DownloadWanted::count());
        $this->assertSame('Removed “Skyward” from the library (2 KB freed).', AudiobookRemoval::message($report));
    }

    // --- The web, the API ---------------------------------------------------------------------

    public function test_the_owner_removes_a_copy_from_manage(): void
    {
        [, $keep, $copy] = $this->starsight();
        $reader = $this->makeReader();
        $this->progress($reader->id, $copy->id, 5_000);

        $html = $this->get(route('audiobooks.manage'))->assertOk()->getContent();
        $this->assertStringContainsString('id="duplicates"', $html);
        $this->assertStringContainsString('<span class="req-tab-badge" data-tab-count="inbox" aria-hidden="true">1</span>', $html, 'counted in the Inbox tab');
        $this->assertStringContainsString('data-duplicate-group="' . $keep->id . ',' . $copy->id . '"', $html);
        $this->assertStringContainsString('Added ' . AudiobookRemoval::day($keep->added_at) . ', downloaded', $html);
        $this->assertStringContainsString('Added 3 Dec, from the inbox', $html);
        $this->assertStringContainsString('2 KB · 2 parts · 14 h 25 min', $html);
        $this->assertStringContainsString('1 listener has a place in it', $html);
        $this->assertStringContainsString('action="' . e(route('audiobooks.manage.remove', $copy->id)) . '"', $html);
        $this->assertStringContainsString('data-confirm="Remove this copy of “Starsight” (2 KB)? Its files are deleted and cannot be brought back. Listening positions move to the other copy."', $html);
        // Each copy's form names the other one as kept.
        $this->assertMatchesRegularExpression('/manage\/' . $copy->id . '\/remove".*?name="keep" value="' . $keep->id . '"/s', $html);
        $this->assertMatchesRegularExpression('/manage\/' . $keep->id . '\/remove".*?name="keep" value="' . $copy->id . '"/s', $html);

        $this->post(route('audiobooks.manage.remove', $copy->id), ['keep' => $keep->id])
            ->assertRedirect(route('audiobooks.manage') . '#duplicates')
            ->assertSessionHas('success', 'Removed the copy of “Starsight” added 3 Dec (2 KB freed). 1 listener\'s position moved to the other copy.');
        $this->assertTrue($copy->fresh()->trashed());

        // No group left: no section.
        $this->assertStringNotContainsString('id="duplicates"', $this->get(route('audiobooks.manage'))->getContent());
        // Again: it is gone.
        $this->post(route('audiobooks.manage.remove', $copy->id), ['keep' => $keep->id])->assertSessionHas('error', 'That audiobook is no longer in the library.');
    }

    public function test_the_audiobook_page_offers_remove_or_points_at_the_duplicates(): void
    {
        [, $keep, $copy] = $this->starsight();
        $single = $this->audiobook('Skyward', ['novel_id' => $this->book('Skyward')->id]);

        $page = $this->get(route('audiobooks.show', $copy->id))->assertOk()->getContent();
        $this->assertStringContainsString('id="audiobookDuplicate"', $page);
        $this->assertStringContainsString('This is one of 2 copies of the same audiobook in the library.', $page);
        $this->assertStringContainsString('href="' . route('audiobooks.manage') . '#duplicates"', $page);
        $this->assertStringNotContainsString('id="audiobookRemoveForm"', $page);

        $page = $this->get(route('audiobooks.show', $single->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="audiobookDuplicate"', $page);
        $this->assertStringContainsString('action="' . e(route('audiobooks.manage.remove', $single->id)) . '"', $page);
        $this->assertStringContainsString('data-confirm="Remove “Skyward” from the library? Its files (2 KB) are deleted and cannot be brought back."', $page);

        $this->post(route('audiobooks.manage.remove', $single->id))
            ->assertRedirect(route('audiobooks.index'))
            ->assertSessionHas('success', 'Removed “Skyward” from the library (2 KB freed).');

        // A copy kept that is not one of its copies: refused, nothing removed.
        $this->post(route('audiobooks.manage.remove', $copy->id), ['keep' => $single->id])->assertSessionHas('error');
        $this->assertFalse($copy->fresh()->trashed());
        $this->assertNotNull($keep);
    }

    public function test_a_reader_cannot_remove(): void
    {
        [, $keep, $copy] = $this->starsight();
        $reader = $this->makeReader();
        $this->enableSignIn();
        $this->asSignedIn($reader)->post(route('audiobooks.manage.remove', $copy->id), ['keep' => $keep->id])->assertForbidden();
        $this->assertStringNotContainsString('audiobookRemoveForm', $this->get(route('audiobooks.show', $copy->id))->assertOk()->getContent());
        $this->assertFalse($copy->fresh()->trashed());
    }

    public function test_a_removed_audiobook_is_gone_everywhere_cleanly(): void
    {
        [$book, $keep, $copy] = $this->starsight();
        $token = $this->tokenFor($this->owner());
        app(AudiobookRemoval::class)->remove($copy, $keep);

        $this->asToken($token)->getJson("/api/v1/audiobooks/{$copy->id}")->assertNotFound();
        $this->asToken($token)->getJson("/api/v1/audiobooks/{$copy->id}/parts/0")->assertNotFound();
        $this->asToken($token)->putJson("/api/v1/audiobooks/{$copy->id}/progress", ['position_ms' => 1, 'speed' => 1])->assertNotFound();
        $this->assertSame([$keep->id], array_column($this->asToken($token)->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'), 'id'));
        $novel = collect($this->asToken($token)->getJson('/api/v1/novels?medium=book')->json('novels'))->firstWhere('id', $book->id);
        $this->assertSame([$keep->id], array_column($novel['audiobooks'], 'id'));

        $this->asNobody();
        $this->get(route('audiobooks.show', $copy->id))->assertNotFound();
        $shelf = $this->get(route('audiobooks.index', ['view' => 'table']))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-id="' . $copy->id . '"', $shelf);
        $this->assertStringContainsString('data-id="' . $keep->id . '"', $shelf);

        // Health → Storage: nothing of it is left on disk, so it is not listed (nor its parts "missing").
        $this->assertSame([(string) $keep->id], array_column(app(\App\Services\StorageUsage::class)->audiobookUsage()['rows'], 'key'));
    }

    // --- The command ------------------------------------------------------------------------

    public function test_the_command_lists_and_removes_a_copy(): void
    {
        [, $keep, $copy] = $this->starsight();
        $single = $this->audiobook('Skyward');

        $this->artisan('audiobooks:duplicates')
            ->expectsTable(['Id', 'Title', 'Added', 'Size', 'Source', 'Listeners'], [
                [$keep->id, 'Starsight', $keep->added_at->format('Y-m-d H:i'), '2 KB', 'downloaded (Starsight.m4b)', 0],
                [$copy->id, 'Starsight', $copy->added_at->format('Y-m-d H:i'), '2 KB', 'from the inbox (Starsight.m4b)', 0],
            ])
            ->expectsOutputToContain('1 audiobook is in the library more than once.')
            ->assertSuccessful();

        $this->artisan('audiobooks:duplicates', ['--remove' => $single->id])->expectsOutputToContain('is not a duplicate copy')->assertFailed();
        $this->artisan('audiobooks:duplicates', ['--remove' => 999])->assertFailed();
        $this->artisan('audiobooks:duplicates', ['--remove' => $copy->id])
            ->expectsConfirmation("Remove copy #{$copy->id} “Starsight” (2 KB)? Its files are deleted and cannot be brought back; listening positions move to #{$keep->id}.", 'no')
            ->expectsOutput('Nothing was removed.')
            ->assertSuccessful();
        $this->assertFalse($copy->fresh()->trashed());

        $this->artisan('audiobooks:duplicates', ['--remove' => $copy->id, '--force' => true])
            ->expectsOutputToContain('Removed the copy of “Starsight” added 3 Dec (2 KB freed).')
            ->assertSuccessful();
        $this->assertTrue($copy->fresh()->trashed());
        $this->assertFalse($single->fresh()->trashed());
        $this->artisan('audiobooks:duplicates')->expectsOutput('No audiobook is in the library twice.')->assertSuccessful();
    }
}
