<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;

/**
 * The real ArchiveTool: unar and 7z, as config('novarr.comics.unar') and
 * config('novarr.comics.sevenzip') name them (NOVARR_UNAR, NOVARR_7Z). Each
 * is run with an argument list (no shell), with the timeout it is given.
 */
class ShellArchiveTool implements ArchiveTool
{
    public function available(string $kind): bool
    {
        return self::have($this->unar()) || self::have($this->sevenZip());
    }

    public function unpack(string $file, string $kind, string $directory, int $timeout): array
    {
        $tools = $kind === self::RAR ? ['unar', '7z'] : ['7z', 'unar'];
        $tried = false;
        $failures = [];
        foreach ($tools as $tool) {
            $binary = $tool === 'unar' ? $this->unar() : $this->sevenZip();
            if (!self::have($binary)) {
                continue;
            }
            $tried = true;
            // unar: -o where, -D no folder of its own, -f overwrite, -q quiet; 7z: x keeps paths.
            $command = $tool === 'unar'
                ? [$binary, '-q', '-f', '-D', '-o', $directory, $file]
                : [$binary, 'x', '-y', '-bd', '-o' . $directory, $file];
            $result = Process::timeout($timeout)->run($command);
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

    private function unar(): string
    {
        return (string) config('novarr.comics.unar', 'unar');
    }

    private function sevenZip(): string
    {
        return (string) config('novarr.comics.sevenzip', '7z');
    }
}
