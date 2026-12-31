<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The owner's two navigation groups, Manage and System: one definition for
 * the desktop menu (partials/navbar-menu), the phone's More sheet
 * (partials/tabbar), the command palette (partials/palette) and the page
 * breadcrumb (layouts/app), so a page always sits under the group its menu
 * shows it in. Admin only, as the menus are.
 *
 * Each entry: key, label, route (+ params, fragment), match (route patterns
 * that mark it current), icon, keywords (the palette's), and optionally id
 * (the desktop link's), ruleAbove (a divider above it on desktop), countLabel
 * (what its count means) and partOf (its count is already inside that
 * entry's, so a group total does not count it twice).
 */
final class Navigation
{
    /** @return array<string, array{label: string, links: list<array>}> keyed manage, system; [] for a reader */
    public static function groups(): array
    {
        if (!Gate::allows('admin')) {
            return [];
        }

        $manage = [
            ['key' => 'downloads', 'keywords' => 'usenet torrents grabs nzbget transmission prowlarr needs you', 'label' => 'Downloads', 'route' => 'downloads.index', 'match' => ['downloads.*', 'books.review*'], 'icon' => 'download', 'id' => 'navDownloads', 'countLabel' => 'need you'],
            // The uploaded and downloaded books waiting for a check: their
            // list is on the Downloads page's Needs you tab (no page of its
            // own), so it marks no page as its own (match: none).
            ['key' => 'books-to-check', 'keywords' => 'review check uploaded downloaded books epub match approve', 'label' => 'Books to check', 'route' => 'downloads.index', 'params' => ['tab' => 'attention'], 'fragment' => 'booksToCheck',
                'match' => [], 'icon' => 'book-open', 'id' => 'navBooksToCheck', 'countLabel' => 'to check', 'partOf' => 'downloads'],
            ['key' => 'audiobooks', 'keywords' => 'audiobook inbox match import', 'label' => 'Audiobook inbox', 'route' => 'audiobooks.manage', 'match' => ['audiobooks.manage*'], 'icon' => 'headphones'],
            ['key' => 'comics', 'keywords' => 'comics inbox cbz cbr import upload', 'label' => 'Comics inbox', 'route' => 'comics.manage', 'match' => ['comics.manage*', 'comics.upload'], 'icon' => 'layout-grid'],
            ['key' => 'calibre', 'keywords' => 'calibre-web import books', 'label' => 'Calibre import', 'route' => 'books.calibre', 'match' => ['books.calibre*'], 'icon' => 'library'],
            ['key' => 'upload-book', 'keywords' => 'upload epub book add', 'label' => 'Upload a book', 'route' => 'books.upload', 'match' => ['books.upload*'], 'icon' => 'file-text'],
        ];
        if (\App\Audiobooks\AudiobookUploads::enabled()) {
            $manage[] = ['key' => 'upload-audiobook', 'keywords' => 'upload audiobook mp3 m4b add', 'label' => 'Upload an audiobook', 'route' => 'audiobooks.upload', 'match' => ['audiobooks.upload'], 'icon' => 'headphones'];
        }
        $manage[] = ['key' => 'add-series', 'keywords' => 'new create add novel manga', 'label' => 'Add a series', 'route' => 'novels.create', 'match' => ['novels.create'], 'icon' => 'plus'];

        $system = [
            ['key' => 'health', 'keywords' => 'status sources failing attention', 'label' => 'Health', 'route' => 'health.index', 'match' => ['health.index'], 'icon' => 'heart-pulse'],
            ['key' => 'storage', 'keywords' => 'disk space size', 'label' => 'Storage', 'route' => 'health.storage', 'match' => ['health.storage'], 'icon' => 'layout-grid'],
            ['key' => 'trash', 'keywords' => 'deleted series restore undelete bin purge', 'label' => 'Trash', 'route' => 'trash.index', 'match' => ['trash.*'], 'icon' => 'trash-2'],
            ['key' => 'sources', 'keywords' => 'sites scraping failing degraded', 'label' => 'Sources', 'route' => 'health.sources', 'match' => ['health.sources'], 'icon' => 'refresh-cw'],
            ['key' => 'readers', 'keywords' => 'readers users activity who is reading history tautulli', 'label' => 'Readers', 'route' => 'readers.index', 'match' => ['readers.*'], 'icon' => 'users'],
            ['key' => 'activity', 'keywords' => 'chapters fetching queue queued sources recent', 'label' => 'Activity', 'route' => 'activity.index', 'match' => ['activity.*'], 'icon' => 'activity'],
            ['key' => 'logs', 'keywords' => 'errors log viewer', 'label' => 'Logs', 'route' => 'logs.index', 'match' => ['logs.*'], 'icon' => 'scroll-text'],
            ['key' => 'commands', 'keywords' => 'artisan run scrape jobs', 'label' => 'Commands', 'route' => 'commands.index', 'match' => ['commands.*'], 'icon' => 'terminal'],
            ['key' => 'settings', 'keywords' => 'preferences config kindle tailscale', 'label' => 'Settings', 'route' => 'settings.index', 'match' => ['settings.*'], 'icon' => 'settings', 'ruleAbove' => true],
        ];

        $withHref = fn(array $links) => array_map(fn(array $l) => $l + [
            'href' => route($l['route'], $l['params'] ?? []) . (isset($l['fragment']) ? '#' . $l['fragment'] : ''),
        ], $links);

        return [
            'manage' => ['label' => 'Manage', 'links' => $withHref($manage)],
            'system' => ['label' => 'System', 'links' => $withHref($system)],
        ];
    }

    /**
     * Where the request's page sits: its group's label and the entry whose
     * match takes it (the first one), and whether it is that entry's own page.
     *
     * @return array{group: string, label: string, href: string, own: bool}|null null off the owner's menus
     */
    public static function place(Request $request): ?array
    {
        foreach (self::groups() as $group) {
            foreach ($group['links'] as $l) {
                if ($request->routeIs(...$l['match'])) {
                    return ['group' => $group['label'], 'label' => $l['label'], 'href' => $l['href'], 'own' => $request->routeIs($l['route'])];
                }
            }
        }

        return null;
    }

    /** A group's waiting count: its entries' counts, an entry counted inside another's (partOf) left out. */
    public static function groupCount(array $links): int
    {
        return (int) collect($links)->filter(fn($l) => empty($l['partOf']))->sum(fn($l) => (int) ($l['count'] ?? 0));
    }
}
