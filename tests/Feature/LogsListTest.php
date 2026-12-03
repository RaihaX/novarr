<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The Logs list (/logs): the name opens the log, Download is the one row
 * button, Clear and Delete sit in a ⋯ menu and still ask before they act.
 */
class LogsListTest extends TestCase
{
    public function test_a_row_has_download_and_a_menu_with_clear_and_delete(): void
    {
        $name = 'logs-list-test.log';
        $path = storage_path('logs/' . $name);
        File::put($path, "[2026-12-01 12:00:00] local.INFO: hello\n");

        try {
            $html = $this->get(route('logs.index'))->assertOk()->getContent();
        } finally {
            File::delete($path);
        }

        $row = collect(explode('<tr>', $html))->first(fn($r) => str_contains($r, $name));
        $this->assertNotNull($row);

        // The name is the link to the log; no separate View button.
        $this->assertStringContainsString('<a href="' . route('logs.show', $name) . '" class="log-name">' . $name . '</a>', $row);
        $this->assertStringNotContainsString('>View</a>', $row);
        // Download stays a visible button.
        $this->assertStringContainsString('<a href="' . route('logs.download', $name) . '" class="btn btn-secondary"', $row);
        // Clear and Delete only inside the row's dropdown menu.
        $this->assertMatchesRegularExpression('#data-bs-toggle="dropdown"[^>]*aria-label="More actions for ' . preg_quote($name, '#') . '"#', $row);
        $menu = \Illuminate\Support\Str::between($row, '<ul class="dropdown-menu', '</ul>');
        $this->assertStringContainsString('class="dropdown-item log-clear-btn" data-filename="' . $name . '"', $menu);
        $this->assertStringContainsString('class="dropdown-item item-danger log-delete-btn" data-filename="' . $name . '"', $menu);
        $this->assertSame(2, substr_count($row, 'data-filename="'), 'no Clear / Delete outside the menu');

        // The page script still confirms first, then posts / deletes on the same routes.
        $this->assertStringContainsString("confirmDialog('Clear ' + filename", $html);
        $this->assertStringContainsString("fetch('/logs/' + encodeURIComponent(filename) + '/clear', {\n                    method: 'POST'", $html);
        $this->assertStringContainsString("confirmDialog('Delete ' + filename", $html);
        $this->assertStringContainsString("fetch('/logs/' + encodeURIComponent(filename), {\n                    method: 'DELETE'", $html);
        $this->assertSame('/logs/' . $name . '/clear', parse_url(route('logs.clear', $name), PHP_URL_PATH));
        $this->assertSame('/logs/' . $name, parse_url(route('logs.destroy', $name), PHP_URL_PATH));
    }
}
