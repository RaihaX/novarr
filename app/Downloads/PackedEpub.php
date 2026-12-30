<?php

namespace App\Downloads;

use App\Comics\ShellPageExtractor;
use App\NovelRequest;
use App\Support\ArchiveTool;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * The ePub of a finished ebook download that has no loose one: Usenet
 * "scene" releases pack it, often twice (a dozen zips, each holding one
 * volume of a split RAR, the RAR holding the ePub).
 *
 * find() unpacks the download's archives into a work folder of its own,
 * {storage}/app/tmp/packed-epub/<random>, and never writes into, moves or
 * deletes anything in the download itself (a torrent's files are still
 * seeding):
 *
 *   0. the archives: .zip, .rar with its volumes (.r00…, .s00…,
 *      name.part01.rar) and .7z, by their name AND their first bytes, at
 *      any depth of the download (dot-files ignored);
 *   1. zips (ZipArchive, read-only): only the members that matter, ePubs and
 *      RAR / 7z volumes, are written to volumes/ under their bare file name
 *      (never a path from the archive: nothing can land outside the work
 *      folder); the larger of two with the same name; encrypted ones skipped;
 *   2. RAR sets and 7z files (the download's own are linked into volumes/,
 *      so a set split between the download and its zips is whole there):
 *      the shared unar / 7z runner (App\Support\ArchiveTool) on each first
 *      volume, into out/<n>. Only when the zips gave no ePub of their own.
 *      One level only: a zip in a zip, a RAR in a RAR, is not followed;
 *   3. the ePub: BookDownloads::chooseEpub() of the work folder (the wanted
 *      book's, else the largest; samples and links ignored), exactly as for
 *      a loose one.
 *
 * Nothing is thrown for a bad archive: what went wrong is the result's
 * problem, in one plain sentence (and the detail in the log), and local says
 * whether the server is to blame for it, not the release. The caller
 * removes the work folder with discard() when it is done with the ePub.
 */
class PackedEpub
{
    /** Archive files looked at per download: a real release has a few dozen at most. */
    public const MAX_ARCHIVES = 200;

    /** Bytes written to a work folder at most (2 GiB): no ebook is anywhere near it, a zip bomb is. */
    public const MAX_BYTES = 2 * 1024 * 1024 * 1024;

    /** Seconds one unar / 7z run may take. */
    public const TOOL_TIMEOUT = 300;

    public const NO_TOOL = 'The ePub is packed in a RAR or 7z archive, and neither unar nor 7z is on the server (NOVARR_UNAR, NOVARR_7Z).';
    public const NOT_WRITTEN = 'Novarr could not write the unpacked files (is the disk that holds storage/app full or read-only?).';
    public const PASSWORD = 'The archive in this download is password-protected.';
    public const INCOMPLETE = 'The archive in this download is incomplete (its first volume is missing).';
    public const TOO_LARGE = 'The archives in this download unpack to more than 2 GB: not an ebook.';

    /** A RAR volume: name.rar, name.r00, name.s00 (or name.part01.rar, read from the .rar). */
    private const RAR_VOLUME = '/^(.+)\.(rar|r\d{2}|s\d{2})$/i';

    public function __construct(private ArchiveTool $tools)
    {
    }

    /**
     * The ePub packed in the download at $path (a file or a folder of the
     * books inbox); of several, the one that is $wanted (EpubChoice).
     *
     * @return array{epub: ?string, workdir: string, from: string, problem: ?string, local: bool}|null
     *   null: the download holds no archive at all. epub: the ePub found
     *   (inside workdir), or null with the problem; from: what it was
     *   unpacked from, for the owner ("13 zip files, then a RAR archive
     *   (x.rar)"); local: the problem is the server's (no room, no tool),
     *   not the archive's. The caller discard()s workdir.
     */
    public function find(string $path, ?NovelRequest $wanted = null): ?array
    {
        $archives = self::archives($path);
        if ($archives === []) {
            return null;
        }
        if (count($archives) > self::MAX_ARCHIVES) {
            Log::warning("Downloads: {$path} has " . count($archives) . ' archives; only the first ' . self::MAX_ARCHIVES . ' are looked at.');
            $archives = array_slice($archives, 0, self::MAX_ARCHIVES);
        }

        $workdir = self::root() . '/' . bin2hex(random_bytes(8));
        $result = ['epub' => null, 'workdir' => $workdir, 'from' => self::describe($archives), 'problem' => null, 'local' => false];
        if (!@mkdir($workdir . '/volumes', 0775, true) && !is_dir($workdir . '/volumes')) {
            Log::warning("Downloads: could not make the work folder {$workdir}.");

            return ['problem' => 'Novarr could not make a working folder to unpack this download in (check that ' . self::root() . ' is writable and has room).', 'local' => true] + $result;
        }

        try {
            return $this->unpack($path, $archives, $workdir, $result, $wanted);
        } catch (\Throwable $e) {
            // Never thrown at the caller: a bad archive is a problem like any other.
            Log::warning("Downloads: unpacking {$path} failed: " . $e->getMessage(), ['exception' => $e]);

            // A full disk is a PHP notice, which Laravel throws.
            if (ShellPageExtractor::couldNotWrite([['output' => $e->getMessage()]])) {
                return ['problem' => self::NOT_WRITTEN, 'local' => true] + $result;
            }

            return ['problem' => self::couldNotUnpack($e->getMessage()), 'local' => $e instanceof ProcessTimedOutException] + $result;
        }
    }

    /** Remove a work folder find() made (only ever one inside the temp root). */
    public function discard(string $workdir): void
    {
        $root = realpath(self::root());
        $real = realpath($workdir);
        if ($root === false || $real === false || $real === $root || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_dir($real) || is_link($workdir)) {
            return;
        }
        // deleteDirectory() unlinks links (the download's volumes), never what they point at.
        File::deleteDirectory($real);
    }

    /** Where the work folders are made. */
    public static function root(): string
    {
        return storage_path('app/tmp/packed-epub');
    }

    /** Bytes the work folder may hold (a seam: tests lower it). */
    protected function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    /**
     * Steps 1 to 3 (see the class).
     *
     * @param list<string> $archives
     */
    private function unpack(string $path, array $archives, string $workdir, array $result, ?NovelRequest $wanted): array
    {
        $volumes = $workdir . '/volumes';
        $zips = array_values(array_filter($archives, fn (string $file) => self::kindOf($file) === 'zip'));
        $loose = array_values(array_filter($archives, fn (string $file) => self::kindOf($file) !== 'zip'));

        // Step 1: the zips' ePubs and volumes, by bare name. origin: name → the zip it came from.
        $origin = [];
        $names = [];
        $problem = $this->fromZips($zips, $volumes, $origin, $names);
        if ($problem === self::TOO_LARGE) {
            return ['problem' => $problem] + $result;
        }
        $epub = BookDownloads::chooseEpub($workdir, $wanted)?->path;
        if ($epub !== null) {
            return ['epub' => $epub, 'from' => basename($origin[basename($epub)] ?? $epub), 'problem' => null] + $result;
        }

        // The download's own volumes beside the zips' (links: nothing is copied out of, or into, the download).
        foreach ($loose as $file) {
            $target = $volumes . '/' . basename($file);
            if (file_exists($target) || is_link($target)) {
                // A zip gave a file of this name too: keep the larger.
                if (filesize($file) <= (int) @filesize($target)) {
                    continue;
                }
                @unlink($target);
                unset($origin[basename($file)]);
            }
            if (!@symlink($file, $target) && !@copy($file, $target)) {
                Log::warning("Downloads: could not link {$file} into {$volumes}.");
            }
        }

        // Step 2: each RAR set and 7z, from its first volume.
        $sets = self::sets($volumes);
        $run = 0;
        foreach ($sets as $set) {
            if ($set['first'] === null) {
                Log::warning("Downloads: the archive {$set['name']} in {$path} has no first volume (" . implode(', ', $set['volumes']) . ').');
                $problem ??= self::INCOMPLETE;
                continue;
            }
            if (!$this->tools->available($set['kind'])) {
                Log::warning("Downloads: {$path} holds {$set['first']}, and neither unar nor 7z is on the server.");
                $problem ??= self::NO_TOOL;
                continue;
            }
            $out = $workdir . '/out/' . (++$run);
            File::ensureDirectoryExists($out, 0775);
            $ran = $this->tools->unpack($volumes . '/' . $set['first'], $set['kind'], $out, self::TOOL_TIMEOUT);
            if (self::size($workdir) > $this->maxBytes()) {
                Log::warning("Downloads: {$set['first']} in {$path} unpacks to more than " . $this->maxBytes() . ' bytes.');

                return ['problem' => self::TOO_LARGE] + $result;
            }
            if (!$ran['ok']) {
                $said = implode("\n", array_map(fn (array $f) => "{$f['tool']}: {$f['output']}", $ran['failures']));
                Log::warning("Downloads: could not unpack {$set['first']} in {$path}: " . ($said !== '' ? $said : 'no tool ran'));
                $problem ??= !$ran['tried'] ? self::NO_TOOL : self::toolProblem($ran['failures']);
                continue;
            }
            if (BookDownloads::chooseEpub($out) !== null) {
                // One of all the sets' ePubs is chosen below; remember where each came from.
                $origin['out/' . $run] = self::describeSet($set, $origin);
            }
        }

        // Step 3: the ePub, as for a loose one.
        $epub = BookDownloads::chooseEpub($workdir, $wanted)?->path;
        if ($epub !== null) {
            $relative = substr($epub, strlen($workdir) + 1);
            $from = preg_match('#^(out/\d+)/#', $relative, $m) ? ($origin[$m[1]] ?? $result['from']) : $result['from'];

            return ['epub' => $epub, 'from' => $from, 'problem' => null] + $result;
        }
        if ($problem === null) {
            $has = is_dir($workdir . '/out') ? BookDownloads::listing($workdir . '/out') : '';
            $has = $has !== '' ? $has : implode(', ', array_slice($names, 0, 5));
            $problem = 'The archives in this download hold no ePub' . ($has !== '' ? " (they have {$has})." : '.');
        }

        return ['problem' => $problem, 'local' => in_array($problem, [self::NO_TOOL, self::NOT_WRITTEN], true)] + $result;
    }

    /**
     * Step 1: write the zips' ePubs and RAR / 7z volumes to $volumes, by
     * bare name, the larger of two with one name. The whole size is checked
     * against the limit from the zips' own directories BEFORE anything is
     * written, and again while copying (a directory can lie).
     *
     * @param list<string> $zips
     * @param array<string,string> $origin  filled: name → the zip it came from
     * @param list<string> $names  filled: the zips' file names (for "they have …")
     * @return ?string  a problem (the first), or null
     */
    private function fromZips(array $zips, string $volumes, array &$origin, array &$names): ?string
    {
        $problem = null;
        $wanted = []; // name → [zip, index, size]
        foreach ($zips as $file) {
            $zip = new \ZipArchive();
            $opened = $zip->open($file, \ZipArchive::RDONLY);
            if ($opened !== true) {
                Log::warning("Downloads: the zip {$file} could not be opened (ZipArchive error {$opened}).");
                $problem ??= self::couldNotUnpack('a damaged zip file: ' . basename($file));
                continue;
            }
            try {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if ($stat === false) {
                        continue;
                    }
                    $name = basename(str_replace('\\', '/', (string) $stat['name']));
                    // The zip-slip guard: a bare name only, never "", ".", ".." or a dot-file.
                    if ($name === '' || str_starts_with($name, '.') || str_ends_with((string) $stat['name'], '/') || str_contains($name, "\0")) {
                        continue;
                    }
                    $names[] = $name;
                    if (!self::wantedMember($name)) {
                        continue;
                    }
                    if (($stat['encryption_method'] ?? 0) !== 0) {
                        // Skipped; said only when nothing else gives an ePub.
                        Log::warning("Downloads: {$name} in {$file} is encrypted; skipped.");
                        $problem ??= self::PASSWORD;
                        continue;
                    }
                    if (!isset($wanted[$name]) || $stat['size'] > $wanted[$name][2]) {
                        $wanted[$name] = [$file, $i, (int) $stat['size']];
                    }
                }
            } finally {
                $zip->close();
            }
        }

        $total = array_sum(array_map(fn (array $w) => $w[2], $wanted));
        if ($total > $this->maxBytes()) {
            Log::warning('Downloads: the zips ' . implode(', ', array_map('basename', $zips)) . " hold {$total} bytes of ePubs and volumes.");

            return self::TOO_LARGE;
        }

        $written = 0;
        foreach ($wanted as $name => [$file, $index, $size]) {
            $zip = new \ZipArchive();
            if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
                continue;
            }
            try {
                $in = $zip->getStreamIndex($index);
                $out = @fopen($volumes . '/' . $name, 'wb');
                if ($in === false || $out === false) {
                    Log::warning("Downloads: {$name} in {$file} could not be unpacked.");
                    $problem ??= $out === false ? self::NOT_WRITTEN : self::couldNotUnpack("{$name} could not be read from " . basename($file));
                    is_resource($in) && fclose($in);
                    is_resource($out) && fclose($out);
                    continue;
                }
                $room = $this->maxBytes() - $written;
                $copied = (int) stream_copy_to_stream($in, $out, $room + 1);
                fclose($in);
                fclose($out);
                $written += $copied;
                if ($copied > $room) {
                    Log::warning("Downloads: {$name} in {$file} is larger than its zip says.");

                    return self::TOO_LARGE;
                }
                $origin[$name] = $file;
            } finally {
                $zip->close();
            }
        }

        return $problem;
    }

    /**
     * The RAR sets and 7z files in $volumes, each with its first volume (or
     * null: missing). A set is name.rar + name.rNN / name.sNN, or
     * name.partNN.rar; files that are not what their name says (by their
     * first bytes) are left out.
     *
     * @return list<array{name: string, kind: string, first: ?string, volumes: list<string>}>
     */
    private static function sets(string $volumes): array
    {
        $sets = [];
        $files = scandir($volumes) ?: [];
        sort($files, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($files as $name) {
            $file = $volumes . '/' . $name;
            if ($name === '.' || $name === '..' || !is_file($file)) {
                continue;
            }
            $kind = self::kindOf($file);
            if ($kind === ArchiveTool::SEVENZIP) {
                $sets['7z:' . $name] = ['name' => $name, 'kind' => ArchiveTool::SEVENZIP, 'first' => $name, 'volumes' => [$name]];
                continue;
            }
            if ($kind !== ArchiveTool::RAR || !preg_match(self::RAR_VOLUME, $name, $m)) {
                continue;
            }
            $stem = $m[1];
            $first = strtolower($m[2]) === 'rar';
            if ($first && preg_match('/^(.+)\.part(\d+)$/i', $stem, $p)) {
                // name.part01.rar: only part 1 is the first volume.
                $stem = $p[1];
                $first = (int) $p[2] === 1;
            }
            $key = 'rar:' . mb_strtolower($stem);
            $sets[$key] ??= ['name' => $stem, 'kind' => ArchiveTool::RAR, 'first' => null, 'volumes' => []];
            $sets[$key]['volumes'][] = $name;
            if ($first) {
                $sets[$key]['first'] = $name;
            }
        }

        return array_values($sets);
    }

    /**
     * The download's archives (zips, RAR volumes, 7z), by name and first
     * bytes, at any depth; dot-files, dot-folders and links left out.
     *
     * @return list<string>
     */
    private static function archives(string $path): array
    {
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
            Log::warning("Downloads: cannot read {$path}: " . $e->getMessage());
        }
        sort($found, SORT_NATURAL | SORT_FLAG_CASE);

        return $found;
    }

    /** zip, rar or 7z when the file's name AND first bytes say so (ShellPageExtractor::kind()), else null. */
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

    /** A zip member worth writing out: an ePub, or a RAR / 7z volume (never another zip). */
    private static function wantedMember(string $name): bool
    {
        return (bool) preg_match('/\.(epub|7z)$/i', $name) || (bool) preg_match(self::RAR_VOLUME, $name);
    }

    /**
     * What the download's archives are, for the owner: "Book.zip",
     * "13 zip files", "Book.rar", "2 zip files and Book.rar".
     *
     * @param list<string> $archives
     */
    private static function describe(array $archives): string
    {
        $zips = array_values(array_filter($archives, fn (string $f) => self::kindOf($f) === ShellPageExtractor::ZIP));
        $parts = $zips !== [] ? [self::zipCount($zips)] : [];
        foreach (array_diff($archives, $zips) as $file) {
            if (self::isFirstVolume(basename($file))) {
                $parts[] = basename($file);
            }
        }

        // Only volumes without their first: the first file found names them.
        return implode(' and ', $parts !== [] ? $parts : [basename($archives[0])]);
    }

    /** A 7z, name.rar, or the first of name.partNN.rar. */
    private static function isFirstVolume(string $name): bool
    {
        if (preg_match('/\.part(\d+)\.rar$/i', $name, $p)) {
            return (int) $p[1] === 1;
        }

        return (bool) preg_match('/\.(rar|7z)$/i', $name);
    }

    /**
     * Where one set's ePub came from: "x.rar" (loose in the download), or
     * "13 zip files, then a RAR archive (x.rar)".
     *
     * @param array<string,string> $origin
     */
    private static function describeSet(array $set, array $origin): string
    {
        $zips = array_values(array_unique(array_filter(array_map(fn (string $v) => $origin[$v] ?? null, $set['volumes']))));
        if ($zips === []) {
            return $set['first'];
        }
        $what = $set['kind'] === ArchiveTool::RAR ? 'a RAR archive' : 'a 7z archive';

        return self::zipCount($zips) . ", then {$what} ({$set['first']})";
    }

    /** "Book.zip" for one, "13 zip files" for more. */
    private static function zipCount(array $zips): string
    {
        return count($zips) === 1 ? basename($zips[0]) : count($zips) . ' zip files';
    }

    /** The tool's failure as the owner reads it: no room to write, password-protected, else its first line. */
    private static function toolProblem(array $failures): string
    {
        $said = implode("\n", array_map(fn (array $f) => (string) $f['output'], $failures));
        if (ShellPageExtractor::couldNotWrite($failures)) {
            return self::NOT_WRITTEN;
        }
        if (preg_match('/password|encrypt/i', $said)) {
            return self::PASSWORD;
        }
        $first = '';
        foreach (preg_split('/\R/', $said) ?: [] as $line) {
            if (trim($line) !== '') {
                $first = trim($line);
                break;
            }
        }

        return self::couldNotUnpack($first !== '' ? $first : 'the tool gave no reason');
    }

    private static function couldNotUnpack(string $why): string
    {
        $why = rtrim(mb_substr(trim($why), 0, 200), '.');

        return "The archive in this download could not be unpacked ({$why}).";
    }

    /** Bytes of the regular files under $dir (links not followed, not counted). */
    private static function size(string $dir): int
    {
        $total = 0;
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file->isLink() && $file->isFile()) {
                    $total += $file->getSize();
                }
            }
        } catch (\Throwable) {
        }

        return $total;
    }
}
