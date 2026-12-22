<?php

namespace App\Audiobooks;

/**
 * An inbox entry that cannot become an audiobook (unreadable, a duplicate,
 * no audio in it): the message is the reason written next to it in
 * {inbox}/_failed.
 *
 * $releaseAtFault false: the files may well be good, Novarr could not store
 * or read them (a full or read-only disk, a missing tool, the database): a
 * grabbed release is then not blocklisted or replaced
 * (App\Downloads\AudiobookGrabs::failed()).
 */
class ImportFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $releaseAtFault = true)
    {
        parent::__construct($message);
    }
}
