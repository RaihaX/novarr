<?php

namespace App\Comics;

use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookUploads;
use App\Audiobooks\UploadRefused;
use App\ComicUpload;
use App\Downloads\ComicIssueFinder;
use App\Services\DuplicateSeries;
use App\Jobs\ScanComics;
use App\Novel;
use App\NovelChapter;
use App\Support\ChunkedFile;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * The owner's own comic files, uploaded from the web (owner only):
 * "Upload issues" on a comic series' page (bound to that series) and
 * "Upload a comic" on Manage comics / Discover (not bound).
 *
 *   1. create()    one file: its name (cleaned, display only), its size
 *                  (novarr.comics.upload_max_mb), its kind by extension (a
 *                  comic file the inbox takes: ComicLibrary::EXTENSIONS), the
 *                  series (a comic); free space on the inbox's drive.
 *   2. putChunk()  the audiobook upload's chunk mechanics (App\Support\
 *                  ChunkedFile): each chunk at its offset of
 *                  {inbox}/.uploads/{id}.part (hidden from the scan), a marker
 *                  per chunk, a chunk sent twice counted once.
 *   3. complete()  every chunk in, the size exact, the content a comic
 *                  archive by its first bytes (ShellPageExtractor::kind(), as
 *                  the scan reads it): moved into the inbox under its clean
 *                  name (renamed when taken), marked settled (it is complete:
 *                  no need to wait for a copy to finish) and a comics scan of
 *                  that entry queued at once (ScanComics).
 *   4. the scan    ComicInbox asks options(): an upload bound to a series
 *                  imports into it (novel_id, as a grab of "Find more issues"
 *                  is bound) and fills its pending issues by number;
 *                  imported() / failed() record what became of it (a failed
 *                  one goes to _failed with its reason, as any entry).
 *
 * The binding is this table (comic_uploads), not a sidecar file: it also
 * carries each upload's status for the page, survives a Retry from
 * _failed (the entry keeps its name), and needs no file in the inbox.
 */
class ComicUploads
{
    /** filled_from of an issue an upload filled. */
    public const ORIGIN = 'Upload';

    /** Free space the inbox's drive keeps after an upload. */
    public const MIN_FREE_BYTES = 1073741824;

    /** An upload left half-sent this long is removed (InboxTidy, nightly). */
    public const ABANDONED_HOURS = 48;

    /** Tests replace the free-space reading (bytes, or null when unknown). */
    public static ?\Closure $freeSpaceUsing = null;

    public static function maxBytes(): int
    {
        return max(1, (int) config('novarr.comics.upload_max_mb', 2048)) * 1048576;
    }

    /** ".cbz, .cbr, .cb7, .cbt, .pdf": what the inbox takes (ComicLibrary::EXTENSIONS). */
    public static function formatsList(): string
    {
        return implode(', ', array_map(fn($e) => '.' . $e, ComicLibrary::EXTENSIONS));
    }

    // ---- 1. Create ---------------------------------------------------------------------

    /** @throws UploadRefused */
    public function create(?User $user, string $name, int $size, ?int $novelId = null): ComicUpload
    {
        $clean = self::cleanName($name);
        if ($clean === '' || $size <= 0) {
            throw new UploadRefused(422, 'The file needs a name and its size in bytes.', 'bad_file');
        }
        if (!ComicLibrary::isComicFile($clean)) {
            throw new UploadRefused(422, "“{$clean}” is not a comic file Novarr can read (" . self::formatsList() . ').', 'bad_type');
        }
        if ($size > self::maxBytes()) {
            throw new UploadRefused(422, "“{$clean}” is larger than " . AudiobookUploads::human(self::maxBytes()) . ', the most one comic file can be (NOVARR_COMICS_UPLOAD_MAX_MB).', 'file_too_big');
        }
        if ($novelId !== null && !ComicLibrary::series()->whereKey($novelId)->exists()) {
            throw new UploadRefused(422, 'That is not a comic series in the library.', 'bad_series');
        }
        $free = self::freeBytes();
        if ($free !== null) {
            $owed = (int) ComicUpload::where('status', ComicUpload::STATUS_UPLOADING)->sum(DB::raw('size - received_bytes'));
            if ($free - $owed < $size + self::MIN_FREE_BYTES) {
                throw new UploadRefused(507, 'There is not enough free space on the comics inbox’s drive for this file.', 'no_space');
            }
        }
        $dir = ComicLibrary::inbox() . '/' . ComicUpload::PARTS_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            Log::error("Comic upload: cannot make {$dir}");
            throw new UploadRefused(500, 'The server could not make room for the upload in the comics inbox (check its permissions).', 'storage_error');
        }

        $upload = ComicUpload::create([
            'user_id' => (int) ($user?->id ?? 0),
            'novel_id' => $novelId,
            'status' => ComicUpload::STATUS_UPLOADING,
            'file_name' => mb_substr($clean, 0, 255),
            'size' => $size,
            'chunk_size' => AudiobookUploads::chunkSize(),
            'received_bytes' => 0,
        ]);
        Log::info('Comic upload started', ['upload' => $upload->id, 'novel' => $novelId, 'bytes' => $size]);

        return $upload;
    }

    // ---- 2. Chunks ---------------------------------------------------------------------

    /**
     * @param  resource|string  $body
     *
     * @throws UploadRefused
     */
    public function putChunk(ComicUpload $upload, int $n, $body, ?string $contentRange = null): void
    {
        if ($upload->status !== ComicUpload::STATUS_UPLOADING) {
            throw new UploadRefused(409, 'This upload is not taking chunks any more.', 'not_uploading', ['status' => $upload->status]);
        }
        $chunks = $upload->chunks();
        if ($n < 0 || $n >= $chunks) {
            throw new UploadRefused(422, "This file has {$chunks} " . ($chunks === 1 ? 'chunk' : 'chunks') . ': there is no chunk ' . $n . '.', 'bad_chunk');
        }
        $expected = ChunkedFile::length((int) $upload->size, (int) $upload->chunk_size, $n);
        $offset = $n * (int) $upload->chunk_size;
        ChunkedFile::checkRange($contentRange, $n, $offset, $expected, (int) $upload->size);
        $data = ChunkedFile::readBody($body, $n, $expected);
        if (ChunkedFile::write($upload->partPath(), $upload->markerDir(), $n, $offset, $data)) {
            ComicUpload::whereKey($upload->id)->update(['received_bytes' => DB::raw('received_bytes + ' . (int) $expected), 'updated_at' => now()]);
        }
    }

    // ---- 3. Complete ---------------------------------------------------------------------

    /**
     * Every chunk in: into the comics inbox, and its scan queued. A file
     * that is not a comic archive fails here (deleted, the reason kept).
     *
     * @throws UploadRefused  chunks missing, or not uploading
     */
    public function complete(ComicUpload $upload): ComicUpload
    {
        if ($upload->status !== ComicUpload::STATUS_UPLOADING) {
            return $upload; // completing again is harmless
        }
        $missing = array_values(array_diff(range(0, $upload->chunks() - 1), ChunkedFile::received($upload->markerDir(), $upload->chunks())));
        if ($missing !== []) {
            throw new UploadRefused(422, count($missing) . ' ' . (count($missing) === 1 ? 'chunk has' : 'chunks have') . ' not arrived yet.', 'incomplete', ['missing' => $missing]);
        }
        $part = $upload->partPath();
        clearstatcache(true, $part);
        if (!is_file($part) || filesize($part) !== (int) $upload->size) {
            $this->fail($upload, 'It did not arrive in one piece: upload it again.');

            return $upload->refresh();
        }
        // The same test the scan's extractor makes: its first bytes.
        if (ShellPageExtractor::kind($part) === null) {
            $this->fail($upload, 'It is not a comic archive (' . self::formatsList() . ' by its content, not only its name).');

            return $upload->refresh();
        }

        $target = AudiobookInbox::uniquePath(ComicLibrary::inbox(), $upload->file_name);
        if (!@rename($part, $target)) {
            $this->fail($upload, 'The server could not move it into the comics inbox (check the folder’s permissions).');

            return $upload->refresh();
        }
        @chmod($target, 0664);
        File::deleteDirectory($upload->markerDir());
        $entry = basename($target);
        $upload->forceFill(['status' => ComicUpload::STATUS_WAITING, 'entry_name' => $entry, 'received_bytes' => (int) $upload->size, 'error' => null])->save();
        ComicInbox::markSettled($entry);
        try {
            ScanComics::dispatch($entry);
        } catch (\Throwable $e) {
            Log::info("Comic upload {$upload->id}: scan not queued (the scheduled one takes it): " . $e->getMessage());
        }
        Log::info('Comic upload in the inbox', ['upload' => $upload->id, 'entry' => $entry]);

        return $upload->refresh();
    }

    /** It failed before reaching the inbox: the reason kept, its bytes deleted. */
    private function fail(ComicUpload $upload, string $reason): void
    {
        $this->removeParts($upload);
        $upload->forceFill(['status' => ComicUpload::STATUS_FAILED, 'error' => mb_substr($reason, 0, 1000)])->save();
        Log::info("Comic upload {$upload->id} failed: {$reason}");
    }

    /** Cancel an upload still arriving: its bytes and row go. One in the inbox stays (the scan imports it). */
    public function cancel(ComicUpload $upload): void
    {
        if ($upload->status === ComicUpload::STATUS_WAITING) {
            throw new UploadRefused(409, 'It is in the comics inbox already: the next scan imports it.', 'in_inbox');
        }
        $this->removeParts($upload);
        $upload->delete();
    }

    private function removeParts(ComicUpload $upload): void
    {
        @unlink($upload->partPath());
        File::deleteDirectory($upload->markerDir());
    }

    // ---- 4. The scan -------------------------------------------------------------------------

    /** The upload an inbox entry is (in the inbox, or back from _failed by Retry), or null. */
    public static function forEntry(string $name): ?ComicUpload
    {
        if ($name === '') {
            return null;
        }

        return ComicUpload::where('entry_name', $name)
            ->whereIn('status', [ComicUpload::STATUS_WAITING, ComicUpload::STATUS_FAILED])
            ->orderByDesc('id')->first();
    }

    /** The importer's options for an uploaded entry: its series (when bound) and where it came from. */
    public static function options(string $name): array
    {
        $upload = self::forEntry($name);
        if ($upload === null) {
            return [];
        }

        return ['novel_id' => $upload->novel_id ? (int) $upload->novel_id : null, 'origin' => self::ORIGIN];
    }

    /** The scan imported it: what it became ("#1 of Dune"). */
    public static function imported(string $name, array $result): void
    {
        $upload = self::forEntry($name);
        if ($upload === null) {
            return;
        }
        $novels = collect($result['novels'] ?? [])->keyBy('id');
        $what = collect($result['chapters'] ?? [])->map(fn(NovelChapter $c) => $c->label . ' of ' . ($novels->get($c->novel_id)?->name ?? 'its series'))->all();
        $upload->forceFill([
            'status' => ComicUpload::STATUS_IMPORTED,
            'result' => mb_substr($what !== [] ? implode('; ', $what) : 'in the comics', 0, 1000),
            'error' => null,
            'imported_novel_id' => ($result['novels'][0] ?? null)?->id,
        ])->save();
    }

    /** The scan could not import it (it is in _failed now, with the reason). */
    public static function failed(string $name, string $reason): void
    {
        self::forEntry($name)?->forceFill(['status' => ComicUpload::STATUS_FAILED, 'error' => mb_substr($reason, 0, 1000)])->save();
    }

    // ---- Before uploading: what the name says ---------------------------------------------------

    /**
     * What a file of this name would do to the series (owner's check before
     * uploading to it): ok (fills / adds an issue), wrong (looks like
     * another comic, a volume of an issue series, an issue it has: needs
     * "Upload anyway"), or unknown (the name says nothing: it becomes the
     * next issue). The importer's own reading of the name
     * (ComicImporter::identify()) and the "Find more issues" rule
     * (ComicIssueFinder::explain()); a ComicInfo.xml inside the file can
     * still say otherwise.
     *
     * @return array{name: string, verdict: string, text: string, warning: ?string}
     */
    public static function checkName(Novel $novel, string $name, ?array $context = null): array
    {
        $context ??= ComicIssueFinder::context($novel);
        $base = self::cleanName($name) ?: $name;
        $out = fn(string $verdict, string $text, ?string $warning = null) => ['name' => $base, 'verdict' => $verdict, 'text' => $text, 'warning' => $warning];
        if (!ComicLibrary::isComicFile($base)) {
            return $out('wrong', 'Not a comic file Novarr can read (' . self::formatsList() . ')');
        }
        $parsed = ComicName::parse($base);
        $what = ComicImporter::identify($base, null, null);
        $v = ComicIssueFinder::explain($base, $context);
        $number = fn(?float $n) => $n === null ? '' : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');

        // A name of digits only ("003.cbz"): an issue number, no series named.
        if ($v['reason'] === 'different_series' && $what['kind'] === 'issue' && preg_match('/^[\d\s#.\-]*$/', (string) $parsed['series'])) {
            $v['reason'] = 'ok';
        }
        // Another comic: a name with a number or year that is not this series',
        // or one that starts with this series' name and goes on ("Dune - The Graphic Novel").
        $key = DuplicateSeries::normalize((string) $parsed['series']);
        $related = $key !== '' && collect($context['keys'])->contains(fn(string $k) => $k !== '' && $key !== $k && str_starts_with($key, $k));
        $numbered = $parsed['issue'] !== null || $parsed['volume'] !== null || $parsed['pack'] !== null || $parsed['year'] !== null || $what['kind'] !== 'single';
        if ($v['reason'] === 'different_series' && ($numbered || $related)) {
            return $out('wrong', 'Looks like a different comic: ' . (preg_replace('/^A different comic: /', '', $v['text']) ?? $v['text']) . '; it would still go into this series', $v['warning']);
        }
        if ($parsed['pack'] !== null && $parsed['pack']['kind'] === 'issue') {
            return $out('wrong', 'Several issues in one file (#' . $number($parsed['pack']['from']) . '–' . $number($parsed['pack']['to']) . '): it would become one entry, the next issue', $v['warning']);
        }
        // Nothing the importer can read a number from ("scan_final.cbz", "Dune.cbz"): the next issue.
        if ($what['kind'] === 'single') {
            $next = (float) NovelChapter::where('novel_id', $novel->id)->max('chapter') + 1;

            return $out('unknown', 'Cannot tell from the name: it becomes the next issue (#' . $number($next) . '), unless a ComicInfo.xml inside says which');
        }

        $volumes = self::inVolumes($novel);
        if ($what['kind'] === 'volume' && !$volumes) {
            return $out('wrong', 'Looks like a volume (Volume ' . $number($what['volume']) . '); this series is in issues', $v['warning']);
        }
        if ($what['kind'] === 'issue' && $volumes) {
            return $out('wrong', 'Looks like a single issue (#' . $number($what['issue']) . '); this series is in volumes', $v['warning']);
        }
        if (in_array($v['reason'], ['year', 'pack_year'], true)) {
            return $out('wrong', 'Looks like another run: ' . $v['text'], $v['warning']);
        }

        $label = $what['kind'] === 'volume' ? 'Volume ' . $number($what['volume']) : 'Issue #' . $number($what['issue']);
        $existing = NovelChapter::where('novel_id', $novel->id)->where('unique_id', $what['unique_id'])->first();
        $pending = ComicImporter::pendingRow($novel, $what, $existing);
        if ($pending !== null) {
            return $out('ok', 'Fills ' . $label . ($pending->label && $pending->label !== $label && $pending->label !== '#' . $number($what['number']) ? ' (“' . $pending->label . '”)' : ''), $v['warning']);
        }
        if ($existing !== null || ComicImporter::downloadedRow($novel, $what) !== null) {
            return $out('wrong', $label . ' is in the library already: it would be skipped', $v['warning']);
        }

        return $out('ok', 'Adds ' . $label . ' (the series does not list it yet)', $v['warning']);
    }

    /** Is the series kept in volumes ("Saga v01") rather than issues (most of its rows say)? */
    private static function inVolumes(Novel $novel): bool
    {
        $rows = NovelChapter::where('novel_id', $novel->id)->where('blacklist', 0)->count();
        if ($rows === 0) {
            return false;
        }

        return NovelChapter::where('novel_id', $novel->id)->where('blacklist', 0)->where('unique_id', 'like', 'comic:v:%')->count() * 2 > $rows;
    }

    // ---- Names, space, tidy ----------------------------------------------------------------------

    /** A browser's file name, cleaned and flattened (no folders, no leading dots, no reserved characters). */
    public static function cleanName(string $name): string
    {
        $clean = AudiobookUploads::cleanName($name);
        $clean = basename(str_replace('\\', '/', $clean));
        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        $stem = mb_substr(pathinfo($clean, PATHINFO_FILENAME), 0, 180);

        return $stem === '' ? '' : ($ext !== '' ? "{$stem}.{$ext}" : $stem);
    }

    public static function freeBytes(): ?float
    {
        if (static::$freeSpaceUsing !== null) {
            return (static::$freeSpaceUsing)();
        }
        $dir = ComicLibrary::inbox();
        while ($dir !== '' && $dir !== '/' && !is_dir($dir)) {
            $dir = dirname($dir);
        }
        $free = @disk_free_space($dir === '' ? '/' : $dir);

        return $free === false ? null : (float) $free;
    }

    /**
     * The nightly tidy-up (InboxTidy): uploads left half-sent for
     * ABANDONED_HOURS go, bytes and row.
     *
     * @return list<string>
     */
    public function tidy(bool $dryRun = false): array
    {
        $deleted = [];
        foreach (ComicUpload::where('status', ComicUpload::STATUS_UPLOADING)->where('updated_at', '<', now()->subHours(self::ABANDONED_HOURS))->get() as $upload) {
            $deleted[] = ComicUpload::PARTS_DIR . "/{$upload->id}.part — comic upload abandoned (nothing sent for " . self::ABANDONED_HOURS . ' hours)';
            if (!$dryRun) {
                $this->removeParts($upload);
                $upload->delete();
            }
        }

        return $deleted;
    }
}
