<?php

namespace App\Mail;

/**
 * To the requester: the series they asked for is in the library and has
 * chapters to read; for an audiobook request (medium label "audiobook"),
 * the audiobook is here to listen to ($seriesUrl opens it).
 */
class RequestAvailable extends RequestMail
{
    public function __construct(
        public string $name,
        string $seriesTitle,
        string $mediumLabel,
        ?string $coverUrl,
        string $seriesUrl,
    ) {
        parent::__construct($seriesTitle, $mediumLabel, $coverUrl, null, null, $seriesUrl, $mediumLabel === 'audiobook' ? 'Start listening' : 'Start reading');
    }

    private function audiobook(): bool
    {
        return $this->mediumLabel === 'audiobook';
    }

    public function subjectLine(): string
    {
        return $this->audiobook() ? "The audiobook {$this->seriesTitle} is ready to listen" : "{$this->seriesTitle} is ready to read";
    }

    public function heading(): string
    {
        return "Hi {$this->name},";
    }

    public function eyebrow(): ?string
    {
        return $this->audiobook() ? 'Ready to listen' : 'Ready to read';
    }

    public function tone(): string
    {
        return 'success';
    }

    public function chip(): ?string
    {
        return 'In the library';
    }

    public function intro(): string
    {
        return $this->audiobook()
            ? "The audiobook of \u{201C}{$this->seriesTitle}\u{201D}, which you requested, is in the library, ready to listen."
            : "{$this->seriesTitle} ({$this->mediumLabel}), which you requested, is in the library and its first chapters have downloaded.";
    }
}
