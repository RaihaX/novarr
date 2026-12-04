<?php

namespace Tests\Support;

use App\Support\ArchiveTool;

/**
 * An ArchiveTool without unar / 7z. unpack() "extracts" $epub (a prepared
 * ePub file) into the folder as $epubName, or fails with $failure (what
 * the tool said). $available false: no tool on the server. $calls lists
 * each run: the file, its kind, the folder and the files beside the file
 * at that moment (what the real tool would see).
 */
class FakeArchiveTool implements ArchiveTool
{
    public bool $available = true;

    public ?string $epub = null;

    public string $epubName = 'x1.epub';

    public ?string $failure = null;

    /** @var list<array{file: string, kind: string, directory: string, beside: list<string>}> */
    public array $calls = [];

    public function available(string $kind): bool
    {
        return $this->available;
    }

    public function unpack(string $file, string $kind, string $directory, int $timeout): array
    {
        $beside = array_values(array_diff(scandir(dirname($file)) ?: [], ['.', '..']));
        $this->calls[] = ['file' => $file, 'kind' => $kind, 'directory' => $directory, 'beside' => $beside];
        if (!$this->available) {
            return ['tried' => false, 'ok' => false, 'tool' => null, 'failures' => []];
        }
        if ($this->failure !== null) {
            return ['tried' => true, 'ok' => false, 'tool' => null, 'failures' => [['tool' => 'unar', 'output' => $this->failure]]];
        }
        if ($this->epub !== null) {
            copy($this->epub, $directory . '/' . $this->epubName);
        }

        return ['tried' => true, 'ok' => true, 'tool' => 'unar', 'failures' => []];
    }
}
