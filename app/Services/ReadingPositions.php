<?php

namespace App\Services;

use App\NovelChapter;
use App\ReadingDevicePosition;
use App\ReadingPosition;
use App\Support\CurrentReader;
use App\Support\ReadingClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The "latest position" of each series for each reader: which chapter was
 * read last, how far in, on which device and when — one reading_positions
 * row per (reader, novel). The readers use it to offer "read on Kindle 2
 * hours ago — go there?".
 *
 * Written by the read-state endpoints that mean "I am reading this here"
 * (progress, an explicit mark-read, opening a chapter in the web reader),
 * never by bulk marking. A device is whatever id the client generated for
 * itself.
 *
 * The row also keeps the position a write from ANOTHER device replaced
 * (prev_*: chapter, progress, device, time), so a device that has just made
 * itself the latest (the web reader records an open; the apps a page turn)
 * can still be offered where the other device was ("Jump to latest",
 * latestWithOther()). prev_* is always from a different device than the
 * current position. The reader is the current one (App\Support\CurrentReader) unless a
 * user id is passed, resolved per call: this service is held by controllers
 * across requests under Octane.
 */
class ReadingPositions
{
    public const HEADER_ID = 'X-Novarr-Device';
    public const HEADER_NAME = 'X-Novarr-Device-Name';
    public const COOKIE_ID = 'novarr_device';
    public const COOKIE_NAME = 'novarr_device_name';

    /** Set by the browser's JS, so never encrypted (AppServiceProvider). */
    public const COOKIES = [self::COOKIE_ID, self::COOKIE_NAME];

    public const MAX_NAME_LENGTH = 40;

    /**
     * The device a request comes from. Header first; body/query fields for
     * sendBeacon and plain links; cookies for page navigations. The first
     * source that carries a value wins. PHP has already URL-decoded cookie
     * values, so they are not decoded again.
     *
     * @return array{id: ?string, name: ?string}
     */
    public function device(Request $request): array
    {
        $id = $this->firstValue($request, self::HEADER_ID, 'device', self::COOKIE_ID);
        $id = is_string($id) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id) ? $id : null;
        if ($id === null) {
            // A name without an id can't be told apart from this device's own.
            return ['id' => null, 'name' => null];
        }

        return ['id' => $id, 'name' => $this->cleanName($this->firstValue($request, self::HEADER_NAME, 'device_name', self::COOKIE_NAME))];
    }

    private function firstValue(Request $request, string $header, string $field, string $cookie): mixed
    {
        foreach ([$request->header($header), $request->input($field), $request->cookie($cookie)] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function cleanName(mixed $name): ?string
    {
        if (!is_string($name)) {
            return null;
        }
        // Invalid UTF-8 makes preg_replace return null: no name.
        $name = preg_replace('/\p{Cc}+/u', '', $name);
        if ($name === null) {
            return null;
        }
        $name = trim(mb_substr(trim($name), 0, self::MAX_NAME_LENGTH));

        return $name === '' ? null : $name;
    }

    /**
     * Record that $chapter was being read at $at. Applies only when $at is
     * not older than the stored position, so a write replayed from an
     * offline queue never moves the series back. Never throws: losing a
     * position must not fail the progress write that triggered it.
     *
     * $client (App\Support\ReadingClient) stores the address, client
     * description and public flag with the position, under the same rule
     * (an offline replay carries the address of the request that delivered
     * it). Without one they are stored empty.
     *
     * When the write comes from another device than the stored position (no
     * id counts as different from an id; two without one as the same), the
     * stored position moves into prev_* in the same statement; a write from
     * the same device leaves prev_* alone.
     *
     * @param array{id: ?string, name: ?string} $device
     */
    public function record(NovelChapter $chapter, ?int $progress, Carbon $at, array $device, ?int $userId = null, ?ReadingClient $client = null): void
    {
        try {
            $userId = $userId ?? app(CurrentReader::class)->id();
            $novelId = (int) $chapter->novel_id;
            $values = [
                'novel_chapter_id' => (int) $chapter->id,
                'progress' => $progress === null ? null : max(0, min(100, $progress)),
                'device_id' => $device['id'] ?? null,
                'device_name' => ($device['id'] ?? null) === null ? null : ($device['name'] ?? null),
                // Stored to the second, like chapter_reads.progress_at.
                'recorded_at' => $at->copy()->startOfSecond(),
                'ip' => $client?->ip,
                'client' => $client?->client,
                'public' => $client?->public ?? false,
            ];

            $this->recordDevice($userId, $novelId, $values);

            // Conditional update first: the age check and the write are one
            // statement, so two racing writes cannot both win.
            if ($this->updateIfNotNewer($userId, $novelId, $values) > 0) {
                return;
            }
            if (ReadingPosition::where('user_id', $userId)->where('novel_id', $novelId)->exists()) {
                return; // A newer position is stored.
            }

            try {
                ReadingPosition::create(['user_id' => $userId, 'novel_id' => $novelId] + $values);
            } catch (UniqueConstraintViolationException) {
                // Another write created the row first: apply ours if it's newer.
                $this->updateIfNotNewer($userId, $novelId, $values);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * This device's own place (reading_device_positions), under the same
     * not-older rule per device. Never throws.
     */
    private function recordDevice(int $userId, int $novelId, array $values): void
    {
        try {
            $key = ['user_id' => $userId, 'novel_id' => $novelId, 'device_id' => $values['device_id'] ?? ''];
            $row = [
                'device_name' => $values['device_name'],
                'novel_chapter_id' => $values['novel_chapter_id'],
                'progress' => $values['progress'],
                'recorded_at' => $values['recorded_at'],
            ];
            $update = fn() => ReadingDevicePosition::where($key)
                ->where(fn($q) => $q->whereNull('recorded_at')->orWhere('recorded_at', '<=', $values['recorded_at']))
                ->update($row + ['updated_at' => now()]);
            if ($update() > 0 || ReadingDevicePosition::where($key)->exists()) {
                return;
            }
            try {
                ReadingDevicePosition::create($key + $row);
            } catch (UniqueConstraintViolationException) {
                $update();
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The furthest place (in reading order, NovelChapter::scopeOrdered())
     * any device OTHER than $deviceId has reached in the series, as
     * present() gives it plus `ahead`: further on than where the asking
     * device is — $chapterId at $progress when given (null = 0), else that
     * device's own stored place (none = ahead). Same chapter: ahead when
     * its progress is higher. Null when no other device has a place (or
     * their chapters are gone). Ties on the chapter go to the higher
     * progress, then the newer write.
     *
     * Unlike latest() this ignores which device wrote last, so a device
     * that just opened an old chapter never sends the others back there.
     */
    public function furthest(int $novelId, ?string $deviceId, ?int $chapterId = null, ?int $progress = null, ?int $userId = null): ?array
    {
        $userId = $userId ?? app(CurrentReader::class)->id();
        $rows = ReadingDevicePosition::where('user_id', $userId)->where('novel_id', $novelId)->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $mine = $deviceId === null ? null : $rows->firstWhere('device_id', $deviceId);
        $others = $rows->reject(fn($r) => $deviceId !== null && $r->device_id === $deviceId);
        if ($others->isEmpty()) {
            return null;
        }

        $ids = $others->pluck('novel_chapter_id')->push($chapterId ?? $mine?->novel_chapter_id)->filter()->unique()->values();
        $chapters = NovelChapter::whereIn('id', $ids)->where('novel_id', $novelId)->where('blacklist', 0)
            ->get(['id', 'book', 'sort_key', 'chapter'])->keyBy('id');

        $best = null;
        foreach ($others as $row) {
            $chapter = $chapters->get($row->novel_chapter_id);
            if ($chapter === null) {
                continue;
            }
            if ($best === null || $this->compare($chapter, $row, $best[0], $best[1]) > 0) {
                $best = [$chapter, $row];
            }
        }
        if ($best === null) {
            return null;
        }
        [$chapter, $row] = $best;
        $out = $this->present($novelId, $row->novel_chapter_id, $row->progress, $row->device_id === '' ? null : $row->device_id, $row->device_name, $row->recorded_at ?? $row->updated_at);
        if ($out === null) {
            return null;
        }

        $refId = $chapterId ?? $mine?->novel_chapter_id;
        $refProgress = $chapterId !== null ? ($progress ?? 0) : ($mine?->progress ?? 0);
        $ref = $refId === null ? null : ($chapters->get($refId) ?? NovelChapter::whereKey($refId)->where('novel_id', $novelId)->first(['id', 'book', 'sort_key', 'chapter']));
        if ($ref === null) {
            $out['ahead'] = true;
        } elseif ((int) $ref->id === (int) $chapter->id) {
            $out['ahead'] = $row->progress !== null && $row->progress > $refProgress;
        } else {
            $out['ahead'] = $this->order($chapter) > $this->order($ref);
        }

        return $out;
    }

    /** -1 / 0 / 1: place ($a, $ra) against ($b, $rb) — reading order, then progress, then time. */
    private function compare(NovelChapter $a, ReadingDevicePosition $ra, NovelChapter $b, ReadingDevicePosition $rb): int
    {
        return [$this->order($a), $ra->progress ?? 0, $ra->recorded_at?->getTimestamp() ?? 0]
            <=> [$this->order($b), $rb->progress ?? 0, $rb->recorded_at?->getTimestamp() ?? 0];
    }

    /** The ordered() sort tuple (book, sort_key NULLS FIRST, chapter, id), comparable with <=>. */
    private function order(NovelChapter $c): array
    {
        return [(int) $c->book, $c->sort_key === null ? 0 : 1, (float) ($c->sort_key ?? 0), (float) $c->chapter, (int) $c->id];
    }

    private function updateIfNotNewer(int $userId, int $novelId, array $values): int
    {
        return ReadingPosition::where('user_id', $userId)
            ->where('novel_id', $novelId)
            ->where(fn($q) => $q->whereNull('recorded_at')->orWhere('recorded_at', '<=', $values['recorded_at']))
            ->update($this->previousOf($values['device_id']) + $values + ['updated_at' => now()]);
    }

    /**
     * SET expressions keeping the stored position in prev_* when the write
     * comes from another device. They come FIRST in the statement: MySQL /
     * MariaDB evaluate SET assignments left to right (a column assigned
     * earlier is seen with its new value), SQLite reads the old row for
     * every expression; with prev_* ahead of the current columns both see
     * the old values. The device id is validated by device() (8-64 of
     * [A-Za-z0-9_-]) and quoted besides.
     *
     * @return array<string, \Illuminate\Contracts\Database\Query\Expression>
     */
    private function previousOf(?string $deviceId): array
    {
        $otherDevice = $deviceId === null
            ? 'device_id IS NOT NULL'
            : '(device_id IS NULL OR device_id <> ' . DB::connection()->getPdo()->quote($deviceId) . ')';

        $out = [];
        foreach (['novel_chapter_id', 'progress', 'device_id', 'device_name', 'recorded_at'] as $column) {
            $out['prev_' . $column] = DB::raw("CASE WHEN {$otherDevice} THEN {$column} ELSE prev_{$column} END");
        }

        return $out;
    }

    /**
     * The series' latest position, as served by GET /api/v1/novels/{id}/position
     * (without `url`), or null when there is none or its chapter is gone,
     * soft-deleted or blacklisted. Two primary-key/unique lookups.
     */
    public function latest(int $novelId, ?int $userId = null): ?array
    {
        $row = $this->row($novelId, $userId);

        return $row ? $this->present($novelId, $row->novel_chapter_id, $row->progress, $row->device_id, $row->device_name, $row->recorded_at ?? $row->updated_at) : null;
    }

    /**
     * GET /api/v1/novels/{id}/position: {position, other}. `other` is the
     * position another device left (prev_*), offered only to the device
     * that holds the latest position ($deviceId, the asking device; none =
     * no `other`), with the same fields as `position` plus `ahead`: it is
     * further on in the series (a later chapter in reading order, or the
     * same chapter at a higher progress). Null when there is none or its
     * chapter is gone, soft-deleted or blacklisted.
     *
     * @return array{position: ?array, other: ?array}
     */
    public function latestWithOther(int $novelId, ?string $deviceId, ?int $userId = null): array
    {
        $row = $this->row($novelId, $userId);
        $position = $row ? $this->present($novelId, $row->novel_chapter_id, $row->progress, $row->device_id, $row->device_name, $row->recorded_at ?? $row->updated_at) : null;

        $other = null;
        if ($position !== null && $deviceId !== null && $row->device_id === $deviceId && $row->prev_novel_chapter_id !== null) {
            $other = $this->present($novelId, $row->prev_novel_chapter_id, $row->prev_progress, $row->prev_device_id, $row->prev_device_name, $row->prev_recorded_at);
            if ($other !== null) {
                $other['ahead'] = $this->isAhead($novelId, $other, $position);
            }
        }

        return ['position' => $position, 'other' => $other];
    }

    /** Is $other further on in the series than $current (reading order: NovelChapter::scopeRelativeTo())? */
    private function isAhead(int $novelId, array $other, array $current): bool
    {
        if ($other['chapter_id'] === $current['chapter_id']) {
            return $other['progress'] !== null && $other['progress'] > ($current['progress'] ?? 0);
        }
        $currentChapter = NovelChapter::find($current['chapter_id']);

        return $currentChapter !== null && NovelChapter::whereKey($other['chapter_id'])
            ->where('novel_id', $novelId)
            ->relativeTo($currentChapter, '>')
            ->exists();
    }

    /**
     * When the reader's position in each series was recorded, keyed by novel
     * id (as stored, in the app timezone) — the API summaries' position_at.
     * Series without one are absent. One statement.
     *
     * @return array<int, string>
     */
    public function recordedTimes(?int $userId = null): array
    {
        return ReadingPosition::where('user_id', $userId ?? app(CurrentReader::class)->id())
            ->whereNotNull('recorded_at')
            ->toBase()
            ->pluck('recorded_at', 'novel_id')
            ->all();
    }

    private function row(int $novelId, ?int $userId): ?ReadingPosition
    {
        return ReadingPosition::where('user_id', $userId ?? app(CurrentReader::class)->id())
            ->where('novel_id', $novelId)
            ->first();
    }

    /** A position as the API serves it, or null when its chapter is gone, soft-deleted or blacklisted. */
    private function present(int $novelId, ?int $chapterId, ?int $progress, ?string $deviceId, ?string $deviceName, ?Carbon $at): ?array
    {
        if ($chapterId === null) {
            return null;
        }
        $chapter = NovelChapter::whereKey($chapterId)
            ->where('novel_id', $novelId)
            ->where('blacklist', 0)
            ->first(['id', 'novel_id', 'chapter', 'book', 'number', 'part', 'label', 'status']);
        if ($chapter === null) {
            return null;
        }

        return [
            'chapter_id' => (int) $chapter->id,
            'chapter_label' => $chapter->label ?: null,
            'chapter_number' => $chapter->displayNumber(),
            'progress' => $progress === null ? null : (int) $progress,
            'downloaded' => (bool) $chapter->status,
            'device_id' => $deviceId,
            'device_name' => $deviceName,
            'at' => $at?->copy()->utc()->toIso8601String(),
            'age_seconds' => $at ? max(0, (int) $at->diffInSeconds(now(), false)) : 0,
        ];
    }

    /**
     * furthest() relative to $chapter (opened, at its stored progress) with
     * the web reader URL — the readers' `furthest_position`.
     */
    public function furthestForWeb(NovelChapter $chapter, ?string $deviceId, ?int $userId = null): ?array
    {
        $position = $this->furthest((int) $chapter->novel_id, $deviceId, (int) $chapter->id, $chapter->readProgress() ?? 0, $userId);
        if ($position !== null) {
            $position['url'] = route('chapters.show', $position['chapter_id']);
        }

        return $position;
    }

    /** latest() plus the chapter's web reader URL — the readers' `latest_position`. */
    public function latestForWeb(int $novelId, ?int $userId = null): ?array
    {
        $position = $this->latest($novelId, $userId);
        if ($position !== null) {
            $position['url'] = route('chapters.show', $position['chapter_id']);
        }

        return $position;
    }
}
