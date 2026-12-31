<?php

namespace App\Http\Controllers;

use App\Books\BookUploads;
use App\Novel;
use App\NovelRequest;
use App\Services\Requests\RequestRefused;
use App\Support\CurrentReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The owner's review of an uploaded book (admin only, see RouteAccess):
 * what the file says about itself beside catalogue matches, a search to
 * find the right book when the file's details are wrong, and the details
 * that will be used, pre-filled from the chosen match (?match=N) or from the
 * file (?match=file). The title is pre-filled named the library's way
 * (App\Books\TitleNaming: "Evershore" for "Evershore: Skyward Flight:
 * Novella 3"); what the owner submits is stored as typed. A file that says it
 * is another book than the one asked for (BookUploads::otherBook()) is only
 * added, or the request closed with that book, once the owner confirms it
 * (confirm_other_book).
 */
class BookReviewController extends Controller
{
    public function show(int $id, Request $request, BookUploads $uploads): View
    {
        $bookRequest = $this->find($id);

        // Asked for by title: nothing to match until the owner uploads the ePub.
        if ($bookRequest->isWanted()) {
            // A book the library already has under this title (a catalogue's
            // "Title (Series Book 6)" is the library's "Title"): said first,
            // with the one-click way out, instead of a search for an ePub.
            $existing = $bookRequest->isPending() && $bookRequest->isWantedBook() ? $this->inLibrary($bookRequest) : null;

            return view('books.wanted', [
                'existing' => $existing,
                'existingCover' => $existing?->coverUrl('sm'),
                'book' => $bookRequest,
                'requester' => $bookRequest->requester,
                'followers' => \App\NovelRequestFollower::where('novel_request_id', $bookRequest->id)->count(),
                'cover' => \App\Http\Controllers\RequestCoverController::url($bookRequest->cover_url),
                'maxMb' => BookUploadController::maxMb(),
            ]);
        }

        // The first visit searches with the file's own details.
        if ($bookRequest->isPending() && $bookRequest->candidates_ranked_at === null) {
            $uploads->search($bookRequest);
            $bookRequest->refresh();
        }

        $meta = (array) ($bookRequest->upload_meta ?? []);
        $candidates = $bookRequest->candidateList();
        // After a refused add: the match it was sent with ("Use this" never changes the address),
        // so adding it anyway keeps that match's series, cover and long title.
        $sent = $request->old('match');
        $match = is_string($sent) ? $sent : (string) $request->query('match', '');
        $chosen = ctype_digit($match) && isset($candidates[(int) $match]) ? $candidates[(int) $match] : null;

        // The form's starting values: the chosen match over the file's own.
        $fileAuthor = implode(', ', (array) ($meta['authors'] ?? [])) ?: (string) $bookRequest->author;
        $named = self::named($chosen, $meta, $bookRequest);
        $form = [
            'match' => $chosen !== null ? (int) $match : 'file',
            'title' => $named['title'],
            // The series the title named, added with it when the file has none (approve()).
            'series' => empty($meta['series']) ? \App\Books\BookSeries::label($named['series'], $named['series_index']) : null,
            'author' => $chosen !== null ? implode(', ', (array) $chosen['authors']) : $fileAuthor,
            'description' => ($chosen['description'] ?? null) ?: (string) $bookRequest->description,
            'genres' => implode(', ', $chosen !== null && $chosen['genres'] !== []
                ? $chosen['genres']
                : \App\Books\BookLibrary::subjectTags((array) ($meta['subjects'] ?? []))),
            'cover' => $chosen !== null && !empty($chosen['cover_url']) ? 'match' : (!empty($meta['cover_path']) ? 'file' : 'none'),
        ];

        // A book the library already has (by the details about to be used, or the file's own).
        $existing = $bookRequest->isPending()
            ? (\App\Books\BookLibrary::existing($form['title'], $form['author'])
                ?? \App\Books\BookLibrary::existing($meta['title'] ?? null, implode(', ', (array) ($meta['authors'] ?? []))))
            : null;

        return view('books.review', [
            'existing' => $existing,
            'existingCover' => $existing?->coverUrl('sm'),
            // The file is another book than the one asked for: said, and confirmed before it is used.
            'otherBook' => $bookRequest->isPending() ? BookUploads::otherBook($bookRequest) : null,
            'confirmExisting' => $existing !== null && BookUploads::closesWithOtherBook($bookRequest, $existing),
            'book' => $bookRequest,
            'meta' => $meta,
            'candidates' => $candidates,
            'chosen' => $chosen,
            'form' => $form,
            // On the address in use (the disk's URL is built on APP_URL).
            'fileCover' => !empty($meta['cover_path']) ? \App\Http\Controllers\Api\V1\Presenter::url(\Illuminate\Support\Facades\Storage::disk('public')->url($meta['cover_path'])) : null,
            'requester' => $bookRequest->requester,
            'novel' => $bookRequest->novel_id ? Novel::find($bookRequest->novel_id) : null,
            'fileMissing' => $bookRequest->isPending() && !is_file((string) BookUploads::pendingPath($bookRequest)),
        ]);
    }

    public function search(int $id, Request $request, BookUploads $uploads): RedirectResponse
    {
        $bookRequest = $this->find($id);
        $data = $request->validate([
            'q_title' => ['nullable', 'string', 'max:255'],
            'q_author' => ['nullable', 'string', 'max:255'],
            'q_isbn' => ['nullable', 'string', 'max:32'],
        ]);
        $title = trim((string) ($data['q_title'] ?? ''));
        $isbn = trim((string) ($data['q_isbn'] ?? ''));
        if ($title === '' && $isbn === '') {
            return back()->withErrors(['q_title' => 'Type a title or an ISBN to search for.'])->withInput();
        }

        $found = $uploads->search($bookRequest, $title !== '' ? $title : null, trim((string) ($data['q_author'] ?? '')) ?: null, $isbn !== '' ? $isbn : null);

        return redirect()->route('books.review', $bookRequest->id)
            ->withInput()
            ->with($found === [] ? 'error' : 'success', $found === [] ? 'Nothing found. Try fewer words, the author\'s surname, or the ISBN.' : count($found) . ' matches found.');
    }

    public function approve(int $id, Request $request, BookUploads $uploads, CurrentReader $reader): RedirectResponse
    {
        $bookRequest = $this->find($id);
        $data = $request->validate([
            'match' => ['required', 'string', 'max:8'],
            'title' => ['required', 'string', 'max:250'],
            'author' => ['nullable', 'string', 'max:250'],
            'description' => ['nullable', 'string', 'max:20000'],
            'genres' => ['nullable', 'string', 'max:500'],
            // match: the chosen match's cover; alt-N: its Nth other cover (another catalogue's, App\Books\BookLookup::merge()).
            'cover' => ['required', 'string', 'regex:/^(?:match|file|none|alt-[1-9][0-9]?)$/'],
            'force' => ['nullable', 'boolean'],
            'confirm_other_book' => ['nullable', 'boolean'],
        ]);
        if ($bookRequest->isPending() && BookUploads::otherBook($bookRequest) !== null && !$request->boolean('confirm_other_book')) {
            return $this->unconfirmed($bookRequest)->withInput();
        }

        $candidates = $bookRequest->candidateList();
        $chosen = ctype_digit($data['match']) ? ($candidates[(int) $data['match']] ?? null) : null;

        $details = [
            'title' => $data['title'],
            'author' => (string) ($data['author'] ?? ''),
            'description' => (string) ($data['description'] ?? ''),
            'genres' => array_values(array_filter(array_map('trim', explode(',', (string) ($data['genres'] ?? ''))))),
            'cover_url' => match (true) {
                $data['cover'] === 'match' => $chosen['cover_url'] ?? null,
                str_starts_with($data['cover'], 'alt-') => $chosen['covers'][(int) substr($data['cover'], 4)]['url'] ?? null,
                default => null,
            },
            'file_cover' => $data['cover'] === 'file',
            // Typed by the owner: stored as it is, never named again.
            'keep_title' => true,
        ];
        // The title as pre-filled (the plain title of the file's or the
        // match's): the series that title named comes with it, unless the
        // file has its own series (which the import uses).
        $named = self::named($chosen, (array) ($bookRequest->upload_meta ?? []), $bookRequest);
        if (trim($data['title']) === $named['title']) {
            if ($named['series'] !== null && empty($bookRequest->upload_meta['series'])) {
                $details += ['series' => $named['series'], 'series_index' => $named['series_index'], 'series_source' => \App\Books\BookSeries::TITLE];
            }
            // The long form it came with stays findable (search, duplicates).
            $long = self::longTitle($chosen, (array) ($bookRequest->upload_meta ?? []), $bookRequest);
            if ($long !== $named['title']) {
                $details['alternative_titles'] = [$long];
            }
        }

        try {
            $novel = $uploads->approve($bookRequest, $reader->user(), $details, (bool) ($data['force'] ?? false));
        } catch (RequestRefused $e) {
            return back()->withInput()
                ->withErrors(['approve' => $e->getMessage()])
                ->with('duplicate', $e->errorCode === 'duplicate');
        }
        // Another catalogue's cover picked by hand: the owner's (books:covers never replaces it).
        if (str_starts_with($data['cover'], 'alt-') && $novel->file()->exists()) {
            \Illuminate\Support\Facades\DB::table('novels')->where('id', $novel->id)->update(['cover_source' => \App\Books\BookCovers::SOURCE_MANUAL]);
        }

        return $this->next($bookRequest, "“{$novel->name}” is in the library.", route('novels.show', $novel->id));
    }

    /**
     * The title the form starts with, named the library's way: the chosen
     * match's (with its series, when it has one), else the file's (with the
     * ePub's series), else the request's. TitleNaming::split()'s answer.
     *
     * @return array{title: string, series: ?string, series_index: ?float}
     */
    public static function named(?array $chosen, array $meta, NovelRequest $bookRequest): array
    {
        $series = $chosen !== null ? ($chosen['series'] ?? null) : ($meta['series'] ?? null);

        return \App\Books\TitleNaming::split(self::longTitle($chosen, $meta, $bookRequest), trim((string) $series) !== '' ? (string) $series : null);
    }

    /**
     * The title named() starts from: the chosen match's, else the file's,
     * else the request's. A match titled as one part of the book the file
     * is whole ("… [2/2]") gives the file's title (BookLookup::wholeTitle()).
     */
    private static function longTitle(?array $chosen, array $meta, NovelRequest $bookRequest): string
    {
        return $chosen !== null
            ? \App\Books\BookLookup::wholeTitle((string) ($chosen['title'] ?? ''), $meta['title'] ?? null)
            : (string) (($meta['title'] ?? null) ?: $bookRequest->title);
    }

    /**
     * The library's book a request asked for by title names, or null: the
     * same title and author (BookLibrary::existing(), which also knows the
     * books moved to Novels), else the book the request matcher finds
     * (Requests::libraryBooksFor(): a trailing series note apart, the
     * authors not contradicting).
     */
    private function inLibrary(NovelRequest $bookRequest): ?Novel
    {
        $existing = \App\Books\BookLibrary::existing($bookRequest->title, $bookRequest->author);
        if ($existing === null && ($id = app(\App\Services\Requests\Requests::class)->libraryBooksFor([$bookRequest])[(int) $bookRequest->id] ?? null) !== null) {
            $existing = Novel::with('file')->find($id);
        }

        return $existing;
    }

    /** Back to the review page: the file is another book than the one asked for, and the owner has not confirmed it. */
    private function unconfirmed(NovelRequest $bookRequest): RedirectResponse
    {
        $other = BookUploads::otherBook($bookRequest);

        return back()->withErrors(['approve' => "This file says it is \u{201C}{$other['file']}\u{201D}, but the request is for \u{201C}{$other['requested']}\u{201D}. Tick the box to confirm it is the right book, or decline the request."]);
    }

    /** It is a book the library already has: the request is closed as that book (the reader can read it now). */
    public function useExisting(int $id, Request $request, BookUploads $uploads, CurrentReader $reader): RedirectResponse
    {
        $bookRequest = $this->find($id);
        $data = $request->validate(['novel_id' => ['required', 'integer'], 'confirm_other_book' => ['nullable', 'boolean']]);
        $existing = Novel::where(fn($q) => $q->where('medium', Novel::MEDIUM_BOOK)->orWhere('translator_url', 'like', \App\Books\BookLibrary::URL_PREFIX . '%'))
            ->find((int) $data['novel_id']);
        if ($existing === null) {
            return back()->withErrors(['approve' => 'That book is no longer in the library.']);
        }
        if ($bookRequest->isPending() && BookUploads::closesWithOtherBook($bookRequest, $existing) && !$request->boolean('confirm_other_book')) {
            return $this->unconfirmed($bookRequest);
        }

        try {
            $uploads->useExisting($bookRequest, $reader->user(), $existing);
        } catch (RequestRefused $e) {
            return back()->withErrors(['approve' => $e->getMessage()]);
        }
        $who = $bookRequest->requester?->name;

        return $this->next($bookRequest, "Marked ready: “{$existing->name}” was already in the library" . ($who ? ", and {$who} can read it now." : '.'), route('novels.show', $existing->id));
    }

    /** The owner fulfils a book asked for by title with the ePub they found (BookUploads::attach()). */
    public function upload(int $id, Request $request, BookUploads $uploads): RedirectResponse
    {
        $bookRequest = $this->find($id);
        $maxMb = BookUploadController::maxMb();
        $request->validate([
            'epub' => ['required', 'file', 'max:' . ($maxMb * 1024), 'extensions:epub'],
        ], [
            'epub.required' => 'Choose the ePub file to upload.',
            'epub.max' => "The file is larger than {$maxMb} MB.",
            'epub.extensions' => 'Only ePub files (.epub) can be added.',
        ]);
        $file = $request->file('epub');

        try {
            $uploads->attach($bookRequest, $file->getRealPath(), $file->getClientOriginalName());
        } catch (\App\Books\EpubException $e) {
            return back()->withErrors(['epub' => $e->getMessage()]);
        } catch (RequestRefused $e) {
            return back()->withErrors(['epub' => $e->getMessage()]);
        }

        return redirect()->route('books.review', [$bookRequest->id, 'match' => 0])
            ->with('success', 'Uploaded. Check the details and cover, then add it to the library.');
    }

    public function decline(int $id, Request $request, BookUploads $uploads, CurrentReader $reader): RedirectResponse
    {
        $bookRequest = $this->find($id);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            $uploads->decline($bookRequest, $reader->user(), $data['reason'] ?? null);
        } catch (RequestRefused $e) {
            return back()->withErrors(['approve' => $e->getMessage()]);
        }

        return $this->next($bookRequest, "Declined “{$bookRequest->title}”.");
    }

    /**
     * After a decision: the next uploaded book waiting (oldest first), so a
     * batch is reviewed one after another; the Requests page when none is left.
     */
    private function next(NovelRequest $decided, string $message, ?string $link = null): RedirectResponse
    {
        $next = NovelRequest::where('medium', Novel::MEDIUM_BOOK)
            ->where('status', NovelRequest::STATUS_PENDING)
            ->whereKeyNot($decided->id)
            ->orderBy('id')
            ->first();
        $flash = ['success' => $message, 'success_link' => $link];
        if ($next !== null) {
            $left = NovelRequest::where('medium', Novel::MEDIUM_BOOK)->where('status', NovelRequest::STATUS_PENDING)->count();

            return redirect()->route('books.review', $next->id)->with($flash + ['queue_left' => $left]);
        }

        return redirect()->route('requests.index', ['tab' => 'review'])->with($flash);
    }

    private function find(int $id): NovelRequest
    {
        $bookRequest = NovelRequest::find($id);
        abort_if($bookRequest === null || !$bookRequest->isUpload(), 404);

        return $bookRequest;
    }
}
