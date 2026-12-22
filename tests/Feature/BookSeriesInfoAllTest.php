<?php

namespace Tests\Feature;

use App\BookSeriesInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** `books:series-info --all`: every series, also those asked in the last 30 days. */
class BookSeriesInfoAllTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['novarr.books.hardcover_token' => 'test-token']);
        Http::preventStrayRequests();
        foreach (['Fresh' => now()->subDay(), 'Stale' => now()->subDays(60), 'Never' => null] as $name => $checked) {
            (new BookSeriesInfo())->forceFill(['key' => BookSeriesInfo::keyOf($name), 'name' => $name, 'checked_at' => $checked])->save();
        }
    }

    /** @return list<string> the series a dry run names, in order */
    private function named(array $options): array
    {
        $this->assertSame(0, Artisan::call('books:series-info', $options + ['--dry-run' => true]));
        preg_match_all('/Would ask about "([^"]+)"/', Artisan::output(), $m);

        return $m[1];
    }

    public function test_all_lists_a_freshly_checked_series_too_oldest_check_first_whatever_the_limit(): void
    {
        $this->assertSame(['Never', 'Stale'], $this->named([]));
        $this->assertSame(['Never', 'Stale', 'Fresh'], $this->named(['--all' => true, '--limit' => 1]));
    }

    public function test_one_series_wins_over_all(): void
    {
        $this->assertSame(['Fresh'], $this->named(['--all' => true, '--series' => 'fresh']));
    }
}
