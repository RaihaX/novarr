<?php

namespace App\Support;

use App\Audiobooks\UploadRefused;

/**
 * The chunked upload's file mechanics, shared by the audiobook upload
 * (App\Audiobooks\AudiobookUploads) and the comic upload
 * (App\Comics\ComicUploads):
 *
 *   checkRange()  an optional Content-Range must name exactly this chunk;
 *   readBody()    the chunk's bytes, never more than it may be (the
 *                 client's length is not trusted);
 *   write()       the bytes at their own offset of the part file (fseek +
 *                 fwrite: parallel PUTs never touch each other's bytes), and
 *                 a marker file {markerDir}/{n} created exclusively, so a
 *                 chunk sent twice is written twice and counted once;
 *   received()    which chunks are in, from the markers.
 *
 * Every failure is an UploadRefused with the sentence the client shows.
 */
final class ChunkedFile
{
    /** Bytes of chunk $n of a file of $size bytes in chunks of $chunkSize (the last one is shorter). */
    public static function length(int $size, int $chunkSize, int $n): int
    {
        return max(0, min($chunkSize, $size - $n * $chunkSize));
    }

    /** @throws UploadRefused */
    public static function checkRange(?string $contentRange, int $n, int $offset, int $expected, int $size): void
    {
        if ($contentRange === null || trim($contentRange) === '') {
            return;
        }
        if (!preg_match('#^bytes\s+(\d+)-(\d+)/(\d+|\*)$#i', trim($contentRange), $m)
            || (int) $m[1] !== $offset || (int) $m[2] !== $offset + $expected - 1
            || ($m[3] !== '*' && (int) $m[3] !== $size)) {
            throw new UploadRefused(422, "Content-Range does not match chunk {$n}: expected bytes {$offset}-" . ($offset + $expected - 1) . '/' . $size . '.', 'bad_range');
        }
    }

    /**
     * @param  resource|string  $body
     *
     * @throws UploadRefused  not exactly $expected bytes
     */
    public static function readBody($body, int $n, int $expected): string
    {
        // Never trust the client's length: read one byte more than the chunk may be.
        $data = is_resource($body) ? (string) stream_get_contents($body, $expected + 1) : substr((string) $body, 0, $expected + 1);
        if (strlen($data) !== $expected) {
            throw new UploadRefused(422, "Chunk {$n} should be {$expected} bytes; " . (strlen($data) > $expected ? 'more' : strlen($data)) . ' arrived.', 'chunk_size', ['expected' => $expected]);
        }

        return $data;
    }

    /**
     * Write $data at $offset of $part and record chunk $n. True when this
     * call recorded it (the first time); false when it was in already.
     *
     * @throws UploadRefused
     */
    public static function write(string $part, string $markerDir, int $n, int $offset, string $data): bool
    {
        $dir = dirname($part);
        $handle = @fopen($part, 'c+b'); // created when missing, never truncated
        if ($handle === false) {
            throw new UploadRefused(is_dir($dir) ? 500 : 409, is_dir($dir) ? 'The server could not store this chunk. Try again.' : 'This upload was cancelled.', is_dir($dir) ? 'storage_error' : 'not_uploading');
        }
        try {
            if (fseek($handle, $offset) !== 0) {
                throw new UploadRefused(500, 'The server could not store this chunk. Try again.', 'storage_error');
            }
            $written = 0;
            $expected = strlen($data);
            while ($written < $expected) {
                $w = fwrite($handle, $written === 0 ? $data : substr($data, $written));
                if ($w === false || $w === 0) {
                    throw new UploadRefused(500, 'The server could not store this chunk (is the disk full?). Try again.', 'storage_error');
                }
                $written += $w;
            }
            fflush($handle);
        } finally {
            fclose($handle);
        }

        // The marker is made once (exclusive create): only its maker counts the bytes.
        if (!is_dir($markerDir)) {
            @mkdir($markerDir, 0775, true);
        }
        $marker = @fopen("{$markerDir}/{$n}", 'x');
        if ($marker !== false) {
            fwrite($marker, (string) strlen($data));
            fclose($marker);

            return true;
        }
        if (!is_file("{$markerDir}/{$n}")) {
            throw new UploadRefused(500, 'The server could not record this chunk. Try again.', 'storage_error');
        }

        return false;
    }

    /**
     * The chunk numbers below $chunks recorded in $markerDir, in order.
     *
     * @return list<int>
     */
    public static function received(string $markerDir, int $chunks): array
    {
        $have = [];
        foreach (is_dir($markerDir) ? (scandir($markerDir) ?: []) : [] as $name) {
            if (ctype_digit($name) && (int) $name < $chunks) {
                $have[] = (int) $name;
            }
        }
        sort($have);

        return $have;
    }
}
