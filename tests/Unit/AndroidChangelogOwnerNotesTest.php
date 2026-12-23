<?php

namespace Tests\Unit;

use App\Support\AndroidChangelog;
use PHPUnit\Framework\TestCase;

/** Release notes for the owner only ("Owner: …"), left out of the readers' emails. */
class AndroidChangelogOwnerNotesTest extends TestCase
{
    public function test_a_note_starting_with_owner_colon_is_owner_only(): void
    {
        foreach (['Owner: a list.', 'owner: a list.', 'OWNER:a list.', "  \tOwner: a list.", 'For the owner: a list.', 'for the Owner: a list.'] as $note) {
            $this->assertTrue(AndroidChangelog::isOwnerOnly($note), $note);
        }
        foreach (['A Stats page.', 'Owners: a list.', 'Owner can do more.', 'The owner: a list.', 'New for the Owner: a list.', ''] as $note) {
            $this->assertFalse(AndroidChangelog::isOwnerOnly($note), $note);
        }
    }

    public function test_the_readers_notes_are_the_others_in_order(): void
    {
        $this->assertSame(['One', 'Two'], AndroidChangelog::forReaders(['Owner: a', 'One', ' owner: b', 'Two']));
        $this->assertSame([], AndroidChangelog::forReaders(['Owner: a']));
        $this->assertSame([], AndroidChangelog::forReaders([]));
    }
}
