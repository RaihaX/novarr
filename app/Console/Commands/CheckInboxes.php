<?php

namespace App\Console\Commands;

use App\Services\AdminAlert;
use App\Services\InboxHealth;
use App\Services\Requests\RequestNotifier;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Check that the comics, audiobooks and books inboxes can be read
 * (App\Services\InboxHealth) and store the result Health and Downloads
 * show. Every five minutes (routes/console.php).
 *
 * When an inbox is found unreadable, the owner is told once (AdminAlert),
 * and not again for the same folder within ALERT_REPEAT_HOURS, even if it
 * came back in between (as storage:measure does for a low disk). When an
 * inbox they were told about can be read again, they are told that too.
 * An unreadable inbox is a finding, not a failure: the command exits 0.
 */
class CheckInboxes extends Command
{
    protected $signature = 'inboxes:check';

    protected $description = 'Check that the comics, audiobooks and books inboxes can be read (Health warns when one cannot)';

    /** When the owner was last told a folder cannot be read (ISO-8601): the prefix, then sha1 of the path. */
    public const ALERT_KEY = 'inbox_health_alerted_at:';

    public const ALERT_REPEAT_HOURS = 24;

    public function handle(InboxHealth $health, AdminAlert $alert): int
    {
        $previous = [];
        foreach ($health->stored()['inboxes'] ?? [] as $row) {
            $previous[$row['path']] = $row;
        }

        $state = $health->check(function (array $row) {
            $name = ucfirst($row['label']) . ' inbox';
            if ($row['skipped']) {
                $this->line(sprintf('%-32s not set up (%s)', $name, $row['path']));
            } elseif ($row['ok']) {
                $this->line(sprintf('%-32s OK (%s)', $name, $row['path']));
            } else {
                $this->warn(sprintf('%-32s %s (%s)', $name, $row['reason'], $row['path']));
            }
        });

        foreach ($state['inboxes'] as $i => $row) {
            $before = $previous[$row['path']] ?? null;
            if (!$row['ok'] && !$row['alerted']) {
                $state['inboxes'][$i]['alerted'] = $this->tellUnreadable($alert, $row);
            } elseif ($row['ok'] && $before !== null && empty($before['ok']) && !empty($before['alerted'])) {
                $this->tellReadable($alert, $row);
            }
        }
        $health->store($state);

        return self::SUCCESS;
    }

    /** Whether the owner was told (false within ALERT_REPEAT_HOURS of the last time). */
    private function tellUnreadable(AdminAlert $alert, array $row): bool
    {
        $key = self::ALERT_KEY . sha1($row['path']);
        $last = Cache::get($key);
        if (is_string($last) && Carbon::parse($last)->gt(now()->subHours(self::ALERT_REPEAT_HOURS))) {
            $this->line("The owner was already told about {$row['path']} in the last " . self::ALERT_REPEAT_HOURS . ' hours.');

            return false;
        }

        [$subject, $message] = self::unreadableMessage($row);
        $alert->send($subject, $message, self::pageUrl(), [
            'eyebrow' => 'Health',
            'heading' => ucfirst(InboxHealth::joinLabels($row['labels'])) . ' inbox cannot be read',
            'tone' => 'warning',
            'intro' => 'Finished downloads are not imported until Novarr can read this folder again. ' . InboxHealth::advice($row['reason']),
            'facts' => ['Folder' => $row['path'], 'Reason' => (string) $row['reason']],
            'button' => 'Open Health',
        ]);
        Cache::put($key, now()->toIso8601String(), now()->addHours(self::ALERT_REPEAT_HOURS * 2));
        Log::warning("Inboxes: {$message}");
        $this->warn("Alert sent: {$message}");

        return true;
    }

    private function tellReadable(AdminAlert $alert, array $row): void
    {
        [$subject, $message] = self::readableMessage($row);
        $alert->send($subject, $message, self::pageUrl(), [
            'eyebrow' => 'Health',
            'heading' => ucfirst(InboxHealth::joinLabels($row['labels'])) . ' inbox is back',
            'tone' => 'success',
            'intro' => $message,
            'facts' => ['Folder' => $row['path']],
            'button' => 'Open Health',
        ]);
        Log::info("Inboxes: {$message}");
        $this->info("Told the owner: {$message}");
    }

    /** @return array{0: string, 1: string} subject, message */
    public static function unreadableMessage(array $row): array
    {
        $label = InboxHealth::joinLabels($row['labels']);

        return [
            "Novarr cannot read the {$label} inbox",
            "Novarr cannot read the {$label} inbox ({$row['path']}): {$row['reason']}. "
                . 'Finished downloads are not imported until it is back. ' . InboxHealth::advice($row['reason']),
        ];
    }

    /** @return array{0: string, 1: string} subject, message */
    public static function readableMessage(array $row): array
    {
        $label = InboxHealth::joinLabels($row['labels']);

        return [
            "Novarr can read the {$label} inbox again",
            "The {$label} inbox ({$row['path']}) can be read again: finished downloads are imported again.",
        ];
    }

    /** Health on the home address (APP_URL), where admin pages work. */
    public static function pageUrl(): string
    {
        return RequestNotifier::adminBase() . route('health.index', [], false);
    }
}
