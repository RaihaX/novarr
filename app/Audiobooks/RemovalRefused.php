<?php

namespace App\Audiobooks;

/**
 * An audiobook that AudiobookRemoval will not remove (already removed, a
 * "kept" copy that is not one of its copies, a folder that cannot be moved
 * aside). The message says why in plain words; nothing was changed.
 */
class RemovalRefused extends \RuntimeException
{
}
