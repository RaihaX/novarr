<?php

namespace App\Http\Controllers\Api\V1;

use App\ChapterPage;
use App\Http\Controllers\Controller;
use App\NovelChapter;
use App\Support\CbzCache;
use App\Support\CurrentReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * One manga chapter (or comic issue / volume: medium 'comic' has pages too) as a CBZ, for readers that open comic archives (the
 * KOReader plugin on a Kindle):
 *
 *   GET /api/v1/chapters/{id}/cbz[?max_width=1236&gray=1]
 *       200 application/vnd.comicbook+zip — the chapter's pages in order
 *           (001.jpg, 002.png, …) and a ComicInfo.xml (series, number,
 *           title, page count, reading direction). Entries are STOREd: page
 *           images are compressed already.
 *       404 not a manga chapter (or unknown)
 *       422 {message, code: "no_pages"} — nothing downloaded yet
 *       429 {message, code: "throttled"} — this reader had too many archives
 *           built in the last minute (cached ones are not counted)
 *       503 {message, code: "busy" | "disk_full"} + Retry-After — too many
 *           builds running, or the server's disk is nearly full
 *
 * max_width (200–4000) scales wider pages down to that width, taken up to
 * the next of WIDTHS so a chapter has few variants; gray=1 turns
 * them grey: an e-ink screen shows neither more pixels nor colour, and both
 * cut the file a lot. Either one (or a page the archive readers may not know,
 * such as WebP) re-encodes the page as JPEG through GD when GD can read it;
 * otherwise (or when it has more pixels than novarr.cbz.max_megapixels) the
 * original bytes go in unchanged.
 *
 * Built archives are cached on disk (storage/app/cbz-cache) under a key of
 * the chapter's pages and the options, so a re-downloaded or refetched page
 * makes a new one. How long and how many are kept, and how many are built at
 * once: App\Support\CbzCache.
 */
class MangaCbzController extends Controller
{
    /** Bump when the archive layout changes (old cached files are then never served). */
    public const VERSION = 1;

    /** The widths pages are scaled to (e-ink screens' and a few larger): max_width goes up to the next one. */
    public const WIDTHS = [600, 758, 800, 1072, 1236, 1264, 1404, 1448, 1648, 1860, 1872, 2400, 3200, 4000];

    public const JPEG_QUALITY = 80;

    public function show(Request $request, $id): BinaryFileResponse|JsonResponse
    {
        $data = $request->validate([
            'max_width' => 'nullable|integer|min:200|max:4000',
            'gray' => 'nullable|boolean',
        ]);
        $chapter = NovelChapter::with('novel:id,name,medium,reading_mode')->find($id);
        if ($chapter === null || !$chapter->novel?->hasPages()) {
            return response()->json(['message' => 'Not a manga chapter.'], 404);
        }
        $pages = $chapter->isReadable()
            ? ChapterPage::where('novel_chapter_id', $chapter->id)->orderBy('page')->get(['page', 'path', 'mime', 'bytes'])
            : collect();
        if ($pages->isEmpty()) {
            return response()->json(['message' => 'This chapter has no pages on the server yet.', 'code' => 'no_pages'], 422);
        }

        $maxWidth = isset($data['max_width']) ? static::snapWidth((int) $data['max_width']) : null;
        $gray = $request->boolean('gray');
        $key = sha1(json_encode([
            static::VERSION, (int) $chapter->id, $maxWidth, $gray, $chapter->novel->reading_mode,
            $pages->map(fn(ChapterPage $p) => [(int) $p->page, (string) $p->path, (int) $p->bytes])->all(),
        ]));
        $path = CbzCache::directory() . '/' . (int) $chapter->id . '-' . $key . '.cbz';

        if (is_file($path)) {
            @touch($path);
        } else {
            $refused = static::throttled($request) ?? static::buildOnce($chapter, $pages, $maxWidth, $gray, $path, $key);
            if ($refused !== null) {
                return $refused;
            }
        }

        return response()->download($path, static::fileName($chapter), [
            'Content-Type' => 'application/vnd.comicbook+zip',
            'Cache-Control' => 'private, max-age=0',
        ]);
    }

    /** The smallest of WIDTHS that is at least $width. */
    public static function snapWidth(int $width): int
    {
        foreach (static::WIDTHS as $step) {
            if ($step >= $width) {
                return $step;
            }
        }

        return max(static::WIDTHS);
    }

    /**
     * Counts a build against the reader's novarr.cbz.builds_per_minute; the
     * answer when it is one too many. Here and not a throttle on the route,
     * so archives served from the cache are never counted: a Kindle takes a
     * 429 as a failed chapter. The admin is not limited (as elsewhere).
     */
    private static function throttled(Request $request): ?JsonResponse
    {
        if (Gate::allows('admin')) {
            return null;
        }
        $reader = app(CurrentReader::class);
        $key = 'cbz-build|' . ($reader->isGuest() ? $request->ip() : $reader->id());
        if (RateLimiter::attempt($key, max(1, (int) config('novarr.cbz.builds_per_minute', 60)), fn() => true)) {
            return null;
        }

        return response()->json(['message' => 'Too many requests. Wait a minute and try again.', 'code' => 'throttled'], 429, [
            'Retry-After' => max(1, RateLimiter::availableIn($key)),
        ]);
    }

    /**
     * Builds the archive unless another request just did, within the limits
     * of App\Support\CbzCache. Returns an error response, or null when the
     * archive is at $path.
     */
    private static function buildOnce(NovelChapter $chapter, $pages, ?int $maxWidth, bool $gray, string $path, string $key): ?JsonResponse
    {
        $busy = fn() => response()->json(['message' => 'The server is busy building other archives. Try again in a moment.', 'code' => 'busy'], 503, ['Retry-After' => 15]);
        // One wait for both locks: the reader's device gives up after a while.
        $deadline = microtime(true) + max(0, (int) config('novarr.cbz.build_wait_seconds', 10));
        $slot = null;
        $archive = CbzCache::lockArchive($key, $deadline);
        try {
            if ($archive === null) {
                return $busy();
            }
            clearstatcache();
            if (is_file($path)) {
                @touch($path);

                return null; // the request this one waited for built it
            }
            $slot = CbzCache::lockSlot($deadline);
            if ($slot === null) {
                return $busy();
            }
            CbzCache::pruneOld();
            CbzCache::pruneToSize();
            if (CbzCache::diskIsLow()) {
                Log::warning('CBZ: not built, the disk of ' . CbzCache::directory() . ' is nearly full (novarr.cbz.min_free_mb)');

                return response()->json(['message' => 'The server is low on disk space and cannot build the archive now.', 'code' => 'disk_full'], 503, ['Retry-After' => 600]);
            }
            $failed = static::build($chapter, $pages, $maxWidth, $gray, $path);
            if ($failed === null) {
                CbzCache::pruneToSize(); // with the new one
            }

            return $failed;
        } finally {
            CbzCache::release($slot);
            CbzCache::release($archive);
        }
    }

    /** Builds the archive at $path (temp file + rename). Returns an error response, or null when built. */
    private static function build(NovelChapter $chapter, $pages, ?int $maxWidth, bool $gray, string $path): ?JsonResponse
    {
        $tmp = $path . '.' . Str::random(8) . '.tmp';
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            Log::warning("CBZ: cannot create {$tmp}");

            return response()->json(['message' => 'The server could not build the archive.'], 500);
        }
        $disk = ChapterPage::disk();
        $added = 0;
        foreach ($pages as $page) {
            try {
                $bytes = $disk->get($page->path);
            } catch (\Throwable $e) {
                $bytes = null;
            }
            if (!is_string($bytes) || $bytes === '') {
                Log::warning("CBZ: page {$page->page} of chapter {$chapter->id} is missing on the manga disk");
                continue;
            }
            [$bytes, $ext] = static::prepare($bytes, (string) $page->mime, $maxWidth, $gray);
            $name = str_pad((string) $page->page, 3, '0', STR_PAD_LEFT) . '.' . $ext;
            $zip->addFromString($name, $bytes);
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
            $added++;
        }
        if ($added === 0) {
            $zip->close();
            @unlink($tmp);

            return response()->json(['message' => 'This chapter has no pages on the server yet.', 'code' => 'no_pages'], 422);
        }
        $zip->addFromString('ComicInfo.xml', static::comicInfo($chapter, $added));
        $zip->setCompressionName('ComicInfo.xml', ZipArchive::CM_STORE);
        if (!$zip->close() || !@rename($tmp, $path)) {
            @unlink($tmp);
            Log::warning("CBZ: cannot write {$path}");

            return response()->json(['message' => 'The server could not build the archive.'], 500);
        }

        return null;
    }

    /**
     * A page as it goes into the archive: [bytes, extension]. Re-encoded as
     * JPEG when asked to scale or grey it, or when it is not JPEG / PNG / GIF
     * (WebP, AVIF: not every comic reader opens them), and GD can read it.
     * An image of more than novarr.cbz.max_megapixels, or whose size cannot
     * be told, is never decoded (a small file can unpack to gigabytes).
     */
    public static function prepare(string $bytes, string $mime, ?int $maxWidth, bool $gray): array
    {
        $ext = match ($mime) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
            default => 'jpg',
        };
        $plain = in_array($ext, ['jpg', 'png', 'gif'], true);
        if (($plain && $maxWidth === null && !$gray) || !function_exists('imagecreatefromstring')) {
            return [$bytes, $ext];
        }
        $size = @getimagesizefromstring($bytes);
        $pixels = $size === false ? 0 : $size[0] * $size[1];
        if ($pixels < 1 || $pixels > (float) config('novarr.cbz.max_megapixels', 60) * 1_000_000) {
            return [$bytes, $ext];
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return [$bytes, $ext];
        }
        $width = imagesx($image);
        $height = imagesy($image);
        if ($maxWidth !== null && $width > $maxWidth) {
            $scaledHeight = max(1, (int) round($height * $maxWidth / $width));
            $scaled = imagescale($image, $maxWidth, $scaledHeight, IMG_BICUBIC);
            if ($scaled === false) {
                // Some GD builds have no bicubic imagescale() (it only answers
                // false). On white, as below: JPEG has no alpha.
                $scaled = imagecreatetruecolor($maxWidth, $scaledHeight);
                imagefill($scaled, 0, 0, imagecolorallocate($scaled, 255, 255, 255));
                imagecopyresampled($scaled, $image, 0, 0, 0, 0, $maxWidth, $scaledHeight, $width, $height);
            }
            $image = $scaled;
        }
        if ($gray) {
            imagefilter($image, IMG_FILTER_GRAYSCALE);
        }
        // A transparent PNG goes onto white (JPEG has no alpha).
        $canvas = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        ob_start();
        $ok = imagejpeg($canvas, null, static::JPEG_QUALITY);
        $jpeg = ob_get_clean();

        return $ok && is_string($jpeg) && $jpeg !== '' ? [$jpeg, 'jpg'] : [$bytes, $ext];
    }

    public static function comicInfo(NovelChapter $chapter, int $pageCount): string
    {
        $e = fn($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $number = Presenter::number($chapter->number ?? $chapter->chapter);
        $rtl = $chapter->novel->effectiveReadingMode() === 'rtl';

        return '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<ComicInfo xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">' . "\n"
            . '  <Series>' . $e($chapter->novel->name) . "</Series>\n"
            . '  <Number>' . $e($number) . "</Number>\n"
            . '  <Title>' . $e(Presenter::label($chapter)) . "</Title>\n"
            . '  <PageCount>' . $pageCount . "</PageCount>\n"
            // A comic reads left to right: "No" (readers then never flip it); a manga "Yes".
            . '  <Manga>' . ($rtl ? 'YesAndRightToLeft' : ($chapter->novel->isComic() ? 'No' : 'Yes')) . "</Manga>\n"
            . "</ComicInfo>\n";
    }

    /** "Series - Chapter 12.cbz", ASCII-safe. */
    public static function fileName(NovelChapter $chapter): string
    {
        $name = Str::ascii($chapter->novel->name . ' - ' . Presenter::label($chapter));
        $name = trim(preg_replace('/[^A-Za-z0-9 ._()\-]+/', '', $name) ?? '');

        return ($name !== '' ? Str::limit($name, 150, '') : 'chapter-' . (int) $chapter->id) . '.cbz';
    }
}
