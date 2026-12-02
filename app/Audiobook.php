<?php

namespace App;

use App\Audiobooks\AudiobookLibrary;
use App\Services\CoverThumbnails;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * An audiobook: its files (parts) under config('novarr.audiobooks.path')/
 * {dir}, its chapters (whole-book positions) and, when matched, the book it
 * is an audiobook of (novel_id; App\Audiobooks\AudiobookMatcher). A
 * standalone one (no book) still lists and plays, with the title, author
 * and cover from its own tags.
 *
 * A book can have several audiobooks: a collection in one ePub ("Skyward
 * Flight: the Collection") with an audiobook per story ("Sunreach",
 * "ReDawn", "Evershore"). A book's audiobooks are always listed in
 * listening order (scopeListeningOrder()), and each then shows its own
 * title, not the book's name (displayTitle()).
 *
 * Imported by App\Audiobooks\AudiobookImporter from the drop-in folder.
 * The listening state (ListeningProgress, bookmarks) is per reader.
 *
 * Every save fulfils the audiobook requests it answers (the same title as
 * its own or its book's, or bound to its book on the wanted list:
 * App\Services\Requests\Requests::audiobookArrived()), after the import's
 * transaction commits; then the book's audiobook is no longer wanted.
 *
 * A soft delete hides it everywhere and keeps its files and rows (a
 * restore brings it back); a hard delete removes its rows and the readers'
 * progress and bookmarks, not its files (they are the owner's: the folder
 * is left for them to remove).
 */
class Audiobook extends Model
{
    use SoftDeletes;

    public const STATUS_READY = 'ready';

    public const STATUS_UNMATCHED = 'unmatched';

    protected $fillable = [
        'novel_id', 'title', 'author', 'narrator', 'description', 'year', 'duration_ms', 'size_bytes',
        'cover_path', 'dir', 'status', 'match_note', 'source_name', 'fingerprint', 'added_at',
        'asin', 'metadata_source', 'enriched_at', 'chapters_source', 'cover_source', 'series', 'series_index',
        // What the files called it, when the library's naming changed the title (App\Books\TitleNaming).
        'original_title',
    ];

    protected $casts = [
        'novel_id' => 'integer',
        'year' => 'integer',
        'duration_ms' => 'integer',
        'size_bytes' => 'integer',
        'added_at' => 'datetime',
        'enriched_at' => 'datetime',
        'series_index' => 'float',
    ];

    protected static function booted(): void
    {
        static::forceDeleted(function (self $audiobook) {
            AudiobookPart::where('audiobook_id', $audiobook->id)->delete();
            AudiobookChapter::where('audiobook_id', $audiobook->id)->delete();
            AudiobookBookmark::where('audiobook_id', $audiobook->id)->delete();
            DB::table('audiobook_progress')->where('audiobook_id', $audiobook->id)->delete();
            DB::table('listening_activity')->where('audiobook_id', $audiobook->id)->delete();
        });
        // The books' "has an audiobook" map (novel payloads) follows every change.
        static::saved(function (self $audiobook) {
            AudiobookLibrary::forgetNovelMap();
            if ($audiobook->trashed()) {
                return;
            }
            // The audiobook requests it answers (once the import's rows are
            // committed: a failed import fulfils nothing), then the book has
            // its audiobook: no longer wanted (App\Downloads\WantedList).
            $id = (int) $audiobook->id;
            DB::afterCommit(function () use ($id) {
                $fresh = self::find($id);
                if ($fresh === null) {
                    return;
                }
                app(\App\Services\Requests\Requests::class)->audiobookArrived($fresh);
                if ($fresh->novel_id) {
                    \App\Downloads\WantedList::audiobookArrived((int) $fresh->novel_id);
                }
            });
        });
        static::deleted(fn() => AudiobookLibrary::forgetNovelMap());
        static::restored(fn() => AudiobookLibrary::forgetNovelMap());
    }

    public function novel(): BelongsTo
    {
        return $this->belongsTo(Novel::class);
    }

    public function parts(): HasMany
    {
        return $this->hasMany(AudiobookPart::class)->orderBy('idx');
    }

    public function chapters(): HasMany
    {
        return $this->hasMany(AudiobookChapter::class)->orderBy('idx');
    }

    /**
     * Listening order, the one order a book's audiobooks are listed in:
     * series_index ascending with the unnumbered ones last, then title,
     * then id (so the order never depends on the database's whims).
     */
    public function scopeListeningOrder($query)
    {
        $index = $query->qualifyColumn('series_index');

        return $query->orderByRaw("CASE WHEN {$index} IS NULL THEN 1 ELSE 0 END")
            ->orderBy($index)
            ->orderBy($query->qualifyColumn('title'))
            ->orderBy($query->qualifyColumn('id'));
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    /** The audiobook's folder on disk (absolute). */
    public function directory(): string
    {
        return rtrim(AudiobookLibrary::root(), '/') . '/' . trim((string) $this->dir, '/');
    }

    /**
     * Its cover for display: its own (thumbnail when there is one), else the
     * matched book's (when `novel.file` is loaded), else null. Never
     * lazy-loads (lists render many at once).
     */
    public function coverUrl(string $size = 'md'): ?string
    {
        if ($this->cover_path) {
            $thumbnails = app(CoverThumbnails::class);
            $path = $thumbnails->exists($this->cover_path, $size) ? $thumbnails->path($this->cover_path, $size) : $this->cover_path;

            // Built like a book cover's URL ("/storage/…", on whatever host the page is on).
            return Storage::url('public/' . $path);
        }
        if ($this->relationLoaded('novel') && $this->novel !== null) {
            return $this->novel->coverUrl($size);
        }

        return null;
    }

    /**
     * The title shown: the matched book's name when it is that book's only
     * audiobook, else its own (a part of a collection is "Sunreach", not
     * "Skyward Flight: the Collection" three times). Never lazy-loads.
     */
    public function displayTitle(): string
    {
        $book = $this->relationLoaded('novel') && $this->novel !== null ? (string) $this->novel->name : null;

        return static::shownTitle($book !== null ? (int) $this->novel_id : null, $book, (string) $this->title);
    }

    /**
     * The displayTitle() rule for rows read without the model (joined
     * queries: $bookName is the matched book's name, null or '' for none):
     * the book's name when it has this one audiobook only, else $ownTitle.
     * "Only one" comes from the cached AudiobookLibrary::novelParts(), so
     * a list pays no query per row.
     */
    public static function shownTitle(?int $novelId, ?string $bookName, string $ownTitle): string
    {
        $name = trim((string) $bookName);
        if ($novelId === null || $name === '') {
            return $ownTitle;
        }

        return count(AudiobookLibrary::novelParts()[$novelId] ?? []) > 1 ? $ownTitle : $name;
    }

    /** The author shown: the matched book's, else its own (tags). */
    public function displayAuthor(): ?string
    {
        $author = $this->relationLoaded('novel') && $this->novel !== null && $this->novel->author ? $this->novel->author : $this->author;

        return $author !== null && trim((string) $author) !== '' ? (string) $author : null;
    }
}
