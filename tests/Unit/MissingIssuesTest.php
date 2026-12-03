<?php

namespace Tests\Unit;

use App\Comics\ComicLibrary;
use App\Comics\MissingIssues;
use PHPUnit\Framework\TestCase;

/** A comic's missing issues (App\Comics\MissingIssues) and its name with the year (ComicLibrary::nameWithYear()). Pure. */
class MissingIssuesTest extends TestCase
{
    private static function span(int $from, int $to): array
    {
        return ['from' => $from, 'to' => $to, 'count' => $to - $from + 1];
    }

    public function test_no_gap_without_two_whole_issues_or_when_every_number_is_held(): void
    {
        $this->assertSame([], MissingIssues::runs([]));
        $this->assertSame([], MissingIssues::runs([7]));
        $this->assertSame([], MissingIssues::runs([1, 2, 3]));
        $this->assertSame([], MissingIssues::runs(['1.0', '2.0', '3.0']));
    }

    public function test_runs_between_the_lowest_and_the_highest_issue(): void
    {
        $this->assertSame([self::span(3, 3), self::span(5, 6)], MissingIssues::runs(['1.0', '2.0', '4.0', '7.0']));
        // Numbers below the lowest issue are not missing: a run starting at #10 has no gap 1–9.
        $this->assertSame([self::span(12, 14)], MissingIssues::runs([10, 11, 15]));
        // Issue 0 is a whole issue: it starts the range.
        $this->assertSame([self::span(1, 2)], MissingIssues::runs([0, 3]));
        // Order and repeats (two rows of one issue) do not matter.
        $this->assertSame([self::span(2, 3)], MissingIssues::runs([4, 1, 4, 1]));
    }

    public function test_decimal_issues_never_create_or_fill_a_gap(): void
    {
        // 7.5 does not fill 7, and does not stretch the range past 8.
        $this->assertSame([self::span(7, 7)], MissingIssues::runs([6, 7.5, 8]));
        $this->assertSame([], MissingIssues::runs([1, 2, 2.5]));
        $this->assertSame([], MissingIssues::runs([1.5, 4]));
        $this->assertSame([], MissingIssues::runs([null, 'Annual', 1]));
    }

    public function test_no_gap_is_worked_out_above_issue_500(): void
    {
        // A year or a code read as an issue number is left out.
        $this->assertSame([], MissingIssues::runs([1, 2, 2019]));
        $this->assertSame([self::span(2, 4)], MissingIssues::runs([1, 5, 900]));
        $this->assertSame([self::span(499, 499)], MissingIssues::runs([498, 500, 501, 600]));
    }

    public function test_each_run_is_placed_before_the_issue_after_it(): void
    {
        $by = MissingIssues::byNextIssue([self::span(3, 3), self::span(5, 6)]);
        $this->assertSame(self::span(3, 3), MissingIssues::before($by, '4.0'));
        $this->assertSame(self::span(5, 6), MissingIssues::before($by, 7));
        $this->assertNull(MissingIssues::before($by, '2.0'));
        $this->assertNull(MissingIssues::before($by, 7.5));
        $this->assertNull(MissingIssues::before($by, null));
    }

    public function test_the_row_text(): void
    {
        $this->assertSame('Issue 7 is not in the library', MissingIssues::text(self::span(7, 7)));
        $this->assertSame('Issues 7–9 · 3 not in the library', MissingIssues::text(self::span(7, 9)));
    }

    public function test_a_name_ending_with_its_year_does_not_get_it_twice(): void
    {
        $this->assertSame('Angel (1999)', ComicLibrary::nameWithYear('Angel (1999)', 1999));
        $this->assertSame('Invincible (2003)', ComicLibrary::nameWithYear('Invincible (2003)', 2003));
        $this->assertSame('Saga (2012)', ComicLibrary::nameWithYear('Saga', 2012));
        $this->assertSame('Spider-Man 2099 (1992)', ComicLibrary::nameWithYear('Spider-Man 2099', 1992));
        $this->assertSame('Batman', ComicLibrary::nameWithYear('Batman', null));
    }
}
