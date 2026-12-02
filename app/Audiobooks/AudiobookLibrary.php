<?php

namespace App\Audiobooks;

use App\Audiobook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Where audiobooks live and what counts as one: the library root and the
 * drop-in folder (config novarr.audiobooks), the formats streamed as they
 * are, and the books' audiobook maps that every novel payload reads
 * (`audiobook` and `audiobooks` on the API's novel summaries): a book can
 * have several audiobooks (the parts of a collection), always in listening
 * order (App\Audiobook::scopeListeningOrder()).
 */
final class AudiobookLibrary
{
    /** Extension => the Content-Type it is streamed with (no transcoding in v1). */
    public const FORMATS = [
        'm4b' => 'audio/mp4',
        'm4a' => 'audio/mp4',
        'mp3' => 'audio/mpeg',
        'aac' => 'audio/aac',
        'ogg' => 'audio/ogg',
        'opus' => 'audio/ogg',
        'flac' => 'audio/flac',
    ];

    /** Pictures in an audiobook's folder taken as its cover (in this order), when the files carry none. */
    public const COVER_NAMES = ['cover', 'folder', 'front', 'albumart', 'albumartlarge'];

    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** The cache key of novelMap() and novelParts() (built together); dropped by every App\Audiobook change. */
    private const NOVEL_MAP_KEY = 'audiobooks.novel_map.v3';

    public static function root(): string
    {
        return rtrim((string) config('novarr.audiobooks.path', storage_path('app/audiobooks')), '/');
    }

    public static function inbox(): string
    {
        return rtrim((string) config('novarr.audiobooks.inbox', storage_path('app/audiobooks-inbox')), '/');
    }

    /** The inbox's folder for entries that could not be imported. */
    public static function failedDir(): string
    {
        return self::inbox() . '/' . AudiobookInbox::FAILED_DIR;
    }

    public static function isAudio(string $name): bool
    {
        return isset(self::FORMATS[strtolower(pathinfo($name, PATHINFO_EXTENSION))]);
    }

    public static function mimeFor(string $name): string
    {
        return self::FORMATS[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * Every book's first audiobook in listening order: novel_id => {id,
     * duration_ms} (soft-deleted audiobooks left out). Released apps read
     * it as a novel's `audiobook`, so it keeps this shape with one per book.
     * Cached until an audiobook changes, so a novel listing pays nothing
     * for it once warm (one statement cold).
     *
     * @return array<int, array{id: int, duration_ms: int}>
     */
    public static function novelMap(): array
    {
        return self::maps()['first'];
    }

    /**
     * Every book's audiobooks, in listening order: novel_id => list of {id,
     * title (the audiobook's own), duration_ms, series_index (float or
     * null)}; soft-deleted ones left out. Cached with novelMap().
     *
     * @return array<int, list<array{id: int, title: string, duration_ms: int, series_index: ?float}>>
     */
    public static function novelParts(): array
    {
        return self::maps()['parts'];
    }

    /**
     * Both maps from one statement, cached forever (forgetNovelMap() drops them).
     *
     * @return array{first: array<int, array{id: int, duration_ms: int}>, parts: array<int, list<array{id: int, title: string, duration_ms: int, series_index: ?float, foreign_language: ?string}>>}
     */
    private static function maps(): array
    {
        return Cache::rememberForever(self::NOVEL_MAP_KEY, function () {
            $first = [];
            $parts = [];
            $rows = Audiobook::query()->whereNotNull('novel_id')->listeningOrder()
                ->get(['id', 'novel_id', 'title', 'duration_ms', 'series_index', 'language']);
            // Books whose "first" so far is in another language than the library's.
            $foreignFirst = [];
            foreach ($rows as $row) {
                $novelId = (int) $row->novel_id;
                // "German" for one not in the library's language (the apps' tag), else null.
                $foreign = AudiobookLanguage::name(AudiobookLanguage::foreignCode($row->language));
                // The book's Listen button opens its first audiobook: one in the
                // library's language when it has one, not a German copy that
                // happens to sort first.
                if (!isset($first[$novelId]) || (isset($foreignFirst[$novelId]) && $foreign === null)) {
                    $first[$novelId] = ['id' => (int) $row->id, 'duration_ms' => (int) $row->duration_ms];
                    if ($foreign !== null) {
                        $foreignFirst[$novelId] = true;
                    } else {
                        unset($foreignFirst[$novelId]);
                    }
                }
                $parts[$novelId][] = [
                    'id' => (int) $row->id,
                    'title' => (string) $row->title,
                    'duration_ms' => (int) $row->duration_ms,
                    'series_index' => $row->series_index !== null ? (float) $row->series_index : null,
                    'foreign_language' => $foreign,
                ];
            }

            return ['first' => $first, 'parts' => $parts];
        });
    }

    public static function forgetNovelMap(): void
    {
        Cache::forget(self::NOVEL_MAP_KEY);
    }

    /** A book's first audiobook in listening order (not soft-deleted), or null. */
    public static function forNovel(int $novelId): ?Audiobook
    {
        return Audiobook::where('novel_id', $novelId)->listeningOrder()->first();
    }

    /**
     * Every audiobook of a book (not soft-deleted), in listening order.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Audiobook>
     */
    public static function allForNovel(int $novelId): Collection
    {
        return Audiobook::where('novel_id', $novelId)->listeningOrder()->get();
    }

    /** "41234000" ms → "11 h 27 min" (under an hour: "27 min"; under a minute: "45 s"). */
    public static function humanDuration(int $ms): string
    {
        $seconds = intdiv(max(0, $ms), 1000);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        if ($hours > 0) {
            return $minutes > 0 ? "{$hours} h {$minutes} min" : "{$hours} h";
        }
        if ($minutes > 0) {
            return "{$minutes} min";
        }

        return ($seconds % 60) . ' s';
    }
}
