<?php

namespace Tests\Feature;

use App\Audiobook;
use App\AudiobookPart;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Books\BookLibrary;
use App\DownloadBlock;
use App\DownloadEvent;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Downloads\BookDownloads;
use App\Downloads\DownloadHistory;
use App\Downloads\DownloadPoller;
use App\Downloads\DownloadProfile;
use App\Downloads\Grabber;
use App\Downloads\PackedEpub;
use App\Downloads\Prowlarr;
use App\Downloads\ReleaseRanking;
use App\Downloads\WantedList;
use App\Mail\AdminAlertMail;
use App\Mail\RequestAvailable;
use App\Novel;
use App\NovelRequest;
use App\Support\ArchiveTool;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\EpubBuilder;
use Tests\Support\FakeArchiveTool;
use Tests\Support\FakeAudioProbe;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Searching Usenet & torrents (App\Downloads): Prowlarr's search and the
 * ranking, grabbing to NZBGet / Transmission (their RPC payloads, the
 * session-id handshake), `downloads:poll` (status, failures, stalls), a
 * finished ebook into the review queue or the library (auto-approve), a
 * finished audiobook imported for its book (copied for torrents), the
 * automation (wanted list, backoff, daily cap, confident auto-grab,
 * blocklist and the next best release), the pages and who may open them.
 *
 * Every service is faked here (Http::fake): no request leaves the test.
 */
class DownloadsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private string $tmp;

    /** @var list<array>|null Prowlarr's answer (null: 500). */
    private ?array $prowlarr = [];

    /** NZBGet's state: queue and history by NZBID, the next NZBID. */
    private array $nzbQueue = [];
    private array $nzbHistory = [];
    private int $nzbNext = 101;

    /** Transmission's torrents by hash; its session id. */
    private array $torrents = [];
    private string $session = 'sess-1';
    private bool $transmissionDown = false;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([\App\Jobs\RunNovelCommand::class, \App\Jobs\PushBookToCalibre::class]);
        $this->tmp = sys_get_temp_dir() . '/novarr-downloads-' . uniqid();
        config([
            'mail.default' => 'smtp',
            'novarr.books.path' => $this->tmp . '/books',
            'novarr.books.download_inbox' => $this->tmp . '/books-inbox',
            'novarr.books.lookup' => true,
            'novarr.audiobooks.settle_seconds' => 0,
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.nzbget.url' => 'http://nzbget.test:6789',
            'novarr.nzbget.username' => 'nzb',
            'novarr.nzbget.password' => 'nzbpass',
            'novarr.transmission.url' => 'http://transmission.test:9091',
            'novarr.transmission.username' => 'tr',
            'novarr.transmission.password' => 'trpass',
            // Each test turns on the automation it is about.
            'novarr.downloads.auto_search' => false,
            'novarr.downloads.auto_grab' => true,
            'novarr.downloads.auto_approve' => false,
        ]);
        File::ensureDirectoryExists($this->tmp . '/books-inbox');
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::ensureDirectoryExists(AudiobookLibrary::inbox());
        $this->owner()->forceFill(['email' => 'owner@example.test'])->save();
        $this->reader = $this->makeReader();
        $this->reader->forceFill(['email' => 'sam@example.test'])->save();
        $this->fakeServices();
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        File::deleteDirectory($this->tmp);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    // --- Fakes -----------------------------------------------------------------

    private function fakeServices(): void
    {
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_starts_with($url, 'http://prowlarr.test/api/v1/search')) {
                return $this->prowlarr === null ? Http::response('boom', 500) : Http::response($this->prowlarr);
            }
            if (str_starts_with($url, 'http://prowlarr.test/2/download')) {
                return Http::response('', 302, ['Location' => 'magnet:?xt=urn:btih:REDIRECTED']);
            }
            if ($url === 'http://nzbget.test:6789/jsonrpc') {
                $body = $request->data();
                $result = match ($body['method']) {
                    'append' => $this->nzbNext++,
                    'listgroups' => array_values($this->nzbQueue),
                    'history' => array_values($this->nzbHistory),
                    'status' => ['DownloadRate' => 1048576],
                    default => null,
                };

                return Http::response(['version' => '1.1', 'id' => $body['id'], 'result' => $result]);
            }
            if ($url === 'http://transmission.test:9091/transmission/rpc') {
                if ($this->transmissionDown) {
                    return Http::response('down', 503);
                }
                if (($request->header('X-Transmission-Session-Id')[0] ?? null) !== $this->session) {
                    return Http::response('<h1>409: Conflict</h1>', 409, ['X-Transmission-Session-Id' => $this->session]);
                }
                $body = json_decode($request->body(), true);
                if ($body['method'] === 'torrent-add') {
                    $hash = 'abc' . count($this->torrents);
                    $this->torrents[$hash] = ['hashString' => $hash, 'name' => 'Torrent ' . count($this->torrents), 'percentDone' => 0, 'leftUntilDone' => 100, 'status' => 3, 'error' => 0, 'errorString' => '', 'eta' => -1];

                    return Http::response(['result' => 'success', 'arguments' => ['torrent-added' => ['id' => 1, 'hashString' => $hash, 'name' => $this->torrents[$hash]['name']]]]);
                }
                if ($body['method'] === 'torrent-set') {
                    return Http::response(['result' => 'success', 'arguments' => []]);
                }
                if ($body['method'] === 'torrent-get') {
                    $all = !isset($body['arguments']['ids']);

                    return Http::response(['result' => 'success', 'arguments' => ['torrents' => $all ? array_values($this->torrents) : array_values(array_intersect_key($this->torrents, array_flip($body['arguments']['ids'])))]]);
                }
            }
            if (str_contains($url, 'googleapis.com')) {
                return Http::response(['items' => [
                    ['id' => 'g1', 'volumeInfo' => [
                        'title' => 'The Quiet Orchard', 'authors' => ['Ada Wren'], 'description' => 'The catalogue description.',
                        'canonicalVolumeLink' => 'https://books.google.com/books/about/x.html?id=g1',
                    ]],
                ]]);
            }
            if (str_contains($url, 'openlibrary.org')) {
                return Http::response(['docs' => []]);
            }

            return Http::response('unexpected ' . $url, 599);
        });
    }

    private function row(string $title, array $extra = []): array
    {
        $protocol = $extra['protocol'] ?? 'usenet';

        return array_merge([
            'guid' => 'guid-' . md5($title . $protocol . ($extra['indexer'] ?? '')),
            'indexer' => $protocol === 'torrent' ? 'TorrentDay' : 'NZBgeek',
            'indexerId' => $protocol === 'torrent' ? 5 : 2,
            'protocol' => $protocol,
            'title' => $title,
            'size' => 1_200_000,
            'age' => 30,
            'publishDate' => now()->subDays(30)->toIso8601String(),
            'grabs' => 4,
            'seeders' => $protocol === 'torrent' ? 12 : null,
            'leechers' => $protocol === 'torrent' ? 1 : null,
            'downloadUrl' => 'http://prowlarr.test/1/download?apikey=secret-key&link=' . md5($title),
            'infoUrl' => 'https://indexer.test/details/' . md5($title),
            'categories' => [['id' => 7020, 'name' => 'Books/EBook']],
        ], $extra);
    }

    private function wantedRequest(string $title = 'The Quiet Orchard', ?string $author = 'Ada Wren'): NovelRequest
    {
        return NovelRequest::create([
            'user_id' => $this->reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $title,
            'normalized_title' => mb_strtolower($title), 'author' => $author, 'status' => NovelRequest::STATUS_PENDING,
            'candidates' => [], 'upload_path' => null, 'upload_meta' => null,
        ]);
    }

    private function book(string $name = 'The Final Empire', ?string $author = 'Brandon Sanderson'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function grab(array $attrs): DownloadGrab
    {
        return DownloadGrab::create(array_merge([
            'kind' => 'ebook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '101',
            'title' => 'Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB', 'size' => 1_200_000, 'indexer' => 'NZBgeek',
            'status' => 'queued', 'guid' => 'g-1', 'user_id' => $this->owner()->id, 'progress_at' => now(),
        ], $attrs));
    }

    /** A finished usenet download of an ePub in the books inbox. */
    private function finishedEpub(string $folder, array $epub = []): string
    {
        $dir = $this->tmp . '/books-inbox/' . $folder;
        File::ensureDirectoryExists($dir);
        copy(EpubBuilder::epub3($epub), $dir . '/book.epub');
        file_put_contents($dir . '/book.sample.epub', 'x');

        return $dir;
    }

    // --- Prowlarr and the ranking --------------------------------------------------

    public function test_prowlarr_is_asked_across_all_indexers_in_the_book_categories_and_results_are_ranked(): void
    {
        $this->prowlarr = [
            $this->row('Brandon Sanderson - The Final Empire (retail) (pdf)'),
            $this->row('Brandon.Sanderson-The.Final.Empire.2006.RETAIL.EPUB.eBook'),
            $this->row('Brandon Sanderson - The Well of Ascension (epub)'),
            $this->row('The Final Empire - Brandon Sanderson [EPUB]', ['protocol' => 'torrent', 'seeders' => 0]),
            ['title' => 'no link at all', 'protocol' => 'usenet'],
        ];

        $results = app(Prowlarr::class)->search('The Final Empire Brandon Sanderson', 'ebook', ['title' => 'The Final Empire', 'author' => 'Brandon Sanderson']);

        $this->assertCount(4, $results, 'a result without a link is dropped');
        $titles = array_column($results, 'title');
        $this->assertSame('Brandon.Sanderson-The.Final.Empire.2006.RETAIL.EPUB.eBook', $titles[0], 'epub beats pdf');
        $this->assertLessThan(array_search('Brandon Sanderson - The Final Empire (retail) (pdf)', $titles), 0);
        $this->assertSame('Brandon Sanderson - The Well of Ascension (epub)', end($titles), 'the wrong book ranks last');
        $zero = collect($results)->firstWhere('protocol', 'torrent');
        $this->assertContains('no seeders', $zero['warnings']);
        $this->assertLessThan(collect($results)->firstWhere('format', 'pdf')['score'], $zero['score'], 'a zero-seed torrent is penalised');
        $this->assertSame('epub · 1.1 MB · NZBgeek', $results[0]['why']);
        $this->assertSame(['guid', 'indexer', 'indexer_id', 'protocol', 'title', 'size', 'age_days', 'publish_date', 'seeders', 'leechers', 'grabs', 'download_url', 'magnet_url', 'info_url', 'categories'],
            array_slice(array_keys($results[0]), 0, 15));

        Http::assertSent(fn(HttpRequest $r) => str_starts_with($r->url(), 'http://prowlarr.test/api/v1/search?')
            && str_contains($r->url(), 'query=The%20Final%20Empire%20Brandon%20Sanderson')
            && str_contains($r->url(), 'categories=7000&categories=7020') && str_contains($r->url(), 'type=search')
            && !str_contains($r->url(), 'indexerIds') && $r->header('X-Api-Key')[0] === 'secret-key');
    }

    public function test_audiobooks_prefer_m4b_and_skip_other_languages_and_abridged(): void
    {
        $wanted = ['kind' => 'audiobook', 'title' => 'The Final Empire', 'author' => 'Brandon Sanderson'];
        $big = ['size' => 900 * 1024 * 1024, 'protocol' => 'usenet', 'indexer' => 'NZBgeek'];
        $ranked = ReleaseRanking::rank([
            $big + ['title' => 'Brandon Sanderson - The Final Empire (Unabridged) MP3'],
            $big + ['title' => 'Brandon Sanderson - The Final Empire (Unabridged) [M4B]'],
            $big + ['title' => 'Brandon Sanderson - The Final Empire GERMAN Hörbuch M4B'],
            $big + ['title' => 'Brandon Sanderson - The Final Empire (Abridged) M4B'],
            ['size' => 1_000_000] + $big + ['title' => 'Brandon Sanderson - The Final Empire epub'],
        ], $wanted);

        $this->assertSame('Brandon Sanderson - The Final Empire (Unabridged) [M4B]', $ranked[0]['title']);
        $this->assertSame('Brandon Sanderson - The Final Empire (Unabridged) MP3', $ranked[1]['title']);
        $german = collect($ranked)->first(fn($r) => str_contains($r['title'], 'GERMAN'));
        $this->assertContains('in German', $german['warnings']);
        $this->assertContains('abridged', collect($ranked)->first(fn($r) => str_contains($r['title'], '(Abridged)'))['warnings']);
        $this->assertContains('an ebook, not audio', end($ranked)['warnings']);

        // A sample, and a summary, of the right book.
        $junk = ReleaseRanking::score(['title' => 'Summary of The Final Empire by Brandon Sanderson epub', 'size' => 500_000], ['kind' => 'ebook'] + $wanted);
        $this->assertContains('summary', $junk['warnings']);
    }

    public function test_a_prowlarr_failure_is_said_in_plain_words(): void
    {
        $this->prowlarr = null;
        $this->postJson('/downloads/search', ['kind' => 'ebook', 'q' => 'Orchard'])
            ->assertStatus(422)->assertJsonPath('message', 'Prowlarr answered 500 to the search.');
    }

    // --- Grabbing --------------------------------------------------------------------

    public function test_a_usenet_result_is_appended_to_nzbget_in_the_books_category(): void
    {
        $request = $this->wantedRequest();
        $this->prowlarr = [$this->row('Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB')];

        $search = $this->postJson('/downloads/search', ['kind' => 'ebook', 'request_id' => $request->id])->assertOk()->json();
        $this->assertSame('The Quiet Orchard Ada Wren', $search['query']);
        $this->assertSame('ok', $search['results'][0]['auto']);

        $grab = $this->postJson('/downloads/grab', ['search_id' => $search['search_id'], 'guid' => $search['results'][0]['guid']])
            ->assertCreated()->json('grab');

        Http::assertSent(fn(HttpRequest $r) => $r->url() === 'http://nzbget.test:6789/jsonrpc' && $r['method'] === 'append'
            && $r['params'][0] === 'Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB.nzb'
            && $r['params'][1] === $this->row('Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB')['downloadUrl']
            && $r['params'][2] === 'Novarr-Books' && $r['params'][8] === 'SCORE'
            && $r->header('Authorization')[0] === 'Basic ' . base64_encode('nzb:nzbpass'));
        $row = DownloadGrab::sole();
        $this->assertSame(['ebook', 'usenet', 'nzbget', '101', 'queued', $request->id], [$row->kind, $row->protocol, $row->client, $row->client_ref, $row->status, $row->novel_request_id]);
        $this->assertSame('Queued in NZBGet', $grab['status_line']);
        $this->assertFalse($row->auto);
        $this->assertSame(DownloadEvent::GRABBED, DownloadEvent::sole()->event);

        // The browser can only name a result of the server's own search.
        $this->postJson('/downloads/grab', ['search_id' => $search['search_id'], 'guid' => 'made-up'])->assertNotFound();
        $this->postJson('/downloads/grab', ['search_id' => (string) \Illuminate\Support\Str::uuid(), 'guid' => 'x'])->assertStatus(410);
    }

    public function test_transmission_gets_the_session_id_handshake_and_the_download_dir(): void
    {
        $result = Prowlarr::normalise($this->row('Ada Wren - The Quiet Orchard [EPUB]', ['protocol' => 'torrent', 'magnetUrl' => 'magnet:?xt=urn:btih:ORCHARD']));
        $grab = app(Grabber::class)->grab($result, 'ebook');

        $calls = collect(Http::recorded())->map(fn($pair) => $pair[0])->filter(fn($r) => str_contains($r->url(), 'transmission'))->values();
        // The 409 is answered once with the session id; then the new torrent is set to seed without limit.
        $this->assertCount(3, $calls);
        $this->assertSame('torrent-set', $calls[2]['method']);
        $this->assertSame(['ids' => ['abc0'], 'seedRatioMode' => 2, 'seedIdleMode' => 2], json_decode($calls[2]->body(), true)['arguments']);
        $this->assertSame([], $calls[0]->header('X-Transmission-Session-Id'));
        $this->assertSame('sess-1', $calls[1]->header('X-Transmission-Session-Id')[0]);
        $this->assertSame('torrent-add', $calls[1]['method']);
        $this->assertSame(['download-dir' => '/downloads/Novarr-Books', 'paused' => false, 'filename' => 'magnet:?xt=urn:btih:ORCHARD'], json_decode($calls[1]->body(), true)['arguments']);
        $this->assertSame('Basic ' . base64_encode('tr:trpass'), $calls[1]->header('Authorization')[0]);
        $this->assertSame(['transmission', 'abc0', 'Torrent 0'], [$grab->client, $grab->client_ref, $grab->completed_path]);

        // An audiobook goes to the audiobooks folder; Prowlarr's link that redirects to a magnet is followed by Novarr.
        $other = Prowlarr::normalise($this->row('Brandon Sanderson - The Final Empire M4B', ['protocol' => 'torrent', 'downloadUrl' => 'http://prowlarr.test/2/download?x=1']));
        app(Grabber::class)->grab($other, 'audiobook');
        Http::assertSent(fn(HttpRequest $r) => str_contains($r->url(), 'transmission') && ($r['method'] ?? null) === 'torrent-add'
            && json_decode($r->body(), true)['arguments']['download-dir'] === '/downloads/Audiobooks'
            && json_decode($r->body(), true)['arguments']['filename'] === 'magnet:?xt=urn:btih:REDIRECTED');
    }

    public function test_a_result_without_its_client_cannot_be_grabbed(): void
    {
        config(['novarr.transmission.url' => '']);
        $this->expectException(\App\Downloads\DownloadFailed::class);
        $this->expectExceptionMessage('Transmission is not set up');
        app(Grabber::class)->grab(Prowlarr::normalise($this->row('X', ['protocol' => 'torrent'])), 'ebook');
    }

    // --- Polling ----------------------------------------------------------------------

    public function test_poll_moves_a_usenet_grab_from_queued_to_downloading_to_completed(): void
    {
        $grab = $this->grab(['kind' => 'audiobook', 'title' => 'Some.Audiobook']);
        $this->nzbQueue[101] = ['NZBID' => 101, 'NZBName' => 'Some.Audiobook', 'Status' => 'DOWNLOADING', 'FileSizeMB' => 200, 'RemainingSizeMB' => 114];

        app(DownloadPoller::class)->poll();
        $grab->refresh();
        $this->assertSame(['downloading', 43], [$grab->status, $grab->progress]);
        $this->assertSame(114, $grab->eta_seconds, '114 MB at 1 MB/s');
        $this->assertSame('Downloading 43%', $this->getJson("/downloads/grabs/{$grab->id}")->json('grab.status_line'));

        unset($this->nzbQueue[101]);
        $this->nzbHistory[101] = ['NZBID' => 101, 'Name' => 'Some.Audiobook', 'Status' => 'SUCCESS/ALL', 'DestDir' => '/downloads/Audiobooks/Some.Audiobook', 'FinalDir' => ''];
        app(DownloadPoller::class)->poll();
        $grab->refresh();
        $this->assertSame(['completed', 100, 'Some.Audiobook'], [$grab->status, $grab->progress, $grab->completed_path]);
        $this->assertNotNull($grab->completed_at);
    }

    public function test_a_failed_download_is_recorded_and_blocklisted(): void
    {
        $grab = $this->grab([]);
        $this->nzbHistory[101] = ['NZBID' => 101, 'Name' => 'x', 'Status' => 'FAILURE/PAR', 'DestDir' => '/downloads/Novarr-Books/x'];

        $counts = app(DownloadPoller::class)->poll();

        $this->assertSame(1, $counts['failed']);
        $grab->refresh();
        $this->assertSame('failed', $grab->status);
        $this->assertSame('NZBGet could not finish the download (FAILURE/PAR).', $grab->error);
        $this->assertSame('Failed: NZBGet could not finish the download (FAILURE/PAR).', $grab->present()['status_line']);
        $block = DownloadBlock::sole();
        $this->assertSame([$grab->title, 'NZBgeek', 'g-1'], [$block->title, $block->indexer, $block->guid]);
        $this->assertSame(['failed', 'blocklisted'], DownloadEvent::orderBy('id')->pluck('event')->all());
    }

    public function test_a_torrent_with_a_local_error_fails_and_a_stalled_download_fails(): void
    {
        $request = $this->wantedRequest();
        $wanted = app(WantedList::class)->addRequest($request);
        $due = now()->addDays(3)->startOfSecond();
        $wanted->forceFill(['next_search_at' => $due])->save();
        $torrent = $this->grab(['protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0', 'novel_request_id' => $request->id]);
        $this->torrents['abc0'] = ['hashString' => 'abc0', 'name' => 'x', 'percentDone' => 0.4, 'leftUntilDone' => 5, 'status' => 4, 'error' => 3, 'errorString' => 'No space left on device'];
        $stalled = $this->grab(['client_ref' => '102', 'title' => 'Stalled', 'guid' => 'g-2', 'progress' => 10, 'progress_at' => now()->subHours(7)]);
        $this->nzbQueue[102] = ['NZBID' => 102, 'NZBName' => 'Stalled', 'Status' => 'DOWNLOADING', 'FileSizeMB' => 100, 'RemainingSizeMB' => 90];

        $counts = app(DownloadPoller::class)->poll();

        $this->assertSame([], $counts['problems']);
        $this->assertSame('failed', $torrent->fresh()->status);
        $this->assertSame('Transmission: No space left on device', $torrent->fresh()->error);
        $this->assertEquals($due, $wanted->fresh()->next_search_at, "the client's disk, not the release: not searched again");
        $this->assertSame(['Stalled'], DownloadBlock::pluck('title')->all(), 'only the stalled release is blocklisted');
        $this->assertSame('failed', $stalled->fresh()->status);
        $this->assertSame('No progress for 6 hours (stuck at 10%).', $stalled->fresh()->error);
    }

    public function test_time_queued_or_paused_does_not_count_as_a_stall(): void
    {
        $queued = $this->grab(['progress_at' => now()->subHours(20)]);
        $paused = $this->grab(['client_ref' => '102', 'guid' => 'g-2', 'status' => 'downloading', 'progress' => 40, 'progress_at' => now()->subHours(20)]);
        $waiting = $this->grab(['protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0', 'guid' => 'g-3', 'progress_at' => now()->subHours(20)]);
        $this->nzbQueue[101] = ['NZBID' => 101, 'NZBName' => 'x', 'Status' => 'QUEUED', 'FileSizeMB' => 100, 'RemainingSizeMB' => 100];
        $this->nzbQueue[102] = ['NZBID' => 102, 'NZBName' => 'y', 'Status' => 'PAUSED', 'FileSizeMB' => 100, 'RemainingSizeMB' => 60];
        $this->torrents['abc0'] = ['hashString' => 'abc0', 'name' => 'z', 'percentDone' => 0, 'leftUntilDone' => 5, 'status' => 3, 'error' => 0];

        $this->assertSame(0, app(DownloadPoller::class)->poll()['failed']);
        $this->assertSame(['queued', 'downloading', 'queued'], [$queued->fresh()->status, $paused->fresh()->status, $waiting->fresh()->status]);

        // They start: the six hours are counted from here.
        $this->nzbQueue[101]['Status'] = $this->nzbQueue[102]['Status'] = 'DOWNLOADING';
        $this->torrents['abc0']['status'] = 4;
        $this->travel(5)->hours();
        $this->assertSame(0, app(DownloadPoller::class)->poll()['failed']);
        $this->travel(2)->hours();
        $this->assertSame(3, app(DownloadPoller::class)->poll()['failed']);
        $this->assertSame('No progress for 6 hours (stuck at 40%).', $paused->fresh()->error);
    }

    public function test_a_grab_the_client_does_not_list_is_failed_on_the_third_poll_only(): void
    {
        $grab = $this->grab(['status' => 'downloading', 'progress' => 10]);
        $this->travel(1)->hours();

        $this->assertSame([0, 0], [app(DownloadPoller::class)->poll()['failed'], app(DownloadPoller::class)->poll()['failed']]);
        $this->assertSame(['downloading', 2], [$grab->fresh()->status, (int) $grab->fresh()->missing_polls]);
        $this->assertSame(0, DownloadBlock::count());

        $this->assertSame(1, app(DownloadPoller::class)->poll()['failed']);
        $this->assertSame('NZBGet no longer has this download (removed from it?).', $grab->fresh()->error);
    }

    public function test_a_grab_that_shows_up_again_starts_the_count_over(): void
    {
        $grab = $this->grab(['status' => 'downloading', 'progress' => 10]);
        $this->travel(1)->hours();
        app(DownloadPoller::class)->poll();
        app(DownloadPoller::class)->poll();

        $this->nzbQueue[101] = ['NZBID' => 101, 'NZBName' => 'x', 'Status' => 'DOWNLOADING', 'FileSizeMB' => 100, 'RemainingSizeMB' => 80];
        app(DownloadPoller::class)->poll();
        $this->assertNull($grab->fresh()->missing_polls);

        // Three quick polls ("Check now") within ten minutes of being listed are not enough.
        $this->nzbQueue = [];
        foreach ([1, 2, 3] as $poll) {
            $this->assertSame(0, app(DownloadPoller::class)->poll()['failed'], "poll {$poll}");
        }
        $this->travel(11)->minutes();
        $this->assertSame(1, app(DownloadPoller::class)->poll()['failed']);
    }

    public function test_a_poll_the_client_cannot_answer_is_not_a_missing_one(): void
    {
        $grab = $this->grab(['protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0', 'status' => 'downloading']);
        $this->travel(1)->hours();
        $this->transmissionDown = true;
        foreach ([1, 2, 3, 4] as $_) {
            app(DownloadPoller::class)->poll();
        }
        $this->assertSame(['downloading', null], [$grab->fresh()->status, $grab->fresh()->missing_polls]);
    }

    // --- A finished ebook ---------------------------------------------------------------

    public function test_a_finished_ebook_is_attached_to_the_wanted_request_and_the_owner_is_emailed(): void
    {
        $request = $this->wantedRequest();
        $grab = $this->grab(['novel_request_id' => $request->id]);
        $dir = $this->finishedEpub('Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB');
        $this->nzbHistory[101] = ['NZBID' => 101, 'Name' => 'x', 'Status' => 'SUCCESS/UNPACK', 'DestDir' => '/downloads/Novarr-Books/Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB'];

        $counts = app(DownloadPoller::class)->poll();

        $this->assertSame(1, $counts['imported']);
        $request->refresh();
        $this->assertFalse($request->isWanted(), 'the request has its ePub now');
        $this->assertTrue($request->isPending(), 'the owner reviews it (auto-approve is off)');
        $this->assertSame('book.epub', $request->upload_meta['original_name'], 'the largest epub, not the sample');
        $grab->refresh();
        $this->assertSame(['imported', 'request', $request->id], [$grab->status, $grab->imported_type, $grab->imported_id]);
        $this->assertSame('Finished: waiting for your review', $grab->present()['status_line']);
        $this->assertStringEndsWith("/books/review/{$request->id}", $grab->present()['next_url']);
        Mail::assertSent(AdminAlertMail::class, fn($m) => $m->hasTo('owner@example.test')
            && str_contains($m->body, 'Your download of “The Quiet Orchard” finished') && str_ends_with((string) $m->url, "/books/review/{$request->id}"));
        $this->assertDirectoryDoesNotExist($dir, 'a usenet download leaves the inbox');
    }

    /** A finished ebook's row says what its review decided, not "waiting" for ever. */
    public function test_a_reviewed_download_says_what_its_review_decided(): void
    {
        $finish = function (string $guid, int $nzb): array {
            $request = $this->wantedRequest();
            $grab = $this->grab(['novel_request_id' => $request->id, 'guid' => $guid, 'client_ref' => (string) $nzb]);
            $this->finishedEpub('Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB');
            $this->nzbHistory[$nzb] = ['NZBID' => $nzb, 'Name' => 'x', 'Status' => 'SUCCESS/UNPACK', 'DestDir' => '/downloads/Novarr-Books/Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB'];
            app(DownloadPoller::class)->poll();
            $this->assertSame('Finished: waiting for your review', $grab->fresh()->present()['status_line'], 'still waiting');

            return [$request->fresh(), $grab];
        };
        $queue = fn () => $this->get(route('downloads.index', ['tab' => 'queue']))->assertOk();

        // Declined on its review page.
        [$request, $grab] = $finish('g-declined', 101);
        $queue()->assertSee('Finished: waiting for your review');
        $this->post(route('books.review.decline', $request->id), ['reason' => 'Wrong edition.'])->assertRedirect();
        $this->assertSame('Declined: not added to the library', $grab->fresh()->present()['status_line']);
        $queue()->assertSee('Declined: not added to the library')->assertDontSee('Finished: waiting for your review');
        $request->forceDelete();

        // Added to the library on its review page.
        [$request, $grab] = $finish('g-approved', 102);
        $this->post(route('books.review.approve', $request->id), ['match' => 'file', 'title' => 'The Quiet Orchard', 'author' => 'Ada Wren', 'cover' => 'none'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame('Imported: in the library', $grab->fresh()->present()['status_line']);
        $queue()->assertSee('Imported: in the library')->assertDontSee('Finished: waiting for your review');
    }

    public function test_a_finished_torrent_ebook_is_copied_and_left_seeding(): void
    {
        $grab = $this->grab(['protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0', 'completed_path' => 'Orchard']);
        $this->torrents['abc0'] = ['hashString' => 'abc0', 'name' => 'Orchard', 'percentDone' => 1, 'leftUntilDone' => 0, 'status' => 6, 'error' => 0];
        $dir = $this->finishedEpub('Orchard');

        app(DownloadPoller::class)->poll();
        app(DownloadPoller::class)->poll();

        $this->assertSame('imported', $grab->fresh()->status);
        $this->assertFileExists($dir . '/book.epub', 'the torrent keeps its files: it keeps seeding');
        $this->assertSame(1, NovelRequest::whereNotNull('upload_path')->count(), 'not taken twice');
        $upload = NovelRequest::whereNotNull('upload_path')->sole();
        $this->assertSame($this->owner()->id, $upload->user_id, 'a standalone search lands in the review queue as the owner');
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), 'transmission') && in_array($r['method'] ?? null, ['torrent-remove'], true));
    }

    public function test_a_download_without_an_epub_fails_with_what_it_holds(): void
    {
        $grab = $this->grab(['status' => 'completed', 'completed_path' => 'Only.Pdf', 'completed_at' => now()]);
        File::ensureDirectoryExists($this->tmp . '/books-inbox/Only.Pdf');
        file_put_contents($this->tmp . '/books-inbox/Only.Pdf/book.pdf', '%PDF');

        app(DownloadPoller::class)->poll();

        $this->assertSame('There is no ePub in this download (it has book.pdf).', $grab->fresh()->error);
    }

    public function test_a_clear_match_is_added_to_the_library_at_once_and_the_reader_told(): void
    {
        config(['novarr.downloads.auto_approve' => true]);
        $request = $this->wantedRequest();
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $this->finishedEpub('Orchard');

        app(DownloadPoller::class)->poll();

        $novel = Novel::where('medium', Novel::MEDIUM_BOOK)->sole();
        $this->assertSame('The Quiet Orchard', $novel->name);
        $this->assertSame('The catalogue description.', $novel->description, "the request's catalogue details");
        $request->refresh();
        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->status);
        $this->assertSame($novel->id, $request->novel_id);
        Mail::assertSent(RequestAvailable::class, fn($m) => $m->hasTo('sam@example.test'));
        Mail::assertSent(AdminAlertMail::class, fn($m) => str_starts_with($m->body, 'Added automatically: “The Quiet Orchard”'));
        Mail::assertSent(AdminAlertMail::class, fn($m) => $m->details['title'] === 'The Quiet Orchard' && $m->details['button'] === 'Open the book'
            && $m->details['tone'] === 'success' && str_contains($m->render(), 'Open the book'));
        $this->assertSame(['imported', 'book', $novel->id], [$grab->fresh()->status, $grab->fresh()->imported_type, $grab->fresh()->imported_id]);
        $this->assertTrue(DownloadEvent::where('event', DownloadEvent::AUTO_APPROVED)->exists());
    }

    /** Two clear matches, the first of which breaks while it is added: the second is still added. */
    public function test_a_book_that_breaks_while_it_is_added_waits_in_review_and_the_next_one_is_added(): void
    {
        config(['novarr.downloads.auto_approve' => true]);
        Log::spy();
        $first = $this->wantedRequest();
        $broken = $this->grab(['novel_request_id' => $first->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $this->finishedEpub('Orchard');
        $second = $this->wantedRequest('The Loud Meadow', 'Bo Lark');
        $fine = $this->grab(['novel_request_id' => $second->id, 'guid' => 'g-2', 'client_ref' => '102', 'title' => 'Bo.Lark-The.Loud.Meadow', 'status' => 'completed', 'completed_path' => 'Meadow', 'completed_at' => now()]);
        $this->finishedEpub('Meadow', ['title' => 'The Loud Meadow', 'author' => 'Bo Lark']);
        // As a lock that is not given in time, or a database error, does.
        Novel::creating(fn(Novel $n) => $n->name === 'The Quiet Orchard' ? throw new \RuntimeException('the library is locked') : null);

        $counts = app(DownloadPoller::class)->poll();
        app(DownloadPoller::class)->poll();

        $this->assertSame([2, 0], [$counts['imported'], $counts['failed']]);
        $this->assertNotNull(Cache::get(DownloadPoller::LAST_POLL_KEY));
        $this->assertSame('The Loud Meadow', Novel::where('medium', Novel::MEDIUM_BOOK)->sole()->name);
        $this->assertSame('approved', $second->fresh()->status);
        $this->assertSame('book', $fine->fresh()->imported_type);
        // The broken one is in review, its file safe, and the owner told once why.
        $this->assertTrue($first->fresh()->isPending());
        $this->assertFileExists(\App\Books\BookUploads::pendingPath($first->fresh()));
        $this->assertSame(['imported', 'request'], [$broken->fresh()->status, $broken->fresh()->imported_type]);
        $told = Mail::sent(AdminAlertMail::class, fn($m) => str_contains($m->body, 'The Quiet Orchard'));
        $this->assertCount(1, $told);
        $this->assertStringContainsString('an error stopped it being added automatically (the library is locked)', $told->first()->body);
        $this->assertStringEndsWith("/books/review/{$first->id}", (string) $told->first()->url);
        Log::shouldHaveReceived('error')->withArgs(fn($message) => str_contains($message, 'the library is locked'))->once();
    }

    public function test_a_book_added_before_a_later_step_broke_is_not_sent_to_review(): void
    {
        config(['novarr.downloads.auto_approve' => true]);
        $request = $this->wantedRequest();
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $this->finishedEpub('Orchard');
        $broke = false;
        DownloadGrab::saving(function (DownloadGrab $g) use (&$broke) {
            if ($g->imported_type === DownloadGrab::IMPORTED_BOOK && !$broke) {
                $broke = true;
                throw new \RuntimeException('database is locked');
            }
        });

        app(DownloadPoller::class)->poll();

        $this->assertTrue($broke);

        $novel = Novel::where('medium', Novel::MEDIUM_BOOK)->sole();
        $this->assertSame(['imported', 'book', $novel->id], [$grab->fresh()->status, $grab->fresh()->imported_type, $grab->fresh()->imported_id]);
        $this->assertSame(['Added with a problem'], Mail::sent(AdminAlertMail::class)->map(fn($m) => $m->details['heading'])->values()->all());
    }

    /** Anything else that throws: that grab fails (its release not blamed), the owner is told once, the rest go on. */
    public function test_one_download_that_throws_does_not_stop_the_poll(): void
    {
        $bad = $this->grab(['status' => 'completed', 'completed_path' => 'Broken', 'completed_at' => now(), 'title' => 'Broken One']);
        File::ensureDirectoryExists($this->tmp . '/books-inbox/Broken');
        $good = $this->grab(['status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now(), 'guid' => 'g-2', 'client_ref' => '102']);
        $this->finishedEpub('Orchard');
        $this->app->bind(PackedEpub::class, fn() => new class(app(ArchiveTool::class)) extends PackedEpub {
            public function find(string $path, ?NovelRequest $wanted = null): ?array
            {
                throw new \RuntimeException('no entropy');
            }
        });

        $counts = app(DownloadPoller::class)->poll();
        app(DownloadPoller::class)->poll();

        $this->assertSame([1, 1], [$counts['imported'], $counts['failed']]);
        $this->assertStringContainsString('no entropy', $counts['problems'][0]);
        $this->assertSame('imported', $good->fresh()->status);
        $this->assertSame('failed', $bad->fresh()->status);
        $this->assertSame(0, DownloadBlock::count());
        $this->assertDirectoryExists($this->tmp . '/books-inbox/Broken');
        $this->assertCount(1, Mail::sent(AdminAlertMail::class, fn($m) => str_contains($m->body, 'Broken One')));
    }

    public function test_an_automatically_added_book_keeps_the_series_its_request_knew(): void
    {
        $request = $this->wantedRequest();
        $request->forceFill(['candidates' => [['source' => 'book-link', 'source_name' => 'Goodreads', 'url' => 'https://www.goodreads.com/book/show/1', 'title' => 'The Quiet Orchard', 'series' => 'Orchard Cycle', 'series_index' => 1.0]]])->save();

        $details = \App\Downloads\BookDownloads::details($request->fresh());
        $this->assertSame('Orchard Cycle', $details['series']);
        $this->assertSame(1.0, (float) $details['series_index']);
    }

    public function test_a_mismatched_epub_waits_in_review(): void
    {
        config(['novarr.downloads.auto_approve' => true]);
        $request = $this->wantedRequest('The Quiet Orchard', 'Bo Lark');
        $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $this->finishedEpub('Orchard');

        app(DownloadPoller::class)->poll();

        $this->assertSame(0, Novel::where('medium', Novel::MEDIUM_BOOK)->count());
        $this->assertTrue($request->fresh()->isPending());
        $this->assertNotNull($request->fresh()->upload_path);
        Mail::assertSent(AdminAlertMail::class, fn($m) => str_contains($m->body, "check it's the right book"));
        Mail::assertSent(AdminAlertMail::class, fn($m) => $m->details['button'] === 'Review and match' && $m->details['tone'] === 'warning');
    }

    public function test_a_book_already_in_the_library_closes_the_request_as_it(): void
    {
        $existing = app(BookLibrary::class)->import(EpubBuilder::epub3(), 'orchard.epub', false, false)['novel'];
        $request = $this->wantedRequest();
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $this->finishedEpub('Orchard');

        app(DownloadPoller::class)->poll();

        $request->refresh();
        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->status);
        $this->assertSame($existing->id, $request->novel_id);
        $this->assertSame(['book', $existing->id], [$grab->fresh()->imported_type, $grab->fresh()->imported_id]);
        $this->assertSame(1, Novel::where('medium', Novel::MEDIUM_BOOK)->count());
    }

    /**
     * A post named after one book can hold another the library has ("Ready
     * Player Two" holding Ready Player One): the request is not closed as it.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['The Loud Orchard', 'orchard.epub'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['The Quiet Orchard and Empire', 'orchard.epub'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['The Loud Orchard', null])]
    public function test_a_file_that_is_another_library_book_waits_in_review(string $wanted, ?string $sameFile): void
    {
        config(['novarr.downloads.auto_approve' => true]);
        // The very file, or only a book of the title the file gives itself.
        $other = $sameFile !== null
            ? app(BookLibrary::class)->import(EpubBuilder::epub3(), $sameFile, false, false)['novel']
            : $this->book('The Quiet Orchard', 'Ada Wren');
        $request = $this->wantedRequest($wanted);
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $this->finishedEpub('Orchard');

        app(DownloadPoller::class)->poll();

        $request->refresh();
        $this->assertTrue($request->isPending(), 'not closed as the other book, nor approved by itself');
        $this->assertNull($request->novel_id);
        $this->assertNotNull($request->upload_path);
        $this->assertSame(1, Novel::where('medium', Novel::MEDIUM_BOOK)->count());
        $this->assertSame(['imported', 'request', $request->id], [$grab->fresh()->status, $grab->fresh()->imported_type, $grab->fresh()->imported_id]);
        $this->assertStringContainsString("The file says it is \u{201C}{$other->name}\u{201D}", DownloadEvent::where('event', DownloadEvent::IMPORTED)->sole()->message);
        Mail::assertNotSent(RequestAvailable::class);
    }

    public function test_the_same_file_under_a_renamed_library_book_still_closes_the_request(): void
    {
        $existing = app(BookLibrary::class)->import(EpubBuilder::epub3(), 'orchard.epub', false, false)['novel'];
        $existing->forceFill(['name' => 'Orchard, Book One', 'alternative_titles' => null])->save();
        $request = $this->wantedRequest();
        $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $this->finishedEpub('Orchard');

        app(DownloadPoller::class)->poll();

        $this->assertSame($existing->id, $request->fresh()->novel_id);
        $this->assertNull($request->fresh()->upload_path);
    }

    // --- A download holding several books (App\Downloads\EpubChoice) ------------------------

    /** A series' ePubs in one download, by file name; the FIRST is made the largest. */
    private function seriesDownload(string $folder, array $books): void
    {
        $dir = $this->tmp . '/books-inbox/' . $folder;
        File::ensureDirectoryExists($dir);
        $padding = 20000;
        foreach ($books as $name => $epub) {
            // Random text: it must not compress away.
            copy(EpubBuilder::epub3($epub + ['isbn' => '', 'description' => bin2hex(random_bytes($padding))]), "{$dir}/{$name}");
            $padding = max(1, intdiv($padding, 4));
        }
    }

    private function seriesGrab(NovelRequest $request): DownloadGrab
    {
        config(['novarr.downloads.auto_approve' => true]);

        return $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Series', 'completed_at' => now()]);
    }

    public function test_the_requested_book_is_taken_from_a_download_of_its_whole_series(): void
    {
        // The largest is in the library already: it must not close the request.
        $other = $this->book('Oathbringer');
        $request = $this->wantedRequest('Rhythm of War', 'Brandon Sanderson');
        $grab = $this->seriesGrab($request);
        $this->seriesDownload('Series', [
            'Brandon Sanderson - [The Stormlight Archive 03] - Oathbringer.epub' => ['title' => 'Oathbringer', 'author' => 'Brandon Sanderson'],
            'Brandon Sanderson - [The Stormlight Archive 04] - Rhythm of War.epub' => ['title' => 'Rhythm of War', 'author' => 'Brandon Sanderson'],
            'Brandon Sanderson - [The Stormlight Archive 01] - The Way of Kings.epub' => ['title' => 'The Way of Kings', 'author' => 'Brandon Sanderson'],
        ]);

        $this->assertSame(DownloadGrab::STATUS_IMPORTED, app(BookDownloads::class)->import($grab));

        $request->refresh();
        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->status);
        $this->assertNotSame($other->id, $request->novel_id);
        $this->assertSame('Rhythm of War', Novel::find($request->novel_id)->name);
    }

    #[TestWith(['Wind and Truth', 'Stormlight Archive 05 - Wind and Truth', 'b.epub', 'a part of its own title'])]
    #[TestWith(['Wind and Truth', 'Wind and Truth: Book Five of the Stormlight Archive', 'b.epub', 'a title with a subtitle'])]
    #[TestWith(['Wind and Truth', 'unknown', 'Brandon_Sanderson - [Stormlight 05] - Wind_and_Truth.epub', 'its file name'])]
    public function test_a_book_of_several_is_known_by_its_title_or_file_name(string $wanted, string $title, string $file, string $by): void
    {
        $request = $this->wantedRequest($wanted, 'Brandon Sanderson');
        $this->seriesDownload('Series', [
            'a.epub' => ['title' => 'Oathbringer', 'author' => 'Brandon Sanderson'],
            $file => ['title' => $title, 'author' => 'Brandon Sanderson'],
        ]);

        $choice = BookDownloads::chooseEpub($this->tmp . '/books-inbox/Series', $request);

        $this->assertSame([$file, 2, false], [basename($choice->path), $choice->count, $choice->unsure], "known by {$by}");
    }

    public function test_the_exact_title_beats_a_book_that_only_starts_with_it_and_another_authors_is_never_taken(): void
    {
        $request = $this->wantedRequest('Dune', 'Frank Herbert');
        $this->seriesDownload('Series', [
            'x.epub' => ['title' => 'Dune', 'author' => 'Bo Lark'],
            'y.epub' => ['title' => 'Dune: Messiah', 'author' => 'Frank Herbert'],
            'z.epub' => ['title' => 'Dune', 'author' => 'Herbert, Frank'],
        ]);

        $this->assertSame('z.epub', basename(BookDownloads::chooseEpub($this->tmp . '/books-inbox/Series', $request)->path));
    }

    public function test_several_books_that_fit_equally_well_wait_for_the_owner(): void
    {
        $request = $this->wantedRequest('Mistborn', 'Brandon Sanderson');
        $grab = $this->seriesGrab($request);
        $this->seriesDownload('Series', [
            'a.epub' => ['title' => 'Mistborn: The Well of Ascension', 'author' => 'Brandon Sanderson'],
            'b.epub' => ['title' => 'Mistborn: The Final Empire', 'author' => 'Brandon Sanderson'],
        ]);

        app(BookDownloads::class)->import($grab);

        $this->assertTrue($request->fresh()->isPending(), 'a guess is never added by itself');
        $this->assertNotNull($request->fresh()->upload_path, 'the owner checks it');
        $this->assertSame(0, Novel::where('medium', Novel::MEDIUM_BOOK)->count());
    }

    public function test_a_guess_that_is_a_library_book_fails_the_download_and_leaves_the_request_open(): void
    {
        $this->book('Oathbringer');
        $request = $this->wantedRequest('Rhythm of War', 'Brandon Sanderson');
        $grab = $this->seriesGrab($request);
        $this->seriesDownload('Series', [
            'a.epub' => ['title' => 'Oathbringer', 'author' => 'Brandon Sanderson'],
            'b.epub' => ['title' => 'The Way of Kings', 'author' => 'Brandon Sanderson'],
        ]);

        $this->assertSame(DownloadGrab::STATUS_FAILED, app(BookDownloads::class)->import($grab));

        $this->assertStringContainsString('holds 2 books, and none is clearly “Rhythm of War”', $grab->fresh()->error);
        $this->assertTrue($request->fresh()->isPending());
        $this->assertNull($request->fresh()->novel_id);
    }

    public function test_the_requested_book_is_taken_from_a_zip_of_several(): void
    {
        $request = $this->wantedRequest('The Crown Tower', 'Michael J. Sullivan');
        $grab = $this->seriesGrab($request);
        $make = fn (string $title, int $padding) => file_get_contents(EpubBuilder::epub3(['title' => $title, 'author' => 'Michael J. Sullivan', 'isbn' => '', 'description' => bin2hex(random_bytes($padding))]));
        $this->packedDownload('Series', ['Riyria.zip' => ['Dulgath.epub' => $make('The Death of Dulgath', 20000), 'Crown.epub' => $make('The Crown Tower', 10)]]);

        app(BookDownloads::class)->import($grab);

        $this->assertSame('The Crown Tower', Novel::find($request->fresh()->novel_id)?->name);
        $this->assertNoWorkFolder();
    }

    // --- A packed ebook download (App\Downloads\PackedEpub) ----------------------------------

    /** A finished download in the books inbox holding these zips (name => [member => bytes]). */
    private function packedDownload(string $folder, array $zips): string
    {
        File::deleteDirectory(PackedEpub::root());
        $dir = $this->tmp . '/books-inbox/' . $folder;
        File::ensureDirectoryExists($dir);
        foreach ($zips as $name => $members) {
            $zip = new \ZipArchive();
            $zip->open("{$dir}/{$name}", \ZipArchive::CREATE);
            foreach ($members as $member => $bytes) {
                $zip->addFromString($member, $bytes);
            }
            $zip->close();
        }

        return $dir;
    }

    private function assertNoWorkFolder(): void
    {
        $this->assertSame([], glob(PackedEpub::root() . '/*') ?: [], 'the work folder is removed');
    }

    public function test_a_packed_download_is_unpacked_and_added_like_a_loose_one(): void
    {
        config(['novarr.downloads.auto_approve' => true]);
        $this->app->instance(ArchiveTool::class, $tool = new FakeArchiveTool());
        $tool->epub = EpubBuilder::epub3();
        $tool->epubName = 'aqo1.epub';
        $request = $this->wantedRequest();
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB', 'completed_at' => now()]);
        $rar = "Rar!\x1A\x07\x00volume";
        $dir = $this->packedDownload('Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB', [
            'aqoa.zip' => ['aqo.nfo' => 'nfo', 'aqo.r00' => $rar],
            'aqob.zip' => ['aqo.nfo' => 'nfo', 'aqo.rar' => $rar],
            'aqoc.zip' => ['aqo.nfo' => 'nfo', 'aqo.r01' => $rar],
        ]);

        $this->assertSame(DownloadGrab::STATUS_IMPORTED, app(BookDownloads::class)->import($grab));

        $novel = Novel::where('medium', Novel::MEDIUM_BOOK)->sole();
        $this->assertSame('The Quiet Orchard', $novel->name);
        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->fresh()->status, 'a clear match is approved at once, as a loose one is');
        $this->assertSame(['imported', 'book', $novel->id], [$grab->fresh()->status, $grab->fresh()->imported_type, $grab->fresh()->imported_id]);
        $this->assertCount(1, $tool->calls);
        $this->assertSame('Unpacked “aqo1.epub” from 3 zip files, then a RAR archive (aqo.rar).',
            DownloadEvent::where('event', DownloadEvent::UNPACKED)->where('grab_id', $grab->id)->sole()->message);
        $this->assertSame('Unpacked', DownloadEvent::where('event', DownloadEvent::UNPACKED)->sole()->label());
        $this->assertTrue(DownloadEvent::where('event', DownloadEvent::AUTO_APPROVED)->exists());
        $this->assertNoWorkFolder();
        $this->assertDirectoryDoesNotExist($dir, 'a usenet download leaves the inbox');

        // The History shows the release as imported, with the unpacked line in its timeline.
        $this->get(route('downloads.index', ['tab' => 'history']))->assertOk()
            ->assertSee('Unpacked “aqo1.epub” from 3 zip files, then a RAR archive (aqo.rar).')
            ->assertSee('data-event="unpacked"', false);
        $this->assertSame(DownloadHistory::IMPORTED, app(DownloadHistory::class)->page([])->items()[0]->state);
    }

    public function test_a_packed_epub_waits_in_review_under_the_grabs_title(): void
    {
        $request = $this->wantedRequest('The Quiet Orchard', 'Bo Lark');
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard.Zipped', 'completed_at' => now()]);
        $this->packedDownload('Orchard.Zipped', ['qo.zip' => ['qo1.epub' => file_get_contents(EpubBuilder::epub3()), 'qo.nfo' => 'nfo']]);

        app(BookDownloads::class)->import($grab);

        $request->refresh();
        $this->assertTrue($request->isPending());
        $this->assertSame('Ada.Wren-The.Quiet.Orchard.RETAIL.EPUB.epub', $request->upload_meta['original_name'], "the grab's title, not the scene name");
        $this->assertSame('Unpacked “qo1.epub” from qo.zip.', DownloadEvent::where('event', DownloadEvent::UNPACKED)->sole()->message);
        $this->assertNoWorkFolder();
    }

    public function test_a_packed_download_that_cannot_be_unpacked_fails_with_why(): void
    {
        $grab = $this->grab(['status' => 'completed', 'completed_path' => 'Only.Text', 'completed_at' => now()]);
        $dir = $this->packedDownload('Only.Text', ['t.zip' => ['readme.txt' => 'hello']]);

        $this->assertSame(DownloadGrab::STATUS_FAILED, app(BookDownloads::class)->import($grab));

        $this->assertSame('The archives in this download hold no ePub (they have readme.txt).', $grab->fresh()->error);
        $this->assertFalse(DownloadEvent::where('event', DownloadEvent::UNPACKED)->exists());
        $this->assertFileExists($dir . '/t.zip', 'the files stay');
        $this->assertNoWorkFolder();
    }

    /** A packed ebook grab for a wanted request whose next search is days away: [grab, wanted row]. */
    private function packedWanted(): array
    {
        $request = $this->wantedRequest();
        $wanted = app(WantedList::class)->addRequest($request);
        $wanted->forceFill(['next_search_at' => now()->addDays(3)])->save();
        $this->packedDownload('Orchard', ['o.zip' => ['o.rar' => "Rar!\x1A\x07\x00volume"]]);

        return [$this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]), $wanted];
    }

    #[TestWith(['folder', 'could not make a working folder'])]
    #[TestWith(['tool', 'neither unar nor 7z is on the server'])]
    #[TestWith(['full', 'could not write the unpacked files'])]
    public function test_a_packed_ebook_novarr_cannot_unpack_does_not_blame_its_release(string $fault, string $reason): void
    {
        $this->app->instance(ArchiveTool::class, $tool = new FakeArchiveTool());
        $tool->available = $fault !== 'tool';
        $tool->failure = $fault === 'full' ? "Extracting o.epub\nwrite error: No space left on device" : null;
        [$grab, $wanted] = $this->packedWanted();
        if ($fault === 'folder') {
            // A file where the work folders go: none can be made.
            File::ensureDirectoryExists(dirname(PackedEpub::root()));
            file_put_contents(PackedEpub::root(), 'x');
        }

        try {
            $this->assertSame(DownloadGrab::STATUS_FAILED, app(BookDownloads::class)->import($grab));
        } finally {
            is_file(PackedEpub::root()) && unlink(PackedEpub::root());
        }

        $this->assertSame(0, DownloadBlock::count());
        $this->assertTrue($wanted->fresh()->next_search_at->gt(now()->addDays(2)), 'not searched again');
        $this->assertStringContainsString($reason, $grab->fresh()->error);
        $this->assertNoWorkFolder();
    }

    public function test_a_packed_ebook_with_a_bad_archive_is_blocklisted_and_searched_again(): void
    {
        $this->app->instance(ArchiveTool::class, $tool = new FakeArchiveTool());
        $tool->failure = 'o.rar: Corrupt header';
        [$grab, $wanted] = $this->packedWanted();

        $this->assertSame(DownloadGrab::STATUS_FAILED, app(BookDownloads::class)->import($grab));

        $this->assertStringContainsString('Corrupt header', $grab->fresh()->error);
        $this->assertSame($grab->title, DownloadBlock::sole()->title);
        $this->assertTrue($wanted->fresh()->next_search_at->lte(now()), 'searched again');
    }

    public function test_an_unreadable_packed_epub_fails_and_its_work_folder_goes(): void
    {
        $grab = $this->grab(['status' => 'completed', 'completed_path' => 'Broken', 'completed_at' => now()]);
        $this->packedDownload('Broken', ['b.zip' => ['b.epub' => file_get_contents(EpubBuilder::notAnEpub())]]);

        $this->assertSame(DownloadGrab::STATUS_FAILED, app(BookDownloads::class)->import($grab));

        $this->assertStringStartsWith('The ePub could not be read', (string) $grab->fresh()->error);
        $this->assertNoWorkFolder();
    }

    public function test_a_packed_book_already_in_the_library_closes_the_request_and_its_work_folder_goes(): void
    {
        $existing = app(BookLibrary::class)->import(EpubBuilder::epub3(), 'orchard.epub', false, false)['novel'];
        $request = $this->wantedRequest();
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $this->packedDownload('Orchard', ['o.zip' => ['o.epub' => file_get_contents(EpubBuilder::epub3())]]);

        app(BookDownloads::class)->import($grab);

        $this->assertSame($existing->id, $request->fresh()->novel_id);
        $this->assertNoWorkFolder();
    }

    public function test_a_loose_epub_never_asks_for_a_packed_one(): void
    {
        $this->app->instance(PackedEpub::class, new class(new FakeArchiveTool()) extends PackedEpub {
            public function find(string $path, ?NovelRequest $wanted = null): ?array
            {
                throw new \LogicException('PackedEpub was asked');
            }
        });
        $grab = $this->grab(['status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $dir = $this->finishedEpub('Orchard');
        $this->packedDownload('Orchard', ['o.zip' => ['other.epub' => 'x']]);

        $this->assertSame(DownloadGrab::STATUS_IMPORTED, app(BookDownloads::class)->import($grab));
        $this->assertDirectoryDoesNotExist($dir);
    }

    // --- A finished audiobook --------------------------------------------------------------

    public function test_a_grabbed_torrent_audiobook_is_copied_and_linked_to_its_book(): void
    {
        $book = $this->book('The Final Empire');
        // Tags that would never match the book by themselves.
        $file = AudiobookLibrary::inbox() . '/Mistborn.1.m4b';
        file_put_contents($file, FakeAudioProbe::audioFile(600000, ['title' => 'TFE Unabr', 'artist' => 'Someone']));
        $grab = $this->grab(['kind' => 'audiobook', 'protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0', 'novel_id' => $book->id, 'completed_path' => 'Mistborn.1.m4b']);
        app(WantedList::class)->monitorAudiobook($book);
        $this->assertNotNull(WantedList::audiobookFor($book->id));

        // Still downloading: the scan leaves it alone whatever its sizes say.
        $this->assertSame(0, app(AudiobookInbox::class)->scan()['imported']);
        $this->assertSame('downloading', app(AudiobookInbox::class)->status()['pending'][0]['state']);

        $grab->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
        $this->assertSame(1, app(AudiobookInbox::class)->scan()['imported']);

        $audiobook = Audiobook::sole();
        $this->assertSame($book->id, $audiobook->novel_id, 'the expected book for this inbox entry');
        $this->assertSame(Audiobook::STATUS_READY, $audiobook->status);
        $this->assertFileExists($file, 'copied, not moved: the torrent keeps seeding');
        $this->assertFileExists(AudiobookLibrary::root() . "/{$audiobook->id}/part-001.m4b");
        $this->assertSame(['imported', 'audiobook', $audiobook->id], [$grab->fresh()->status, $grab->fresh()->imported_type, $grab->fresh()->imported_id]);
        $this->assertNull(WantedList::audiobookFor($book->id), 'a book that gets its audiobook is no longer wanted');

        // The next scans skip it (not "already in the library" → _failed, which would break the seeding).
        $counts = app(AudiobookInbox::class)->scan();
        $this->assertSame([0, 0], [$counts['imported'], $counts['failed']]);
        $this->assertFileExists($file);
        $this->assertSame('seeding', app(AudiobookInbox::class)->status()['pending'][0]['state']);
    }

    public function test_a_grab_whose_files_are_another_library_book_is_linked_to_that_book(): void
    {
        $wanted = $this->book('A Court of Thorns and Roses', 'Sarah J. Maas');
        $actual = $this->book('A Court of Splintered Harmony', 'Sarah J. Maas');
        $file = AudiobookLibrary::inbox() . '/06 - A Court of Splintered Harmony.m4b';
        file_put_contents($file, FakeAudioProbe::audioFile(600000, ['title' => 'A Court of Splintered Harmony', 'album' => 'A Court of Splintered Harmony', 'artist' => 'Sarah J. Maas']));
        $this->grab(['kind' => 'audiobook', 'protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0', 'novel_id' => $wanted->id,
            'completed_path' => '06 - A Court of Splintered Harmony.m4b', 'status' => 'completed', 'completed_at' => now()]);

        $this->assertSame(1, app(AudiobookInbox::class)->scan()['imported']);
        $this->assertSame($actual->id, Audiobook::sole()->novel_id);
    }

    public function test_a_release_naming_another_book_of_the_series_is_never_taken_by_itself(): void
    {
        $wanted = ['kind' => 'audiobook', 'title' => 'A Court of Thorns and Roses', 'author' => 'Sarah J. Maas', 'series_index' => 1.0];
        $other = \App\Downloads\ReleaseRanking::score(['title' => 'Sarah J Maas (Narrated by Elizabeth Evans) - A Court of Splintered Harmony - A Court of Thorns and Roses Book 6 [m4b]', 'size' => 700 * 1048576, 'protocol' => 'torrent', 'seeders' => 18], $wanted);
        $right = \App\Downloads\ReleaseRanking::score(['title' => 'Sarah J. Maas - A Court of Thorns and Roses (Book 1) [m4b]', 'size' => 700 * 1048576, 'protocol' => 'torrent', 'seeders' => 18], $wanted);

        $this->assertContains('says book 6 (this is book 1)', $other['warnings']);
        $this->assertSame([], $right['warnings']);
        $this->assertGreaterThan($other['score'], $right['score']);
        $this->assertSame([6.0], \App\Downloads\ReleaseRanking::bookNumbers('ACOTAR Book Six'));
        $this->assertSame([], \App\Downloads\ReleaseRanking::bookNumbers('Dune 1965 Retail 1080p'));
    }

    public function test_a_reader_asks_for_an_audiobook_from_the_app(): void
    {
        $book = $this->book('The Final Empire');
        $reader = $this->makeReader('kim', 'Kim');

        $this->asToken($this->tokenFor($reader))->postJson("/api/v1/novels/{$book->id}/audiobook/ask")
            ->assertOk()->assertJsonPath('asked', true);
        $this->assertNotNull(WantedList::audiobookFor($book->id));
        $this->asToken($this->tokenFor($reader))->postJson('/api/v1/novels/999999/audiobook/ask')->assertNotFound();
    }

    public function test_the_tidy_up_never_touches_what_a_torrent_uses(): void
    {
        $inbox = AudiobookLibrary::inbox();
        $books = \App\Downloads\Downloads::booksInbox();
        @mkdir($books, 0777, true);
        $make = function (string $dir, string $name) { @mkdir("{$dir}/{$name}", 0777, true); file_put_contents("{$dir}/{$name}/a.m4b", 'x'); };

        // Imported torrent, still in Transmission (any state): kept.
        $make($inbox, 'Seeding Book');
        $this->grab(['kind' => 'audiobook', 'protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0', 'status' => 'imported', 'completed_path' => 'Seeding Book']);
        $this->torrents['abc0'] = ['hashString' => 'abc0', 'name' => 'Seeding Book', 'downloadDir' => '/downloads/Audiobooks', 'status' => 0];
        // A torrent the owner added by hand (no grab), same folder: kept.
        $make($inbox, 'Hand Added');
        $this->torrents['zzz'] = ['hashString' => 'zzz', 'name' => 'Hand Added', 'downloadDir' => '/downloads/Audiobooks', 'status' => 6];
        // Imported torrent the owner removed from Transmission: goes.
        $make($inbox, 'Retired Book');
        $this->grab(['kind' => 'audiobook', 'protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'old1', 'status' => 'imported', 'completed_path' => 'Retired Book']);
        // A usenet ebook left behind after import: goes.
        $make($books, 'Usenet Leftover');
        $this->grab(['kind' => 'ebook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '7', 'status' => 'imported', 'completed_path' => 'Usenet Leftover']);
        // Still downloading, and a file the owner dropped in: kept.
        $make($inbox, 'In Progress');
        $this->grab(['kind' => 'audiobook', 'protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'new1', 'status' => 'downloading', 'completed_path' => 'In Progress']);
        $make($inbox, 'Owner Dropped');
        // _failed: old goes (with its reason), recent stays.
        @mkdir("{$inbox}/_failed", 0777, true);
        file_put_contents("{$inbox}/_failed/Old.mp3", 'x');
        file_put_contents("{$inbox}/_failed/Old.mp3.reason.txt", 'bad');
        touch("{$inbox}/_failed/Old.mp3", now()->subDays(40)->getTimestamp());
        file_put_contents("{$inbox}/_failed/New.mp3", 'x');

        // Dry run deletes nothing.
        $this->artisan('downloads:tidy --dry-run')->assertSuccessful();
        $this->assertDirectoryExists("{$inbox}/Retired Book");

        $this->artisan('downloads:tidy')->expectsOutputToContain('3 deleted')->assertSuccessful();
        foreach (['Seeding Book', 'Hand Added', 'In Progress', 'Owner Dropped'] as $kept) {
            $this->assertDirectoryExists("{$inbox}/{$kept}", "{$kept} must be kept");
        }
        $this->assertDirectoryDoesNotExist("{$inbox}/Retired Book");
        $this->assertDirectoryDoesNotExist("{$books}/Usenet Leftover");
        $this->assertFileDoesNotExist("{$inbox}/_failed/Old.mp3");
        $this->assertFileDoesNotExist("{$inbox}/_failed/Old.mp3.reason.txt");
        $this->assertFileExists("{$inbox}/_failed/New.mp3");
        // A tidied download is logged under its grab (History shows it in that release's timeline).
        $retired = DownloadGrab::where('completed_path', 'Retired Book')->sole();
        $this->assertSame($retired->id, DownloadEvent::where('event', DownloadEvent::TIDIED)->where('title', 'Retired Book')->sole()->grab_id);
    }

    public function test_the_tidy_up_keeps_a_download_that_failed_on_novarrs_side_for_a_while(): void
    {
        $books = \App\Downloads\Downloads::booksInbox();
        $failed = function (string $name, string $error, bool $releaseAtFault, array $extra = []) use ($books): DownloadGrab {
            File::ensureDirectoryExists("{$books}/{$name}");
            file_put_contents("{$books}/{$name}/book.epub", 'x');

            return $this->grab($extra + ['title' => $name, 'guid' => $name, 'status' => 'completed', 'completed_path' => $name])->fail($error, $releaseAtFault);
        };
        $failed('Bad Release', 'The ePub could not be read.', true);
        $failed('Disk Full', 'No space left on device', false);
        // Another grab of a release that is blocklisted already: this failure was not the release's.
        $failed('Second Try', 'No space left on device', false, ['title' => 'Bad Release']);
        // Its release was at fault once; then an import by hand failed on a full disk.
        $failed('By Hand', 'There is no ePub in this download.', true)
            ->forceFill(['status' => 'completed', 'error' => null])->fail('No space left on device', false);
        // A torrent no longer in Transmission: the same rule.
        $failed('Torrent', 'No space left on device', false, ['protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'gone']);

        $this->artisan('downloads:tidy')->expectsOutputToContain('1 deleted')->assertSuccessful();
        $this->assertDirectoryDoesNotExist("{$books}/Bad Release");
        foreach (['Disk Full', 'Second Try', 'By Hand', 'Torrent'] as $kept) {
            $this->assertFileExists("{$books}/{$kept}/book.epub");
        }

        $this->travel(29)->days();
        $this->artisan('downloads:tidy')->expectsOutputToContain('0 deleted')->assertSuccessful();
        $this->travel(2)->days();
        $this->artisan('downloads:tidy')->expectsOutputToContain('4 deleted')->assertSuccessful();
        $this->assertDirectoryDoesNotExist("{$books}/Disk Full");
    }

    public function test_a_download_novarr_may_not_read_is_not_blamed_on_its_release_and_can_be_imported_again(): void
    {
        if (posix_getuid() === 0) {
            $this->markTestSkipped('root may read everything');
        }
        $grab = $this->grab(['status' => 'completed', 'completed_path' => 'Orchard', 'completed_at' => now()]);
        $dir = $this->finishedEpub('Orchard');
        chmod($dir . '/book.epub', 0000);

        try {
            app(DownloadPoller::class)->poll();
            $this->artisan('downloads:tidy')->assertSuccessful();
            $this->assertStringContainsString('may not read all of this download (book.epub)', $grab->fresh()->error);
            $this->assertSame(0, DownloadBlock::count());
        } finally {
            chmod($dir . '/book.epub', 0644);
        }

        $this->post(route('downloads.grabs.import', $grab->id))->assertSessionHas('success');
        $this->assertSame('imported', $grab->fresh()->status);
    }

    public function test_the_tidy_up_clears_old_files_put_into_the_books_inbox_by_hand(): void
    {
        $books = \App\Downloads\Downloads::booksInbox();
        $audio = AudiobookLibrary::inbox();
        @mkdir("{$books}/Old Folder/sub", 0777, true);
        file_put_contents("{$books}/Old Folder/sub/a.epub", 'x');
        file_put_contents("{$books}/Dropped.epub", 'x');
        file_put_contents("{$books}/._Dropped.epub", 'x');
        // Copied in today, but the file itself is from 2022.
        touch("{$books}/Dropped.epub", strtotime('2022-03-05'));
        file_put_contents("{$books}/Seeding.epub", 'x');
        $this->torrents['zzz'] = ['hashString' => 'zzz', 'name' => 'Seeding.epub', 'downloadDir' => '/downloads/Novarr-Books', 'status' => 6];
        file_put_contents("{$books}/Waiting.epub", 'x');
        $this->grab(['kind' => 'ebook', 'status' => 'completed', 'completed_path' => 'Waiting.epub']);
        file_put_contents("{$audio}/Owner Dropped.m4b", 'x');

        $this->travel(29)->days();
        $this->artisan('downloads:tidy')->expectsOutputToContain('0 deleted')->assertSuccessful();
        $this->assertFileExists("{$books}/Dropped.epub");

        $this->travel(2)->days();
        config(['novarr.books.inbox_keep_days' => 0]);
        $this->artisan('downloads:tidy')->expectsOutputToContain('0 deleted')->assertSuccessful();

        config(['novarr.books.inbox_keep_days' => 30]);
        $this->artisan('downloads:tidy --dry-run')->expectsOutputToContain('2 deleted')->assertSuccessful();
        $this->assertFileExists("{$books}/Dropped.epub");

        $this->artisan('downloads:tidy')->expectsOutputToContain('2 deleted')->assertSuccessful();
        foreach (['Dropped.epub', '._Dropped.epub', 'Old Folder'] as $gone) {
            $this->assertFileDoesNotExist("{$books}/{$gone}");
        }
        foreach (["{$books}/Seeding.epub", "{$books}/Waiting.epub", "{$audio}/Owner Dropped.m4b"] as $kept) {
            $this->assertFileExists($kept);
        }
        $this->assertSame(1, DownloadEvent::where('event', DownloadEvent::TIDIED)->where('title', 'Dropped.epub')->count());
    }

    public function test_the_tidy_up_deletes_nothing_when_transmission_cannot_be_asked(): void
    {
        $inbox = AudiobookLibrary::inbox();
        @mkdir("{$inbox}/Retired Book", 0777, true);
        $this->grab(['kind' => 'audiobook', 'protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'old1', 'status' => 'imported', 'completed_path' => 'Retired Book']);
        $this->transmissionDown = true;

        $this->artisan('downloads:tidy')->expectsOutputToContain('nothing was deleted')->assertSuccessful();
        $this->assertDirectoryExists("{$inbox}/Retired Book");
    }

    public function test_needs_you_and_seeding_tabs(): void
    {
        $book = $this->book('The Final Empire');
        \App\Audiobook::create(['title' => 'Mystery Tape', 'status' => \App\Audiobook::STATUS_UNMATCHED, 'match_note' => 'no book in the library has this title and author', 'dir' => 'x', 'fingerprint' => 'fp1', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now()]);
        $this->grab(['kind' => 'ebook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '9', 'status' => 'failed', 'error' => 'Wrong book']);
        $this->grab(['kind' => 'audiobook', 'protocol' => 'torrent', 'client' => 'transmission', 'client_ref' => 'abc0', 'novel_id' => $book->id, 'status' => 'imported']);
        $this->torrents['abc0'] = ['hashString' => 'abc0', 'name' => 'Mistborn', 'percentDone' => 1, 'leftUntilDone' => 0, 'status' => 6, 'error' => 0, 'errorString' => '', 'uploadRatio' => 1.25, 'uploadedEver' => 1048576, 'secondsSeeding' => 90000, 'peersGettingFromUs' => 2, 'seedRatioMode' => 2];

        $this->asSignedIn($this->owner())->get(route('downloads.index'))->assertOk()
            ->assertSee('Needs you')->assertSee('Audiobooks to match')->assertSee('Mystery Tape')->assertSee('Failed this week')->assertSee('Wrong book');
        $this->asSignedIn($this->owner())->get(route('downloads.index', ['tab' => 'seeding']))->assertOk()
            ->assertSee('Mistborn')->assertSee('1.25')->assertSee('Seeding')->assertSee('None');
    }

    public function test_a_usenet_audiobook_is_moved_as_usual_and_a_failed_import_is_recorded(): void
    {
        $book = $this->book('The Final Empire');
        file_put_contents(AudiobookLibrary::inbox() . '/Bad.mp3', FakeAudioProbe::audioFile(1000) . 'unreadable');
        $bad = $this->grab(['kind' => 'audiobook', 'status' => 'completed', 'completed_path' => 'Bad.mp3', 'novel_id' => $book->id]);
        file_put_contents(AudiobookLibrary::inbox() . '/Good.m4b', FakeAudioProbe::audioFile(5000, ['title' => 'x']));
        $this->grab(['kind' => 'audiobook', 'status' => 'completed', 'completed_path' => 'Good.m4b', 'client_ref' => '102', 'title' => 'Good', 'guid' => 'g-2', 'novel_id' => $book->id]);

        app(AudiobookInbox::class)->scan();

        $this->assertFileDoesNotExist(AudiobookLibrary::inbox() . '/Good.m4b', 'usenet: moved into the library');
        $this->assertSame($book->id, Audiobook::sole()->novel_id);
        $this->assertSame('failed', $bad->fresh()->status);
        $this->assertStringStartsWith('Not imported:', $bad->fresh()->error);
    }

    public function test_an_audiobook_the_library_cannot_store_does_not_blame_its_release(): void
    {
        $wanted = app(WantedList::class)->monitorAudiobook($book = $this->book());
        $due = now()->addDays(3)->startOfSecond();
        $wanted->forceFill(['next_search_at' => $due])->save();
        file_put_contents(AudiobookLibrary::inbox() . '/Good.m4b', FakeAudioProbe::audioFile(5000, ['title' => 'x']));
        $grab = $this->grab(['kind' => 'audiobook', 'status' => 'completed', 'completed_path' => 'Good.m4b', 'novel_id' => $book->id]);
        // As a full disk or a database error part way through does.
        AudiobookPart::creating(fn() => throw new \RuntimeException('cannot copy Good.m4b'));

        try {
            app(AudiobookInbox::class)->scan();
        } finally {
            AudiobookPart::flushEventListeners();
        }

        $this->assertSame('failed', $grab->fresh()->status);
        $this->assertStringContainsString('is writable and has room', $grab->fresh()->error);
        $this->assertSame(0, DownloadBlock::count());
        $this->assertEquals($due, $wanted->fresh()->next_search_at, 'not searched again');
    }

    public function test_an_audiobook_with_bad_files_is_blocklisted_and_searched_again(): void
    {
        $wanted = app(WantedList::class)->monitorAudiobook($book = $this->book());
        $wanted->forceFill(['next_search_at' => now()->addDays(3)])->save();
        file_put_contents(AudiobookLibrary::inbox() . '/Bad.mp3', FakeAudioProbe::audioFile(1000) . 'unreadable');
        $grab = $this->grab(['kind' => 'audiobook', 'status' => 'completed', 'completed_path' => 'Bad.mp3', 'novel_id' => $book->id]);

        app(AudiobookInbox::class)->scan();

        $this->assertSame('failed', $grab->fresh()->status);
        $this->assertSame($grab->title, DownloadBlock::sole()->title);
        $this->assertTrue($wanted->fresh()->next_search_at->lte(now()), 'searched again');
    }

    // --- Automation ------------------------------------------------------------------------------

    public function test_the_backoff_and_the_daily_cap(): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->assertEquals(now()->addHour(), WantedList::nextSearch(1));
        $this->assertEquals(now()->addHours(6), WantedList::nextSearch(2));
        $this->assertEquals(now()->addHours(24), WantedList::nextSearch(3));
        $this->assertEquals(now()->addHours(72), WantedList::nextSearch(4));
        $this->assertEquals(now()->addHours(72), WantedList::nextSearch(9), 'then every three days');

        config(['novarr.downloads.auto_search' => true, 'novarr.downloads.searches_per_day' => 2]);
        $this->prowlarr = [];
        Bus::fake([\App\Jobs\SearchWanted::class]);
        foreach (['One Book', 'Two Book', 'Three Book'] as $title) {
            $this->wantedRequest($title);
        }
        $this->assertSame(3, DownloadWanted::count(), 'every wanted book is on the list');
        Bus::assertDispatchedTimes(\App\Jobs\SearchWanted::class, 3);

        Artisan::call('downloads:search-wanted');

        $this->assertSame(2, collect(Http::recorded())->filter(fn($p) => str_contains($p[0]->url(), 'prowlarr.test/api/v1/search'))->count());
        $this->assertSame(1, DownloadWanted::whereNull('last_searched_at')->count(), 'the cap leaves the third for tomorrow');
        $searched = DownloadWanted::whereNotNull('last_searched_at')->first();
        $this->assertSame(1, $searched->searches);
        $this->assertEquals(now()->addHour(), $searched->next_search_at);

        // Not due again yet: nothing more is searched, even with the cap lifted.
        config(['novarr.downloads.searches_per_day' => 60]);
        Artisan::call('downloads:search-wanted');
        $this->assertSame(0, DownloadWanted::whereNull('last_searched_at')->count());
        $this->assertSame(3, collect(Http::recorded())->filter(fn($p) => str_contains($p[0]->url(), 'prowlarr.test/api/v1/search'))->count());
    }

    public function test_a_confident_result_is_grabbed_automatically_at_once(): void
    {
        config(['novarr.downloads.auto_search' => true]);
        $this->prowlarr = [
            $this->row('Ada Wren - The Quiet Orchard (pdf)'),
            $this->row('Ada Wren - The Quiet Orchard (retail) (epub)'),
            $this->row('Ada Wren - The Quiet Orchard [EPUB]', ['protocol' => 'torrent', 'seeders' => 40]),
        ];

        $request = $this->wantedRequest();

        $grab = DownloadGrab::sole();
        $this->assertTrue($grab->auto);
        $this->assertSame('Ada Wren - The Quiet Orchard (retail) (epub)', $grab->title, 'usenet first, epub, never pdf');
        $this->assertSame($request->id, $grab->novel_request_id);
        $this->assertSame(DownloadWanted::sole()->id, $grab->wanted_id);
        $this->assertSame(DownloadEvent::AUTO_GRABBED, DownloadEvent::sole()->event);

        // While it downloads, the item is not searched again.
        DownloadWanted::query()->update(['next_search_at' => now()->subMinute()]);
        Artisan::call('downloads:search-wanted');
        $this->assertSame(1, collect(Http::recorded())->filter(fn($p) => str_contains($p[0]->url(), 'prowlarr.test/api/v1/search'))->count());
    }

    public function test_the_choice_email_says_when_an_earlier_download_failed_and_counts_several_titles(): void
    {
        config(['novarr.downloads.auto_search' => true]);
        $this->prowlarr = [$this->row('Ada Wren - The Quiet Orchard (retail) (epub)', ['protocol' => 'usenet'])];
        $this->wantedRequest();
        $grab = DownloadGrab::sole();
        $grab->forceFill(['status' => DownloadGrab::STATUS_FAILED])->save();
        $row = DownloadWanted::sole();
        $row->forceFill(['needs_choice' => true, 'results_count' => 1, 'notified_at' => null, 'next_search_at' => now()->addDay()])->save();
        // Its own request adds a row of its own: that one is replaced by $other.
        config(['novarr.downloads.auto_search' => false]);
        $second = $this->wantedRequest('Second Harvest');
        DownloadWanted::where('novel_request_id', $second->id)->delete();
        config(['novarr.downloads.auto_search' => true]);
        $other = $row->replicate();
        $other->forceFill(['novel_request_id' => $second->id])->save();

        Artisan::call('downloads:search-wanted');

        Mail::assertSent(AdminAlertMail::class, function ($m) {
            $items = collect($m->details['items'] ?? [])->keyBy('title');

            return $m->subjectLine === 'Found, but not downloaded: 2 titles'
                && str_contains($m->details['intro'], 'Choose one for each')
                && str_ends_with($items['The Quiet Orchard']['meta'], '1 copy found · an earlier download failed')
                && !str_contains($items['Second Harvest']['meta'], 'failed');
        });
    }

    public function test_without_a_confident_result_it_waits_for_the_owner_who_is_told_once(): void
    {
        config(['novarr.downloads.auto_search' => true]);
        $this->prowlarr = [
            $this->row('Ada Wren - The Quiet Orchard (pdf)'),
            $this->row('The Quiet Orchard [EPUB]'), // no author in the name
            $this->row('Ada Wren - The Quiet Orchard [EPUB]', ['protocol' => 'torrent', 'seeders' => 1]),
        ];

        $this->wantedRequest();

        $this->assertSame(0, DownloadGrab::count());
        $row = DownloadWanted::sole();
        $this->assertTrue($row->needs_choice);
        $this->assertSame(3, $row->results_count);

        Artisan::call('downloads:search-wanted');
        Artisan::call('downloads:search-wanted');
        Mail::assertSent(AdminAlertMail::class, 1);
        Mail::assertSent(AdminAlertMail::class, fn($m) => str_contains($m->body, '“The Quiet Orchard”') && str_ends_with((string) $m->url, '/downloads?tab=wanted'));
        // The email says nothing is downloaded yet (it is not "a download" that waits).
        Mail::assertSent(AdminAlertMail::class, fn($m) => $m->details['heading'] === 'Found, but not downloaded: The Quiet Orchard'
            && $m->subjectLine === $m->details['heading'] && str_starts_with($m->body, 'Nothing is downloading yet for')
            && str_contains($m->details['intro'], 'so nothing is downloading yet. Choose one and Novarr will download it.')
            && $m->details['items'][0]['status'] === 'Not downloaded'
            && str_ends_with($m->details['items'][0]['meta'], '3 copies found'));
        // So does its line on the Downloads page.
        $this->get(route('downloads.index'))->assertOk()->assertSee('Not downloaded yet: pick a result')
            ->assertSee('3 results found, none a clear match. Nothing downloaded yet.')->assertSee('Ebook · Ada Wren · asked for by ' . $this->reader->name);
        Mail::assertSent(AdminAlertMail::class, fn($m) => $m->details['button'] === 'Choose which copy to download' && count($m->details['items']) === 1
            && $m->details['items'][0]['title'] === 'The Quiet Orchard' && str_contains($m->render(), 'data-mail-item'));

        // The owner's manual grab overrides the profile.
        $search = $this->postJson('/downloads/search', ['kind' => 'ebook', 'request_id' => $row->novel_request_id])->json();
        $pdf = collect($search['results'])->firstWhere('format', 'pdf');
        $this->assertSame('pdf is not an allowed format', $pdf['auto']);
        $this->postJson('/downloads/grab', ['search_id' => $search['search_id'], 'guid' => $pdf['guid']])->assertCreated();
        $this->assertFalse($row->fresh()->needs_choice);
    }

    public function test_a_failed_grab_is_blocklisted_and_the_next_best_release_grabbed(): void
    {
        config(['novarr.downloads.auto_search' => true]);
        $this->prowlarr = [
            $this->row('Ada Wren - The Quiet Orchard (retail) (epub)'),
            $this->row('Ada.Wren.The.Quiet.Orchard.EPUB', ['indexer' => 'NZBFinder', 'age' => 900]),
        ];
        $this->wantedRequest();
        $first = DownloadGrab::sole();
        $this->assertSame('Ada Wren - The Quiet Orchard (retail) (epub)', $first->title);

        $this->nzbHistory[$first->client_ref] = ['NZBID' => (int) $first->client_ref, 'Name' => 'x', 'Status' => 'FAILURE/HEALTH', 'DestDir' => ''];
        app(DownloadPoller::class)->poll();

        $this->assertSame('failed', $first->fresh()->status);
        $this->assertTrue(DownloadBlock::where('title', $first->title)->exists());
        $next = DownloadGrab::where('status', 'queued')->sole();
        $this->assertSame('Ada.Wren.The.Quiet.Orchard.EPUB', $next->title, 'the next best, not the blocklisted one');
        $this->assertTrue($next->auto);

        // The owner takes it off the blocklist.
        $block = DownloadBlock::sole();
        $this->delete(route('downloads.blocklist.destroy', $block->id))->assertRedirect();
        $this->assertSame(0, DownloadBlock::count());
    }

    public function test_mark_failed_and_search_again(): void
    {
        $request = $this->wantedRequest();
        app(WantedList::class)->addRequest($request);
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'downloading']);
        config(['novarr.downloads.auto_search' => true]);
        $this->prowlarr = [];

        $this->post(route('downloads.grabs.fail', $grab->id))->assertRedirect()->assertSessionHas('success');

        $this->assertSame('Marked failed by the owner.', $grab->fresh()->error);
        $this->assertSame(1, DownloadBlock::count());
        $this->assertNotNull(DownloadWanted::sole()->last_searched_at, 'searched again at once');
    }

    public function test_a_book_audiobook_is_monitored_by_the_owner_and_asked_for_by_a_reader(): void
    {
        $book = $this->book();
        $this->enableSignIn();

        // A reader asks: an audiobook request for the book (bound to it on
        // the wanted list); the owner hears through the request's own
        // "new request" mail, not a separate alert.
        $this->asSignedIn($this->reader)->get(route('novels.show', $book->id))->assertOk()->assertSee('Ask for the audiobook')->assertDontSee('Find the audiobook');
        $this->asSignedIn($this->reader)->post(route('novels.audiobook_ask', $book->id))->assertRedirect()->assertSessionHas('success');
        $request = NovelRequest::sole();
        $this->assertSame([NovelRequest::MEDIUM_AUDIOBOOK, $this->reader->id], [$request->medium, (int) $request->user_id]);
        $row = WantedList::audiobookFor($book->id);
        $this->assertSame([$request->id, null], [$row->novel_request_id, $row->requested_by]);
        Mail::assertNotSent(AdminAlertMail::class);
        Mail::assertSent(\App\Mail\RequestCreated::class, fn($m) => $m->hasTo('owner@example.test') && str_contains($m->subjectLine(), 'Sam asked for the audiobook of The Final Empire'));
        // Asking again: already asked.
        $this->asSignedIn($this->reader)->post(route('novels.audiobook_ask', $book->id))->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, NovelRequest::count());
        $this->asSignedIn($this->reader)->get(route('novels.show', $book->id))->assertSee('Audiobook asked for');
        // The reader cannot reach the owner's switch.
        $this->asSignedIn($this->reader)->post(route('novels.audiobook_monitor', $book->id))->assertForbidden();
        // The owner sees who asked.
        $owner = $this->owner();
        $this->asSignedIn($owner)->get(route('novels.show', $book->id))->assertOk()->assertSee('Find the audiobook')->assertSee('asked for by Sam')->assertSee('Stop looking for it');

        // The owner's own switch on another book (no request): stop and start looking for it.
        $other = $this->book('The Well of Ascension');
        $this->asSignedIn($owner)->post(route('novels.audiobook_monitor', $other->id), ['want' => 1])->assertRedirect();
        $this->assertNotNull(WantedList::audiobookFor($other->id));
        $this->assertNull(WantedList::audiobookFor($other->id)->novel_request_id);
        $this->asSignedIn($owner)->post(route('novels.audiobook_monitor', $other->id), ['want' => 0])->assertRedirect();
        $this->assertNull(WantedList::audiobookFor($other->id));
        $this->asSignedIn($owner)->post(route('novels.audiobook_monitor', $other->id), ['want' => 1])->assertRedirect();
        $this->assertNotNull(WantedList::audiobookFor($other->id));
        $this->assertSame(1, NovelRequest::count(), 'the owner\'s switch makes no request');

        // It arrives (matched by hand): no longer wanted, the request fulfilled, and no more buttons.
        $audiobook = Audiobook::create(['title' => 'x', 'fingerprint' => sha1('x'), 'status' => 'unmatched', 'dir' => '1']);
        app(\App\Audiobooks\AudiobookMatcher::class)->match($audiobook, $book->id);
        $this->assertNull(WantedList::audiobookFor($book->id));
        $this->assertSame([NovelRequest::STATUS_AVAILABLE, $audiobook->id, $book->id], [$request->fresh()->displayStatus(), $request->fresh()->audiobook_id, $request->fresh()->novel_id]);
        $this->asSignedIn($this->reader)->get(route('novels.show', $book->id))->assertDontSee('Ask for the audiobook');
    }

    public function test_an_older_readers_ask_without_a_request_keeps_working(): void
    {
        // A book-bound row with requested_by and no request (asked before
        // asks became requests): searched and dropped as before, nobody told.
        $book = $this->book();
        $row = app(WantedList::class)->monitorAudiobook($book, $this->reader);
        $this->assertSame([$this->reader->id, null], [$row->requested_by, $row->novel_request_id]);
        app(WantedList::class)->sync();
        $this->assertSame($row->id, WantedList::audiobookFor($book->id)->id);

        $audiobook = Audiobook::create(['title' => 'x', 'fingerprint' => sha1('x'), 'status' => 'unmatched', 'dir' => '1']);
        app(\App\Audiobooks\AudiobookMatcher::class)->match($audiobook, $book->id);
        $this->assertNull(WantedList::audiobookFor($book->id));
        $this->assertSame(0, NovelRequest::count());
        Mail::assertNotSent(RequestAvailable::class);
    }

    // --- Pages, access, off ------------------------------------------------------------------------

    public function test_the_widget_is_on_the_wanted_page_for_the_owner_only(): void
    {
        $request = $this->wantedRequest();
        $this->enableSignIn();

        $this->asSignedIn($this->owner())->get(route('books.review', $request->id))
            ->assertOk()->assertSee('data-download-finder', false)->assertSee('Search Usenet &amp; torrents', false)
            ->assertSee('value="The Quiet Orchard Ada Wren"', false);
        $this->asSignedIn($this->reader)->get(route('books.review', $request->id))->assertForbidden();
        $this->asSignedIn($this->reader)->get(route('downloads.index'))->assertForbidden();
        $this->asSignedIn($this->reader)->postJson('/downloads/search', ['kind' => 'ebook', 'q' => 'x'])->assertForbidden();
    }

    public function test_a_failed_import_says_what_it_imports_as_by_title_and_still_imports(): void
    {
        Bus::fake([\App\Jobs\RunNovelCommand::class, \App\Jobs\PushBookToCalibre::class, \App\Jobs\ScanAudiobooks::class, \App\Jobs\ScanComics::class]);
        $orchard = $this->wantedRequest();
        $twin = $this->wantedRequest('Harbour Lights', 'Lena Moss');
        $twin2 = $this->wantedRequest('Harbour Lights', 'Lena Moss');
        $decided = $this->wantedRequest('Old News', 'Nobody');
        $decided->forceFill(['status' => NovelRequest::STATUS_DECLINED])->save();
        $book = $this->book('The Well of Ascension');
        $series = Novel::create(['name' => 'Saga', 'status' => 0, 'group_id' => 1, 'medium' => Novel::MEDIUM_COMIC, 'translator_url' => 'comic://library/saga']);

        $ebook = $this->grab(['status' => 'failed', 'novel_request_id' => $orchard->id, 'completed_path' => 'orchard', 'error' => 'There is no ePub in this download.']);
        $audio = $this->grab(['kind' => 'audiobook', 'guid' => 'g-2', 'status' => 'failed', 'novel_id' => $book->id, 'completed_path' => 'well', 'error' => 'No audio.']);
        $comic = $this->grab(['kind' => 'comic', 'guid' => 'g-3', 'status' => 'failed', 'novel_id' => $series->id, 'completed_path' => 'saga', 'error' => 'Unreadable.']);

        $html = $this->asSignedIn($this->owner())->get(route('downloads.index', ['tab' => 'queue']))->assertOk()->getContent();
        foreach (['Request id', 'Comic series id', 'aria-label="Book id"'] as $old) {
            $this->assertStringNotContainsString($old, $html);
        }

        // An ebook: a labelled select of the books waiting for their ePub, by title, the current one chosen.
        $this->assertStringContainsString('<label class="dl-import-label" for="importAs' . $ebook->id . '">Import as</label>', $html);
        $this->assertMatchesRegularExpression('#<select class="form-select form-select-sm" id="importAs' . $ebook->id . '" name="request_id">.*?</select>#s', $html);
        preg_match('#id="importAs' . $ebook->id . '" name="request_id">(.*?)</select>#s', $html, $m);
        $this->assertMatchesRegularExpression('#<option value="' . $orchard->id . '"\s+selected>The Quiet Orchard — Ada Wren</option>#', $m[1]);
        $this->assertMatchesRegularExpression('#<option value="' . $twin->id . '"\s*>Harbour Lights — Lena Moss \(\#' . $twin->id . '\)</option>#', $m[1], 'two alike carry their number');
        $this->assertStringContainsString('Harbour Lights — Lena Moss (#' . $twin2->id . ')', $m[1]);
        $this->assertStringNotContainsString('Old News', $m[1], 'a decided request is no target');
        $this->assertMatchesRegularExpression('#<option value=""\s*>A new book to check and add</option>#', $m[1]);

        // An audiobook and a comic, in a small library: a select of books / comic series by title (same field name).
        $twinBook = $this->book('The Well of Ascension');
        Novel::create(['name' => 'Saga', 'status' => 0, 'group_id' => 1, 'medium' => Novel::MEDIUM_COMIC, 'translator_url' => 'comic://library/saga-2'])->forceFill(['start_year' => 2012])->save();
        $html = $this->get(route('downloads.index', ['tab' => 'queue']))->assertOk()->getContent();
        preg_match('#id="importAs' . $audio->id . '" name="novel_id">(.*?)</select>#s', $html, $m);
        $this->assertMatchesRegularExpression('#<option value="' . $book->id . '"\s+selected>The Well of Ascension — Brandon Sanderson \(\#' . $book->id . '\)</option>#', $m[1], 'two alike carry their number');
        $this->assertStringContainsString('(#' . $twinBook->id . ')', $m[1]);
        $this->assertStringNotContainsString('Saga', $m[1], 'books only');
        preg_match('#id="importAs' . $comic->id . '" name="novel_id">(.*?)</select>#s', $html, $m);
        $this->assertMatchesRegularExpression('#<option value="' . $series->id . '"\s+selected>Saga</option>#', $m[1]);
        $this->assertStringContainsString('>Saga (2012)</option>', $m[1], 'a year tells them apart');
        $this->assertStringNotContainsString('Well of Ascension', $m[1], 'comic series only');

        // More than the list holds: the title, then the labelled number field.
        $max = \App\Http\Controllers\DownloadController::$importListMax;
        \App\Http\Controllers\DownloadController::$importListMax = 1;
        try {
            $big = $this->get(route('downloads.index', ['tab' => 'queue']))->assertOk()->getContent();
        } finally {
            \App\Http\Controllers\DownloadController::$importListMax = $max;
        }
        foreach ([[$audio, 'The Well of Ascension', $book->id], [$comic, 'Saga', $series->id]] as [$grab, $title, $id]) {
            $this->assertMatchesRegularExpression('#action="' . preg_quote(route('downloads.grabs.import', $grab->id), '#') . '" class="dl-import">.*?Import as</span>\s*<span class="dl-import-current">' . $title . '</span>\s*<input type="number"[^>]*name="novel_id" value="' . $id . '"#s', $big);
        }
        $this->assertStringContainsString('aria-label="Or another book, by its number"', $big);
        $this->assertSame(3, substr_count($html, '<button type="submit" class="btn btn-sm btn-secondary">Import</button>'));

        // A finished one not imported (Needs you) gets the same form.
        $stuck = $this->grab(['guid' => 'g-4', 'status' => 'completed', 'novel_request_id' => $twin->id, 'completed_path' => 'harbour']);
        DownloadGrab::whereKey($stuck->id)->update(['updated_at' => now()->subHour()]);
        $needs = $this->get(route('downloads.index', ['tab' => 'attention']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="importAs' . $stuck->id . '" name="request_id">.*?<option value="' . $twin->id . '"\s+selected>#s', $needs);

        // Posting the select's value still imports: the ePub is attached to the request chosen.
        $this->finishedEpub('orchard');
        $this->post(route('downloads.grabs.import', $ebook->id), ['request_id' => (string) $orchard->id])->assertRedirect()->assertSessionHas('success');
        $this->assertSame($orchard->id, $ebook->fresh()->novel_request_id);
        $this->assertNotSame('failed', $ebook->fresh()->status);
        $this->post(route('downloads.grabs.import', $audio->id), ['novel_id' => (string) $book->id])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('completed', $audio->fresh()->status);
        Bus::assertDispatched(\App\Jobs\ScanAudiobooks::class);
    }

    public function test_outcomes_and_actions_have_one_name_each(): void
    {
        // Outcomes: "<State>: <where it is>", and everything imported says "Imported".
        $lines = fn (array $attrs) => \App\Downloads\Downloads::statusLine(new DownloadGrab($attrs));
        $this->assertSame('Imported: in the library', $lines(['status' => 'imported', 'kind' => 'ebook', 'imported_type' => DownloadGrab::IMPORTED_BOOK]));
        $this->assertSame('Imported: in the audiobooks', $lines(['status' => 'imported', 'kind' => 'audiobook', 'imported_type' => DownloadGrab::IMPORTED_AUDIOBOOK]));
        $this->assertSame('Imported: in the comics', $lines(['status' => 'imported', 'kind' => 'comic', 'imported_type' => DownloadGrab::IMPORTED_COMIC]));
        // (Its review's outcome: test_a_reviewed_download_says_what_its_review_decided.)
        $this->assertSame('Finished: no longer in the review queue', $lines(['status' => 'imported', 'kind' => 'ebook', 'imported_type' => DownloadGrab::IMPORTED_REQUEST]));
        $this->assertSame('Finished: waiting for the comics scan', $lines(['status' => 'completed', 'kind' => 'comic']));

        // A plain wanted row: no "Wanted" badge (the tab says it), "Search now" and "Choose" (the results to pick from).
        $request = $this->wantedRequest();
        app(WantedList::class)->addRequest($request);
        $row = DownloadWanted::sole();
        $html = $this->get(route('downloads.index', ['tab' => 'wanted']))->assertOk()->getContent();
        $item = substr($html, strpos($html, 'data-wanted-id="' . $row->id . '"'));
        $item = substr($item, 0, strpos($item, '</li>'));
        $this->assertStringNotContainsString('chip-mono', $item);
        $this->assertStringContainsString('>Search now</button>', $item);
        $this->assertStringContainsString('href="' . e($row->chooseUrl()) . '" class="btn btn-sm btn-secondary">Choose<', $item);
        $this->assertStringNotContainsString('Interactive search', $html);

        // A state that is not plain wanted keeps its badge.
        $row->forceFill(['needs_choice' => true, 'results_count' => 3])->save();
        $this->get(route('downloads.index', ['tab' => 'wanted']))->assertOk()->assertSee('Needs your choice: 3 results');
    }

    public function test_the_downloads_page_tabs(): void
    {
        $request = $this->wantedRequest();
        app(WantedList::class)->addRequest($request);
        $grab = $this->grab(['novel_request_id' => $request->id, 'status' => 'downloading', 'progress' => 43]);
        DownloadEvent::log(DownloadEvent::GRABBED, 'Some release', 'epub · 1.1 MB');
        DownloadBlock::create(['kind' => 'ebook', 'title' => 'Bad release', 'indexer' => 'NZBgeek', 'reason' => 'FAILURE/PAR']);

        $this->get(route('downloads.index'))->assertOk()->assertSee('Needs you');
        $this->get(route('downloads.index', ['tab' => 'queue']))->assertOk()->assertSee('Downloading 43%')->assertSee('Mark failed &amp; search again', false)->assertSee('Wanted: The Quiet Orchard');
        $this->get(route('downloads.index', ['tab' => 'history']))->assertOk()->assertSee('Some release');
        $this->get(route('downloads.index', ['tab' => 'wanted']))->assertOk()->assertSee('The Quiet Orchard')->assertSee('Search now')->assertSee('Unmonitor')->assertSee('>Choose<', false)->assertDontSee('Interactive search');
        $this->get(route('downloads.index', ['tab' => 'blocklist']))->assertOk()->assertSee('Bad release');
        // The tabs are one sideways-scrolling row on a narrow screen (scroll-strip.js), the current one marked for it.
        $this->get(route('downloads.index', ['tab' => 'settings']))->assertOk()->assertSee('Searches a day')
            ->assertSee('<nav class="nv-tabs" aria-label="Downloads" data-scroll-strip>', false)
            ->assertSee('aria-current="page"', false);

        $this->post(route('downloads.settings'), ['auto_grab' => '1', 'min_seeders' => 5, 'prefer_protocol' => 'torrent', 'searches_per_day' => 30])->assertRedirect();
        $this->assertSame([false, true, false, 5, 'torrent', 30], [
            filter_var(DownloadProfile::setting('auto_search'), FILTER_VALIDATE_BOOLEAN), DownloadProfile::autoGrab(), DownloadProfile::autoApprove(),
            DownloadProfile::minSeeders(), DownloadProfile::preferProtocol(), DownloadProfile::searchesPerDay(),
        ]);

        $row = DownloadWanted::sole();
        $this->post(route('downloads.wanted.unmonitor', $row->id))->assertRedirect();
        $this->assertFalse($row->fresh()->monitored);
        $this->assertTrue($grab->fresh()->isActive());
    }

    public function test_the_audiobooks_page_has_the_search_box(): void
    {
        $this->get(route('audiobooks.manage'))->assertOk()->assertSee('Search for an audiobook')->assertSee('data-kind="audiobook"', false);
    }

    public function test_off_without_prowlarr(): void
    {
        config(['novarr.prowlarr.url' => '', 'novarr.prowlarr.api_key' => '']);
        $request = $this->wantedRequest();

        $this->assertSame(0, DownloadWanted::count(), 'nothing is put on the wanted list');
        $this->get(route('books.review', $request->id))->assertOk()->assertDontSee('data-download-finder', false);
        $this->get(route('audiobooks.manage'))->assertOk()->assertDontSee('Search for an audiobook');
        $this->get(route('novels.show', $this->book()->id))->assertOk()->assertDontSee('Find the audiobook');
        $this->get(route('downloads.index'))->assertOk()->assertSee('Searching is off');
        $this->postJson('/downloads/search', ['kind' => 'ebook', 'q' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Prowlarr is not set up (NOVARR_PROWLARR_URL and NOVARR_PROWLARR_API_KEY).');
        $this->assertSame(0, Artisan::call('downloads:poll'));
        $this->assertSame(0, Artisan::call('downloads:search-wanted'));
        Http::assertNothingSent();
    }

    public function test_poll_and_search_are_scheduled(): void
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all();
        $events = collect($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events());

        $poll = $events->firstWhere('description', 'downloads_poll');
        $this->assertSame('*/2 * * * *', $poll->expression);
        $this->assertTrue($poll->withoutOverlapping);
        $search = $events->firstWhere('description', 'downloads_search_wanted');
        $this->assertSame('*/15 * * * *', $search->expression);
        $this->assertStringContainsString('downloads:search-wanted', $search->command);
    }
}
