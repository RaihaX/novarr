<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\Sources\SuwayomiSource;
use App\Support\SourceLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * A series' source as the pages print it (App\Support\SourceLabel): Home's
 * New chapters and a series' page never show a LAN address; the source
 * link on a series' page is the owner's only.
 */
class SourceLabelPagesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('dashboard_attention', [], 900);
    }

    private function series(string $url, array $attrs = []): Novel
    {
        $novel = Novel::create($attrs + [
            'name' => 'Local Serial', 'author' => 'Someone', 'status' => 0, 'group_id' => 1,
            'no_of_chapters' => 2, 'translator_url' => $url,
        ]);
        $chapter = NovelChapter::create(['novel_id' => $novel->id, 'chapter' => 1, 'book' => 0, 'label' => 'Chapter 1', 'url' => $url . '/1']);
        $chapter->forceFill(['description' => '<p>Text.</p>', 'status' => 1, 'download_date' => now()])->save();

        return $novel;
    }

    public function test_home_names_a_lan_source_and_keeps_a_public_one(): void
    {
        $this->series('http://192.168.1.37:4567/manga/12', ['name' => 'LAN Serial']);
        $this->series('http://localhost:4567/manga/13', ['name' => 'Named Serial', 'source_ref' => '4242']);
        $this->series('https://www.novelfire.net/book/x', ['name' => 'Public Serial']);
        Cache::put(SuwayomiSource::sourcesCacheKey(), [['id' => '4242', 'name' => 'ComicHubFree', 'lang' => 'en']], 60);

        $html = $this->get(route('home'))->assertOk()->getContent();
        $this->assertStringNotContainsString('192.168.1.37', $html);
        $this->assertStringNotContainsString('localhost:4567', $html);
        $this->assertStringContainsString('· <span class="home-mono">' . SourceLabel::LOCAL . '</span>', $html);
        $this->assertStringContainsString('· <span class="home-mono">ComicHubFree</span>', $html);
        $this->assertStringContainsString('· <span class="home-mono">novelfire.net</span>', $html);
    }

    public function test_a_series_page_links_its_source_for_the_owner_only(): void
    {
        $lan = $this->series('http://192.168.1.37:4567/manga/12');
        $public = $this->series('https://novelfire.net/book/x', ['name' => 'Public Serial']);
        $owner = $this->enableSignIn();
        $reader = $this->makeReader();

        // The owner: the label, linked.
        $ownerBrowser = $this->webSignIn($owner->username, self::OWNER_PASSWORD);
        $html = $this->withBrowser($ownerBrowser)->get(route('novels.show', $lan->id))->assertOk()->getContent();
        $this->assertStringContainsString('href="http://192.168.1.37:4567/manga/12" class="nv-meta-link" target="_blank" rel="noopener">' . SourceLabel::LOCAL . '<', $html);
        $this->assertStringNotContainsString('>192.168.1.37<', $html);
        $this->withBrowser($ownerBrowser)->get(route('novels.show', $public->id))->assertOk()
            ->assertSee('href="https://novelfire.net/book/x" class="nv-meta-link" target="_blank" rel="noopener">novelfire.net<', false);

        // A reader: plain text, no address anywhere on the page.
        $readerBrowser = $this->webSignIn($reader->username, self::READER_PASSWORD);
        $html = $this->withBrowser($readerBrowser)->get(route('novels.show', $lan->id))->assertOk()->getContent();
        $this->assertStringContainsString('<span>' . SourceLabel::LOCAL . '</span>', $html);
        $this->assertStringNotContainsString('192.168.1.37', $html);
        $html = $this->withBrowser($readerBrowser)->get(route('novels.show', $public->id))->assertOk()->getContent();
        $this->assertStringContainsString('<span>novelfire.net</span>', $html);
        // Never the source's address (the byline's other links are catalogue pages: CatalogueLinkPagesTest).
        $this->assertStringNotContainsString('novelfire.net/book/x', $html);
    }
}
