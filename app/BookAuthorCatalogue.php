<?php

namespace App;

use App\Books\AuthorNames;
use Illuminate\Database\Eloquent\Model;

/**
 * What Hardcover lists as one author's BOOK series, owned or not: one row
 * per author of the library's books and audiobooks. Kept by
 * App\Books\AuthorCatalogue.
 *
 * An author is found by their key (keyOf()), never by the name as typed.
 *
 * hardcover_ids: the Hardcover author records taken, the main one first
 *                (Hardcover has several for some people).
 * series: [{hardcover_id: int, name, slug: ?string, author: ?string,
 *           description: ?string, books_count: ?int, completed: ?bool,
 *           readers: int, minor: bool, entries: [..]}], the entries as in
 *         BookSeriesInfo::entries (Hardcover's shape).
 * uncertain: that author was picked by name alone (AuthorCatalogue::pick()
 * found none of the library's series or titles there) and may be somebody
 * else; never with linked_by_owner_at.
 * linked_by_owner_at: the owner chose the Hardcover author, or confirmed the
 * one picked; hidden_by_owner_at:
 * the owner hid the list. Either keeps the row when the library no longer
 * has the author.
 */
class BookAuthorCatalogue extends Model
{
    public const HARDCOVER_AUTHOR_URL = 'https://hardcover.app/authors/';

    protected $guarded = ['id'];

    protected $casts = [
        'hardcover_ids' => 'array',
        'series' => 'array',
        'uncertain' => 'boolean',
        'linked_by_owner_at' => 'datetime',
        'hidden_by_owner_at' => 'datetime',
        'checked_at' => 'datetime',
        'tried_at' => 'datetime',
    ];

    /**
     * An author as the table looks them up: AuthorNames::listingKey(), cut
     * to the column ('' for a name without words). Pure.
     */
    public static function keyOf(string $name): string
    {
        return mb_substr(AuthorNames::listingKey($name), 0, 191);
    }

    /** The row of an author, or null. */
    public static function forAuthor(string $name): ?self
    {
        $key = static::keyOf($name);

        return $key === '' ? null : static::where('key', $key)->first();
    }

    /** Hardcover has this author. */
    public function isKnown(): bool
    {
        return !empty($this->hardcover_ids);
    }

    /** @return list<array> the series to show: none when the owner hid them */
    public function seriesList(): array
    {
        return $this->hidden_by_owner_at === null && is_array($this->series) ? $this->series : [];
    }

    /** Their page on Hardcover. */
    public function hardcoverUrl(): ?string
    {
        $slug = trim((string) $this->hardcover_slug);

        return $slug !== '' ? self::HARDCOVER_AUTHOR_URL . rawurlencode($slug) : null;
    }
}
