<?php

namespace Tests\Unit;

use App\Books\SeriesList;
use PHPUnit\Framework\TestCase;

/**
 * The owner's pasted book list (App\Books\SeriesList): the number first or
 * as a bracketed marker at the end, what is a title and not a number, the
 * numbering of a list without any, the limits, and the form's text read
 * back.
 */
class SeriesListTest extends TestCase
{
    /** parse() of one line: [position, title]. */
    private static function one(string $line): array
    {
        $parsed = SeriesList::parse($line);

        return [$parsed[0]['position'] ?? 'none', $parsed[0]['title'] ?? 'none'];
    }

    public function test_a_leading_number_in_every_form(): void
    {
        foreach ([
            '27. Title', '27) Title', '27 - Title', '27 – Title', '27 — Title', "27\tTitle", '#27 Title', '#27. Title', '  27.   Title  ',
        ] as $line) {
            $this->assertSame([27.0, 'Title'], self::one($line), $line);
        }
        $this->assertSame([2.5, 'A Novella'], self::one('2.5. A Novella'));
        $this->assertSame([1.0, 'Star Force: Origin Series 1'], self::one('1. Star Force: Origin Series 1'));
        // Inner whitespace collapsed.
        $this->assertSame([3.0, 'Two Words'], self::one("3) Two \t  Words"));
    }

    public function test_a_number_that_belongs_to_the_title_is_not_taken(): void
    {
        // Each alone in its list: no number anywhere, so it is book 1.
        foreach (['2001: A Space Odyssey', '1984', '11 22 63', 'Title (2019)', 'Box Set (1-4)', 'Title (3)', 'Star Force: Origin Series 1'] as $line) {
            $this->assertSame([1.0, $line], self::one($line), $line);
        }
        // Beside a numbered line: no position.
        $parsed = SeriesList::parse("1984\n2. Animal Farm");
        $this->assertSame([['position' => null, 'title' => '1984'], ['position' => 2.0, 'title' => 'Animal Farm']], $parsed);
    }

    public function test_a_bracketed_marker_at_the_end(): void
    {
        $this->assertSame([29.0, "Star Force: Mak'to'ran 3"], self::one("Star Force: Mak'to'ran 3 (SF29)"));
        $this->assertSame([93.0, 'Gauntlet Wars: Superweapon, I am'], self::one('Gauntlet Wars: Superweapon, I am (SF93)'));
        $this->assertSame([27.0, 'Title'], self::one('Title (#27)'));
        $this->assertSame([27.0, 'Title'], self::one('Title (Book 27)'));
        $this->assertSame([3.0, 'Title'], self::one('Title (Vol. 3)'));
        $this->assertSame([2.0, 'Title'], self::one('Title [Book 2]'));
        $this->assertSame([2.5, 'Title'], self::one('Title (Book 2.5)'));
        // Not the whole bracket, or not at the end: part of the title.
        $parsed = SeriesList::parse("1. One\nTitle (Book 2) Again\nTitle (Books 1-4)");
        $this->assertSame([null, null], [$parsed[1]['position'], $parsed[2]['position']]);
        $this->assertSame(['Title (Book 2) Again', 'Title (Books 1-4)'], [$parsed[1]['title'], $parsed[2]['title']]);
        // A leading number wins; the bracket stays in the title.
        $this->assertSame([4.0, 'Title (Book 9)'], self::one('4. Title (Book 9)'));
    }

    public function test_a_list_without_numbers_is_numbered_in_its_order_and_blank_lines_are_skipped(): void
    {
        $this->assertSame([
            ['position' => 1.0, 'title' => 'First'],
            ['position' => 2.0, 'title' => 'Second'],
            ['position' => 3.0, 'title' => 'Third'],
        ], SeriesList::parse("First\n\n  \r\nSecond\r\nThird\n"));

        // Mixed: the unnumbered keep no position, the order is the text's.
        $this->assertSame([
            ['position' => 1.0, 'title' => 'One'],
            ['position' => null, 'title' => 'Side Story'],
            ['position' => 2.0, 'title' => 'Two'],
        ], SeriesList::parse("1. One\nSide Story\nTwo (SF2)"));

        // A line with nothing but its number is skipped.
        $this->assertSame([['position' => 2.0, 'title' => 'Two']], SeriesList::parse("1. \n(SF5)\n2. Two"));
        $this->assertSame([], SeriesList::parse("\n  \n"));
    }

    public function test_the_limits(): void
    {
        $lines = [];
        for ($i = 1; $i <= 650; $i++) {
            $lines[] = "{$i}. Book {$i}";
        }
        $parsed = SeriesList::parse(implode("\n", $lines));
        $this->assertCount(600, $parsed);
        $this->assertSame(600.0, $parsed[599]['position']);

        $this->assertSame(300, mb_strlen(self::one('1. ' . str_repeat('é', 400))[1]));
        // An absurd number is no position (BookSeries::index()).
        $this->assertSame([['position' => 1.0, 'title' => 'One'], ['position' => null, 'title' => 'Huge']], SeriesList::parse("1. One\n9999999. Huge"));
    }

    public function test_the_forms_text_reads_back(): void
    {
        $entries = [
            ['position' => null, 'title' => 'Prequel', 'authors' => ['Aer-ki Jyr']],
            ['position' => 1.0, 'title' => 'Star Force: Origin Series 1'],
            ['position' => 2.5, 'title' => 'A Novella'],
            ['position' => 29.0, 'title' => "Star Force: Mak'to'ran 3"],
            ['position' => 93.0, 'title' => 'Gauntlet Wars: Superweapon, I am'],
            ['position' => 94.0, 'title' => '1984'],
        ];
        $text = SeriesList::format($entries);
        $this->assertSame("Prequel\n1. Star Force: Origin Series 1\n2.5. A Novella\n29. Star Force: Mak'to'ran 3\n93. Gauntlet Wars: Superweapon, I am\n94. 1984", $text);
        $this->assertSame(
            array_map(fn(array $e) => ['position' => $e['position'], 'title' => $e['title']], $entries),
            SeriesList::parse($text),
        );
        $this->assertSame('', SeriesList::format([]));
    }
}
