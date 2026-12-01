<?php

namespace App\Mail;

/**
 * To the owner: a reader requested a series (link to the web Requests page),
 * a book (its review page), a comic (medium label "comic": Manage comics,
 * where its inbox is; it is added when it is downloaded or dropped there)
 * or an audiobook (medium label "audiobook": its search on the audiobooks
 * page). Only a book asked for by title ($wantedBook,
 * NovelRequest::isWantedBook()) speaks of uploading an ePub.
 */
class RequestCreated extends RequestMail
{
    public function __construct(
        public string $requesterName,
        string $seriesTitle,
        string $mediumLabel,
        ?string $coverUrl,
        ?string $note,
        string $requestsUrl,
        /** A book asked for by title (NovelRequest::isWantedBook()): the owner finds its ePub and uploads it. */
        public bool $wantedBook = false,
    ) {
        parent::__construct($seriesTitle, $mediumLabel, $coverUrl, $note, $note !== null ? "{$requesterName}'s note" : null, $requestsUrl, match (true) {
            $mediumLabel === 'audiobook' => 'Find the audiobook',
            $mediumLabel === 'comic' => 'Open Manage comics',
            $wantedBook => 'Upload the ePub',
            default => 'Review the request',
        });
    }

    public function subjectLine(): string
    {
        if ($this->mediumLabel === 'audiobook') {
            return "{$this->requesterName} asked for the audiobook of {$this->seriesTitle}";
        }

        return $this->mediumLabel === 'book' && !$this->wantedBook
            ? "{$this->requesterName} uploaded {$this->seriesTitle}"
            : "{$this->requesterName} requested {$this->seriesTitle}";
    }

    public function heading(): string
    {
        return 'New request';
    }

    public function intro(): string
    {
        if ($this->mediumLabel === 'audiobook') {
            return "{$this->requesterName} asked for the audiobook of \u{201C}{$this->seriesTitle}\u{201D}. It is on the downloads' wanted list, and it is added (and the request approved) when it is downloaded or dropped into the audiobooks inbox; or decline it on the Requests page, from your home network.";
        }
        if ($this->mediumLabel === 'comic') {
            return "{$this->requesterName} would like the comic \u{201C}{$this->seriesTitle}\u{201D} in the library. It is added (and the request approved) when it is downloaded or dropped into the comics inbox (Manage comics), or approve it with a comic series already in the library; or decline it on the Requests page, from your home network.";
        }
        if ($this->wantedBook) {
            return "{$this->requesterName} would like the book “{$this->seriesTitle}” in the library. Find its ePub, then upload it on the book's page to add it (from your home network), or decline the request.";
        }
        if ($this->mediumLabel === 'book') {
            return "{$this->requesterName} uploaded an ePub, “{$this->seriesTitle}”, for the library. Check it is the right book, match its details and cover, then add or decline it, from your home network.";
        }

        return "{$this->requesterName} would like {$this->seriesTitle} ({$this->mediumLabel}) added to the library. Approve or decline it on the Requests page, from your home network.";
    }

    public function eyebrow(): ?string
    {
        return match ($this->mediumLabel) {
            'book' => 'Books',
            'comic' => 'Comics',
            'audiobook' => 'Audiobooks',
            default => 'Requests',
        };
    }

    public function homeUrl(): string
    {
        return \App\Services\Requests\RequestNotifier::adminBase() . '/';
    }

    public function footer(): string
    {
        return 'You get this email because you are the owner of this Novarr.';
    }
}
