<?php

namespace App\Services\Requests;

use App\Http\Controllers\RequestCoverController;
use App\Http\Controllers\UserInviteController;
use App\Mail\RequestAvailable;
use App\Mail\RequestCreated;
use App\Mail\RequestDeclined;
use App\NovelRequest;
use App\RequestNotification;
use App\Support\CurrentReader;
use App\Support\PublicAddress;
use App\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Who hears about a request, and how. Every channel is best effort: a
 * notification that fails is logged and never fails the request.
 *
 *   new       → the owner: webhook "<reader> requested <title> (manga)",
 *               an email (the owner's address, else the summary address),
 *               and a request_new feed item for the admins.
 *   approved  → the requester and every follower: a request_approved feed
 *               item each (no email; "available" follows). Not for an
 *               audiobook request: it is approved and available in one
 *               step (Requests::audiobookArrived()), so only "available".
 *
 * An audiobook request reads as one: "asked for the audiobook of “X”",
 * "The audiobook “X” is ready to listen", and links open the audiobook (the
 * owner's: its search on the audiobooks page).
 *   declined  → the requester and every follower: a request_declined feed
 *               item and an email each.
 *   available → the requester and every follower: a request_available feed
 *               item and an email each.
 *   joined    → nothing (a follower joining is shown on the owner's review
 *               list, never announced).
 *
 * Emails need mail set up as the other mails do (not the "log" mailer)
 * and a recipient address. A request the admin made (always, with sign-in
 * off) tells nobody that it was made; decisions are not announced to the
 * one who made them (the admin who requested or joined).
 */
class RequestNotifier
{
    public function created(NovelRequest $request): void
    {
        $requester = $request->requester;
        if ($requester === null || $requester->isAdmin()) {
            return;
        }
        $name = static::nameOf($requester);
        if ($request->isAudiobook()) {
            $line = "{$name} asked for the audiobook of \u{201C}{$request->title}\u{201D}";
        } else {
            $verb = $request->isUpload() && !$request->isWanted() ? 'uploaded' : 'requested';
            $line = "{$name} {$verb} {$request->title} ({$request->mediumLabel()})";
        }
        $this->feed(null, RequestNotification::KIND_NEW, 'New request', "{$line}.", $request);
        $this->webhook($line);

        $to = static::ownerEmail();
        if ($to !== null) {
            $ownerId = $this->ownerId();
            $this->mail($to, new RequestCreated(
                $name,
                (string) $request->title,
                $request->mediumLabel(),
                RequestCoverController::url($request->cover_url, $ownerId, static::adminBase()),
                $request->note ?: null,
                // A book (uploaded, or asked for to be found) is matched on its
                // own review page; an audiobook is looked for on the audiobooks
                // page; a comic on Manage comics (its search, pointed at the request).
                match (true) {
                    $request->isUpload() => static::adminBase() . route('books.review', $request->id, false),
                    $request->isAudiobook() => static::adminBase() . route('audiobooks.manage', ['request' => $request->id], false),
                    $request->isComic() => static::adminBase() . route('comics.manage', ['request' => $request->id], false) . '#comicSearch',
                    default => static::requestsPageUrl(),
                },
                // Only a book asked for by title waits for an ePub (not a comic or an audiobook).
                $request->isWantedBook(),
            ));
        }
    }

    public function approved(NovelRequest $request): void
    {
        if ($request->isAudiobook()) {
            return; // approved and available at once: available() says it
        }
        foreach ($this->recipients($request) as $user) {
            $this->feed((int) $user->id, RequestNotification::KIND_APPROVED, 'Request approved',
                "{$request->title} was approved and is being added to the library.", $request);
        }
    }

    public function declined(NovelRequest $request): void
    {
        $reason = $request->decline_reason ?: null;
        $what = $request->isAudiobook() ? "The audiobook of \u{201C}{$request->title}\u{201D}" : (string) $request->title;
        foreach ($this->recipients($request) as $user) {
            $this->feed((int) $user->id, RequestNotification::KIND_DECLINED, 'Request declined',
                "{$what} was declined" . ($reason !== null ? ": {$reason}" : '.'), $request);

            if (static::hasEmail($user)) {
                $this->mail((string) $user->email, new RequestDeclined(
                    static::nameOf($user),
                    (string) $request->title,
                    $request->mediumLabel(),
                    RequestCoverController::url($request->cover_url, (int) $user->id, static::readerBase()),
                    $reason,
                    static::readerBase() . '/requests?tab=mine',
                ));
            }
        }
    }

    public function available(NovelRequest $request): void
    {
        $audiobook = $request->isAudiobook();
        // Where it opens: the audiobook's page, the series', else the requests.
        $path = match (true) {
            $audiobook && $request->audiobook_id !== null => route('audiobooks.show', (int) $request->audiobook_id, false),
            $request->novel_id !== null => '/novels/' . (int) $request->novel_id,
            default => '/requests?tab=mine',
        };
        foreach ($this->recipients($request, false) as $user) {
            $this->feed((int) $user->id, RequestNotification::KIND_AVAILABLE, $audiobook ? 'Ready to listen' : 'Ready to read',
                $audiobook ? "The audiobook \u{201C}{$request->title}\u{201D} is ready to listen." : "{$request->title} is in the library and ready to read.", $request);

            if (static::hasEmail($user)) {
                $this->mail((string) $user->email, new RequestAvailable(
                    static::nameOf($user),
                    (string) $request->title,
                    $request->mediumLabel(),
                    RequestCoverController::url($request->cover_url, (int) $user->id, static::readerBase()),
                    static::readerBase() . $path,
                ));
            }
        }
        $request->forceFill(['requester_notified_at' => now()])->save();
    }

    /**
     * Who hears about a decision: the requester, then the followers (oldest
     * first). $skipDecider leaves out whoever decided (their own decision is
     * not news to them). A requester whose account is gone still gets the
     * feed item (it goes with nothing); followers without an account are
     * skipped.
     *
     * @return User[]
     */
    protected function recipients(NovelRequest $request, bool $skipDecider = true): array
    {
        $decider = $skipDecider && $request->decided_by !== null ? (int) $request->decided_by : null;
        $users = [];
        $requester = $request->requester;
        if ($requester === null) {
            // No account to mail; the feed row is still written (and removed with the account).
            $requester = new User();
            $requester->id = (int) $request->user_id;
        }
        if ((int) $requester->id !== $decider) {
            $users[(int) $requester->id] = $requester;
        }

        try {
            $followerIds = $request->followers()->orderBy('created_at')->orderBy('id')->pluck('user_id')->map(fn($id) => (int) $id)->all();
            $followers = $followerIds === [] ? collect() : User::whereIn('id', $followerIds)->get()->keyBy('id');
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: followers not read: " . $e->getMessage());
            $followerIds = [];
            $followers = collect();
        }
        foreach ($followerIds as $id) {
            if ($id !== $decider && !isset($users[$id]) && $followers->has($id)) {
                $users[$id] = $followers->get($id);
            }
        }

        return array_values($users);
    }

    /** The web Requests page, on its To review tab (config novarr.requests.page_url, else APP_URL/requests?tab=review). */
    public static function requestsPageUrl(): string
    {
        $url = trim((string) config('novarr.requests.page_url', ''));

        return $url !== '' ? $url : static::adminBase() . '/requests?tab=review';
    }

    /** Where the owner reads and decides: the home address (APP_URL). */
    public static function adminBase(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** Where readers read: the public address when there is one, else APP_URL. */
    public static function readerBase(): string
    {
        return PublicAddress::url() ?? static::adminBase();
    }

    /** The owner's address: their account's email, else the daily summary's. */
    public static function ownerEmail(): ?string
    {
        try {
            $owner = User::find(CurrentReader::ownerId());
        } catch (\Throwable) {
            $owner = null;
        }
        if ($owner !== null && static::hasEmail($owner)) {
            return (string) $owner->email;
        }
        $summary = trim((string) setting('summary_email', config('mail.summary_email')));

        return filter_var($summary, FILTER_VALIDATE_EMAIL) ? $summary : null;
    }

    public static function nameOf(?User $user): string
    {
        if ($user === null) {
            return 'Someone';
        }

        return trim((string) ($user->name ?: $user->username)) ?: 'Someone';
    }

    public static function hasEmail(User $user): bool
    {
        return filter_var(trim((string) $user->email), FILTER_VALIDATE_EMAIL) !== false;
    }

    private function ownerId(): ?int
    {
        try {
            return CurrentReader::ownerId();
        } catch (\Throwable) {
            return null;
        }
    }

    /** A feed item (App\Services\Requests\RequestFeed); null recipient = the admins. */
    protected function feed(?int $userId, string $kind, string $title, string $body, NovelRequest $request): void
    {
        try {
            RequestNotification::create([
                'user_id' => $userId,
                'novel_request_id' => $request->id,
                'kind' => $kind,
                'title' => mb_substr($title, 0, 255),
                'body' => mb_substr($body, 0, 1000),
                'novel_id' => $request->novel_id,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: feed item {$kind} not stored: " . $e->getMessage());
        }
    }

    /** The notification webhook (notify_webhook()); overridable for tests. */
    protected function webhook(string $message): void
    {
        try {
            notify_webhook($message);
        } catch (\Throwable $e) {
            Log::warning('Request webhook failed: ' . $e->getMessage());
        }
    }

    /** Send one mail the request way (off with mail, a failure only logged): for App\Books\BookInbox. */
    public function sendMail(string $to, Mailable $mail): void
    {
        $this->mail($to, $mail);
    }

    protected function mail(string $to, Mailable $mail): void
    {
        if (UserInviteController::mailIsOff()) {
            return;
        }
        try {
            Mail::to($to)->send($mail);
        } catch (\Throwable $e) {
            Log::warning("Request email to {$to} failed: " . $e->getMessage());
        }
    }
}
