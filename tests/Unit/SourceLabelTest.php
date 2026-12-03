<?php

namespace Tests\Unit;

use App\Support\SourceLabel;
use PHPUnit\Framework\TestCase;

/**
 * A series' source as readers see it (SourceLabel::forUrl()): a public
 * site's host, never an address on the owner's own network.
 */
class SourceLabelTest extends TestCase
{
    public function test_a_public_site_is_its_host_without_www(): void
    {
        $this->assertSame('novelfire.net', SourceLabel::forUrl('https://novelfire.net/book/a-novel'));
        $this->assertSame('royalroad.com', SourceLabel::forUrl('https://www.royalroad.com/fiction/1'));
        // A port is not part of the name.
        $this->assertSame('comics.example.org', SourceLabel::forUrl('http://comics.example.org:8080/series/7'));
    }

    public function test_a_local_host_is_never_printed(): void
    {
        foreach ([
            'IPv4' => 'http://192.168.1.37:4567/manga/12',
            'IPv6' => 'http://[fd00::1a2b]:4567/manga/12',
            'IPv6 loopback' => 'http://[::1]/manga/12',
            'localhost' => 'http://localhost:4567/manga/12',
            'single label' => 'http://suwayomi:4567/manga/12',
            'single label, trailing dot' => 'http://nas./manga/12',
        ] as $case => $url) {
            $this->assertSame(SourceLabel::LOCAL, SourceLabel::forUrl($url), $case);
            // The source's own name when the record gives one.
            $this->assertSame('ComicHubFree', SourceLabel::forUrl($url, 'ComicHubFree'), $case);
        }
        // A public site keeps its host even when a name is given.
        $this->assertSame('mangadex.org', SourceLabel::forUrl('https://mangadex.org/title/1', 'MangaDex'));
    }

    public function test_the_host_rule(): void
    {
        $this->assertTrue(SourceLabel::isLocalHost('10.0.0.5'));
        $this->assertTrue(SourceLabel::isLocalHost('[2001:db8::1]'));
        $this->assertTrue(SourceLabel::isLocalHost('LOCALHOST'));
        $this->assertTrue(SourceLabel::isLocalHost('nas'));
        $this->assertFalse(SourceLabel::isLocalHost('novelfire.net'));
        $this->assertFalse(SourceLabel::isLocalHost('nas.lan'));
    }

    public function test_no_url_has_no_label(): void
    {
        $this->assertNull(SourceLabel::forUrl(null));
        $this->assertNull(SourceLabel::forUrl(''));
        $this->assertNull(SourceLabel::forUrl('book://library/abc'));
    }
}
