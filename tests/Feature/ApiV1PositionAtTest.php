<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\ReadingPosition;
use App\Services\ReadingLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `position_at` on the API's novel summaries: when the reader's place in the
 * series last moved, on any device (reading_positions.recorded_at).
 */
class ApiV1PositionAtTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\UsesAccounts;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Novel, 1: NovelChapter[]} */
    private function series(string $name = 'Position Novel'): array
    {
        [$novel, $chapters] = $this->novelWithChapters($name, 3);

        return [$novel, collect($chapters)->values()->all()];
    }

    private function listed(int $novelId): array
    {
        $novel = collect($this->getJson('/api/v1/novels')->assertOk()->json('novels'))->firstWhere('id', $novelId);
        $this->assertNotNull($novel);

        return $novel;
    }

    public function test_it_is_present_and_null_without_a_position(): void
    {
        [$novel] = $this->series();

        $listed = $this->listed($novel->id);
        $this->assertArrayHasKey('position_at', $listed);
        $this->assertNull($listed['position_at']);

        $shown = $this->getJson("/api/v1/novels/{$novel->id}")->assertOk()->json('novel');
        $this->assertArrayHasKey('position_at', $shown);
        $this->assertNull($shown['position_at']);
    }

    public function test_it_is_the_time_the_position_was_recorded_everywhere_a_summary_is_served(): void
    {
        [$novel, $chapters] = $this->series();
        ReadingLists::setFavourite($this->owner()->id, $novel->id, true);

        Carbon::setTestNow('2026-12-23 08:00:00');
        $this->postJson("/api/v1/chapters/{$chapters[1]->id}/progress", ['progress' => 40])->assertOk();
        Carbon::setTestNow('2026-12-23 09:30:00');

        $expected = Carbon::parse('2026-12-23 08:00:00', config('app.timezone'))->utc()->format('Y-m-d\TH:i:s\Z');
        $listed = $this->listed($novel->id);
        $this->assertSame($expected, $listed['position_at']);
        $this->assertNull($listed['last_read_at'], 'no chapter was marked read');

        $this->getJson("/api/v1/novels/{$novel->id}")->assertJsonPath('novel.position_at', $expected);
        $this->getJson('/api/v1/home')->assertJsonPath('continue.0.novel.position_at', $expected);
        $this->getJson('/api/v1/favourites')->assertJsonPath('items.0.novel.position_at', $expected);
    }

    public function test_a_look_up_does_not_move_it(): void
    {
        [$novel, $chapters] = $this->series();

        Carbon::setTestNow('2026-12-23 08:00:00');
        $this->postJson("/api/v1/chapters/{$chapters[2]->id}/progress", ['progress' => 40])->assertOk();
        $before = $this->listed($novel->id)['position_at'];
        $this->assertNotNull($before);

        Carbon::setTestNow('2026-12-23 10:00:00');
        $this->postJson("/api/v1/chapters/{$chapters[0]->id}/progress", ['progress' => 100, 'read' => true, 'lookup' => true])->assertOk();

        $this->assertSame($before, $this->listed($novel->id)['position_at']);
    }

    public function test_another_readers_position_is_not_shown(): void
    {
        [$novel, $chapters] = $this->series();
        $owner = $this->enableSignIn();
        $sam = $this->makeReader();

        $this->asToken($this->tokenFor($owner));
        $this->postJson("/api/v1/chapters/{$chapters[1]->id}/progress", ['progress' => 40])->assertOk();
        $this->assertNotNull($this->listed($novel->id)['position_at']);

        $this->asToken($this->tokenFor($sam));
        $this->assertNull($this->listed($novel->id)['position_at']);
        $this->getJson("/api/v1/novels/{$novel->id}")->assertOk()->assertJsonPath('novel.position_at', null);
    }

    public function test_the_lists_read_every_position_in_one_statement(): void
    {
        $add = function (int $novels): void {
            for ($i = 0; $i < $novels; $i++) {
                [$novel, $chapters] = $this->series('Bulk ' . uniqid());
                ReadingLists::setFavourite($this->owner()->id, $novel->id, true);
                $this->postJson("/api/v1/chapters/{$chapters[0]->id}/progress", ['progress' => 40])->assertOk();
            }
        };
        $positionReads = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return count(array_filter($log, fn($q) => preg_match('/from [`"]reading_positions[`"]/', $q['query']) === 1));
        };

        foreach ([2, 5] as $more) {
            $add($more);
            foreach (['/api/v1/novels', '/api/v1/home', '/api/v1/favourites'] as $url) {
                $this->assertSame(1, $positionReads($url), $url);
            }
        }
        $this->assertSame(7, ReadingPosition::count());
    }
}
