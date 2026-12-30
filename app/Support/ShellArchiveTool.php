<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;

/**
 * The real ArchiveTool: unrar, unar and 7z, as config('novarr.comics.unrar'),
 * config('novarr.comics.unar') and config('novarr.comics.sevenzip') name them
 * (NOVARR_UNRAR, NOVARR_UNAR, NOVARR_7Z). Each is run with an argument list
 * (no shell), with the timeout it is given.
 *
 * unrar (RARLAB's own) is asked first for a RAR: unar and Debian's 7z cannot
 * unpack many RAR5 files. The free "unrar-free" does not take its switches;
 * it fails, and the next tool is asked.
 */
class ShellArchiveTool implements ArchiveTool
{
    public function available(string $kind): bool
    {
        foreach (self::toolsFor($kind) as $tool) {
            if (self::have($this->binary($tool))) {
                return true;
            }
        }

        return false;
    }

    public function unpack(string $file, string $kind, string $directory, int $timeout): array
    {
        $tried = false;
        $failures = [];
        foreach (self::toolsFor($kind) as $tool) {
            $binary = $this->binary($tool);
            if (!self::have($binary)) {
                continue;
            }
            $tried = true;
            $command = match ($tool) {
                // x keeps paths, -o+ overwrite, -p- never ask for a password,
                // -idq errors only; the folder is told by its closing slash.
                'unrar' => [$binary, 'x', '-y', '-o+', '-p-', '-idq', '--', $file, rtrim($directory, '/') . '/'],
                // -o where, -D no folder of its own, -f overwrite, -q quiet.
                'unar' => [$binary, '-q', '-f', '-D', '-o', $directory, $file],
                // x keeps paths.
                '7z' => [$binary, 'x', '-y', '-bd', '-o' . $directory, $file],
            };
            // A UTF-8 locale: unrar writes names with accents through it.
            $result = Process::timeout($timeout)->env($tool === 'unrar' ? ['LC_ALL' => 'C.UTF-8'] : [])->run($command);
            if ($result->successful()) {
                return ['tried' => true, 'ok' => true, 'tool' => $tool, 'failures' => $failures];
            }
            $failures[] = ['tool' => $tool, 'output' => trim($result->errorOutput() ?: $result->output())];
        }

        return ['tried' => $tried, 'ok' => false, 'tool' => null, 'failures' => $failures];
    }

    /** Is this binary there: a path that is executable, or a name on the PATH (asked once per process)? */
    public static function have(string $binary): bool
    {
        static $found = [];
        if (!array_key_exists($binary, $found)) {
            if (str_contains($binary, '/')) {
                $found[$binary] = is_executable($binary);
            } else {
                try {
                    $found[$binary] = Process::timeout(10)->run(['sh', '-c', 'command -v ' . escapeshellarg($binary)])->successful();
                } catch (\Throwable) {
                    $found[$binary] = false;
                }
            }
        }

        return $found[$binary];
    }

    /** The tools for a kind, the best first. @return list<string> */
    private static function toolsFor(string $kind): array
    {
        return $kind === self::RAR ? ['unrar', 'unar', '7z'] : ['7z', 'unar'];
    }

    private function binary(string $tool): string
    {
        return (string) match ($tool) {
            'unrar' => config('novarr.comics.unrar', 'unrar'),
            'unar' => config('novarr.comics.unar', 'unar'),
            '7z' => config('novarr.comics.sevenzip', '7z'),
        };
    }
}
