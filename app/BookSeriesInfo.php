<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * What the library knows about one BOOK series (Skyward, Mistborn: not a
 * web novel, which much of the code also calls "a series"): its name as
 * shown, and from the catalogue (Hardcover) or the owner its author,
 * description, how many main books it has, whether it is complete and its
 * reading order (entries). Kept by App\Books\SeriesCatalogue; read by
 * App\Books\SeriesPage (the series page and GET /api/v1/series).
 *
 * A series is found by its key (keyOf()), never by the name as typed.
 *
 * entries: [{position: ?float, title, authors: [..], year: ?int,
 *            cover_url: ?string, hardcover_book_id: int, hardcover_slug: string}]
 * The owner's list (entries_edited_at set, App\Books\SeriesList) has the
 * same shape without the two Hardcover ids (year and cover_url null); a
 * refresh keeps it and the books_count that came with it.
 */
class BookSeriesInfo extends Model
{
    public const SOURCE_HARDCOVER = 'hardcover';

    public const SOURCE_MANUAL = 'manual';

    public const HARDCOVER_SERIES_URL = 'https://hardcover.app/series/';

    protected $fillable = [
        'key', 'name', 'author', 'description', 'books_count', 'completed', 'entries', 'source',
        'hardcover_id', 'hardcover_slug', 'checked_at', 'description_edited_at',
        'entries_edited_at',
    ];

    protected $casts = [
        'books_count' => 'integer',
        'completed' => 'boolean',
        'entries' => 'array',
        'hardcover_id' => 'integer',
        'checked_at' => 'datetime',
        'description_edited_at' => 'datetime',
        'entries_edited_at' => 'datetime',
    ];

    /**
     * A series name as the library looks it up: lower case, trimmed, inner
     * whitespace collapsed to one space ('' for none). The one place this is
     * spelled: books, audiobooks, the page and the API all key by it. Pure.
     */
    public static function keyOf(?string $name): string
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) $name)) ?? trim((string) $name);

        return mb_substr(mb_strtolower(trim($name)), 0, 255);
    }

    /** The row of a series name, or null. */
    public static function findByName(?string $name): ?self
    {
        $key = static::keyOf($name);

        return $key === '' ? null : static::where('key', $key)->first();
    }

    /** Its page on Hardcover, when it came from there. */
    public function hardcoverUrl(): ?string
    {
        $slug = trim((string) $this->hardcover_slug);

        return $slug !== '' ? self::HARDCOVER_SERIES_URL . rawurlencode($slug) : null;
    }

    /** The owner edited it (a refresh never removes it, sync never deletes it). */
    public function isKept(): bool
    {
        return $this->source === self::SOURCE_MANUAL || $this->description_edited_at !== null || $this->entries_edited_at !== null;
    }

    /** The book list is the owner's (SeriesList), kept by refreshes. */
    public function hasOwnersList(): bool
    {
        return $this->entries_edited_at !== null;
    }
}
