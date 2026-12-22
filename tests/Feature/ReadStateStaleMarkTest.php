<?php

namespace Tests\Feature;

use App\ChapterRead;
use App\Http\Helpers\CacheHelper;
use App\Novel;
use App\NovelChapter;
use App\Services\ReadState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A mark read / unread made offline and delivered late must not undo what
 * the reader did elsewhere in the meantime: per chapter, the newest recorded
 * time wins (App\Services\ReadState::setRead(), markMany(), recordProgress()).
 */
class ReadStateStaleMarkTest extends TestCase
{
    use RefreshDatabase;

    private const MIN = 60_000;

    private const OLD = '2026-11-14 10:00:00';
    private const NEW = '2026-11-14 11:00:00';
    private const NOW = '2026-11-14 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): ReadState
    {
        return app(ReadState::class);
    }

    /** @return NovelChapter[] */
    private function chapters(int $count = 1): array
    {
        $novel = Novel::create(['name' => 'Stale Marks', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => $count]);
        $out = [];
        for ($n = 1; $n <= $count; $n++) {
            $chapter = NovelChapter::create([
                'novel_id' => $novel->id, 'chapter' => $n, 'book' => 0,
                'label' => "Chapter {$n}", 'url' => "https://example.test/{$novel->id}/c-{$n}",
            ]);
            $chapter->forceFill(['status' => 1])->save();
            $out[] = $chapter->fresh();
        }

        return $out;
    }

    /** [read_at, progress, progress_at, manual] as stored. */
    private function stored(NovelChapter $chapter): array
    {
        $row = $this->readStateOf($chapter);

        return [$row?->read_at?->format('Y-m-d H:i:s'), $row?->progress, $row?->progress_at?->format('Y-m-d H:i:s'), $row?->manual];
    }

    public function test_a_stale_unread_mark_leaves_the_newer_position_and_read_mark(): void
    {
        [$chapter] = $this->chapters();
        $this->setReadState($chapter, ['read_at' => self::NEW, 'progress' => 55, 'progress_at' => self::NEW]);
        $before = (array) DB::table('chapter_reads')->where('novel_chapter_id', $chapter->id)->first();

        $row = $this->service()->setRead($chapter, false, Carbon::parse(self::OLD));

        $this->assertSame($before, (array) DB::table('chapter_reads')->where('novel_chapter_id', $chapter->id)->first());
        $this->assertInstanceOf(ChapterRead::class, $row);
        $this->assertSame(55, $row->progress);
        $this->assertTrue($chapter->isRead(), 'the attached state is the stored one');
    }

    public function test_a_stale_read_mark_leaves_the_newer_position(): void
    {
        [$chapter] = $this->chapters();
        $this->setReadState($chapter, ['progress' => 40, 'progress_at' => self::NEW]);

        $row = $this->service()->setRead($chapter, true, Carbon::parse(self::OLD));

        $this->assertSame([null, 40, self::NEW, false], $this->stored($chapter));
        $this->assertNull($row->read_at);
    }

    public function test_a_stale_mark_does_not_clear_the_readers_caches(): void
    {
        [$chapter] = $this->chapters();
        $this->setReadState($chapter, ['progress' => 40, 'progress_at' => self::NEW]);
        $key = CacheHelper::libraryReadingKey($this->owner()->id);
        Cache::put($key, 'kept');

        $this->service()->setRead($chapter, true, Carbon::parse(self::OLD));
        $this->assertSame('kept', Cache::get($key));

        $this->service()->setRead($chapter, true, Carbon::parse(self::NOW));
        $this->assertNull(Cache::get($key));
    }

    public function test_a_mark_of_the_same_second_or_later_applies(): void
    {
        foreach ([self::NEW, '2026-11-14 11:00:00.700', self::NOW] as $at) {
            $recorded = Carbon::parse($at);
            $stamp = $recorded->format('Y-m-d H:i:s');
            [$unread, $read] = $this->chapters(2);
            foreach ([$unread, $read] as $chapter) {
                $this->setReadState($chapter, ['progress' => 40, 'progress_at' => self::NEW]);
            }

            $this->service()->setRead($unread, false, $recorded);
            $this->service()->setRead($read, true, $recorded);

            $this->assertSame([null, null, $stamp, false], $this->stored($unread), $at);
            $this->assertSame([$stamp, 100, $stamp, true], $this->stored($read), $at);
        }
    }

    public function test_fresh_marks_behave_as_before(): void
    {
        [$new, $untimed, $already] = $this->chapters(3);
        $this->setReadState($untimed, ['progress' => 20]);
        $this->setReadState($already, ['read_at' => self::OLD, 'progress' => 30, 'progress_at' => self::OLD]);

        foreach ([$new, $untimed, $already] as $chapter) {
            $this->service()->setRead($chapter, true, Carbon::parse(self::NEW));
        }
        $this->assertSame([self::NEW, 100, self::NEW, true], $this->stored($new), 'no row yet');
        $this->assertSame([self::NEW, 100, self::NEW, true], $this->stored($untimed), 'a row without a time');
        $this->assertSame([self::OLD, 100, self::NEW, false], $this->stored($already), 'read keeps its date and flags');

        $row = $this->service()->setRead($already, false, Carbon::parse(self::NOW));
        $this->assertSame([null, null, self::NOW, false], $this->stored($already));
        $this->assertNull($row->read_at);
    }

    public function test_mark_many_skips_newer_rows_and_counts_only_the_changed_ones(): void
    {
        [$newer, $older, $untouched, $untimed] = $chapters = $this->chapters(4);
        $this->setReadState($newer, ['progress' => 40, 'progress_at' => self::NEW]);
        $this->setReadState($older, ['progress' => 40, 'progress_at' => '2026-11-14 09:00:00']);
        $this->setReadState($untimed, ['progress' => 40]);
        $all = fn() => NovelChapter::whereIn('id', array_map(fn($c) => $c->id, $chapters));

        $this->assertSame(3, $this->service()->markMany($all(), true, Carbon::parse(self::OLD), onlyUnread: true));

        $this->assertSame([null, 40, self::NEW, false], $this->stored($newer));
        foreach ([$older, $untouched, $untimed] as $chapter) {
            $this->assertSame([self::OLD, 100, self::OLD, true], $this->stored($chapter));
        }

        // Unread, recorded between the two: again everything but the newer row.
        $at = '2026-11-14 10:30:00';
        $this->assertSame(3, $this->service()->markMany($all(), false, Carbon::parse($at)));
        $this->assertSame([null, 40, self::NEW, false], $this->stored($newer));
        $this->assertSame([null, null, $at, false], $this->stored($older));

        // A live mark reaches them all.
        $this->assertSame(4, $this->service()->markMany($all(), true, now()));
    }

    public function test_record_progress_reports_a_stale_position_and_still_marks_read(): void
    {
        [$chapter] = $this->chapters();
        $this->setReadState($chapter, ['progress' => 80, 'progress_at' => self::NEW]);

        $this->assertTrue($this->service()->recordProgress($chapter, 20, true, Carbon::parse(self::OLD)));
        $this->assertSame([self::OLD, 80, self::NEW, false], $this->stored($chapter));
        $this->assertTrue($chapter->isRead());

        // The same second is not stale, nor is a repeat of the same write.
        $this->assertFalse($this->service()->recordProgress($chapter, 85, false, Carbon::parse(self::NEW)));
        $this->assertFalse($this->service()->recordProgress($chapter, 85, false, Carbon::parse(self::NEW)));
        $this->assertSame([self::OLD, 85, self::NEW, false], $this->stored($chapter));
    }

    /**
     * Two simultaneous writes: the newer one lands right after the older
     * request has read the row, so only the write itself can notice.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([false], 'no row yet')]
    #[\PHPUnit\Framework\Attributes\TestWith([true], 'an older row')]
    public function test_a_newer_position_written_meanwhile_is_not_overwritten(bool $hasRow): void
    {
        [$chapter] = $this->chapters();
        if ($hasRow) {
            $this->setReadState($chapter, ['progress' => 5, 'progress_at' => '2026-11-14 09:00:00']);
        }
        $raced = false;
        DB::listen(function ($query) use (&$raced, $chapter) {
            if (!$raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'chapter_reads')) {
                $raced = true;
                $this->setReadState($chapter, ['progress' => 70, 'progress_at' => self::NEW]);
            }
        });

        $stale = $this->service()->recordProgress($chapter, 30, true, Carbon::parse(self::OLD));

        $this->assertTrue($raced);
        $this->assertTrue($stale);
        $this->assertSame([self::OLD, 70, self::NEW, false], $this->stored($chapter));
    }

    // ----- Through the endpoints, with the replayed write's `age` -----

    /** The marks a phone replays at 12:00 for something done at 10:00. */
    public static function replays(): array
    {
        $age = ['age' => 120 * self::MIN];

        return [
            'web set unread' => [fn(self $t, NovelChapter $c) => $t->postJson(route('chapters.read', $c->id), ['read' => false] + $age)],
            'api set unread' => [fn(self $t, NovelChapter $c) => $t->postJson(route('api.v1.chapters.read', $c->id), ['read' => false] + $age)],
            'toggle' => [fn(self $t, NovelChapter $c) => $t->postJson(route('chapters.toggle_read', $c->id), $age)],
            'bulk ids' => [fn(self $t, NovelChapter $c) => $t->postJson(route('chapters.bulk_read'), ['ids' => [$c->id], 'read' => false] + $age)],
            'api bulk all' => [fn(self $t, NovelChapter $c) => $t->postJson(route('api.v1.chapters.bulk_read'), ['scope' => 'all', 'novel_id' => $c->novel_id, 'read' => false] + $age)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('replays')]
    public function test_a_replayed_unread_mark_keeps_what_was_read_since(\Closure $replay): void
    {
        [$chapter] = $this->chapters();
        Carbon::setTestNow(self::NEW);
        $this->postJson(route('chapters.progress', $chapter->id), ['progress' => 60, 'read' => true])->assertOk();

        Carbon::setTestNow(self::NOW);
        $replay($this, $chapter)->assertOk()->assertJson(['success' => true]);

        $this->assertSame([self::NEW, 60, self::NEW, false], $this->stored($chapter));
    }

    public function test_a_replayed_mark_to_here_skips_the_chapter_read_since(): void
    {
        [$first, $second] = $this->chapters(2);
        Carbon::setTestNow(self::NEW);
        $this->postJson(route('chapters.progress', $first->id), ['progress' => 60])->assertOk();

        Carbon::setTestNow(self::NOW);
        $this->postJson(route('chapters.read_through', $second->id), ['age' => 120 * self::MIN])
            ->assertOk()->assertJson(['marked' => 1]);

        $this->assertSame([null, 60, self::NEW, false], $this->stored($first));
        $this->assertSame([self::OLD, 100, self::OLD, true], $this->stored($second));
    }

    // ----- The series position a mark records (reading_positions) -----

    private const PHONE = ['X-Novarr-Device' => 'phone-00001', 'X-Novarr-Device-Name' => 'Phone'];

    /** Both position tables' rows for the chapter's series, as stored. */
    private function positions(NovelChapter $chapter): array
    {
        return array_map(
            fn($table) => DB::table($table)->where('novel_id', $chapter->novel_id)->orderBy('id')->get()->map(fn($r) => (array) $r)->all(),
            ['reading_positions', 'reading_device_positions']
        );
    }

    /** route name, does the request say read / unread (the toggle does not) */
    public static function marks(): array
    {
        return [
            'web set' => ['chapters.read', true],
            'api set' => ['api.v1.chapters.read', true],
            'toggle' => ['chapters.toggle_read', false],
        ];
    }

    /**
     * The phone read chapter 2 at 09:00 and marked chapter 1 unread at 10:00,
     * offline; a tablet read chapter 1 at 11:00. The late mark must not say
     * that the phone finished chapter 1.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('marks')]
    public function test_a_stale_unread_mark_records_no_position(string $route, bool $explicit): void
    {
        [$first, $second] = $this->chapters(2);
        Carbon::setTestNow('2026-11-14 09:00:00');
        $this->postJson(route('chapters.progress', $second->id), ['progress' => 10], self::PHONE)->assertOk();
        Carbon::setTestNow(self::NEW);
        $this->postJson(route('chapters.progress', $first->id), ['progress' => 60, 'read' => true], ['X-Novarr-Device' => 'tablet-0001'])->assertOk();
        $before = $this->positions($first);
        $this->assertCount(2, $before[1]);

        Carbon::setTestNow(self::NOW);
        $this->postJson(route($route, $first->id), ($explicit ? ['read' => false] : []) + ['age' => 120 * self::MIN], self::PHONE)
            ->assertOk()->assertJson(['read' => true]);

        $this->assertSame($before, $this->positions($first));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('marks')]
    public function test_a_stale_read_mark_records_no_position(string $route, bool $explicit): void
    {
        [$first, $second] = $this->chapters(2);
        Carbon::setTestNow('2026-11-14 09:00:00');
        $this->postJson(route('chapters.progress', $second->id), ['progress' => 10], self::PHONE)->assertOk();
        Carbon::setTestNow(self::NEW);
        $this->postJson(route('chapters.progress', $first->id), ['progress' => 60], ['X-Novarr-Device' => 'tablet-0001'])->assertOk();
        $before = $this->positions($first);

        Carbon::setTestNow(self::NOW);
        $this->postJson(route($route, $first->id), ($explicit ? ['read' => true] : []) + ['age' => 120 * self::MIN], self::PHONE)
            ->assertOk()->assertJson(['read' => false]);

        $this->assertSame($before, $this->positions($first));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('marks')]
    public function test_a_fresh_read_mark_records_the_position(string $route, bool $explicit): void
    {
        [$chapter] = $this->chapters();

        $this->postJson(route($route, $chapter->id), $explicit ? ['read' => true] : [], self::PHONE)
            ->assertOk()->assertJson(['read' => true]);

        foreach ($this->positions($chapter) as $rows) {
            $this->assertCount(1, $rows);
            $this->assertSame($chapter->id, (int) $rows[0]['novel_chapter_id']);
            $this->assertSame(100, (int) $rows[0]['progress']);
            $this->assertSame('phone-00001', $rows[0]['device_id']);
            $this->assertSame(self::NOW, substr((string) $rows[0]['recorded_at'], 0, 19));
        }
    }
}
