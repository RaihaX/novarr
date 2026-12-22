<?php

namespace App\Services;

use App\Http\Helpers\CacheHelper;
use App\Novel;
use App\NovelChapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Remove duplicates" on the series page and novel:normalize_labels
 * --dedupe: takes away the extra copies of a chapter and nothing else. Sharing a (chapter, book) number is not enough
 * to be a copy: every unnumbered entry (notes, prologues, specials) is
 * stored as chapter 0, and split chapters can share a number. See isCopyOf().
 *
 * What readers did on a removed copy (read marks, positions, highlights)
 * moves to the copy that stays.
 */
class DuplicateChapters
{
    public function __construct(private ReadState $readState)
    {
    }

    /**
     * Remove the copies in one series. 'removed' counts the rows taken away
     * (soft-deleted or blacklisted), 'left' the rows that share their number
     * with the chapter kept for it but are different chapters.
     *
     * @return array{removed: int, left: int}
     */
    public function remove(int $novelId): array
    {
        if ($this->sharedNumbers($novelId)->isEmpty()) {
            return ['removed' => 0, 'left' => 0];
        }

        [$counts, $readers] = DB::transaction(function () use ($novelId) {
            // Rows are about to change outside a TOC run: force the next run to
            // do a full sync rather than trust the unchanged-TOC fingerprint.
            // First in the transaction, so it also makes a second click wait.
            Novel::whereKey($novelId)->update(['toc_fingerprint' => null]);

            ['copies' => $copies, 'left' => $left] = $this->plan($novelId);

            $readers = [];
            $delete = [];
            $blacklist = [];
            foreach ($copies as ['copy' => $copy, 'kept' => $kept, 'hide' => $hide]) {
                $readers = array_merge($readers, $this->moveReaders((int) $copy->id, (int) $kept->id));
                if ($hide) {
                    $blacklist[] = $copy->id;
                } else {
                    $delete[] = $copy->id;
                }
            }
            foreach (array_chunk($delete, 500) as $ids) {
                NovelChapter::whereIn('id', $ids)->delete();
            }
            foreach (array_chunk($blacklist, 500) as $ids) {
                NovelChapter::whereIn('id', $ids)->update(['blacklist' => 1]);
            }

            return [['removed' => count($copies), 'left' => $left], array_unique($readers)];
        });

        CacheHelper::clearNovelCache($novelId);
        foreach ($readers as $userId) {
            CacheHelper::clearReaderCache($userId, [$novelId]);
        }

        return $counts;
    }

    /**
     * The series (or only $novelId) with chapters sharing a number: the ones
     * plan() may find copies in.
     *
     * @return int[]
     */
    public function candidates(?int $novelId = null): array
    {
        return $this->sharedNumbers($novelId)->pluck('novel_id')->map(fn($id) => (int) $id)->unique()->sort()->values()->all();
    }

    /** The (novel, chapter, book) numbers more than one visible row has. */
    private function sharedNumbers(?int $novelId): Collection
    {
        return NovelChapter::query()
            ->when($novelId !== null, fn($q) => $q->where('novel_id', $novelId))
            ->where('blacklist', 0)
            ->select('novel_id', 'chapter', 'book')
            ->groupBy('novel_id', 'chapter', 'book')
            ->havingRaw('count(id) > 1')
            ->toBase()
            ->get();
    }

    /**
     * What remove() would do, changing nothing: every copy with the row that
     * stays for it, and how many rows are left alone. Within a (chapter,
     * book) group the rows are taken best first (downloaded, then earliest);
     * each is a copy of an already kept row or is kept itself.
     *
     * 'hide': the copy is blacklisted instead of soft-deleted. The TOC sync
     * matches rows by URL and does not see soft-deleted ones. The kept row
     * answers for its own URL; a copy under another URL has to stay as a
     * blacklisted row, or the next sync would add and download that page
     * again.
     *
     * @return array{copies: array<int, array{copy: NovelChapter, kept: NovelChapter, hide: bool}>, left: int}
     */
    public function plan(int $novelId): array
    {
        $numbers = $this->sharedNumbers($novelId)->pluck('chapter')->unique()->values()->all();
        if ($numbers === []) {
            return ['copies' => [], 'left' => 0];
        }

        // One query for all the numbers, partitioned by exact (chapter, book)
        // here, instead of one per group.
        $groups = NovelChapter::where('novel_id', $novelId)
            ->where('blacklist', 0)
            ->whereIn('chapter', $numbers)
            ->orderByDesc('status')
            ->orderBy('id')
            ->get(['id', 'chapter', 'book', 'status', 'url', 'label'])
            ->groupBy(fn($c) => $c->chapter . '|' . $c->book);

        $copies = [];
        $left = 0;
        foreach ($groups as $rows) {
            $kept = new Collection();
            foreach ($rows as $row) {
                $original = $kept->first(fn($k) => self::isCopyOf($row, $k));
                if ($original !== null) {
                    $copies[] = ['copy' => $row, 'kept' => $original, 'hide' => self::url($row) !== self::url($original)];
                } else {
                    $kept->push($row);
                }
            }
            $left += $kept->count() - 1;
        }

        return ['copies' => $copies, 'left' => $left];
    }

    /**
     * Are two rows of one (chapter, book) group the same chapter? Yes when
     * they are the same page, or carry the same label under a real number.
     * Chapter 0 means "no number", where equal labels ("Author's note") say
     * nothing. A row without a URL is no page, so two of them do not match
     * on that.
     */
    private static function isCopyOf(NovelChapter $row, NovelChapter $kept): bool
    {
        if (self::url($row) !== '' && self::url($row) === self::url($kept)) {
            return true;
        }

        return (float) $row->chapter !== 0.0 && self::label($row) === self::label($kept);
    }

    private static function url(NovelChapter $chapter): string
    {
        return trim((string) $chapter->url);
    }

    private static function label(NovelChapter $chapter): string
    {
        $label = (string) $chapter->label;

        // Invalid UTF-8 makes preg_replace return null: compare it as it is.
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $label) ?? $label));
    }

    /**
     * Point everything readers have on chapter $from at $to. Positions are
     * one row per series (or device), so only their chapter changes; the
     * query builder leaves updated_at alone, which stands in for the time of
     * a position without one. Returns the readers whose rows moved.
     *
     * @return int[]
     */
    private function moveReaders(int $from, int $to): array
    {
        $readers = $this->readState->moveChapter($from, $to);

        foreach ([
            ['bookmarks', 'novel_chapter_id'],
            ['reading_positions', 'novel_chapter_id'],
            ['reading_positions', 'prev_novel_chapter_id'],
            ['reading_device_positions', 'novel_chapter_id'],
        ] as [$table, $column]) {
            $rows = DB::table($table)->where($column, $from);
            $users = (clone $rows)->whereNotNull('user_id')->distinct()->pluck('user_id')->map(fn($id) => (int) $id)->all();
            $rows->update([$column => $to]);
            $readers = array_merge($readers, $users);
        }

        return $readers;
    }
}
