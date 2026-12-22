<?php

namespace App\Audiobooks;

use App\Comics\ShellPageExtractor;
use App\Support\ArchiveTool;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * An audiobook inbox entry that holds no audio of its own but archives
 * (a release packed as .rar, a split RAR set, .7z or .zip): unpack() runs
 * the shared unar / 7z runner (App\Support\ArchiveTool) on each archive's
 * first volume into a work folder of its own beside the library,
 * {library}/.unpacking-<random>, on the library's disk, so the import then
 * moves the files into the library with a rename, not a second copy.
 *
 * The entry itself is only read: AudiobookInbox decides what becomes of the
 * archive afterwards (removed once the audiobook is in the library, left in
 * place for a torrent that is still seeding, moved to _failed with the
 * reason when unpacking or the import fails).
 *
 * Archives are recognised by their name AND first bytes. One more level is
 * followed when the first gives no audio but archives (a zip of RAR
 * volumes). Nothing is thrown for a bad archive: the problem comes back in
 * one plain sentence (the detail goes to the log).
 */
class PackedAudiobook
{
    /** Archive files looked at per entry. */
    public const MAX_ARCHIVES = 200;

    /** Seconds one unar / 7z run may take: a 2 GB audiobook over the network share. */
    public const TOOL_TIMEOUT = 3600;

    public const WORK_PREFIX = '.unpacking-';

    public const NO_TOOL = 'This audiobook is packed in an archive, and neither unar nor 7z is on the server (NOVARR_UNAR, NOVARR_7Z).';
    public const NOT_WRITTEN = 'Novarr could not write the unpacked files (is the audiobooks disk full or read-only?).';
    public const PASSWORD = 'The archive is password-protected.';
    public const INCOMPLETE = 'The archive is incomplete (its first volume is missing).';

    /** A RAR volume: name.rar, name.r00, name.s00 (name.part01.rar is read from the .rar). */
    private const RAR_VOLUME = '/^(.+)\.(rar|r\d{2}|s\d{2})$/i';

    public function __construct(private ArchiveTool $tools)
    {
    }

    /**
     * Unpack the archives of an inbox entry (AudiobookInbox::entries()).
     *
     * @return array{dir: string, from: string, problem: ?string, local: bool}|null
     *   null: not a packed audiobook (it has audio of its own, or no
     *   archive). dir: the work folder (discard() it when done); problem:
     *   why it could not be unpacked, else null; local: the problem is the
     *   server's (no room, no tool), not the archive's.
     */
    public function unpack(array $entry): ?array
    {
        if (($entry['audio'] ?? []) !== []) {
            return null;
        }
        $archives = self::archives($entry['path']);
        if ($archives === []) {
            return null;
        }
        $archives = array_slice($archives, 0, self::MAX_ARCHIVES);

        $dir = AudiobookLibrary::root() . '/' . self::WORK_PREFIX . bin2hex(random_bytes(6));
        $result = ['dir' => $dir, 'from' => self::describe($archives), 'problem' => null, 'local' => false];
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            Log::warning("Audiobooks inbox: could not make the work folder {$dir}.");

            return ['problem' => 'Novarr could not make a folder to unpack this archive in (check that ' . AudiobookLibrary::root() . ' is writable).', 'local' => true] + $result;
        }

        // Room for the unpacked audio (about the archives' size: audio does not compress).
        $needed = (int) array_sum(array_map(fn (string $f) => (int) @filesize($f), $archives));
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $needed * 1.1) {
            return ['problem' => 'There is not enough free space in ' . AudiobookLibrary::root() . ' to unpack this archive.', 'local' => true] + $result;
        }

        $stopped = false;
        try {
            $problem = $this->unpackAll($archives, $dir . '/1');
            if (!self::hasAudio($dir)) {
                // One more level: a zip holding a RAR set, a RAR holding a 7z.
                $inner = self::archives($dir);
                if ($inner !== []) {
                    $problem = $this->unpackAll($inner, $dir . '/2') ?? $problem;
                    foreach ($inner as $file) {
                        @unlink($file);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Audiobooks inbox: unpacking {$entry['path']} failed: " . $e->getMessage(), ['exception' => $e]);
            $problem = self::couldNotUnpack($e->getMessage());
            $stopped = true;
        }

        if (self::hasAudio($dir)) {
            // Something playable came out: import it, whatever else failed.
            return $result;
        }

        return ['problem' => $problem ?? 'The archive holds no audio file Novarr can play'
            . (($has = self::listing($dir)) !== '' ? " (it has {$has})." : '.'), 'local' => $stopped || in_array($problem, [self::NO_TOOL, self::NOT_WRITTEN], true)] + $result;
    }

    /** Remove a work folder unpack() made (only ever one directly in the library, by its prefix). */
    public function discard(string $dir): void
    {
        $root = realpath(AudiobookLibrary::root());
        $real = realpath($dir);
        if ($root === false || $real === false || is_link($dir) || dirname($real) !== $root
            || !str_starts_with(basename($real), self::WORK_PREFIX) || !is_dir($real)) {
            return;
        }
        File::deleteDirectory($real);
    }

    /** Work folders a scan that stopped half way left behind (called under the scan lock). */
    public function discardLeftovers(): void
    {
        foreach (glob(AudiobookLibrary::root() . '/' . self::WORK_PREFIX . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $this->discard($dir);
        }
    }

    /**
     * Unpack every set among $archives into $out/<n>.
     *
     * @param list<string> $archives
     * @return ?string  the first problem, or null
     */
    private function unpackAll(array $archives, string $out): ?string
    {
        $problem = null;
        $run = 0;
        foreach (self::sets($archives) as $set) {
            if ($set['first'] === null) {
                Log::warning("Audiobooks inbox: the archive {$set['name']} has no first volume (" . implode(', ', array_map('basename', $set['volumes'])) . ').');
                $problem ??= self::INCOMPLETE;
                continue;
            }
            $kind = $set['kind'] === ArchiveTool::RAR ? ArchiveTool::RAR : ArchiveTool::SEVENZIP; // 7z (then unar) for zips too
            if (!$this->tools->available($kind)) {
                $problem ??= self::NO_TOOL;
                continue;
            }
            $target = $out . '/' . (++$run);
            File::ensureDirectoryExists($target, 0775);
            $ran = $this->tools->unpack($set['first'], $kind, $target, self::TOOL_TIMEOUT);
            if (!$ran['ok']) {
                $said = implode("\n", array_map(fn (array $f) => "{$f['tool']}: {$f['output']}", $ran['failures']));
                Log::warning("Audiobooks inbox: could not unpack {$set['first']}: " . ($said !== '' ? $said : 'no tool ran'));
                $problem ??= !$ran['tried'] ? self::NO_TOOL : self::toolProblem($ran['failures']);
            }
        }

        return $problem;
    }

    /**
     * The sets among $archives, each with its first volume (or null): a RAR
     * set (name.rar + name.rNN / name.sNN, or name.partNN.rar), a 7z, a zip.
     *
     * @param list<string> $archives
     * @return list<array{name: string, kind: string, first: ?string, volumes: list<string>}>
     */
    private static function sets(array $archives): array
    {
        $sets = [];
        foreach ($archives as $file) {
            $name = basename($file);
            $kind = self::kindOf($file);
            if ($kind !== ShellPageExtractor::RAR || !preg_match(self::RAR_VOLUME, $name, $m)) {
                $sets[$kind . ':' . $file] = ['name' => $name, 'kind' => (string) $kind, 'first' => $file, 'volumes' => [$file]];
                continue;
            }
            $stem = $m[1];
            $first = strtolower($m[2]) === 'rar';
            if ($first && preg_match('/^(.+)\.part(\d+)$/i', $stem, $p)) {
                $stem = $p[1];
                $first = (int) $p[2] === 1;
            }
            $key = 'rar:' . dirname($file) . '/' . mb_strtolower($stem);
            $sets[$key] ??= ['name' => $stem, 'kind' => ArchiveTool::RAR, 'first' => null, 'volumes' => []];
            $sets[$key]['volumes'][] = $file;
            if ($first) {
                $sets[$key]['first'] = $file;
            }
        }

        return array_values($sets);
    }

    /**
     * The archives at $path (a file, or a folder at any depth; dot-files,
     * dot-folders and links left out), natural order.
     *
     * @return list<string>
     */
    public static function archives(string $path): array
    {
        if (is_link($path)) {
            return [];
        }
        if (is_file($path)) {
            return self::kindOf($path) !== null ? [$path] : [];
        }
        if (!is_dir($path)) {
            return [];
        }
        $found = [];
        try {
            $directories = new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                fn (\SplFileInfo $file) => !str_starts_with($file->getFilename(), '.'),
            );
            foreach (new \RecursiveIteratorIterator($directories) as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile() && !$file->isLink() && self::kindOf($file->getPathname()) !== null) {
                    $found[] = $file->getPathname();
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Audiobooks inbox: cannot read {$path}: " . $e->getMessage());
        }
        sort($found, SORT_NATURAL | SORT_FLAG_CASE);

        return $found;
    }

    /** zip, rar or 7z when the file's name AND first bytes say so, else null. */
    private static function kindOf(string $file): ?string
    {
        $name = basename($file);
        $byName = match (true) {
            (bool) preg_match('/\.zip$/i', $name) => ShellPageExtractor::ZIP,
            (bool) preg_match(self::RAR_VOLUME, $name) => ShellPageExtractor::RAR,
            (bool) preg_match('/\.7z$/i', $name) => ShellPageExtractor::SEVENZIP,
            default => null,
        };

        return $byName !== null && ShellPageExtractor::kind($file) === $byName ? $byName : null;
    }

    private static function hasAudio(string $dir): bool
    {
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && !$file->isLink() && !str_starts_with($file->getFilename(), '.') && AudiobookLibrary::isAudio($file->getFilename())) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }

        return false;
    }

    /** "x.jpg, y.nfo" (the first five names unpacked), for the owner. */
    private static function listing(string $dir): string
    {
        $names = [];
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $names[] = $file->getFilename();
                }
            }
        } catch (\Throwable) {
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ' …' : '');
    }

    /** "x.rar", or "3 archives" for the owner. */
    private static function describe(array $archives): string
    {
        return count($archives) === 1 ? basename($archives[0]) : count($archives) . ' archive files';
    }

    private static function toolProblem(array $failures): string
    {
        $said = implode("\n", array_map(fn (array $f) => (string) $f['output'], $failures));
        if (ShellPageExtractor::couldNotWrite($failures)) {
            return self::NOT_WRITTEN;
        }
        if (preg_match('/password|encrypt/i', $said)) {
            return self::PASSWORD;
        }
        foreach (preg_split('/\R/', $said) ?: [] as $line) {
            if (trim($line) !== '') {
                return self::couldNotUnpack(trim($line));
            }
        }

        return self::couldNotUnpack('the tool gave no reason');
    }

    private static function couldNotUnpack(string $why): string
    {
        return 'The archive could not be unpacked (' . rtrim(mb_substr(trim($why), 0, 200), '.') . ').';
    }
}
