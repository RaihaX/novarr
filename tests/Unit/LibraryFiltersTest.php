<?php

namespace Tests\Unit;

use App\Support\LibraryFilters;
use App\Support\LibraryTags;
use PHPUnit\Framework\TestCase;

/**
 * The Library's "Filters" count (LibraryFilters) and which tag names its
 * tag picker leaves out (LibraryTags::isJunk()).
 */
class LibraryFiltersTest extends TestCase
{
    public function test_nothing_set_is_no_filter(): void
    {
        $this->assertSame(0, LibraryFilters::count([]));
        $this->assertSame(0, LibraryFilters::count(['filter' => 'all', 'list' => '', 'tag' => null, 'origin' => '']));
    }

    public function test_each_filter_counts_once_in_chip_order(): void
    {
        $state = ['origin' => 'jp', 'tag' => '7', 'filter' => 'reading', 'list' => 3];
        $this->assertSame(['filter', 'list', 'tag', 'origin'], LibraryFilters::active($state));
        $this->assertSame(4, LibraryFilters::count($state));
        $this->assertSame(['tag'], LibraryFilters::active(['tag' => '7']));
    }

    public function test_every_chosen_genre_counts_and_ongoing_is_a_choice(): void
    {
        $state = ['filter' => 'all', 'genre' => ['Fantasy', 'Romance'], 'status' => '0', 'tag' => '7', 'in_series' => 'no'];
        $this->assertSame(['genre', 'status', 'in_series', 'tag'], LibraryFilters::active($state));
        $this->assertSame(5, LibraryFilters::count($state));
        $this->assertSame(0, LibraryFilters::count(['genre' => [], 'status' => null, 'fiction' => '']));
        $this->assertSame(3, LibraryFilters::count(['length' => 'under5', 'narrator' => 'Kate Reading', 'fiction' => 'nonfiction']));
    }

    public function test_search_sort_view_and_series_are_not_filters(): void
    {
        $this->assertSame(0, LibraryFilters::count([
            'search' => 'dragon', 'sort' => 'name', 'view' => 'table', 'series' => 'Mistborn', 'medium' => 'book',
        ]));
        $this->assertSame(1, LibraryFilters::count(['search' => 'dragon', 'filter' => 'new']));
    }

    public function test_junk_tags_are_left_out(): void
    {
        foreach (['_Nb_Fixed', '_Rt_Yes', '["Science Fiction"', '"Aliens"]', 'Weird [tag', 'Say "hi"', '', '   '] as $junk) {
            $this->assertTrue(LibraryTags::isJunk($junk), "junk: {$junk}");
        }
        foreach (['Fantasy', 'Science Fiction', 'Alternate History', 'A', '(V5)', 'Rom-Com', 'Mid_dle underscore'] as $fine) {
            $this->assertFalse(LibraryTags::isJunk($fine), "kept: {$fine}");
        }
    }
}
