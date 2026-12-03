<?php

namespace App\Support;

/**
 * How the series page names one chapter in running text ("Continue at
 * chapter 12", "Jump to …", a row's checkbox). A book's chapters are the
 * sections of its ePub, numbered 1..n in file order, so the number is not
 * the book's own ("chapter 2" was its Prologue): a book's section is named
 * by its title, or "section N" when it has none. Everything else is
 * "chapter N" (web novels, manga) or "issue N" (comics).
 */
final class ChapterName
{
    /**
     * @param  string|null  $title   the chapter's label
     * @param  string|null  $number  its display number (NovelChapter::displayNumber())
     * @param  string  $unit  "chapter", or "issue" for a comic (LibraryMedium::unit())
     * @return string|null  null when there is nothing to name it by
     */
    public static function of(bool $isBook, ?string $title, ?string $number, string $unit = 'chapter'): ?string
    {
        $number = trim((string) $number);
        if ($isBook) {
            $title = trim((string) $title);
            if ($title !== '') {
                return $title;
            }

            return $number !== '' ? "section {$number}" : null;
        }

        return $number !== '' ? "{$unit} {$number}" : null;
    }

    /**
     * The primary button's words: "Continue at chapter 12" / "Continue
     * reading" / "Start reading" for a series, "Continue: Prologue" /
     * "Start: Title page" for a book.
     */
    public static function action(bool $isBook, bool $started, ?string $name): string
    {
        if ($isBook && $name !== null) {
            return ($started ? 'Continue: ' : 'Start: ') . $name;
        }
        if (!$started) {
            return 'Start reading';
        }

        return $name !== null ? "Continue at {$name}" : 'Continue reading';
    }
}
