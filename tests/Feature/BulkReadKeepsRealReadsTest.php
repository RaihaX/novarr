<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Mark read up to here" / "Mark all read" (chapters/bulk-read with
 * read=true) only marks chapters that are not read yet. A chapter the reader
 * really read keeps its date, its bulk = 0 and manual flags and the device
 * it was read on, so that day's reading still counts (a bulk row is not
 * activity: App\Services\ReaderStats). This was a broken streak: the bulk
 * mark used to rewrite every selected row as a bulk read dated now.
 */
class BulkReadKeepsRealReadsTest extends TestCase
{
    use RefreshDatabase;

    private const KINDLE = ['X-Novarr-Device' => 'kindle-device-1', 'X-Novarr-Device-Name' => 'Bedroom Kindle'];
    private const PHONE = ['X-Novarr-Device' => 'phone-device-1', 'X-Novarr-Device-Name' => 'Pixel'];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Novel, 1: NovelChapter[]} */
    private function series(int $count = 5): array
    {
        $novel = Novel::create(['name' => 'Streak', 'author' => 'Someone', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 0]);
        $chapters = [];
        for ($n = 1; $n <= $count; $n++) {
            $chapter = NovelChapter::create([
                'novel_id' => $novel->id, 'chapter' => $n, 'book' => 0,
                'label' => "Chapter {$n}", 'url' => "https://example.test/{$novel->id}/c-{$n}",
            ]);
            $chapter->forceFill(['status' => 1])->save();
            $chapters[] = $chapter;
        }

        return [$novel, $chapters];
    }

    /** A real read on the Kindle: the app's finished position with its read flag. */
    private function readOnKindle(NovelChapter $chapter): void
    {
        $this->postJson(route('api.v1.chapters.progress', $chapter->id), ['progress' => 100, 'read' => true], self::KINDLE)
            ->assertOk();
    }

    public static function scopes(): array
    {
        return [
            'up to here' => ['up_to'],
            'all' => ['all'],
            'selected ids' => ['ids'],
        ];
    }

    #[DataProvider('scopes')]
    public function test_a_bulk_mark_keeps_a_real_read_and_marks_the_rest(string $scope): void
    {
        [$novel, $chapters] = $this->series();
        [$c1, $c2, $c3, $c4] = $chapters;

        Carbon::setTestNow('2026-12-04 21:30:00');
        $this->readOnKindle($c3);
        $real = $this->readStateOf($c3);
        $this->assertFalse((bool) $real->bulk);
        $this->assertSame('Bedroom Kindle', $real->device);

        // Later, on the phone: "Mark read up to here" on chapter 4 / "Mark all
        // read" / a selection that includes the read chapter.
        Carbon::setTestNow('2026-12-04 22:00:00');
        $body = match ($scope) {
            'up_to' => ['scope' => 'up_to', 'anchor_id' => $c4->id],
            'all' => ['scope' => 'all', 'novel_id' => $novel->id],
            'ids' => ['scope' => 'ids', 'ids' => [$c1->id, $c2->id, $c3->id, $c4->id]],
        };
        $this->postJson(route('api.v1.chapters.bulk_read'), $body + ['read' => true], self::PHONE)
            ->assertOk()
            ->assertJsonPath('count', $scope === 'all' ? 4 : 3);

        $kept = $this->readStateOf($c3);
        $this->assertSame('2026-12-04 21:30:00', $kept->read_at->format('Y-m-d H:i:s'));
        $this->assertFalse((bool) $kept->bulk);
        $this->assertSame((bool) $real->manual, (bool) $kept->manual);
        $this->assertSame('Bedroom Kindle', $kept->device);

        foreach ([$c1, $c2, $c4] as $chapter) {
            $row = $this->readStateOf($chapter);
            $this->assertSame('2026-12-04 22:00:00', $row->read_at->format('Y-m-d H:i:s'));
            $this->assertTrue((bool) $row->bulk);
            $this->assertTrue((bool) $row->manual);
            $this->assertSame('Pixel', $row->device);
        }

        // The day's real read still counts as reading activity.
        $this->get(route('stats.index'))
            ->assertOk()
            ->assertViewHas('s', fn($s) => $s['headline']['chapters_read'] === ($scope === 'all' ? 5 : 4)
                && $s['headline']['chapters_today'] === 1
                && $s['headline']['current_streak'] === 1);
    }

    public function test_marking_unread_in_bulk_still_clears_real_reads(): void
    {
        [$novel, $chapters] = $this->series(3);
        $this->readOnKindle($chapters[1]);

        $this->postJson(route('chapters.bulk_read'), ['scope' => 'all', 'novel_id' => $novel->id, 'read' => false])
            ->assertOk();

        foreach ($chapters as $chapter) {
            $this->assertNull($this->readAtOf($chapter));
        }
        $this->assertNull($this->readStateOf($chapters[1])->device);
    }
}
