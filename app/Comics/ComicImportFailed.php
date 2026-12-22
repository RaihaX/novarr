<?php

namespace App\Comics;

/**
 * A comic (or an inbox entry) that cannot be imported; the message says why
 * in plain words. $releaseAtFault false: the files may well be good, Novarr
 * could not store or unpack them (a full or read-only disk, a missing tool,
 * the database, another import running): a grabbed release is then not
 * blocklisted or replaced (App\Downloads\ComicGrabs::failed()).
 */
class ComicImportFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $releaseAtFault = true)
    {
        parent::__construct($message);
    }
}
