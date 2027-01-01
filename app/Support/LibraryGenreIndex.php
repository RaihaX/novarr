<?php

namespace App\Support;

use App\Novel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The genres and fiction / non-fiction (LibraryGenres) of every series of
 * one library, or of every book with an audiobook: what the web's Genre and
 * "Fiction or non-fiction" filters count and narrow by. One statement reads
 * all the tag names, whatever the size of the library; the rest is PHP.
 */
final class LibraryGenreIndex
{
    /**
     * @param  array<int, list<string>>  $genres  novel id => its genre names
     * @param  array<int, bool>  $fiction         book id => fiction; a book nothing settles is absent
     */
    private function __construct(private array $genres, private array $fiction)
    {
    }

    /**
     * One library's series.
     *
     * @param  array<int, ?bool>  $overrides  every series of it: id => novels.fiction_override
     */
    public static function forMedium(string $medium, array $overrides): self
    {
        $names = self::tagNames(fn(Builder $q) => $q->join('novels', 'novels.id', '=', 'novel_tag.novel_id')
            ->where('novels.medium', $medium)
            ->whereNull('novels.deleted_at'));

        return self::build($names, $overrides, $medium === Novel::MEDIUM_BOOK);
    }

    /**
     * The books that have an audiobook. Always read as books, as the API
     * does (AudiobookPresenter::summary()).
     *
     * @param  array<int, ?bool>  $overrides  each such book: id => novels.fiction_override
     */
    public static function forAudiobooks(array $overrides): self
    {
        $names = self::tagNames(fn(Builder $q) => $q->whereIn('novel_tag.novel_id', fn(Builder $q) => $q->select('novel_id')
            ->from('audiobooks')->whereNotNull('novel_id')->whereNull('deleted_at')));

        return self::build($names, $overrides, true);
    }

    /** @return list<string> a series' genres in display order, [] for none */
    public function genresOf(int $novelId): array
    {
        return $this->genres[$novelId] ?? [];
    }

    /** Whether a book is fiction; null when unknown (or not a book). */
    public function fictionOf(int $novelId): ?bool
    {
        return $this->fiction[$novelId] ?? null;
    }

    /**
     * How many series each genre has, in display order; only genres some
     * series has, which are the ones the filter offers.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        return self::countGenres($this->genres);
    }

    /**
     * counts() over any list of genre lists (the audiobook shelf counts
     * audiobooks, not books).
     *
     * @param  iterable<list<string>>  $lists
     * @return array<string, int>
     */
    public static function countGenres(iterable $lists): array
    {
        $counts = array_fill_keys(LibraryGenres::names(), 0);
        foreach ($lists as $genres) {
            foreach ($genres as $name) {
                $counts[$name]++;
            }
        }

        return array_filter($counts);
    }

    /** Whether some book is known to be one or the other: else the filter is not offered. */
    public function knowsFiction(): bool
    {
        return $this->fiction !== [];
    }

    /**
     * The series that have ALL of $genres.
     *
     * @param  list<string>  $genres
     * @return list<int>
     */
    public function withGenres(array $genres): array
    {
        return array_keys(array_filter($this->genres, fn(array $has) => array_diff($genres, $has) === []));
    }

    /** @return list<int> the books known to be fiction (true) or non-fiction (false) */
    public function withFiction(bool $fiction): array
    {
        return array_keys($this->fiction, $fiction, true);
    }

    /**
     * Tag names by series.
     *
     * @param  \Closure(Builder): mixed  $scope
     * @return array<int, list<string>>
     */
    private static function tagNames(\Closure $scope): array
    {
        $names = [];
        $links = DB::table('novel_tag')->join('tags', 'tags.id', '=', 'novel_tag.tag_id')->tap($scope)->get(['novel_tag.novel_id', 'tags.name']);
        foreach ($links as $link) {
            $names[(int) $link->novel_id][] = (string) $link->name;
        }

        return $names;
    }

    /**
     * @param  array<int, list<string>>  $names
     * @param  array<int, ?bool>  $overrides
     */
    private static function build(array $names, array $overrides, bool $book): self
    {
        $genres = [];
        $fiction = [];
        foreach ($overrides as $id => $override) {
            $tags = $names[$id] ?? [];
            if ($tags !== [] && ($found = LibraryGenres::forTags($tags, $book, $override)) !== []) {
                $genres[$id] = $found;
            }
            if ($book && ($is = LibraryGenres::fiction($tags, $override)) !== null) {
                $fiction[$id] = $is;
            }
        }

        return new self($genres, $fiction);
    }
}
