<?php

namespace App\Support;

use App\Services\BackgroundHealth;

/**
 * The queue of the long jobs (a series' download, the inbox scans, a painted
 * cover, checking an audiobook upload, emptying the Trash…), so they need not
 * hold up the short ones (send to Kindle, ranking a request, metadata).
 *
 * Off by default: without novarr.queues.long (NOVARR_QUEUE_LONG) every job
 * goes where it always went. A queue no worker listens to is never worked,
 * so whatever drains or watches the queues asks isSeparate() /
 * BackgroundHealth::queues() rather than naming them.
 */
final class LongQueue
{
    /** The queue for a long job: the configured one, else $otherwise, the job's usual queue (null: the connection's default). */
    public static function name(?string $otherwise = 'commands'): ?string
    {
        return config('novarr.queues.long') ?: $otherwise;
    }

    /** Is there a queue for them that the usual workers do not listen to? */
    public static function isSeparate(): bool
    {
        return self::name(null) !== null && !in_array(self::name(null), BackgroundHealth::QUEUES, true);
    }
}
