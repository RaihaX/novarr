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
            'a middle initial, by evidence; the small record without it is the same person' => ['Christopher Nuttall', [241279, 289569]],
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
            ['ids' => [7], 'name' => 'Ada Wren', 'slug' => 'ada-wren', 'evidence' => false],
            AuthorCatalogue::pick([self::hit(7, 'Ada   Wren', 3, ['slug' => 'ada-wren'])], 'ada wren'),
        );
        $this->assertNull(AuthorCatalogue::pick([self::hit(7, 'Ada Wren', 3, ['slug' => null])], 'Ada Wren')['slug']);
        $this->assertSame(['ids' => [], 'name' => '', 'slug' => null, 'evidence' => false], AuthorCatalogue::pick([], 'Ada Wren'));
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

    public function test_evidence_beats_the_name_and_the_number_of_books(): void
    {
        $hits = [self::hit(1, 'A. Wren', 90), self::hit(2, 'Ada Wren', 4, ['series_names' => ['The  Long sky'], 'books' => ['Sky-High: One']])];

        $this->assertSame([1], self::ids($hits, 'A. Wren'));
        $this->assertSame([2], self::ids($hits, 'A. Wren', ['series' => ['The Long Sky']]));
        $this->assertSame([2], self::ids($hits, 'A. Wren', ['titles' => ['Sky High One']]));
        $this->assertSame([1], self::ids($hits, 'A. Wren', ['series' => ['Another'], 'titles' => ['Sky High']]));
    }

    public function test_without_evidence_the_very_name_beats_a_bigger_record_of_a_stranger(): void
    {
        $exact = self::hit(1, 'J. Smith', 3);
        $stranger = self::hit(2, 'John Smith', 300);

        // "J. Smith" does not join "John Smith" either, nor the other way round.
        $this->assertSame([1], self::ids([$stranger, $exact], 'J. Smith'));
        $this->assertSame([2], self::ids([$exact, ['series_names' => ['Long Sky']] + $stranger], 'J. Smith', ['series' => ['Long Sky']]));
    }

    public function test_then_the_most_books_then_the_lower_id(): void
    {
        $this->assertSame([5], self::ids([self::hit(3, 'Ada Wren', 4), self::hit(5, 'Adam Wren', 6)], 'A. Wren'));
        $this->assertSame([3], self::ids([self::hit(5, 'Adam Wren', 4), self::hit(3, 'Ada Wren', 4)], 'A. Wren'));
        $this->assertSame([5, 9], self::ids([self::hit(9, 'Ada Wren', 4), self::hit(5, 'Ada Wren', 4)], 'Ada Wren'));
    }

    public function test_records_that_differ_by_a_middle_name_are_one_person_whichever_has_the_evidence(): void
    {
        $evidence = ['series' => ['Long Sky']];
        $has = ['series_names' => ['Long Sky']];
        $small = self::hit(1, 'Christopher Nuttall', 8);
        $big = self::hit(2, 'Christopher G. Nuttall', 183);
        $expected = ['ids' => [2, 1], 'name' => 'Christopher G. Nuttall', 'slug' => 'author-2', 'evidence' => true];

        $this->assertSame($expected, AuthorCatalogue::pick([$has + $small, $big], 'Christopher Nuttall', $evidence));
        $this->assertSame($expected, AuthorCatalogue::pick([$small, $has + $big], 'Christopher Nuttall', $evidence));
        $this->assertSame(array_replace($expected, ['evidence' => false]), AuthorCatalogue::pick([$small, $big], 'Christopher Nuttall', $evidence));
        $this->assertSame([2], self::ids([['books_count' => 0] + $small, $has + $big], 'Christopher Nuttall', $evidence), 'none without books joins');
    }

    public function test_the_record_with_the_evidence_is_among_the_three_taken(): void
    {
        $hits = [self::hit(1, 'Ada Wren', 9), self::hit(2, 'Ada Wren', 8), self::hit(3, 'Ada Wren', 7), self::hit(4, 'Ada M. Wren', 1, ['series_names' => ['Long Sky']])];

        $this->assertSame(['ids' => [1, 2, 4], 'evidence' => true], array_intersect_key(AuthorCatalogue::pick($hits, 'Ada Wren', ['series' => ['Long Sky']]), ['ids' => 1, 'evidence' => 1]));
        $this->assertSame([1, 2, 3], self::ids($hits, 'Ada Wren'));
    }

    public function test_the_pick_says_whether_it_had_evidence(): void
    {
        $hits = [self::hit(1, 'Ada Wren', 9), self::hit(2, 'Ada Wren', 2, ['books' => ['Sky One']]), self::hit(3, 'Alan Wren', 5, ['books' => ['Other']])];
        $evidence = fn(array $of) => AuthorCatalogue::pick($hits, 'Ada Wren', $of)['evidence'];

        $this->assertTrue($evidence(['titles' => ['Sky One']]), 'on any record taken');
        $this->assertFalse($evidence(['titles' => ['Other']]), 'on a record of nobody we asked for');
        $this->assertFalse($evidence([]));
    }

    public static function middleNames(): array
    {
        return [
            'an initial' => ['Christopher Nuttall', 'Christopher G. Nuttall', true],
            'a name' => ['Ada Wren', 'Ada Marie Wren', true],
            'an initial and a name' => ['Ada M. Wren', 'Ada Marie Wren', true],
            'accents, case and dots' => ['ZOË Brontë', 'Zoe K. BRONTE', true],
            'a suffix is not the last word' => ['William Keith', 'William H. Keith, Jr.', true],
            'the same name' => ['B.V. Larson', 'B. V. Larson', true],
            'an initial is not the first name' => ['J. Smith', 'John Smith', false],
            'initials joined are one first word' => ['J. Tolkien', 'J. R. R. Tolkien', false],
            'another first name' => ['Ada M. Wren', 'Eva M. Wren', false],
            'another last name' => ['Ada Wren', 'Ada Wren Finch', false],
            'one word' => ['Zoras', 'Zoras', false],
            'one word and two' => ['Zoras', 'Zoras Zoras', false],
            'nothing' => ['', '', false],
        ];
    }

    #[DataProvider('middleNames')]
    public function test_names_that_differ_only_by_middle_names(string $a, string $b, bool $same): void
    {
        $this->assertSame($same, AuthorCatalogue::sameButForMiddleNames($a, $b));
        $this->assertSame($same, AuthorCatalogue::sameButForMiddleNames($b, $a));
    }

    public function test_duplicates_of_the_main_record_join_it_three_in_all_and_never_without_books(): void
    {
        $hits = [self::hit(1, 'Ada Wren', 9), self::hit(2, 'ADA WREN', 0), self::hit(3, 'Ada  Wren', 5), self::hit(4, 'Ada Wren', 7), self::hit(5, 'Ada Wren', 3), self::hit(6, 'Alan Wren', 8)];

        $this->assertSame([1, 4, 3], self::ids($hits, 'Ada Wren'));
        $this->assertSame([1], self::ids([$hits[0], $hits[0]], 'Ada Wren'), 'the same record twice is one');
    }

    public function test_a_record_without_a_usable_id_is_skipped(): void
    {
        $this->assertSame([2], self::ids([['name' => 'Ada Wren'], ['id' => 'x', 'name' => 'Ada Wren'], self::hit(2, 'Ada Wren')], 'Ada Wren'));
    }
}
