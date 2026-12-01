<?php

namespace App\Audiobooks;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One-time fill of listening_activity.audio_seconds (book time, recorded
 * beside the real `seconds` and shown nowhere; App\Audiobooks\ListeningTime),
 * and of the real seconds of listening from before the log existed (the
 * only part Stats and Readers show, as real time), run by the migration
 * that adds the column (2026_12_21_000001). Query builder only: models change later, a
 * migration must not.
 *
 *  1. convert(): every row with audio_seconds = 0 and seconds > 0 gets
 *     audio_seconds = round(seconds × speed), speed being the reader's
 *     current audiobook_progress.speed in that audiobook (1.0 without a
 *     progress row, or when it is null or 0). The speed of each hour is not
 *     known; the current one is the best guess.
 *  2. topUp(): listening_activity shipped a few hours after audiobooks did,
 *     so listening before it was never counted. For each started, unfinished
 *     progress row (position_ms > 0, finished_at null) whose audiobook still
 *     exists (soft-deleted included: it can be restored):
 *       missing = floor(position_ms / 1000) − Σ audio_seconds of that reader
 *                 and audiobook
 *     and when missing ≥ TOP_UP_MIN_SECONDS it is added (audio_seconds +=
 *     missing, seconds += round(missing / speed)) to their earliest row
 *     (lowest day, then hour), or, without any row, to a new row in the
 *     hour of the progress row's updated_at (ListeningTime::bucketKey()).
 *     Finished books are skipped on purpose: "mark as finished" would
 *     credit a whole book that was never heard. A row without updated_at
 *     and no activity is skipped too (no hour to put it in).
 *
 * Safe to run again: converted rows are no longer 0, and after a top-up
 * missing is 0.
 */
class ListeningBackfill
{
    /** A top-up smaller than this (5 minutes) is not worth a guess. */
    public const TOP_UP_MIN_SECONDS = 300;

    public function run(): void
    {
        $this->convert();
        $this->topUp();
    }

    /** Step 1: book time of the rows recorded in real time only. */
    public function convert(): void
    {
        $rows = DB::table(ListeningTime::TABLE . ' as la')
            ->leftJoin(ListeningProgress::TABLE . ' as p', fn($j) => $j->on('p.user_id', '=', 'la.user_id')->on('p.audiobook_id', '=', 'la.audiobook_id'))
            ->where('la.audio_seconds', 0)
            ->where('la.seconds', '>', 0)
            ->get(['la.user_id', 'la.day', 'la.hour', 'la.audiobook_id', 'la.seconds', 'p.speed']);

        foreach ($rows as $row) {
            $audio = (int) round((int) $row->seconds * self::speed($row->speed));
            if ($audio <= 0) {
                continue;
            }
            DB::table(ListeningTime::TABLE)
                ->where(self::key($row))
                ->where('audio_seconds', 0)
                ->update(['audio_seconds' => $audio]);
        }
    }

    /** Step 2: listening from before listening_activity existed. */
    public function topUp(): void
    {
        $progress = DB::table(ListeningProgress::TABLE . ' as p')
            ->join('audiobooks as a', 'a.id', '=', 'p.audiobook_id')
            ->where('p.position_ms', '>', 0)
            ->whereNull('p.finished_at')
            ->get(['p.user_id', 'p.audiobook_id', 'p.position_ms', 'p.speed', 'p.updated_at']);

        foreach ($progress as $p) {
            $userId = (int) $p->user_id;
            $audiobookId = (int) $p->audiobook_id;
            $rows = DB::table(ListeningTime::TABLE)->where('user_id', $userId)->where('audiobook_id', $audiobookId);

            $missing = intdiv((int) $p->position_ms, 1000) - (int) (clone $rows)->sum('audio_seconds');
            if ($missing < self::TOP_UP_MIN_SECONDS) {
                continue;
            }
            $seconds = (int) round($missing / self::speed($p->speed));

            $earliest = (clone $rows)->orderBy('day')->orderBy('hour')->first(['user_id', 'day', 'hour', 'audiobook_id']);
            if ($earliest !== null) {
                DB::table(ListeningTime::TABLE)->where(self::key($earliest))->incrementEach(['seconds' => $seconds, 'audio_seconds' => $missing]);
                continue;
            }
            if ($p->updated_at === null) {
                continue;
            }
            // Stored times are in the app timezone (as ListeningProgress::record() reads them).
            $at = Carbon::parse($p->updated_at, config('app.timezone'));
            DB::table(ListeningTime::TABLE)->insert(ListeningTime::bucketKey($userId, $audiobookId, $at) + ['seconds' => $seconds, 'audio_seconds' => $missing]);
        }
    }

    /** A progress row's speed; 1.0 when there is none or it is 0. */
    private static function speed(mixed $speed): float
    {
        $speed = (float) $speed;

        return $speed > 0 ? $speed : 1.0;
    }

    /** @return array{user_id: int, day: string, hour: int, audiobook_id: int} */
    private static function key(object $row): array
    {
        return [
            'user_id' => (int) $row->user_id,
            'day' => substr((string) $row->day, 0, 10),
            'hour' => (int) $row->hour,
            'audiobook_id' => (int) $row->audiobook_id,
        ];
    }
}
