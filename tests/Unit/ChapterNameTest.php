<?php

namespace Tests\Unit;

use App\Http\Helpers\LibraryMedium;
use App\Novel;
use App\Support\ChapterName;
use PHPUnit\Framework\TestCase;

/** How the series page names a chapter (App\Support\ChapterName). */
class ChapterNameTest extends TestCase
{
    public function test_a_books_section_is_named_by_its_title(): void
    {
        $this->assertSame('Prologue', ChapterName::of(true, 'Prologue', '2'));
        $this->assertSame('Chapter 1', ChapterName::of(true, '  Chapter 1 ', '3'));
        // No title: its place in the book, never "chapter N".
        $this->assertSame('section 4', ChapterName::of(true, '', '4'));
        $this->assertSame('section 4', ChapterName::of(true, null, '4'));
        $this->assertNull(ChapterName::of(true, null, ''));
    }

    public function test_everything_else_is_named_by_its_number(): void
    {
        $this->assertSame('chapter 12', ChapterName::of(false, 'The Gate', '12'));
        $this->assertSame('chapter 2.1', ChapterName::of(false, 'Chapter 2.1', '2.1'));
        $this->assertNull(ChapterName::of(false, 'Prologue', ''));
        $this->assertNull(ChapterName::of(false, 'Prologue', null));
    }

    public function test_a_comic_is_named_by_issue(): void
    {
        $this->assertSame('issue 7', ChapterName::of(false, '#7 – Last Bell', '7', 'issue'));
        $this->assertSame('Continue at issue 7', ChapterName::action(false, true, 'issue 7'));
        // A book keeps its section titles whatever unit is passed.
        $this->assertSame('Prologue', ChapterName::of(true, 'Prologue', '2', 'issue'));
    }

    public function test_the_unit_follows_the_medium(): void
    {
        $this->assertSame('issue', LibraryMedium::unit(Novel::MEDIUM_COMIC));
        $this->assertSame('issues', LibraryMedium::unit(Novel::MEDIUM_COMIC, 0));
        $this->assertSame('issues', LibraryMedium::unit(Novel::MEDIUM_COMIC, 3));
        $this->assertSame('chapter', LibraryMedium::unit(Novel::MEDIUM_NOVEL));
        $this->assertSame('chapters', LibraryMedium::unit(Novel::MEDIUM_MANGA, 2));
        $this->assertSame('chapter', LibraryMedium::unit(null));
    }

    public function test_the_primary_button(): void
    {
        $this->assertSame('Continue: Prologue', ChapterName::action(true, true, 'Prologue'));
        $this->assertSame('Start: Title Page', ChapterName::action(true, false, 'Title Page'));
        $this->assertSame('Continue reading', ChapterName::action(true, true, null));
        $this->assertSame('Start reading', ChapterName::action(true, false, null));

        $this->assertSame('Continue at chapter 12', ChapterName::action(false, true, 'chapter 12'));
        $this->assertSame('Continue reading', ChapterName::action(false, true, null));
        $this->assertSame('Start reading', ChapterName::action(false, false, 'chapter 1'));
    }
}
