<?php

namespace App\Comics;

use App\Books\AuthorNames;
use App\Downloads\ComicIssueFinder;
use App\Novel;
use App\NovelChapter;
use App\Scraping\MangaFallback;
use App\Services\DuplicateSeries;

/**
 * Which Comic Vine series ("volume", a run) a comic series is.
 *
 * Candidates: Comic Vine's volumes whose normalised name is the series'
 * name or one of its alternative titles, the run's years left out
 * (ComicIssueFinder::seriesKeys(): "Dune: The Graphic Novel" is not
 * "Dune"). Each candidate is weighed against what the library knows; each
 * piece of evidence agrees, contradicts, or is unknown (left out):
 *
 *   year       the series' start year (novels.start_year, else a year in its
 *              name): the run's start year equal agrees, another contradicts.
 *              Unknown: the issue an import just brought ($issue: its year and
 *              number): a run that can carry it (ComicIssueFinder::yearFits():
 *              #8 of a 2015 run can be dated 2016) agrees, one that cannot
 *              contradicts.
 *   issues     the series' own issue rows (volumes not counted): a run with
 *              fewer issues than the highest number the series lists
 *              contradicts; one with exactly as many as it lists agrees.
 *   publisher  novels.publisher, else one of its tags that names a
 *              candidate's publisher ("Marvel" from a reader site's genres):
 *              loosely equal ("Marvel" = "Marvel Comics") agrees, another
 *              publisher contradicts.
 *   people     the series' author among the run's people (AuthorNames)
 *              agrees; never contradicts (Comic Vine's lists are partial).
 *
 * Identified (confident) only when exactly one candidate is contradicted by
 * nothing and at least one piece of evidence agrees with it, or there is a
 * single candidate of the name and nothing contradicts it. No candidate:
 * none (checked, nothing to choose). Anything else: ambiguous, the owner
 * chooses ("Which comic is this?").
 *
 * decide() asks Comic Vine (one search, cached and throttled by
 * App\Comics\ComicVine) and answers null when it could not answer, so the
 * series is tried again later rather than recorded as checked. record()
 * keeps the decision on the series (comicvine_status, comicvine_candidates,
 * comicvine_checked_at). Filling the series from the chosen run is
 * App\Comics\ComicMetadata's (applyVolume()).
 */
class ComicIdentity
{
    /** Novarr identified it (filled gaps only). */
    public const IDENTIFIED = 'identified';

    /** The owner chose it ("This one", a pasted Comic Vine link): authoritative. */
    public const CHOSEN = 'chosen';

    /** Several runs and nothing tells them apart: the owner chooses. */
    public const AMBIGUOUS = 'ambiguous';

    /** Comic Vine has no series of that name. */
    public const NONE = 'none';

    /** The owner said "None of these": not asked again until forced. */
    public const REJECTED = 'rejected';

    /** Candidates kept for the picker. */
    public const MAX_CANDIDATES = 8;

    /** Comic Vine results asked for (runs of a common name are many). */
    public const SEARCH_LIMIT = 20;

    public const AGREES = 'agrees';

    public const CONTRADICTS = 'contradicts';

    public function __construct(private ComicVine $comicVine)
    {
    }

    /**
     * The decision for a series, or null when Comic Vine could not answer
     * (off, unreachable, over its limit).
     *
     * @param  ?array{year?: int, number?: float}  $issue  the issue an import just brought
     * @return ?array{status: string, volume: ?array, candidates: list<array>}
     */
    public function decide(Novel $novel, ?array $issue = null): ?array
    {
        $name = MangaFallback::comicTitle((string) $novel->name) ?: (string) $novel->name;
        $volumes = $this->comicVine->findVolumes($name, self::SEARCH_LIMIT);
        if ($volumes === null) {
            return null;
        }

        return self::judge($novel, $volumes, $issue);
    }

    /**
     * The decision from Comic Vine's answer (class doc). Reads the series'
     * issue rows and tags; writes nothing.
     *
     * @param  list<array>  $volumes  ComicVine::volumeFrom() rows
     * @return array{status: string, volume: ?array, candidates: list<array>}
     */
    public static function judge(Novel $novel, array $volumes, ?array $issue = null): array
    {
        $keys = ComicIssueFinder::seriesKeys($novel);
        $same = [];
        foreach ($volumes as $volume) {
            if (in_array(DuplicateSeries::normalize((string) ($volume['name'] ?? '')), $keys, true)) {
                $same[(int) $volume['id']] ??= $volume;
            }
        }
        if ($same === []) {
            return ['status' => self::NONE, 'volume' => null, 'candidates' => []];
        }

        $facts = self::facts($novel, $issue, array_values($same));
        $candidates = [];
        $order = 0;
        foreach ($same as $volume) {
            $candidates[] = $volume + ['evidence' => self::evidence($volume, $facts), 'order' => $order++];
        }
        $contradicted = fn(array $c) => self::count($c, self::CONTRADICTS) > 0;
        $clear = array_values(array_filter($candidates, fn($c) => !$contradicted($c)));

        $status = self::AMBIGUOUS;
        $volume = null;
        if (count($clear) === 1 && (self::count($clear[0], self::AGREES) > 0 || count($candidates) === 1)) {
            $status = self::IDENTIFIED;
            $volume = self::strip($clear[0]);
        }

        // The picker's order: not contradicted first, then the most agreeing, then Comic Vine's.
        usort($candidates, fn($a, $b) => [(int) $contradicted($a), -self::count($a, self::AGREES), $a['order']]
            <=> [(int) $contradicted($b), -self::count($b, self::AGREES), $b['order']]);

        return [
            'status' => $status,
            'volume' => $volume,
            'candidates' => array_map(fn($c) => self::keep($c), array_slice($candidates, 0, self::MAX_CANDIDATES)),
        ];
    }

    /**
     * What the library knows about the series: year (and where from), the
     * import's issue, its issue rows (count and highest number), its
     * publisher (and where from), its author.
     */
    public static function facts(Novel $novel, ?array $issue, array $candidates): array
    {
        $titles = array_values(array_filter(array_merge([(string) $novel->name], (array) ($novel->alternative_titles ?? [])), 'is_string'));
        $year = MangaFallback::comicYear($novel, $titles);

        $numbers = $novel->id
            ? NovelChapter::where('novel_id', $novel->id)->where('blacklist', 0)
                ->where(fn($q) => $q->whereNull('unique_id')->orWhere('unique_id', 'not like', 'comic:v:%'))
                ->pluck('chapter')->map(fn($n) => (float) $n)->filter(fn($n) => $n >= 0)->unique()->values()->all()
            : [];

        $publisher = trim((string) $novel->publisher) !== '' ? ['name' => trim((string) $novel->publisher), 'from' => 'publisher'] : null;
        if ($publisher === null && $novel->id) {
            // A tag that names one candidate's publisher ("Marvel" among a reader site's genres).
            $known = [];
            foreach ($candidates as $c) {
                if (($p = self::publisherKey($c['publisher'] ?? null)) !== '') {
                    $known[$p] = true;
                }
            }
            $named = [];
            foreach ($novel->tags()->pluck('tags.name') as $tag) {
                $key = self::publisherKey((string) $tag);
                if ($key !== '' && isset($known[$key])) {
                    $named[$key] = (string) $tag;
                }
            }
            // Two tags naming two different publishers say nothing.
            if (count($named) === 1) {
                $publisher = ['name' => reset($named), 'from' => 'tags'];
            }
        }

        return [
            'year' => $year,
            'year_from' => $year === null ? null : ((int) ($novel->start_year ?? 0) > 0 ? 'start year' : 'name'),
            'issue' => $year === null && is_numeric($issue['year'] ?? null)
                ? ['year' => (int) $issue['year'], 'number' => is_numeric($issue['number'] ?? null) ? (float) $issue['number'] : 1.0]
                : null,
            'issue_count' => count($numbers),
            'highest' => $numbers === [] ? null : max($numbers),
            'publisher' => $publisher,
            'author' => trim((string) $novel->author) !== '' ? trim((string) $novel->author) : null,
        ];
    }

    /**
     * Each piece of evidence for or against one candidate (unknowns left out).
     *
     * @return list<array{kind: string, verdict: string, text: string}>
     */
    public static function evidence(array $volume, array $facts): array
    {
        $out = [];
        $say = function (string $kind, bool $agrees, string $text) use (&$out) {
            $out[] = ['kind' => $kind, 'verdict' => $agrees ? self::AGREES : self::CONTRADICTS, 'text' => $text];
        };
        $start = isset($volume['start_year']) && $volume['start_year'] !== null ? (int) $volume['start_year'] : null;

        if ($start !== null && $facts['year'] !== null) {
            $start === (int) $facts['year']
                ? $say('year', true, "began in {$start}, as this series")
                : $say('year', false, "began in {$start}; this series began in {$facts['year']}");
        } elseif ($start !== null && $facts['issue'] !== null) {
            $n = ComicIssueFinder::numbersText([$facts['issue']['number']]);
            ComicIssueFinder::yearFits($start, $facts['issue']['number'], $facts['issue']['year'])
                ? $say('year', true, "{$n} dated {$facts['issue']['year']} fits a run begun in {$start}")
                : $say('year', false, "{$n} dated {$facts['issue']['year']} cannot be of a run begun in {$start}");
        }

        $issues = isset($volume['issues']) && $volume['issues'] !== null ? (int) $volume['issues'] : null;
        if ($issues !== null && $facts['issue_count'] > 0) {
            $highest = (int) floor((float) $facts['highest']);
            if ($issues < $highest) {
                $say('issues', false, "{$issues} " . self::plural($issues, 'issue') . "; this series lists #{$highest}");
            } elseif ($issues === (int) $facts['issue_count']) {
                $say('issues', true, "{$issues} " . self::plural($issues, 'issue') . ', as many as this series lists');
            }
        }

        $theirs = $volume['publisher'] ?? null;
        if ($facts['publisher'] !== null && self::publisherKey($theirs) !== '') {
            $from = $facts['publisher']['from'] === 'tags' ? 'its tags say' : 'its publisher';
            self::samePublisher($theirs, $facts['publisher']['name'])
                ? $say('publisher', true, "{$theirs}, as {$from}")
                : $say('publisher', false, "{$theirs}; " . ($facts['publisher']['from'] === 'tags' ? 'its tags say' : 'this series is') . " {$facts['publisher']['name']}");
        }

        $people = array_values(array_filter((array) ($volume['people'] ?? []), fn($p) => is_string($p) && trim($p) !== ''));
        if ($facts['author'] !== null && $people !== [] && AuthorNames::people($facts['author']) !== []
            && AuthorNames::compatible($facts['author'], implode('; ', $people))) {
            $who = self::matchingPerson($facts['author'], $people) ?? $facts['author'];
            $say('people', true, "{$who} among its people");
        }

        return $out;
    }

    /** Store a decision on the series: status, candidates, checked now. Saves. */
    public static function record(Novel $novel, array $decision): void
    {
        $novel->forceFill([
            'comicvine_status' => $decision['status'],
            'comicvine_candidates' => $decision['candidates'] !== [] ? $decision['candidates'] : null,
            'comicvine_checked_at' => now(),
        ])->save();
    }

    /**
     * The series' state for the page: identified | chosen | ambiguous |
     * none | rejected | unchecked. A Comic Vine id from before this class
     * (no status) counts as identified.
     */
    public static function state(Novel $novel): string
    {
        $status = (string) $novel->comicvine_status;
        if ($novel->comicvine_id && !in_array($status, [self::IDENTIFIED, self::CHOSEN], true)) {
            return self::IDENTIFIED;
        }
        if ($status !== '') {
            return $status;
        }

        return $novel->comicvine_checked_at !== null ? self::NONE : 'unchecked';
    }

    /** Waiting for the owner's choice ("Which comic is this?"). */
    public static function needsChoice(Novel $novel): bool
    {
        return $novel->comicvine_status === self::AMBIGUOUS && !$novel->comicvine_id;
    }

    /** Comic series waiting for the owner's choice. */
    public static function waiting()
    {
        return ComicLibrary::series()->where('comicvine_status', self::AMBIGUOUS)->whereNull('comicvine_id');
    }

    /**
     * "Marvel · 1985 · 3 issues": the identity line's parts (the run's
     * publisher, start year, issue count), and how the library's rows
     * compare with the run's count, for the series page.
     *
     * @return array{parts: list<string>, url: ?string, note: ?string}
     */
    public static function line(Novel $novel): array
    {
        $parts = array_values(array_filter([
            $novel->publisher ?: null,
            $novel->start_year ? (string) $novel->start_year : null,
            $novel->comicvine_issues !== null ? $novel->comicvine_issues . ' ' . self::plural((int) $novel->comicvine_issues, 'issue') : null,
        ]));
        $note = null;
        if ($novel->comicvine_issues !== null && $novel->id) {
            $listed = NovelChapter::where('novel_id', $novel->id)->where('blacklist', 0)
                ->where(fn($q) => $q->whereNull('unique_id')->orWhere('unique_id', 'not like', 'comic:v:%'))->count();
            if ($listed > 0 && $listed !== (int) $novel->comicvine_issues) {
                $note = "the library lists {$listed}";
            }
        }

        return ['parts' => $parts, 'url' => self::url($novel), 'note' => $note];
    }

    /** The series' Comic Vine page: its candidate's url, else built from the id. */
    public static function url(Novel $novel): ?string
    {
        if (!$novel->comicvine_id) {
            return null;
        }
        foreach ((array) ($novel->comicvine_candidates ?? []) as $c) {
            if ((string) ($c['id'] ?? '') === (string) $novel->comicvine_id && !empty($c['url'])) {
                return (string) $c['url'];
            }
        }

        return 'https://comicvine.gamespot.com/volume/4050-' . (int) $novel->comicvine_id . '/';
    }

    // ---- Publishers and people (pure) --------------------------------------------------

    /** Words that are not the publisher's name ("Marvel Comics" is "Marvel"). */
    private const PUBLISHER_NOISE = ['comics', 'comic', 'publishing', 'publications', 'publication', 'publishers', 'entertainment',
        'studios', 'studio', 'press', 'books', 'group', 'worldwide', 'inc', 'llc', 'ltd', 'co', 'the'];

    /** "Marvel Comics" → "marvel", "Boom! Studios" → "boom": '' for nothing. */
    public static function publisherKey(?string $name): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim((string) $name))) ?: [];
        $words = array_values(array_filter($words, fn($w) => $w !== '' && !in_array($w, self::PUBLISHER_NOISE, true)));

        return implode(' ', $words);
    }

    public static function samePublisher(?string $a, ?string $b): bool
    {
        $a = self::publisherKey($a);

        return $a !== '' && $a === self::publisherKey($b);
    }

    /** The first of the run's people the author field names, as Comic Vine writes it. */
    private static function matchingPerson(string $author, array $people): ?string
    {
        foreach ($people as $person) {
            if (AuthorNames::people($person) !== [] && AuthorNames::compatible($author, $person)) {
                return $person;
            }
        }

        return null;
    }

    private static function count(array $candidate, string $verdict): int
    {
        return count(array_filter((array) ($candidate['evidence'] ?? []), fn($e) => $e['verdict'] === $verdict));
    }

    /** A candidate as kept on the series (no description: it can be long). */
    private static function keep(array $c): array
    {
        return array_intersect_key($c, array_flip(['id', 'name', 'start_year', 'publisher', 'issues', 'url', 'cover_url', 'people', 'evidence']));
    }

    /** A candidate back to ComicVine::volumeFrom()'s shape. */
    private static function strip(array $c): array
    {
        return array_diff_key($c, ['evidence' => true, 'order' => true]);
    }

    private static function plural(int $n, string $word): string
    {
        return $n === 1 ? $word : $word . 's';
    }
}
