<?php

namespace App\Services;

use App\Support\StatsMath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * When a reader was reading, rolled up per reader, day, hour (app timezone)
 * and series: the streak's reading side. Any reading counts, not only a
 * finished chapter: a position moving in a chapter (part of one, a re-read,
 * a look-up) or a chapter marked read one at a time. Bulk marks ("mark all
 * read") are not reading and are never recorded.
 *
 * chapter_reads keeps one row per chapter with only its latest position and
 * first read time, so it cannot say on which days a long chapter was read
 * or a finished one read again; this log can. Written by
 * App\Services\ReadState (recordProgress(), setRead()); read by the streaks
 * of /stats and the API (ReaderStats), the old per-reader page
 * (ReadingStats) and Readers (ReaderActivity). The streak's listening side
 * is listening_activity (App\Audiobooks\ListeningTime).
 *
 * No foreign keys, like listening_activity: rows go with their reader (the
 * User hook) and their series (ReadState::forgetNovel()).
 */
class ReadingActivity
{
    public const TABLE = 'reading_activity';

    /** Notes reading by $userId in $novelId at $at (an offline write's own time, not its delivery). */
    public static function record(int $userId, int $novelId, CarbonInterface $at): void
    {
        $local = CarbonImmutable::instance($at)->setTimezone((string) config('app.timezone'));
        // A clock running ahead must not invent a day not yet reached.
        $now = CarbonImmutable::now((string) config('app.timezone'));
        if ($local->gt($now)) {
            $local = $now;
        }

        DB::table(self::TABLE)->upsert(
            [[
                'user_id' => $userId,
                'day' => $local->toDateString(),
                'hour' => (int) $local->format('G'),
                'novel_id' => $novelId,
                'events' => 1,
            ]],
            ['user_id', 'day', 'hour', 'novel_id'],
            ['events' => DB::raw('events + 1')]
        );
    }

    /** Rows of $userIds (as `ra`), optionally from $fromDay (Y-m-d) on. */
    public static function rows(array $userIds, ?string $fromDay = null): Builder
    {
        return DB::table(self::TABLE . ' as ra')
            ->whereIn('ra.user_id', $userIds)
            ->when($fromDay !== null, fn($q) => $q->where('ra.day', '>=', $fromDay));
    }

    /**
     * The streak days $userId's reading gives: every day with reading, and
     * the day before each day with reading before StatsMath::STREAK_GRACE_HOURS
     * (late-night grace). Y-m-d strings.
     *
     * @return string[]
     */
    public static function streakDays(int $userId): array
    {
        $days = self::rows([$userId])->distinct()->pluck('ra.day')->map(fn($d) => substr((string) $d, 0, 10))->all();
        $early = self::rows([$userId])->where('ra.hour', '<', StatsMath::STREAK_GRACE_HOURS)
            ->distinct()->pluck('ra.day')->map(fn($d) => substr((string) $d, 0, 10))->all();

        return array_values(array_unique(array_merge($days, StatsMath::graceDays($early))));
    }

    /** The days (Y-m-d) $userId read on, no grace: "active days". @return string[] */
    public static function days(int $userId): array
    {
        return self::rows([$userId])->distinct()->pluck('ra.day')->map(fn($d) => substr((string) $d, 0, 10))->all();
    }

    public static function forgetUser(int $userId): void
    {
        DB::table(self::TABLE)->where('user_id', $userId)->delete();
    }

    public static function forgetNovel(int $novelId): void
    {
        DB::table(self::TABLE)->where('novel_id', $novelId)->delete();
    }
}
