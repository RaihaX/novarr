<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A read is dated when it happened, not when it was delivered: a mark
 * replayed from an offline queue carries `age` (ms since it was made) and
 * read_at is now - age (capped at 30 days, never in the future), as
 * progress_at already was. A chapter read at 11 pm offline and delivered
 * after midnight counts on the day it was read. An already read chapter
 * keeps its date.
 */
class ReadDatedWhenRecordedTest extends TestCase
{
    use RefreshDatabase;

    private const MIN = 60_000;
    private const DAY = 24 * 60 * self::MIN;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return NovelChapter[] */
    private function chapters(int $count = 3): array
    {
        $novel = Novel::create(['name' => 'Offline', 'author' => 'Someone', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 0]);
        $out = [];
        for ($n = 1; $n <= $count; $n++) {
            $chapter = NovelChapter::create([
                'novel_id' => $novel->id, 'chapter' => $n, 'book' => 0,
                'label' => "Chapter {$n}", 'url' => "https://example.test/{$novel->id}/c-{$n}",
            ]);
            $chapter->forceFill(['status' => 1])->save();
            $out[] = $chapter;
        }

        return $out;
    }

    private function readAt(NovelChapter $chapter): ?string
    {
        return $this->readAtOf($chapter)?->format('Y-m-d H:i:s');
    }

    /** The three ways a read arrives, each with an optional age. */
    public static function writes(): array
    {
        return [
            'progress read' => [fn(self $t, NovelChapter $c, array $age) => $t->postJson(route('chapters.progress', $c->id), ['read' => true] + $age)],
            'progress finished' => [fn(self $t, NovelChapter $c, array $age) => $t->postJson(route('api.v1.chapters.progress', $c->id), ['progress' => 100] + $age)],
            'set read' => [fn(self $t, NovelChapter $c, array $age) => $t->postJson(route('api.v1.chapters.read', $c->id), ['read' => true] + $age)],
            'bulk read' => [fn(self $t, NovelChapter $c, array $age) => $t->postJson(route('chapters.bulk_read'), ['ids' => [$c->id], 'read' => true] + $age)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writes')]
    public function test_a_replayed_read_is_dated_now_minus_its_age(\Closure $write): void
    {
        [$late, $live, $ancient] = $this->chapters();
        // Read at 23:00 offline, delivered at 00:40 the next day.
        Carbon::setTestNow('2026-12-05 00:40:00');

        $write($this, $late, ['age' => 100 * self::MIN])->assertOk();
        $this->assertSame('2026-12-04 23:00:00', $this->readAt($late));

        // No age: a live write, now.
        $write($this, $live, [])->assertOk();
        $this->assertSame('2026-12-05 00:40:00', $this->readAt($live));

        // Older than the queue's 30-day lifetime: capped.
        $write($this, $ancient, ['age' => 45 * self::DAY])->assertOk();
        $this->assertSame('2026-11-05 00:40:00', $this->readAt($ancient));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writes')]
    public function test_an_already_read_chapter_keeps_its_date(\Closure $write): void
    {
        [$chapter] = $this->chapters(1);
        Carbon::setTestNow('2026-12-05 12:00:00');
        $this->markRead($chapter, null, Carbon::parse('2026-12-03 08:00:00'));

        $write($this, $chapter, ['age' => 10 * self::MIN])->assertOk();
        $this->assertSame('2026-12-03 08:00:00', $this->readAt($chapter));

        $write($this, $chapter, [])->assertOk();
        $this->assertSame('2026-12-03 08:00:00', $this->readAt($chapter));
    }

    public function test_the_late_read_counts_on_the_day_it_happened(): void
    {
        [$chapter] = $this->chapters(1);
        Carbon::setTestNow('2026-12-05 00:40:00');

        $this->postJson(route('chapters.progress', $chapter->id), ['read' => true, 'age' => 100 * self::MIN])->assertOk();

        // Read yesterday: the streak still stands (it runs to yesterday),
        // but nothing was read today.
        $this->get(route('stats.index'))
            ->assertOk()
            ->assertViewHas('s', fn($s) => $s['headline']['chapters_today'] === 0
                && $s['headline']['current_streak'] === 1);
    }
}
