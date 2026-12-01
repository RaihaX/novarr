<?php

namespace App\Audiobooks;

use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Time spent listening, counted from consecutive progress writes of one
 * reader in one audiobook (ListeningProgress::record() calls add()), in
 * two figures:
 *
 *   real  (seconds)        = min( forward position delta / speed,
 *                                 wall-clock time between the writes + SLACK_SECONDS,
 *                                 MAX_SECONDS_PER_WRITE )
 *   book  (audio_seconds)  = min( forward position delta,
 *                                 (wall-clock time + SLACK_SECONDS) × speed,
 *                                 MAX_SECONDS_PER_WRITE × speed )
 *
 * the same clamps, the second in book time, so book ≈ real × speed: at 2x
 * a real minute is two minutes of the book. Stats ("hours listened") and
 * Readers show real time, the time the reader spent listening (an hour at
 * 1.8x covers 1.8 hours of the book). Book time is recorded beside it,
 * shown nowhere; ListeningBackfill measured the uncounted early listening
 * with it.
 *
 * Either way a pause (long wall-clock gap, no movement) adds nothing, a
 * seek forward adds at most what the time that really passed could play,
 * and a write replayed from an offline queue counts by its own recorded
 * time. Going back adds nothing. The first write for a book has nothing to
 * compare with and adds nothing either (clients write every 15 s while
 * playing).
 *
 * Both are rolled up per (reader, day, hour, audiobook) in the app
 * timezone, in listening_activity. Listening from before that table
 * existed was topped up once by ListeningBackfill.
 */
class ListeningTime
{
    public const TABLE = 'listening_activity';

    /** Clock rounding between the two writes' times (whole seconds). */
    public const SLACK_SECONDS = 2;

    /** One write never adds more than this (clients write every 15 s while playing). */
    public const MAX_SECONDS_PER_WRITE = 600;

    /**
     * Real seconds listened between a previous write ($fromMs at $fromAt)
     * and a new one ($toMs at $toAt, at $speed). Pure: no database.
     */
    public static function listenedSeconds(int $fromMs, CarbonInterface $fromAt, int $toMs, CarbonInterface $toAt, float $speed): int
    {
        $forwardMs = $toMs - $fromMs;
        if ($forwardMs <= 0) {
            return 0;
        }
        $speed = self::clampSpeed($speed);
        $wall = $toAt->getTimestamp() - $fromAt->getTimestamp();
        if ($wall < 0) {
            return 0;
        }
        $byPosition = $forwardMs / 1000 / $speed;

        return (int) floor(max(0, min($byPosition, $wall + self::SLACK_SECONDS, self::MAX_SECONDS_PER_WRITE)));
    }

    /**
     * Seconds of the book heard between the same two writes: the clamps of
     * listenedSeconds() in book time (wall-clock and cap × speed). Pure.
     */
    public static function audioSeconds(int $fromMs, CarbonInterface $fromAt, int $toMs, CarbonInterface $toAt, float $speed): int
    {
        $forwardMs = $toMs - $fromMs;
        if ($forwardMs <= 0) {
            return 0;
        }
        $speed = self::clampSpeed($speed);
        $wall = $toAt->getTimestamp() - $fromAt->getTimestamp();
        if ($wall < 0) {
            return 0;
        }

        return (int) floor(max(0, min($forwardMs / 1000, ($wall + self::SLACK_SECONDS) * $speed, self::MAX_SECONDS_PER_WRITE * $speed)));
    }

    /**
     * The listening_activity key of $userId's hour of $at in $audiobookId:
     * day and hour in the app timezone.
     *
     * @return array{user_id: int, day: string, hour: int, audiobook_id: int}
     */
    public static function bucketKey(int $userId, int $audiobookId, CarbonInterface $at): array
    {
        $local = $at->copy()->setTimezone(config('app.timezone'));

        return [
            'user_id' => $userId,
            'day' => $local->toDateString(),
            'hour' => (int) $local->format('G'),
            'audiobook_id' => $audiobookId,
        ];
    }

    /** Adds real $seconds and book $audioSeconds to the reader's row for the hour of $at (app timezone). */
    public function add(int $userId, int $audiobookId, CarbonInterface $at, int $seconds, int $audioSeconds): void
    {
        $seconds = max(0, $seconds);
        $audioSeconds = max(0, $audioSeconds);
        if ($seconds === 0 && $audioSeconds === 0) {
            return;
        }
        $key = self::bucketKey($userId, $audiobookId, $at);
        $increment = fn() => DB::table(self::TABLE)->where($key)->incrementEach(['seconds' => $seconds, 'audio_seconds' => $audioSeconds]);

        if ($increment() > 0) {
            return;
        }
        try {
            DB::table(self::TABLE)->insert($key + ['seconds' => $seconds, 'audio_seconds' => $audioSeconds]);
        } catch (UniqueConstraintViolationException) {
            $increment();
        }
    }

    /** $speed within ListeningProgress's range; 1.0 when not positive. */
    private static function clampSpeed(float $speed): float
    {
        return max(ListeningProgress::MIN_SPEED, min(ListeningProgress::MAX_SPEED, $speed > 0 ? $speed : 1.0));
    }
}
