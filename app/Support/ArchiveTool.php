<?php

namespace App\Support;

/**
 * The server's RAR / 7z unpackers (unrar, unar, 7z), for comics (CBR / CB7,
 * App\Comics\ShellPageExtractor) and packed ebook downloads
 * (App\Downloads\PackedEpub). The archive is only read, never moved or
 * changed (a torrent's stays seeding).
 *
 * The default is App\Support\ShellArchiveTool; tests bind a fake.
 */
interface ArchiveTool
{
    public const RAR = 'rar';
    public const SEVENZIP = '7z';

    /** Is a tool for this kind (RAR or SEVENZIP) on the server? */
    public function available(string $kind): bool;

    /**
     * Unpack $file (a RAR's first volume, or a 7z) into $directory with the
     * tools for its kind, in order (RAR: unrar, unar, then 7z; 7z: 7z, then unar),
     * until one succeeds.
     *
     * @return array{tried: bool, ok: bool, tool: ?string, failures: list<array{tool: string, output: string}>}
     *   tried: a tool was on the server; ok: one unpacked it (tool: which);
     *   failures: what each tool that failed said (its error output, else its output)
     */
    public function unpack(string $file, string $kind, string $directory, int $timeout): array;
}
