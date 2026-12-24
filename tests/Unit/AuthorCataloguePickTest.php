<?php

namespace Tests\Unit;

use App\Books\AuthorCatalogue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which Hardcover author records are the library's author
 * (AuthorCatalogue::pick()): against the live search answers saved in
 * tests/fixtures/hardcover/author-search-hits.json, then rule by rule.
 */
class AuthorCataloguePickTest extends TestCase
{
    private static function hit(int $id, string $name, int $books = 1, array $more = []): array
    {
        return $more + ['id' => (string) $id, 'name' => $name, 'books_count' => $books, 'slug' => 'author-' . $id, 'series_names' => [], 'books' => []];
    }

    /** @return list<int> */
    private static function ids(array $hits, string $name, array $evidence = []): array
    {
        return AuthorCatalogue::pick($hits, $name, $evidence)['ids'];
    }

    public static function realAuthors(): array
    {
        return [
            'case' => ['Aer-Ki Jyr', [484173]],
            'initials; the co-written record is not taken' => ['B. V. Larson', [241367]],
            'a middle initial, by evidence; the same-named small record has another key' => ['Christopher Nuttall', [241279]],
            'turned round' => ['Liu Cixin', [143933]],
            'two records of one person' => ['Michael Chatfield', [346482, 413034]],
            'three records, most books first' => ['Richard Phillips', [250384, 93269, 651993]],
            'no "title by author" records' => ['Brent Weeks', [230423]],
            'no co-author' => ['Kel Kade', [241119]],
            'the suffix with and without its comma is one person' => ['William H. Keith Jr.', [241351, 425146]],
            'only another Robert W.' => ['Robert W. Brady', []],
            'a one-word name is not anybody of that surname' => ['Zoras', []],
            'only the person themself' => ['Jim Baen', [95674]],
            'a main record may have no books' => ['P. P. Corcoran', [1302565]],
        ];
    }

    #[DataProvider('realAuthors')]
    public function test_the_live_answers(string $author, array $expected): void
    {
        $all = json_decode((string) file_get_contents(base_path('tests/fixtures/hardcover/author-search-hits.json')), true);

        $this->assertSame($expected, self::ids($all[$author]['hits'], $author, ['series' => $all[$author]['known_series']]));
    }

    public function test_every_saved_author_is_tested(): void
    {
        $all = json_decode((string) file_get_contents(base_path('tests/fixtures/hardcover/author-search-hits.json')), true);

        $this->assertEqualsCanonicalizing(array_keys($all), array_column(self::realAuthors(), 0));
    }

    public function test_the_main_records_name_and_slug_come_with_it(): void
    {
        $this->assertSame(
            ['ids' => [7], 'name' => 'Ada Wren', 'slug' => 'ada-wren'],
            AuthorCatalogue::pick([self::hit(7, 'Ada   Wren', 3, ['slug' => 'ada-wren'])], 'ada wren'),
        );
        $this->assertNull(AuthorCatalogue::pick([self::hit(7, 'Ada Wren', 3, ['slug' => null])], 'Ada Wren')['slug']);
        $this->assertSame(['ids' => [], 'name' => '', 'slug' => null], AuthorCatalogue::pick([], 'Ada Wren'));
    }

    public function test_a_record_of_two_people_or_of_a_title_is_nobody(): void
    {
        foreach (['Ada Wren & Bo Finch', 'Ada Wren | Bo Finch', 'Ada Wren and Bo Finch', 'Ada Wren, Bo Finch', 'Sky by Ada Wren', 'SKY BY Ada Wren'] as $name) {
            $this->assertSame([], self::ids([self::hit(1, $name, 50)], 'Ada Wren'), $name);
        }
        // "and" and "by" as parts of a name are neither.
        $this->assertSame([1], self::ids([self::hit(1, 'Andy Byrd')], 'Andy Byrd'));
    }

    public function test_only_a_two_word_name_is_read_turned_round(): void
    {
        $this->assertSame([1], self::ids([self::hit(1, 'Cixin Liu')], 'Liu Cixin'));
        $this->assertSame([], self::ids([self::hit(1, 'Wren Marie Ada')], 'Ada Marie Wren'));
    }

    public function test_evidence_beats_the_number_of_books(): void
    {
        $hits = [self::hit(1, 'Ada Wren', 90), self::hit(2, 'Ada M. Wren', 4, ['series_names' => ['The  Long sky'], 'books' => ['Sky-High: One']])];

        $this->assertSame([1], self::ids($hits, 'Ada Wren'));
        $this->assertSame([2], self::ids($hits, 'Ada Wren', ['series' => ['The Long Sky']]));
        $this->assertSame([2], self::ids($hits, 'Ada Wren', ['titles' => ['Sky High One']]));
        $this->assertSame([1], self::ids($hits, 'Ada Wren', ['series' => ['Another'], 'titles' => ['Sky High']]));
    }

    public function test_then_the_librarys_own_spelling_then_the_lower_id(): void
    {
        $this->assertSame([5], self::ids([self::hit(3, 'Ada M. Wren', 4), self::hit(5, 'Ada Wren', 4)], 'Ada Wren'));
        $this->assertSame([5, 9], self::ids([self::hit(9, 'Ada Wren', 4), self::hit(5, 'Ada Wren', 4)], 'Ada Wren'));
    }

    public function test_duplicates_of_the_main_record_join_it_three_in_all_and_never_without_books(): void
    {
        $hits = [self::hit(1, 'Ada Wren', 9), self::hit(2, 'ADA WREN', 0), self::hit(3, 'Ada  Wren', 5), self::hit(4, 'Ada Wren', 7), self::hit(5, 'Ada Wren', 3), self::hit(6, 'Ada M. Wren', 8)];

        $this->assertSame([1, 4, 3], self::ids($hits, 'Ada Wren'));
        $this->assertSame([1], self::ids([$hits[0], $hits[0]], 'Ada Wren'), 'the same record twice is one');
    }

    public function test_a_record_without_a_usable_id_is_skipped(): void
    {
        $this->assertSame([2], self::ids([['name' => 'Ada Wren'], ['id' => 'x', 'name' => 'Ada Wren'], self::hit(2, 'Ada Wren')], 'Ada Wren'));
    }
}
