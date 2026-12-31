<?php

namespace App\Books;

use App\Novel;
use App\Setting;
use Illuminate\Support\Facades\Log;

/**
 * Books from the owner's Calibre-Web into the Books library. Calibre's
 * metadata is already curated, so a book is added straight away (no review):
 * title, authors, description, tags and cover from Calibre, chapters from
 * its ePub. Calibre's title is named the library's way like any import
 * (BookLibrary::naming(): "Evershore: Skyward Flight: Novella 3" is stored
 * as "Evershore", Calibre's own series winning over the title's). The
 * book remembers where it came from (source_ref
 * "calibre:{uuid}"), so it is never imported twice, also when the owner
 * deleted it (deleted books stay skipped).
 *
 * sync(): books added to Calibre since the last run (Calibre's ids only
 * grow; the high-water mark is the setting calibre_sync_after_id), oldest
 * first, so the mark only passes books that were tried. The very first run
 * only sets the mark, so turning sync on does not pull the whole library;
 * `--all` (everything) does that on purpose. A book whose import failed is
 * kept in the setting calibre_sync_retry and tried again on the next runs,
 * MAX_ATTEMPTS times in all.
 */
class CalibreImport
{
    public const MARK = 'calibre_sync_after_id';

    /** Setting: books that failed, as JSON {"calibre id": attempts so far}. */
    public const RETRY = 'calibre_sync_retry';

    /** Tries a book gets before the sync gives up on it. */
    public const MAX_ATTEMPTS = 5;

    public const IMPORTED = 'imported';
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    /** Letters (normalised) a title needs before it can match a web novel loosely. */
    private const NEAR_MIN_LENGTH = 15;

    /** similar_text percentage at which two long titles are the same work. */
    private const NEAR_SIMILARITY = 92;

    /** @var ?array<string, int> normalised web-novel titles => id, built once per instance */
    private ?array $webNovels = null;

    /** @var ?array<int, int> Calibre ids of books Novarr sent there => novel id */
    private ?array $sent = null;

    /** @var ?array<string, int> Calibre uuids already imported => id, kept current by import() */
    private ?array $imported = null;

    public function __construct(private CalibreWeb $calibre, private BookLibrary $library)
    {
    }

    /**
     * The web novel in the library this Calibre book is a copy of, or null.
     * Calibre often holds a web novel split into volumes ("Shadow Slave
     * Vol. 3", "Book 2: …", "Chapters 1-200"), so it compares the title, the
     * title without its volume numbering or subtitle, and the Calibre series.
     */
    public function webNovelFor(array $entry): ?Novel
    {
        if ($this->webNovels === null) {
            $this->webNovels = [];
            foreach (Novel::where('medium', Novel::MEDIUM_NOVEL)->orderBy('id')->get(['id', 'name']) as $novel) {
                $this->webNovels[\App\Services\DuplicateSeries::normalize((string) $novel->name)] ??= (int) $novel->id;
            }
            unset($this->webNovels['']);
        }

        $keys = [];
        foreach (self::titleVariants($entry) as $variant) {
            $key = \App\Services\DuplicateSeries::normalize($variant);
            if ($key !== '' && isset($this->webNovels[$key])) {
                return Novel::find($this->webNovels[$key]);
            }
            $keys[] = $key;
        }

        // Near misses: a misspelt copy ("Patriach") or the web novel's
        // subtitle alone ("Circle of Inevitability" for "Lord of Mysteries 2
        // Circle of Inevitability"). Short titles never match this way.
        foreach (array_filter($keys, fn($k) => strlen($k) >= self::NEAR_MIN_LENGTH) as $key) {
            foreach ($this->webNovels as $webKey => $id) {
                if (strlen($webKey) < self::NEAR_MIN_LENGTH) {
                    continue;
                }
                similar_text($key, $webKey, $percent);
                if ($percent >= self::NEAR_SIMILARITY || str_contains($webKey, $key)) {
                    return Novel::find($id);
                }
            }
        }

        return null;
    }

    /** @return string[] the title, without volume numbering, without its subtitle, and the series */
    public static function titleVariants(array $entry): array
    {
        $title = trim((string) ($entry['title'] ?? ''));
        $base = $title;
        $patterns = [
            '/\s*[\(\[]?\s*(?:ch(?:apters?)?\.?|c\.)\s*\d+\s*(?:-|–|to)\s*\d+.*$/iu',   // "Chapters 1-200"
            '/\s*[\(\[,:\-–—]*\s*\b(?:vol(?:ume)?|book|bk|part|tome)\.?\s*(?:\d+|[ivxlc]+|one|two|three|four|five|six|seven|eight|nine|ten)\b.*$/iu',
            '/\s*#\s*\d+(?:\.\d+)?\s*$/u',                                                // "Title #3"
            '/\s+\d+(?:\.\d+)?\s*$/u',                                                     // "Title 3"
        ];
        foreach ($patterns as $pattern) {
            $base = trim(preg_replace($pattern, '', $base) ?? $base);
        }
        $noSubtitle = trim(preg_split('/\s*:\s+/u', $base)[0]);

        return array_values(array_unique(array_filter([
            $title, $base, $noSubtitle, trim((string) ($entry['series'] ?? '')),
        ], fn($t) => mb_strlen($t) >= 3)));
    }

    /**
     * Calibre uuids already in the library (deleted ones included) => novel
     * id: books imported from Calibre (source_ref), and books Novarr sent to
     * Calibre (calibre_uuid, App\Books\CalibrePush). Whatever their medium
     * now: a book found to be a web novel and moved to Novels stays known.
     */
    public static function importedUuids(bool $withDeleted = true): array
    {
        $query = fn() => $withDeleted ? Novel::withTrashed() : Novel::query();

        $imported = $query()->where('source_ref', 'like', BookLibrary::CALIBRE_REF . '%')
            ->pluck('id', 'source_ref')
            ->mapWithKeys(fn($id, $ref) => [substr((string) $ref, strlen(BookLibrary::CALIBRE_REF)) => (int) $id])
            ->all();
        $sent = $query()->whereNotNull('calibre_uuid')->pluck('id', 'calibre_uuid')->map(fn($id) => (int) $id)->all();

        return $imported + $sent;
    }

    /** Calibre book ids Novarr sent there (CalibrePush) => novel id: never imported back. */
    public static function sentIds(): array
    {
        return Novel::withTrashed()->whereNotNull('calibre_id')->pluck('id', 'calibre_id')->map(fn($id) => (int) $id)->all();
    }

    /**
     * Add one Calibre book.
     *
     * @return array{result: string, novel: ?Novel, message: string}
     */
    public function import(array $entry, bool $force = false): array
    {
        $uuid = (string) ($entry['uuid'] ?? '');
        $this->imported ??= self::importedUuids();
        $this->sent ??= self::sentIds();
        if ($uuid !== '' && ($id = ($this->imported[$uuid] ?? null)) !== null) {
            return ['result' => self::SKIPPED, 'novel' => Novel::withTrashed()->find($id), 'message' => 'already in the library'];
        }
        if (!empty($entry['id']) && ($id = ($this->sent[(int) $entry['id']] ?? null)) !== null) {
            return ['result' => self::SKIPPED, 'novel' => Novel::withTrashed()->find($id), 'message' => 'sent to Calibre from Novarr'];
        }
        if (empty($entry['epub_href'])) {
            return ['result' => self::SKIPPED, 'novel' => null, 'message' => 'no ePub in Calibre'];
        }
        // A web novel the library already follows is not added again as a book.
        if (!$force && ($webNovel = $this->webNovelFor($entry)) !== null) {
            return ['result' => self::SKIPPED, 'novel' => $webNovel, 'message' => "a web novel in the library: {$webNovel->name}"];
        }

        try {
            $file = $this->calibre->downloadEpub($entry);
        } catch (\Throwable $e) {
            return ['result' => self::FAILED, 'novel' => null, 'message' => $e->getMessage()];
        }

        try {
            $details = [
                'title' => $entry['title'],
                'author' => implode(', ', (array) $entry['authors']),
                'source_ref' => $uuid !== '' ? BookLibrary::CALIBRE_REF . $uuid : null,
            ];
            if (!empty($entry['description'])) {
                $details['description'] = $entry['description'];
            }
            if (!empty($entry['tags'])) {
                $details['genres'] = $entry['tags'];
            }
            // Calibre's series is curated: it wins over the ePub's own.
            if (trim((string) ($entry['series'] ?? '')) !== '') {
                $details['series'] = $entry['series'];
                $details['series_index'] = $entry['series_index'] ?? null;
                $details['series_source'] = BookSeries::CALIBRE;
            }
            if ($cover = $this->calibre->cover($entry)) {
                $details['cover_bytes'] = $cover;
            }

            // Only a book Calibre has no description for asks the catalogues.
            $outcome = $this->library->import($file, $entry['title'] . '.epub', $force, empty($entry['description']), $details);
        } catch (EpubException $e) {
            return ['result' => self::FAILED, 'novel' => null, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            Log::error("Calibre import of “{$entry['title']}” failed: " . $e->getMessage());

            return ['result' => self::FAILED, 'novel' => null, 'message' => $e->getMessage()];
        } finally {
            @unlink($file);
        }

        if ($uuid !== '' && $outcome['result'] === BookLibrary::CREATED) {
            $this->imported[$uuid] = (int) $outcome['novel']->id;
        }

        return match ($outcome['result']) {
            BookLibrary::CREATED => ['result' => self::IMPORTED, 'novel' => $outcome['novel'], 'message' => 'imported'],
            BookLibrary::EXISTING => ['result' => self::SKIPPED, 'novel' => $outcome['novel'], 'message' => 'the same file is already in the library'],
            default => ['result' => self::SKIPPED, 'novel' => $outcome['novel'], 'message' => 'a book with this title is already in the library'],
        };
    }

    /** What import() would do, without downloading anything. */
    public function preview(array $entry): array
    {
        $this->imported ??= self::importedUuids();
        $this->sent ??= self::sentIds();
        if (isset($this->imported[(string) ($entry['uuid'] ?? '')]) || isset($this->sent[(int) ($entry['id'] ?? 0)])) {
            return ['result' => self::SKIPPED, 'novel' => null, 'message' => 'already in the library'];
        }
        if (empty($entry['epub_href'])) {
            return ['result' => self::SKIPPED, 'novel' => null, 'message' => 'no ePub in Calibre'];
        }
        if (($webNovel = $this->webNovelFor($entry)) !== null) {
            return ['result' => self::SKIPPED, 'novel' => $webNovel, 'message' => "a web novel in the library: {$webNovel->name}"];
        }

        return ['result' => self::IMPORTED, 'novel' => null, 'message' => 'would import'];
    }

    /**
     * Import what is new in Calibre, and the books that failed before.
     *
     * @param  bool  $all  the whole library, not just what is past the mark
     * @param  ?int  $limit  stop after this many imports; the new books not reached stay new
     * @param  ?callable  $progress  fn(array $entry, array $outcome)
     * @return array{imported: int, skipped: int, failed: int, mark_set: bool, gave_up: string[]}  gave_up: titles not tried again
     */
    public function sync(bool $all = false, ?int $limit = null, bool $dryRun = false, ?callable $progress = null): array
    {
        $counts = ['imported' => 0, 'skipped' => 0, 'failed' => 0, 'mark_set' => false, 'gave_up' => []];
        $mark = Setting::get(self::MARK);

        if ($all) {
            return $this->syncAll($mark === null ? null : (int) $mark, $limit, $dryRun, $progress, $counts);
        }
        if ($mark !== null) {
            return $this->syncNew((int) $mark, $limit, $dryRun, $progress, $counts);
        }

        // First run: only remember where "new" starts.
        foreach ($this->entries() as $entry) {
            if (($id = (int) ($entry['id'] ?? 0)) > 0) {
                if (!$dryRun) {
                    Setting::put(self::MARK, (string) $id);
                    $counts['mark_set'] = true;
                }
                break;
            }
        }

        return $counts;
    }

    /** The books past the mark and the ones to retry, oldest first (so the retries come first). */
    private function syncNew(int $mark, ?int $limit, bool $dryRun, ?callable $progress, array $counts): array
    {
        $retry = self::retryList();
        $floor = $retry === [] ? $mark : min($mark, min(array_keys($retry)) - 1);

        $found = [];
        $listed = false;
        foreach ($this->entries() as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            if ($id === 0) {
                continue;
            }
            $listed = true;
            if ($id <= $floor) {
                break;
            }
            if ($id > $mark || isset($retry[$id])) {
                $found[$id] = $entry;
            }
        }
        ksort($found);

        // Failed before and no longer in Calibre: nothing left to retry.
        if (!$dryRun && $listed && ($kept = array_intersect_key($retry, $found)) !== $retry) {
            self::storeRetryList($retry = $kept);
        }

        foreach ($found as $id => $entry) {
            if ($limit !== null && $counts['imported'] >= $limit) {
                break;
            }
            if ($dryRun) {
                $outcome = $this->preview($entry);
            } elseif (($retry[$id] ?? 0) >= self::MAX_ATTEMPTS) {
                // The run was killed during its last try.
                $counts['gave_up'][] = $this->giveUp($entry, 'the import did not finish');
                unset($retry[$id]);
                self::storeRetryList($retry);
                continue;
            } else {
                // Noted before the try, so a book that kills the run (out of
                // memory) is counted too and cannot block the others for ever.
                $retry[$id] = ($retry[$id] ?? 0) + 1;
                self::storeRetryList($retry);
                if ($id > $mark) {
                    Setting::put(self::MARK, (string) ($mark = $id));
                }
                $outcome = $this->import($entry);
                $this->settle($entry, $outcome, $retry, $counts);
            }

            $counts[$outcome['result']]++;
            if ($progress) {
                $progress($entry, $outcome);
            }
        }

        return $counts;
    }

    /** Every book in Calibre, newest first. */
    private function syncAll(?int $mark, ?int $limit, bool $dryRun, ?callable $progress, array $counts): array
    {
        $retry = self::retryList();
        $highest = (int) $mark;
        $newLeft = false;

        foreach ($this->entries() as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            $highest = max($highest, $id);
            if ($limit !== null && $counts['imported'] >= $limit) {
                // Books past the mark were not reached: it stays, so the next run still sees them as new.
                $newLeft = $mark !== null && $id > $mark;
                break;
            }

            $outcome = $dryRun ? $this->preview($entry) : $this->import($entry);
            if (!$dryRun && $id > 0) {
                if ($outcome['result'] === self::FAILED) {
                    $retry[$id] = ($retry[$id] ?? 0) + 1;
                }
                if (isset($retry[$id])) {
                    $this->settle($entry, $outcome, $retry, $counts);
                }
            }
            $counts[$outcome['result']]++;
            if ($progress) {
                $progress($entry, $outcome);
            }
        }

        // The mark only moves forward, and only on a real run.
        if (!$dryRun && !$newLeft && $highest > (int) $mark) {
            Setting::put(self::MARK, (string) $highest);
            $counts['mark_set'] = $mark === null;
        }

        return $counts;
    }

    /** Calibre's books, newest first, page after page (a page can be empty: other languages are left out). */
    private function entries(): \Generator
    {
        $offset = 0;
        do {
            $page = $this->calibre->recent($offset);
            foreach ($page['entries'] as $entry) {
                yield $entry;
            }
            $more = $page['next'] !== null && $page['next'] > $offset;
            $offset = $page['next'];
        } while ($more);
    }

    /** After a try: only a failed book with tries left stays on the retry list. */
    private function settle(array $entry, array $outcome, array &$retry, array &$counts): void
    {
        $id = (int) $entry['id'];
        if ($outcome['result'] !== self::FAILED) {
            unset($retry[$id]);
        } elseif ($retry[$id] >= self::MAX_ATTEMPTS) {
            unset($retry[$id]);
            $counts['gave_up'][] = $this->giveUp($entry, $outcome['message']);
        }
        self::storeRetryList($retry);
    }

    private function giveUp(array $entry, string $reason): string
    {
        Log::warning("Calibre import of “{$entry['title']}” (Calibre id {$entry['id']}) given up after " . self::MAX_ATTEMPTS . " tries: {$reason}");

        return (string) $entry['title'];
    }

    /** @return array<int, int> Calibre id => tries so far */
    public static function retryList(): array
    {
        $list = json_decode((string) Setting::get(self::RETRY, ''), true);

        return is_array($list) ? array_map('intval', $list) : [];
    }

    /** @param  array<int, int>  $list */
    private static function storeRetryList(array $list): void
    {
        Setting::put(self::RETRY, $list === [] ? '' : json_encode((object) $list));
    }
}
