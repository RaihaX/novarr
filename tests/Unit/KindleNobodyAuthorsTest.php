<?php

namespace Tests\Unit;

use App\Books\AuthorNames;
use PHPUnit\Framework\TestCase;

/**
 * The Kindle plugin offers no "More by …" for an author field that names
 * nobody: it has to know the names itself, since a book's page is drawn
 * offline too. Its list (Authors.NOBODY in koreader/novarr.koplugin/
 * authors.lua) is the server's (AuthorNames::UNKNOWN), and this holds the two
 * together: add a name to one and this fails until the other has it.
 */
class KindleNobodyAuthorsTest extends TestCase
{
    public function test_the_kindles_list_of_nobody_is_the_servers(): void
    {
        $lua = (string) file_get_contents(dirname(__DIR__, 2) . '/koreader/novarr.koplugin/authors.lua');
        $this->assertSame(1, preg_match('/^Authors\.NOBODY\s*=\s*\{([^}]*)\}/m', $lua, $m), 'Authors.NOBODY = { … } in authors.lua');
        preg_match_all('/"([^"]*)"/', $m[1], $names);

        $this->assertSame(AuthorNames::unknownNames(), $names[1]);
        // And the server does read each of them as nobody.
        foreach ($names[1] as $name) {
            $this->assertSame([], AuthorNames::listed($name), $name);
        }
    }
}
