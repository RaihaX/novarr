<?php

namespace App\Comics;

use App\Books\BookLookup;
use App\Novel;
use App\NovelRequest;
use App\Services\DuplicateSeries;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * A comic series' details, filled where they are missing — never over what
 * is there (the owner's edits, an earlier fill): author, publisher, start
 * year, description, cover (a cover_source 'manual' cover is never
 * replaced; a series with a cover keeps it).
 *
 * In order, each filling only the gaps the one before left:
 *
 *   1. the file's ComicInfo.xml (writers, publisher, summary, year);
 *   2. Comic Vine (with a key, App\Comics\ComicVine): the run the series
 *      is (App\Comics\ComicIdentity: by name, start year, issue count,
 *      publisher and writer; ambiguous = nothing filled, the owner
 *      chooses) — description, publisher, start year, author, cover; its id
 *      and issue count are kept (comicvine_id, comicvine_issues). Asked
 *      once per series (comicvine_checked_at) unless forced; Comic Vine not
 *      answering leaves it unchecked, to be tried again. A series already
 *      identified is refreshed from its run by id. The owner's own choice
 *      (applyVolume() with $owner) overwrites publisher, start year and
 *      issue count;
 *   3. without a Comic Vine match: the book catalogues (App\Books\BookLookup)
 *      for a graphic novel — results that are comics / graphic novels
 *      ("Comics & Graphic Novels") of the same title;
 *   4. the reader request's cover / description (what they asked for);
 *   5. the first page of its first issue as the cover.
 */
class ComicMetadata
{
    public function __construct(private ComicVine $comicVine, private ComicIdentity $identity)
    {
    }

    /**
     * $issue: the year and number of an issue of the series just imported
     * (['year', 'number']): ComicIdentity's hint. The decision is in
     * $done['identity'] when Comic Vine was asked (identified | ambiguous |
     * none | refreshed), 'unanswered' when it could not answer.
     */
    public function fill(Novel $novel, ?array $info = null, ?string $firstPage = null, bool $isNew = false, ?NovelRequest $request = null, bool $force = false, ?array $issue = null): array
    {
        $done = [];
        $set = function (string $field, mixed $value) use ($novel, &$done) {
            if ($this->setGap($novel, $field, $value)) {
                $done[$field] = true;
            }
        };

        // 1. ComicInfo.
        if ($info !== null) {
            $set('author', implode(', ', array_slice((array) ($info['writers'] ?? []), 0, 4)) ?: null);
            $set('publisher', $info['publisher'] ?? null);
            $set('description', $info['summary'] ?? null);
            $set('start_year', $info['start_year'] ?? null);
        }

        // 2. Comic Vine.
        $coverUrl = null;
        $matched = false;
        if (ComicVine::enabled() && ($force || $novel->comicvine_checked_at === null)) {
            $volume = null;
            if ($novel->comicvine_id) {
                // Already identified (by Novarr or the owner): its run, by id.
                $volume = $this->comicVine->volume((int) $novel->comicvine_id);
                $done['identity'] = $volume !== null ? 'refreshed' : 'unanswered';
                if ($volume !== null) {
                    $novel->comicvine_checked_at = now();
                }
            } elseif ($force || $novel->comicvine_status !== ComicIdentity::REJECTED) {
                $decision = $this->identity->decide($novel, $issue);
                if ($decision === null) {
                    $done['identity'] = 'unanswered';
                } else {
                    $done['identity'] = $decision['status'];
                    ComicIdentity::record($novel, $decision);
                    $volume = $decision['volume'];
                }
            }
            if ($volume !== null) {
                $matched = true;
                $done += $this->fromVolume($novel, $volume, false);
                $coverUrl = $volume['cover_url'] ?? null;
                $done['comicvine'] = true;
            }
        }

        // 3. The book catalogues, for a graphic novel.
        if (!$matched && ($novel->description === null || $novel->description === '' || !$this->hasCover($novel)) && BookLookup::sources() !== []) {
            $book = $this->fromCatalogues($novel);
            if ($book !== null) {
                $set('description', $book['description'] ?? null);
                $set('author', implode(', ', array_slice((array) ($book['authors'] ?? []), 0, 3)) ?: null);
                $set('publisher', $book['publisher'] ?? null);
                $coverUrl ??= $book['cover_url'] ?? null;
                $done['catalogue'] = true;
            }
        }

        // 4. What the reader asked for.
        if ($request !== null) {
            $set('description', $request->description);
            $coverUrl ??= $request->cover_url;
        }
        $novel->save();

        // Cover: the found one, else the first page.
        if (!$this->hasCover($novel) && $novel->cover_source !== 'manual') {
            if ($coverUrl !== null && $this->storeCoverFromUrl($novel, $coverUrl)) {
                $done['cover'] = 'found';
            } elseif ($firstPage !== null && is_file($firstPage) && $this->storeCoverFromFile($novel, $firstPage)) {
                $done['cover'] = 'first_page';
            }
        }

        return $done;
    }

    /**
     * The owner's choice ("This one", a pasted Comic Vine link): the series
     * is this run. Authoritative: publisher, start year and issue count are
     * the run's; description, author and cover fill gaps as always.
     */
    public function choose(Novel $novel, array $volume): array
    {
        $candidates = array_values(array_filter((array) ($novel->comicvine_candidates ?? []), fn($c) => (int) ($c['id'] ?? 0) !== (int) $volume['id']));
        array_unshift($candidates, array_intersect_key($volume, array_flip(['id', 'name', 'start_year', 'publisher', 'issues', 'url', 'cover_url', 'people'])) + ['evidence' => []]);
        $novel->forceFill([
            'comicvine_status' => ComicIdentity::CHOSEN,
            'comicvine_candidates' => array_slice($candidates, 0, ComicIdentity::MAX_CANDIDATES),
            'comicvine_checked_at' => now(),
        ]);
        $done = $this->fromVolume($novel, $volume, true);
        $novel->save();
        if (!$this->hasCover($novel) && $novel->cover_source !== 'manual' && !empty($volume['cover_url']) && $this->storeCoverFromUrl($novel, (string) $volume['cover_url'])) {
            $done['cover'] = 'found';
        }
        \App\Http\Helpers\CacheHelper::clearNovelCache((int) $novel->id);

        return $done;
    }

    /** "None of these": no run; not asked again until forced. Its candidates stay for "Change". */
    public function reject(Novel $novel): void
    {
        $novel->forceFill([
            'comicvine_status' => ComicIdentity::REJECTED,
            'comicvine_id' => null,
            'comicvine_issues' => null,
            'comicvine_checked_at' => now(),
        ])->save();
        \App\Http\Helpers\CacheHelper::clearNovelCache((int) $novel->id);
    }

    /**
     * The run's facts onto the series (not saved): its id and issue count
     * always; publisher and start year over what is there only for the
     * owner's choice; description and author into gaps.
     */
    private function fromVolume(Novel $novel, array $volume, bool $owner): array
    {
        $done = [];
        $novel->comicvine_id = (string) $volume['id'];
        if (isset($volume['issues']) && $volume['issues'] !== null) {
            $novel->comicvine_issues = (int) $volume['issues'];
        }
        if ($novel->comicvine_status === null || $novel->comicvine_status === '' || in_array($novel->comicvine_status, [ComicIdentity::AMBIGUOUS, ComicIdentity::NONE, ComicIdentity::REJECTED], true)) {
            $novel->comicvine_status = $owner ? ComicIdentity::CHOSEN : ComicIdentity::IDENTIFIED;
        }
        foreach (['publisher', 'start_year'] as $field) {
            $value = $volume[$field] ?? null;
            if ($owner && $value !== null && $value !== '') {
                if ($novel->{$field} != $value) {
                    $novel->{$field} = $value;
                    $done[$field] = true;
                }
            } elseif ($this->setGap($novel, $field, $value)) {
                $done[$field] = true;
            }
        }
        if ($this->setGap($novel, 'description', $volume['description'] ?? null)) {
            $done['description'] = true;
        }
        $people = (array) ($volume['people'] ?? []);
        if ($this->setGap($novel, 'author', $people !== [] ? implode(', ', array_slice($people, 0, 3)) : null)) {
            $done['author'] = true;
        }

        return $done;
    }

    /** Set a field that is empty; true when it was set. */
    private function setGap(Novel $novel, string $field, mixed $value): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return false;
        }
        if ($novel->{$field} === null || $novel->{$field} === '') {
            $novel->{$field} = is_string($value) ? mb_substr($value, 0, $field === 'description' ? 65000 : 250) : $value;

            return true;
        }

        return false;
    }

    /**
     * Comic Vine's run for this series when it can be told with confidence
     * (ComicIdentity's rule: one rule, the same as fill()'s), else null.
     */
    public function match(Novel $novel, ?array $issue = null): ?array
    {
        return $this->identity->decide($novel, $issue)['volume'] ?? null;
    }

    /** The first page of the series' first issue on disk (the cover when nothing better is found), or null. */
    public static function firstPage(Novel $novel): ?string
    {
        $first = \App\ChapterPage::whereIn('novel_chapter_id', $novel->chapters()->orderBy('chapter')->limit(1)->pluck('id'))->orderBy('page')->value('path');

        return $first !== null ? \App\ChapterPage::disk()->path($first) : null;
    }

    /** A catalogue result that is a comic / graphic novel of this title, or null. */
    public function fromCatalogues(Novel $novel): ?array
    {
        try {
            $found = app(BookLookup::class)->candidates(['title' => (string) $novel->name, 'author' => explode(',', (string) $novel->author)[0] ?? null], 8);
        } catch (\Throwable $e) {
            Log::info("Comics: catalogue lookup for {$novel->id} failed: " . $e->getMessage());

            return null;
        }
        $key = DuplicateSeries::normalize((string) $novel->name);
        foreach ($found as $book) {
            if (self::isComicBook($book) && DuplicateSeries::normalize((string) BookLookup::cleanTitle((string) $book['title'])) === $key) {
                return $book;
            }
        }

        return null;
    }

    /** Is a catalogue result a comic / graphic novel (its categories or genres say so)? */
    public static function isComicBook(array $book): bool
    {
        $words = implode(' | ', array_map('strval', array_merge((array) ($book['genres'] ?? []), (array) ($book['categories'] ?? []))));

        return (bool) preg_match('/comic|graphic novel|manga|superhero/i', $words);
    }

    private function hasCover(Novel $novel): bool
    {
        return $novel->file()->exists();
    }

    private function storeCoverFromUrl(Novel $novel, string $url): bool
    {
        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }
        try {
            $response = Http::withUserAgent(ComicVine::USER_AGENT)->timeout(20)->get($url);
        } catch (\Throwable $e) {
            Log::info("Comics: cover {$url} not fetched: " . $e->getMessage());

            return false;
        }
        $bytes = $response->successful() ? $response->body() : '';

        return $bytes !== '' && $this->storeCover($novel, $bytes, 'cover');
    }

    private function storeCoverFromFile(Novel $novel, string $path): bool
    {
        $bytes = (string) @file_get_contents($path);

        return $bytes !== '' && $this->storeCover($novel, $bytes, 'first page');
    }

    private function storeCover(Novel $novel, string $bytes, string $name): bool
    {
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info)) {
            return false;
        }
        $ext = match ($info['mime'] ?? '') {
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $file = md5($novel->id . microtime(true) . random_bytes(4)) . '.' . $ext;
        try {
            Storage::disk('public')->put($file, $bytes);
            $novel->attachCover($file, $name);

            return true;
        } catch (\Throwable $e) {
            Log::warning("Comics: cover of {$novel->id} not stored: " . $e->getMessage());

            return false;
        }
    }
}
