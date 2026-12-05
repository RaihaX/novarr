<?php

namespace App\Services;

use App\NovelChapter;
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
