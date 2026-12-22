<?php

namespace App\Audiobooks;

/**
 * An audio file the tools could not read. The message is the reason in
 * plain words, without a full stop ("there is no audio in it"): the
 * importer puts it in a sentence naming the file. $fileAtFault false: the
 * tool could not be run on it, which says nothing about the file.
 */
class ProbeFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $fileAtFault = true)
    {
        parent::__construct($message);
    }
}
