<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Whether Novarr can read its three download inboxes (comics, audiobooks,
 * books). In production they are network shares (NFS bind mounts): a share
 * that went stale ("Stale file handle") looks like an empty folder to the
 * scanners, so downloads finish and are never imported, without a word.
 *
 * The check runs only from `inboxes:check` (scheduled every five minutes),
 * never during a web request: a hard NFS mount whose server is down blocks
 * stat() for ever and would hang the page. Its result is stored in the cache
 * (STATE_KEY) and the pages read only that (problems()).
 *
 * Which inboxes count: one the owner set (its path differs from the built-in
 * default under storage/app) must exist and be listable. One at its default
 * path that does not exist is simply unused (the folders are made on
 * demand) and is not a problem; one that exists but cannot be listed is.
 * Two inboxes on the same path are checked and reported once.
 *
 * Hangs: before a path is touched a "checking" marker (CHECKING_KEY) is
 * stored, and it is cleared when the check returns. A marker older than
 * HANG_MINUTES means the check is stuck on that path: the share does not
 * answer.
 */
class InboxHealth
{
    /** The last check: checked_at, and per path labels, path, ok, reason, since, alerted. */
    public const STATE_KEY = 'inbox_health';

    /** The path being checked right now: path, label, started_at. */
    public const CHECKING_KEY = 'inbox_health_checking';

    /** A check still running after this many minutes is stuck on its path. */
    public const HANG_MINUTES = 2;

    /** The reason given when the folder is not there at all. */
    public const MISSING = 'the folder does not exist';

    /**
     * The inboxes, in the order the pages name them: label, config key, the
     * configured path and the built-in default (config/novarr.php falls back
     * to it when the env variable is empty). Config only, never env(): the
     * config is cached in production.
     *
     * @return list<array{label: string, key: string, path: string, default: string}>
     */
    public static function inboxes(): array
    {
        $inbox = fn(string $label, string $key, string $default) => [
            'label' => $label,
            'key' => $key,
            'path' => self::normalise((string) config($key, $default)),
            'default' => self::normalise($default),
        ];

        return [
            $inbox('comics', 'novarr.comics.inbox', storage_path('app/comics-inbox')),
            $inbox('audiobooks', 'novarr.audiobooks.inbox', storage_path('app/audiobooks-inbox')),
            $inbox('books', 'novarr.books.download_inbox', storage_path('app/books-inbox')),
        ];
    }

    /**
     * Check every inbox (one path at a time, behind the "checking" marker),
     * store the result and return it. $progress is told each path's result.
     * A path still unreadable keeps the `since` (and `alerted`) of the
     * previous check.
     *
     * @param  (callable(array): void)|null  $progress
     * @return array{checked_at: string, inboxes: list<array>}
     */
    public function check(?callable $progress = null): array
    {
        $previous = [];
        foreach ($this->stored()['inboxes'] ?? [] as $row) {
            $previous[$row['path']] = $row;
        }

        $rows = [];
        foreach ($this->byPath() as $path => $group) {
            $label = self::joinLabels($group['labels']);
            Cache::forever(self::CHECKING_KEY, ['path' => $path, 'label' => $label, 'started_at' => now()->toIso8601String()]);
            try {
                [$readable, $reason] = self::probe($path);
            } finally {
                Cache::forget(self::CHECKING_KEY);
            }

            // An unused inbox at its default path: nothing to read yet.
            $skipped = !$readable && $reason === self::MISSING && $group['default'];
            $ok = $readable || $skipped;
            $before = $previous[$path] ?? null;
            $stillBad = !$ok && $before !== null && empty($before['ok']);

            $row = [
                'labels' => $group['labels'],
                'label' => $label,
                'path' => $path,
                'ok' => $ok,
                'skipped' => $skipped,
                'reason' => $ok ? null : $reason,
                'since' => $ok ? null : ($stillBad && !empty($before['since']) ? $before['since'] : now()->toIso8601String()),
                'alerted' => $stillBad && !empty($before['alerted']),
            ];
            $rows[] = $row;
            if ($progress !== null) {
                $progress($row);
            }
        }

        $state = ['checked_at' => now()->toIso8601String(), 'inboxes' => $rows];
        $this->store($state);

        return $state;
    }

    /** The last stored check (empty when none has run). */
    public function stored(): array
    {
        $state = Cache::get(self::STATE_KEY);

        return is_array($state) ? $state : [];
    }

    public function store(array $state): void
    {
        Cache::forever(self::STATE_KEY, $state);
    }

    /**
     * What the pages warn about, from the cache only (no filesystem call: a
     * dead share would hang the page): each inbox the last check could not
     * read, and the path a check has been stuck on for HANG_MINUTES. Empty
     * when all is well or no check has run yet.
     *
     * @return list<array{label: string, path: string, reason: ?string, since: ?Carbon, hanging: bool}>
     */
    public function problems(): array
    {
        $problems = [];

        $checking = Cache::get(self::CHECKING_KEY);
        $hangingPath = null;
        if (is_array($checking) && !empty($checking['started_at']) && !empty($checking['path'])) {
            $started = self::date($checking['started_at']);
            if ($started !== null && $started->lte(now()->subMinutes(self::HANG_MINUTES))) {
                $hangingPath = (string) $checking['path'];
                $problems[] = [
                    'label' => trim((string) ($checking['label'] ?? '') . ' inbox'),
                    'path' => $hangingPath,
                    'reason' => 'The network share does not answer',
                    'since' => $started,
                    'hanging' => true,
                ];
            }
        }

        foreach ($this->stored()['inboxes'] ?? [] as $row) {
            if (!empty($row['ok']) || ($row['path'] ?? null) === $hangingPath) {
                continue;
            }
            $problems[] = [
                'label' => (string) ($row['label'] ?? '') . ' inbox',
                'path' => (string) ($row['path'] ?? ''),
                'reason' => $row['reason'] ?? null,
                'since' => self::date($row['since'] ?? null),
                'hanging' => false,
            ];
        }

        return $problems;
    }

    /**
     * What the owner can do about a reason, in plain words (the pages and
     * the alert add it after the reason).
     */
    public static function advice(?string $reason): string
    {
        $reason = strtolower((string) $reason);

        return match (true) {
            str_contains($reason, 'stale file handle') => 'This usually means the network share was remounted: remount it, or restart the machine or container Novarr runs in.',
            $reason === self::MISSING => 'Check that the network share is mounted and that the folder is where Novarr is told it is.',
            str_contains($reason, 'permission denied') => 'Check that the user Novarr runs as may read the folder.',
            str_contains($reason, 'does not answer') => 'The network share may be down: check the server it comes from.',
            default => 'Check that the folder is mounted and readable.',
        };
    }

    /**
     * Whether $path can be listed, and why not: the OS's reason (the text
     * after the last ": " of PHP's warning, "Stale file handle",
     * "Permission denied"), or MISSING when there is no such folder.
     *
     * @return array{0: bool, 1: ?string}
     */
    public static function probe(string $path): array
    {
        clearstatcache(true, $path);
        // PHP's last warning, caught here: Laravel's own error handler takes
        // warnings first, so error_get_last() would stay empty.
        $message = '';
        set_error_handler(function (int $level, string $text) use (&$message) {
            $message = $text;

            return true;
        });
        try {
            $listed = scandir($path);
            $isDir = $listed !== false && is_dir($path);
        } finally {
            restore_error_handler();
        }
        if ($isDir) {
            return [true, null];
        }

        $reason = ($at = strrpos($message, ': ')) !== false ? trim(substr($message, $at + 2)) : trim($message);
        if ($reason === '' || stripos($reason, 'No such file or directory') !== false) {
            $reason = file_exists($path) ? 'the folder cannot be read' : self::MISSING;
        }

        return [false, $reason];
    }

    /** "comics", "comics and audiobooks", "comics, audiobooks and books". */
    public static function joinLabels(array $labels): string
    {
        $labels = array_values($labels);
        $last = array_pop($labels);

        return $labels === [] ? (string) $last : implode(', ', $labels) . ' and ' . $last;
    }

    /**
     * The inboxes grouped by path: labels, and whether the path is every
     * one's built-in default (a path any of them was set to counts as set).
     *
     * @return array<string, array{labels: list<string>, default: bool}>
     */
    private function byPath(): array
    {
        $groups = [];
        foreach (self::inboxes() as $inbox) {
            $group = $groups[$inbox['path']] ?? ['labels' => [], 'default' => true];
            $group['labels'][] = $inbox['label'];
            $group['default'] = $group['default'] && $inbox['path'] === $inbox['default'];
            $groups[$inbox['path']] = $group;
        }

        return $groups;
    }

    private static function normalise(string $path): string
    {
        $trimmed = rtrim($path, '/');

        return $trimmed === '' ? $path : $trimmed;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
