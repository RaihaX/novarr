<?php

namespace App\Audiobooks;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Time spent listening, counted from a reader's progress writes in one
 * audiobook (ListeningProgress::record() calls these), in two figures:
 * real time (`seconds`, the time the reader spent listening) and book time
 * (`audio_seconds`, the stretch of the book heard: at 2x a real minute is
 * two minutes of the book). Stats ("hours listened") and Readers show real
 * time (an hour at 1.8x covers 1.8 hours of the book). Book time is
 * recorded beside it, shown nowhere; ListeningBackfill measured the
 * uncounted early listening with it.
 *
 * Two modes, by what the write carries:
 *
 * 1. `played_ms` (newer clients): the real milliseconds the audio actually
 *    played on that device since its last write the server acknowledged.
 *    A client that could not send keeps adding to it, so one late write
 *    carries a whole stretch of offline listening (the phone apps keep only
 *    the latest unsent position per audiobook, so mode 2 would credit two
 *    offline hours as one write's cap). playedSeconds():
 *
 *      real  = min( played_ms / 1000, wall-clock since the previous write + SLACK_SECONDS )
 *              (no previous write: min( played_ms / 1000, MAX_PLAYED_SECONDS ))
 *      book  = round( real × speed )
 *
 *    The wall clock is the guard (no per-write cap): a resent write (same
 *    time) adds at most SLACK_SECONDS. Position movement does not matter:
 *    a rewind listened again counts, a seek forward or "mark as finished"
 *    adds nothing by itself. The seconds are taken to END at the write's
 *    time and spread backwards over the hours they cover (spread(),
 *    addPlayed()): 2 h ending 14:20 is 20 min in hour 14, 60 in 13 and 40
 *    in 12, into the previous day when needed.
 *
 * 2. No `played_ms` (older clients): from the position delta of two
 *    consecutive writes (listenedSeconds(), audioSeconds()):
 *
 *      real  = min( forward position delta / speed,
 *                   wall-clock time between the writes + SLACK_SECONDS,
 *                   MAX_SECONDS_PER_WRITE )
 *      book  = min( forward position delta,
 *                   (wall-clock time + SLACK_SECONDS) × speed,
 *                   MAX_SECONDS_PER_WRITE × speed )
 *
 *    the same clamps, the second in book time, so book ≈ real × speed. A
 *    pause (long wall-clock gap, no movement) adds nothing, a seek forward
 *    adds at most what the time that really passed could play, and a write
 *    replayed from an offline queue counts by its own recorded time. Going
 *    back adds nothing. The first write for a book has nothing to compare
 *    with and adds nothing either (clients write every 15 s while playing).
 *    All of it goes to the hour of the write.
 *
 * In both modes a stale write (older than the stored one) adds nothing.
 * Both figures are rolled up per (reader, day, hour, audiobook) in the app
 * timezone, in listening_activity. Listening from before that table
 * existed was topped up once by ListeningBackfill.
 */
class ListeningTime
{
    public const TABLE = 'listening_activity';

    /** Clock rounding between the two writes' times (whole seconds). */
    public const SLACK_SECONDS = 2;

    /** Without played_ms, one write never adds more than this (clients write every 15 s while playing). */
    public const MAX_SECONDS_PER_WRITE = 600;

    /** With played_ms, one write never adds more than this (a day; the API's max played_ms). */
    public const MAX_PLAYED_SECONDS = 86400;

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
     * Real seconds a write's played_ms adds (mode 1): at most the wall clock
     * since the previous write ($fromAt) + SLACK_SECONDS (a negative wall
     * clock counts as 0), or MAX_PLAYED_SECONDS without a previous write
     * ($fromAt null). Whole seconds, rounded down. Pure: no database.
     */
    public static function playedSeconds(int $playedMs, ?CarbonInterface $fromAt, CarbonInterface $toAt): int
    {
        $seconds = max(0, $playedMs) / 1000;
        if ($fromAt !== null) {
            $wall = max(0, $toAt->getTimestamp() - $fromAt->getTimestamp());
            $seconds = min($seconds, $wall + self::SLACK_SECONDS);
        }

        return (int) floor(min($seconds, self::MAX_PLAYED_SECONDS));
    }

    /** Book seconds for $realSeconds played at $speed (mode 1): round(real × speed), speed clamped. Pure. */
    public static function playedAudioSeconds(int $realSeconds, float $speed): int
    {
        return (int) round(max(0, $realSeconds) * self::clampSpeed($speed));
    }

    /**
     * $seconds of listening (and $audioSeconds of the book) that ENDED at
     * $endAt, split backwards over the hours they cover in the app timezone
     * (the hours of bucketKey()): oldest first, one entry an hour, each
     * {at (the hour's start, app timezone), day, hour, seconds,
     * audio_seconds}. A second belongs to the hour it starts in, so
     * listening that ends at 14:00:00 is all in hour 13. Book time is split
     * in the same proportions (cumulative rounding: the parts add up to
     * $audioSeconds exactly). Nothing to spread: []. Pure: no database.
     *
     * @return list<array{at: CarbonImmutable, day: string, hour: int, seconds: int, audio_seconds: int}>
     */
    public static function spread(CarbonInterface $endAt, int $seconds, int $audioSeconds): array
    {
        $seconds = max(0, $seconds);
        $audioSeconds = max(0, $audioSeconds);
        if ($seconds === 0) {
            return [];
        }
        $tz = config('app.timezone');
        $cursor = $endAt->getTimestamp();
        $remaining = $seconds;
        $parts = [];
        while ($remaining > 0) {
            // The hour the second before $cursor falls in.
            $hourStart = CarbonImmutable::createFromTimestamp($cursor - 1, $tz)->startOfHour();
            $part = min($remaining, $cursor - $hourStart->getTimestamp());
            $parts[] = ['at' => $hourStart, 'seconds' => $part];
            $remaining -= $part;
            $cursor -= $part;
        }
        $parts = array_reverse($parts);

        $out = [];
        $done = 0;
        $audioDone = 0;
        foreach ($parts as $p) {
            $done += $p['seconds'];
            $audioTo = (int) round($audioSeconds * $done / $seconds);
            $out[] = [
                'at' => $p['at'],
                'day' => $p['at']->toDateString(),
                'hour' => (int) $p['at']->format('G'),
                'seconds' => $p['seconds'],
                'audio_seconds' => $audioTo - $audioDone,
            ];
            $audioDone = $audioTo;
        }

        return $out;
    }

    /** Adds played listening that ended at $endAt, spread over its hours (spread()), to the reader's rows. */
    public function addPlayed(int $userId, int $audiobookId, CarbonInterface $endAt, int $seconds, int $audioSeconds): void
    {
        foreach (self::spread($endAt, $seconds, $audioSeconds) as $part) {
            $this->add($userId, $audiobookId, $part['at'], $part['seconds'], $part['audio_seconds']);
        }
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
