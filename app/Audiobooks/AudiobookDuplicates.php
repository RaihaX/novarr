<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\AudiobookUpload;
use App\DownloadGrab;
use Illuminate\Support\Facades\DB;

/**
 * Copies of one audiobook that the library holds twice: the importer only
 * refuses the same FILES again (the fingerprint), so the same edition from
 * a download and from the owner's own files both get in ("Starsight" #12
 * and #13: one ASIN, 49 parts each, a second apart).
 *
 * Two audiobooks (neither trashed) are copies of one another when they are
 * in the same effective language (none recorded = the library's,
 * AudiobookLanguage::wanted()) and either
 *   - have the same non-empty ASIN, or
 *   - are of the same book (novel_id) with durations within
 *     DURATION_TOLERANCE of each other (both known).
 * A group is every audiobook linked by such pairs (two or more). A German
 * and an English edition are never one (the language differs), nor the
 * parts of a split book (other ASINs, other lengths).
 *
 * groups() is a pure read: one statement, then grouping in PHP. Copies in a
 * group are oldest first (id); groups by their first copy's title, then id.
 * The copy kept when one is removed (keeperFor()) is the group's oldest
 * remaining copy. App\Audiobooks\AudiobookRemoval removes one.
 */
final class AudiobookDuplicates
{
    /** Two lengths of one book within this share of the longer are the same recording. */
    public const DURATION_TOLERANCE = 0.01;

    /**
     * Every group of copies (each with `novel` and parts_count loaded).
     *
     * @return list<list<Audiobook>>  each group oldest first (id)
     */
    public function groups(): array
    {
        $candidates = Audiobook::query()
            ->where(fn($q) => $q->whereNotNull('novel_id')->orWhere(fn($q) => $q->whereNotNull('asin')->where('asin', '!=', '')))
            ->with('novel')
            ->withCount('parts')
            ->orderBy('id')
            ->get();

        // Union-find over the pairs, bucketed so only likely pairs are compared.
        $parent = [];
        $find = function (int $id) use (&$parent, &$find): int {
            if ($parent[$id] !== $id) {
                $parent[$id] = $find($parent[$id]);
            }

            return $parent[$id];
        };
        $union = function (int $a, int $b) use (&$parent, $find): void {
            [$ra, $rb] = [$find($a), $find($b)];
            if ($ra !== $rb) {
                // The lower id is the root: nothing depends on it, but it keeps runs identical.
                $parent[max($ra, $rb)] = min($ra, $rb);
            }
        };

        $byAsin = [];
        $byBook = [];
        foreach ($candidates as $a) {
            $parent[(int) $a->id] = (int) $a->id;
            $language = self::language($a->language);
            $asin = strtoupper(trim((string) $a->asin));
            if ($asin !== '') {
                $byAsin[$language . '|' . $asin][] = $a;
            }
            if ($a->novel_id !== null) {
                $byBook[$language . '|' . (int) $a->novel_id][] = $a;
            }
        }
        foreach ($byAsin as $same) {
            for ($i = 1; $i < count($same); $i++) {
                $union((int) $same[0]->id, (int) $same[$i]->id);
            }
        }
        foreach ($byBook as $same) {
            $n = count($same);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if (self::sameLength((int) $same[$i]->duration_ms, (int) $same[$j]->duration_ms)) {
                        $union((int) $same[$i]->id, (int) $same[$j]->id);
                    }
                }
            }
        }

        $groups = [];
        foreach ($candidates as $a) {
            $groups[$find((int) $a->id)][] = $a;
        }
        $groups = array_values(array_filter($groups, fn(array $g) => count($g) > 1));
        foreach ($groups as &$group) {
            usort($group, fn(Audiobook $x, Audiobook $y) => (int) $x->id <=> (int) $y->id);
        }
        unset($group);
        usort($groups, fn(array $x, array $y) => [mb_strtolower($x[0]->displayTitle()), (int) $x[0]->id] <=> [mb_strtolower($y[0]->displayTitle()), (int) $y[0]->id]);

        return $groups;
    }

    /**
     * The group $audiobook is in (oldest first), or null when it is in none.
     *
     * @return ?list<Audiobook>
     */
    public function groupOf(Audiobook|int $audiobook): ?array
    {
        $id = $audiobook instanceof Audiobook ? (int) $audiobook->id : $audiobook;
        foreach ($this->groups() as $group) {
            foreach ($group as $copy) {
                if ((int) $copy->id === $id) {
                    return $group;
                }
            }
        }

        return null;
    }

    /**
     * The copy kept when $copy is removed: the group's oldest copy (lowest
     * id) other than $copy. Null when $copy is in no group.
     */
    public function keeperFor(Audiobook|int $copy): ?Audiobook
    {
        $id = $copy instanceof Audiobook ? (int) $copy->id : $copy;
        $group = $this->groupOf($id);
        if ($group === null) {
            return null;
        }
        foreach ($group as $other) {
            if ((int) $other->id !== $id) {
                return $other;
            }
        }

        return null;
    }

    /** Are two lengths (ms) the same recording: both known and within DURATION_TOLERANCE? Pure. */
    public static function sameLength(int $a, int $b): bool
    {
        if ($a <= 0 || $b <= 0) {
            return false;
        }

        return abs($a - $b) <= self::DURATION_TOLERANCE * max($a, $b);
    }

    /** The language a copy counts as: its own, none recorded being the library's. */
    public static function language(?string $code): string
    {
        $code = strtolower(trim((string) $code));

        return $code !== '' ? $code : AudiobookLanguage::wanted();
    }

    /**
     * What the owner needs to choose between the copies: per audiobook id,
     * where it came from (source: "downloaded" when a download grab
     * imported it, "uploaded by Sam" when a reader's upload was imported as
     * it, else "from the inbox") and how many listeners have a position on
     * it. Two statements for the lot.
     *
     * @param  iterable<Audiobook>  $audiobooks
     * @return array<int, array{source: string, listeners: int}>
     */
    public static function details(iterable $audiobooks): array
    {
        $ids = [];
        $fingerprints = [];
        foreach ($audiobooks as $a) {
            $ids[] = (int) $a->id;
            $fingerprints[(int) $a->id] = (string) $a->fingerprint;
        }
        if ($ids === []) {
            return [];
        }
        $downloaded = DownloadGrab::where('imported_type', DownloadGrab::IMPORTED_AUDIOBOOK)->whereIn('imported_id', $ids)
            ->pluck('imported_id')->map(fn($id) => (int) $id)->flip()->all();
        // An upload "used as" an existing audiobook names it too; only one whose
        // own files became it (the same fingerprint) is where it came from.
        $uploads = AudiobookUpload::query()->where('status', AudiobookUpload::STATUS_APPROVED)->whereIn('audiobook_id', $ids)
            ->with('user:id,name')->get(['id', 'user_id', 'audiobook_id', 'fingerprint']);
        $uploadedBy = [];
        foreach ($uploads as $u) {
            if ($u->fingerprint !== null && $u->fingerprint === ($fingerprints[(int) $u->audiobook_id] ?? null)) {
                $uploadedBy[(int) $u->audiobook_id] = $u->user?->name ?: 'a reader';
            }
        }
        $listeners = DB::table(ListeningProgress::TABLE)->whereIn('audiobook_id', $ids)
            ->where(fn($q) => $q->where('position_ms', '>', 0)->orWhereNotNull('finished_at'))
            ->groupBy('audiobook_id')->selectRaw('audiobook_id, COUNT(*) as n')->pluck('n', 'audiobook_id')
            ->mapWithKeys(fn($n, $id) => [(int) $id => (int) $n])->all();

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'source' => match (true) {
                    isset($downloaded[$id]) => 'downloaded',
                    isset($uploadedBy[$id]) => 'uploaded by ' . $uploadedBy[$id],
                    default => 'from the inbox',
                },
                'listeners' => $listeners[$id] ?? 0,
            ];
        }

        return $out;
    }
}
