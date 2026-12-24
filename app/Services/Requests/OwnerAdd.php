<?php

namespace App\Services\Requests;

use App\Books\AuthorNames;
use App\Books\AuthorPage;
use App\Downloads\DownloadProfile;
use App\Downloads\Downloads;
use App\Downloads\SearchBudget;
use App\Downloads\WantedList;
use App\Novel;
use App\NovelRequest;
use App\Services\Discover;
use App\User;

/**
 * The owner's "Add" (a missing book straight on the wanted list) and what it
 * says: the rules are Requests::addWanted() / addWantedMany(), the words are
 * here, the same for the web pages and the API.
 */
class OwnerAdd
{
    public function __construct(private Requests $requests)
    {
    }

    /**
     * One book. The message says when no search starts (downloads not set
     * up, automatic searching off); label is what the page shows in place
     * of Add.
     *
     * @return array{state: 'added'|'already', message: string, label: string, request_id: int}
     *
     * @throws RequestRefused see Requests::addWanted()
     */
    public function one(User $owner, string $title, ?string $author, ?string $coverUrl): array
    {
        $made = $this->requests->addWanted($owner, $title, $author, $coverUrl);
        $wanted = $made['request']->isWanted();

        return [
            'state' => $made['added'] ? 'added' : 'already',
            'message' => "“{$title}” " . match (true) {
                !$made['added'] && !$wanted => 'has an upload waiting for review already.',
                !$made['added'] => 'is already on the wanted list.',
                !Downloads::enabled() => 'is on the wanted list. Downloads are not set up, so it waits on the Requests page.',
                !DownloadProfile::autoSearch() => 'is on the wanted list. Automatic searching is off, so it waits for Search now on the Downloads page.',
                default => 'is on the wanted list: the search has started.',
            },
            'label' => static::label($wanted),
            'request_id' => (int) $made['request']->id,
        ];
    }

    /**
     * Many books, spaced out (Requests::addWantedMany()). $what names the
     * set in the message (a series' name).
     *
     * @param  list<array{title: string, author?: ?string, cover_url?: ?string}>  $books
     * @return array{added: int, already: int, refused: list<array{title: string, message: string, code: string}>, message: string, last_search_at: ?string}
     *
     * @throws RequestRefused 403 forbidden, 422 too_many
     */
    public function many(User $owner, array $books, string $what): array
    {
        $made = $this->requests->addWantedMany($owner, $books);

        return [
            'added' => count($made['added']),
            'already' => count($made['already']),
            'refused' => $made['refused'],
            'message' => static::manyMessage($made, $what),
            'last_search_at' => $made['last_search_at']?->toIso8601String(),
        ];
    }

    /**
     * "Add all" of a Hardcover series on an author's page: the books of its
     * card still to add (AuthorPage::toAdd()), spaced out like many().
     *
     * @param  array  $card  a `more` or `minor` card of AuthorPage::build($key, true)
     * @return array  many()'s
     *
     * @throws RequestRefused 403 forbidden, 422 too_many
     */
    public function allOf(User $owner, array $card, string $authorName): array
    {
        $books = AuthorPage::toAdd($card, $authorName);
        if ($books === []) {
            return [
                'added' => 0, 'already' => 0, 'refused' => [],
                'message' => "Every book of “{$card['name']}” is in the library or on the wanted list already.",
                'last_search_at' => null,
            ];
        }

        return $this->many($owner, $books, $card['name']);
    }

    /**
     * The normalised titles (Discover::normalizeName()) of every open book
     * request that is not available yet, as keys: true for a wanted book
     * (looked for), false for an upload waiting for review. Nothing while
     * requests are switched off. The title alone: a caller that knows the
     * book's authors asks openFor() instead.
     *
     * @return array<array-key, bool>
     */
    public static function openTitles(): array
    {
        return array_map(fn(array $requests) => in_array(true, array_column($requests, 'wanted'), true), static::open());
    }

    /**
     * The open requests openTitles() speaks of, per normalised title, each
     * with its author: what openFor() is asked against, from one query for
     * any number of books.
     *
     * @return array<array-key, list<array{author: ?string, wanted: bool}>>
     */
    public static function open(): array
    {
        if (!config('novarr.requests.enabled', true)) {
            return [];
        }
        $titles = [];
        $open = NovelRequest::where('medium', Novel::MEDIUM_BOOK)
            ->whereIn('status', NovelRequest::OPEN_STATUSES)
            // Available: approved with available_at (NovelRequest::displayStatus()).
            ->where(fn($q) => $q->where('status', '!=', NovelRequest::STATUS_APPROVED)->orWhereNull('available_at'))
            ->get(['id', 'medium', 'normalized_title', 'author', 'upload_meta']);
        foreach ($open as $request) {
            $titles[(string) $request->normalized_title][] = ['author' => $request->author, 'wanted' => $request->isWanted()];
        }

        return $titles;
    }

    /**
     * Is this book asked for already? null: no open request is for it; true:
     * it is wanted (looked for); false: only an upload of it waits for
     * review. A request is for it when the title is the same and its author
     * may be one of $authors (isBy()).
     *
     * @param  array<array-key, list<array{author: ?string, wanted: bool}>>  $open  open()
     * @param  list<string>  $authors  [] when unknown: the title decides
     */
    public static function openFor(array $open, string $title, array $authors): ?bool
    {
        $found = null;
        foreach ($open[Discover::normalizeName($title)] ?? [] as $request) {
            if (static::isBy($request['author'], $authors)) {
                $found = $found || $request['wanted'];
            }
        }

        return $found;
    }

    /**
     * May a request naming $requestAuthor be for a book by $authors? As the
     * library's books are told apart (App\Services\DuplicateSeries::
     * bookOfTitle()): not when they contradict (AuthorNames::compatible()),
     * and a side that names nobody never does.
     *
     * @param  list<string>  $authors
     */
    public static function isBy(?string $requestAuthor, array $authors): bool
    {
        foreach ($authors as $author) {
            if (AuthorNames::compatible($author, $requestAuthor)) {
                return true;
            }
        }

        return $authors === [];
    }

    /**
     * What adding many books at a time costs, for the question asked before
     * it ("Add 20 books of … to the wanted list?"): how they are searched,
     * and how much of the day's searches they can use. The same words on the
     * website and in the API (add_all_note).
     */
    public static function addAllNote(): string
    {
        if (!Downloads::enabled()) {
            return 'Downloads are not set up, so they wait on the Requests page.';
        }
        if (!DownloadProfile::autoSearch()) {
            return 'Automatic searching is off, so they wait for Search now on the Downloads page.';
        }
        $share = SearchBudget::bulkPerDay();
        if ($share <= 0) {
            return 'Books added many at a time have no share of the day\'s searches, so each waits for Search now on the Downloads page.';
        }
        $spacing = WantedList::addManySpacing();
        $day = DownloadProfile::searchesPerDay();
        $use = $share >= $day
            ? 'can use all of the day\'s ' . number_format($day) . ' searches'
            : 'use at most ' . number_format($share) . ' of the day\'s ' . number_format($day) . ' searches';
        $hours = (float) (array_values((array) config('novarr.downloads.add_many_backoff_hours', [24]))[0] ?? 24);
        $again = match (true) {
            $hours === 24.0 => 'a day',
            $hours > 24 && fmod($hours, 24) === 0.0 => number_format($hours / 24) . ' days',
            $hours === 1.0 => 'an hour',
            default => rtrim(rtrim(number_format($hours, 1), '0'), '.') . ' hours',
        };

        return ($spacing > 0
            ? 'They are searched one every ' . ($spacing === 1 ? 'minute' : number_format($spacing) . ' minutes')
            : 'They are searched at once')
            . ", after everything else that is wanted. Books added this way {$use}, and one that is not found is tried again {$again} later.";
    }

    /** What a missing row says in place of Add once its title has an open request: wanted, or an upload under review. */
    public static function label(bool $wanted): string
    {
        return $wanted ? 'On the wanted list' : 'Waiting for review';
    }

    /** @param  array  $made  what Requests::addWantedMany() answered */
    private static function manyMessage(array $made, string $what): string
    {
        $added = count($made['added']);
        $already = count($made['already']);
        $refused = count($made['refused']);
        if ($added === 0 && $refused === 0) {
            return "Every book of “{$what}” is on the wanted list already.";
        }

        if ($added === 0) {
            $message = "No book of “{$what}” was added to the wanted list.";
        } else {
            $message = 'Added ' . number_format($added) . ' ' . ($added === 1 ? 'book' : 'books') . " of “{$what}” to the wanted list."
                . match (true) {
                    !Downloads::enabled() => ' Downloads are not set up, so ' . ($added === 1 ? 'it waits' : 'they wait') . ' on the Requests page.',
                    !DownloadProfile::autoSearch() => ' Automatic searching is off, so ' . ($added === 1 ? 'it waits' : 'they wait') . ' for Search now on the Downloads page.',
                    $added > 1 && $made['last_search_at'] !== null => ' They are searched one every '
                        . ($made['spacing_minutes'] === 1 ? 'minute' : number_format($made['spacing_minutes']) . ' minutes')
                        . ', the last in about ' . static::duration($made['last_search_at']) . '.',
                    default => '',
                };
        }
        if ($already > 0) {
            $message .= ' ' . number_format($already) . ($already === 1 ? ' was' : ' were') . ' on the list already.';
        }
        if ($refused > 0) {
            $message .= ' ' . number_format($refused) . ' could not be added: ' . $made['refused'][0]['message'];
        }

        return $message;
    }

    /** From now to $until in plain words: "45 minutes", "3 hours", "2 days" (from 48 hours on). */
    private static function duration(\Illuminate\Support\Carbon $until): string
    {
        $minutes = max(1, (int) round(now()->diffInSeconds($until) / 60));
        $hours = (int) round($minutes / 60);
        [$n, $unit] = match (true) {
            $minutes < 60 => [$minutes, 'minute'],
            $hours < 48 => [$hours, 'hour'],
            default => [(int) round($hours / 24), 'day'],
        };

        return number_format($n) . ' ' . $unit . ($n === 1 ? '' : 's');
    }
}
