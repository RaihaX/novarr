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
        // An audiobook often carries this name (the same container as .m4a);
        // a film does too, so it is taken only when it holds sound alone
        // (soundOnly()).
        'mp4' => 'audio/mp4',
        'mp3' => 'audio/mpeg',
        'aac' => 'audio/aac',
        'ogg' => 'audio/ogg',
        'opus' => 'audio/ogg',
        'flac' => 'audio/flac',
    ];

    /** Pictures in an audiobook's folder taken as its cover (in this order), when the files carry none. */
    public const COVER_NAMES = ['cover', 'folder', 'front', 'albumart', 'albumartlarge'];

    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /**
     * The cache key of novelMap(), novelParts() and booksWithForeignAudiobook()
     * (built together); dropped by every App\Audiobook change (save, soft
     * delete, restore). v4: parts' foreign_language is the language tag
     * (AudiobookLanguage::tag()), and the foreign set was added.
     */
    private const NOVEL_MAP_KEY = 'audiobooks.novel_map.v4';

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

    /** Extensions that are a film's as often as an audiobook's: taken only without moving pictures. */
    public const VIDEO_CONTAINERS = ['mp4'];

    /**
     * A probed file's answer (AudioProbe::probe()), refused when the file is
     * a video under a name videos use (.mp4): its sound alone would import
     * and play, but a film dropped into the inbox is not an audiobook. An
     * embedded cover is not a video (has_video is false for it), and the
     * audio-only names (.m4b, .m4a …) are taken as before whatever they hold.
     *
     * @throws ProbeFailed
     */
    public static function soundOnly(string $path, array $probe): array
    {
        if (($probe['has_video'] ?? false) && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::VIDEO_CONTAINERS, true)) {
            throw new ProbeFailed('it is a video, not an audiobook (an .mp4 is taken when it holds sound only)');
        }

        return $probe;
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
     * null), foreign_language (its language tag, AudiobookLanguage::tag():
     * "German", or "English" beside a German one on the same book, else
     * null)}; soft-deleted ones left out. Cached with novelMap().
     *
     * @return array<int, list<array{id: int, title: string, duration_ms: int, series_index: ?float, foreign_language: ?string}>>
     */
    public static function novelParts(): array
    {
        return self::maps()['parts'];
    }

    /**
     * The books that have an audiobook (not soft-deleted) in another known
     * language than the library's: novel_id => true. Their audiobooks in
     * the library's language show its name as their tag
     * (AudiobookLanguage::tagCode()). Cached with novelMap().
     *
     * @return array<int, true>
     */
    public static function booksWithForeignAudiobook(): array
    {
        return self::maps()['foreign_books'];
    }

    /**
     * The maps from one statement, cached forever (forgetNovelMap() drops them).
     *
     * @return array{first: array<int, array{id: int, duration_ms: int}>, parts: array<int, list<array{id: int, title: string, duration_ms: int, series_index: ?float, foreign_language: ?string}>>, foreign_books: array<int, true>}
     */
    private static function maps(): array
    {
        return Cache::rememberForever(self::NOVEL_MAP_KEY, function () {
            $first = [];
            $parts = [];
            $rows = Audiobook::query()->whereNotNull('novel_id')->listeningOrder()
                ->get(['id', 'novel_id', 'title', 'duration_ms', 'series_index', 'language']);
            // First the books with an audiobook in another language: the tag
            // of each of their audiobooks depends on it.
            $foreignBooks = [];
            foreach ($rows as $row) {
                if (AudiobookLanguage::foreignCode($row->language) !== null) {
                    $foreignBooks[(int) $row->novel_id] = true;
                }
            }
            // Books whose "first" so far is in another language than the library's.
            $foreignFirst = [];
            foreach ($rows as $row) {
                $novelId = (int) $row->novel_id;
                $foreign = AudiobookLanguage::foreignCode($row->language) !== null;
                // The tag the apps show: "German" for one in another language,
                // "English" beside it on the same book, else null.
                $tag = AudiobookLanguage::tag($row->language, $novelId, $foreignBooks);
                // The book's Listen button opens its first audiobook: one in the
                // library's language when it has one, not a German copy that
                // happens to sort first.
                if (!isset($first[$novelId]) || (isset($foreignFirst[$novelId]) && !$foreign)) {
                    $first[$novelId] = ['id' => (int) $row->id, 'duration_ms' => (int) $row->duration_ms];
                    if ($foreign) {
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
                    'foreign_language' => $tag,
                ];
            }

            return ['first' => $first, 'parts' => $parts, 'foreign_books' => $foreignBooks];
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

    /**
     * A whole book's length, rounded to the NEAREST minute: 95 s → "2 min",
     * 3,570 s → "1 h" (under a minute: "45 s"). The player's header, next to
     * a slider that shows the seconds; humanDuration() rounds down, as the
     * "… left" lines want. Mirrored by humanLength() in audiobook-player-logic.js.
     */
    public static function humanLength(int $ms): string
    {
        $seconds = intdiv(max(0, $ms), 1000);
        if ($seconds < 60) {
            return "{$seconds} s";
        }
        $total = (int) round($seconds / 60);
        $hours = intdiv($total, 60);
        $minutes = $total % 60;
        if ($hours > 0) {
            return $minutes > 0 ? "{$hours} h {$minutes} min" : "{$hours} h";
        }

        return "{$minutes} min";
    }

    /**
     * Whether an audiobook's tracks are its files ("parts") rather than
     * chapter marks: recorded at import (chapters_source 'files'); for books
     * imported before that was recorded, one track per file starting where
     * each file starts. Audible's or the files' own chapters are chapters.
     */
    public static function tracksAreParts(Audiobook $audiobook): bool
    {
        if ($audiobook->chapters_source !== null) {
            return $audiobook->chapters_source === 'files';
        }
        $partStarts = $audiobook->parts->pluck('start_ms')->map(fn($v) => (int) $v)->values()->all();

        return count($partStarts) > 1
            && $audiobook->chapters->pluck('start_ms')->map(fn($v) => (int) $v)->values()->all() === $partStarts;
    }

    /** "41234000" ms → "11 h 27 min" (under an hour: "27 min"; under a minute: "45 s"). Rounds down. */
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
