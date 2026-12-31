<?php

namespace Tests\Feature;

use App\Books\BookLibrary;
use App\Books\CalibreImport;
use App\Books\CalibreWeb;
use App\Novel;
use App\Services\AdminAlert;
use App\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EpubBuilder;
use Tests\TestCase;

class CalibreImportTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://calibre.test';

    private string $booksDir;

    /** offset => feed XML, read by the one Http fake (fakes stack, so it is set up once). */
    private array $pages = [];

    private bool $faked = false;

    /** @var int[] Calibre ids whose download answers 500 */
    private array $broken = [];

    /** The ISBN in the ePubs Calibre hands out (null: none). */
    private ?string $isbn = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Bus::fake([\App\Jobs\RunNovelCommand::class]);
        $this->booksDir = sys_get_temp_dir() . '/novarr-books-' . uniqid();
        config([
            'novarr.books.path' => $this->booksDir . '/uploads',
            'novarr.books.calibre_path' => $this->booksDir . '/calibre',
            'novarr.calibre_web.url' => self::BASE,
            'novarr.calibre_web.username' => 'novarr',
            'novarr.calibre_web.password' => 'secret',
            'novarr.calibre_web.languages' => ['eng'],
        ]);
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        File::deleteDirectory($this->booksDir);
        parent::tearDown();
    }

    /** A Calibre-Web /opds/new page (its feed.xml), newest first. */
    private static function feed(array $books, ?int $next = null): string
    {
        $entries = '';
        foreach ($books as $b) {
            $lang = isset($b['lang']) ? "<dcterms:language>{$b['lang']}</dcterms:language>" : '';
            $tags = implode('', array_map(fn($t) => "<category scheme=\"x\" term=\"{$t}\" label=\"{$t}\"/>", $b['tags'] ?? []));
            $epub = ($b['epub'] ?? true) ? "<link rel=\"http://opds-spec.org/acquisition\" href=\"/opds/download/{$b['id']}/epub/\" length=\"1\" title=\"EPUB\" type=\"application/epub+zip\"/>" : '';
            // Every book is in "Cycle" #2 unless the fixture says otherwise (false: no series).
            $series = ($b['series'] ?? 'Cycle [2.00]') !== false ? 'SERIES: ' . ($b['series'] ?? 'Cycle [2.00]') . '<br/>' : '';
            $entries .= "<entry><title>{$b['title']}</title><id>urn:uuid:uuid-{$b['id']}</id><updated>2026-11-20T00:00:00+00:00</updated>"
                . "<author><name>{$b['author']}</name></author><published>2021-05-01T00:00:00+00:00</published>{$lang}{$tags}"
                . "<content type=\"xhtml\"><div xmlns=\"http://www.w3.org/1999/xhtml\">TAGS: x<br/>{$series}<p>{$b['title']} description.</p></div></content>"
                . "<link type=\"image/jpeg\" href=\"/opds/cover/{$b['id']}\" rel=\"http://opds-spec.org/image\"/>"
                . "<link rel=\"http://opds-spec.org/acquisition\" href=\"/opds/download/{$b['id']}/mobi/\" title=\"MOBI\" type=\"application/x-mobipocket-ebook\"/>{$epub}</entry>";
        }
        $nextLink = $next !== null ? "<link rel=\"next\" href=\"/opds/new?offset={$next}\" type=\"application/atom+xml\"/>" : '';

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?><feed xmlns=\"http://www.w3.org/2005/Atom\" xmlns:dcterms=\"http://purl.org/dc/terms/\"><id>x</id>{$nextLink}{$entries}</feed>";
    }

    private function fakeCalibre(array $pages): void
    {
        $this->pages = $pages;
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        $png = (function () {
            $i = imagecreatetruecolor(20, 30);
            ob_start();
            imagepng($i);

            return ob_get_clean();
        })();
        Http::fake(function ($request) use ($png) {
            $pages = $this->pages;
            $url = $request->url();
            if (!$request->hasHeader('Authorization')) {
                return Http::response('', 401);
            }
            if (preg_match('#/opds/new(?:\?offset=(\d+))?#', $url, $m)) {
                return Http::response($pages[(int) ($m[1] ?? 0)] ?? self::feed([]));
            }
            if (preg_match('#/opds/download/(\d+)/epub/#', $url, $m)) {
                if (in_array((int) $m[1], $this->broken, true)) {
                    return Http::response('locked', 500);
                }
                return Http::response(file_get_contents(EpubBuilder::epub3(['title' => "File {$m[1]}", 'isbn' => $this->isbn, 'description' => "d{$m[1]}"])));
            }
            if (str_contains($url, '/opds/cover/')) {
                return Http::response($png, 200, ['Content-Type' => 'image/png']);
            }
            if (str_ends_with($url, '/opds')) {
                return Http::response(self::feed([]));
            }

            return Http::response('', 404);
        });
    }

    public function test_the_feed_is_parsed_and_other_languages_left_out(): void
    {
        $page = CalibreWeb::parse(self::feed([
            ['id' => 9, 'title' => 'Dune', 'author' => 'Frank Herbert', 'lang' => 'eng', 'tags' => ['Science Fiction']],
            ['id' => 8, 'title' => 'Ningen Shikkaku', 'author' => 'Dazai', 'lang' => 'jpn'],
            ['id' => 7, 'title' => 'No Language', 'author' => 'Someone', 'epub' => false],
        ], 60));

        $this->assertSame(60, $page['next']);
        $this->assertSame(['Dune', 'No Language'], array_column($page['entries'], 'title'));
        $dune = $page['entries'][0];
        $this->assertSame(9, $dune['id']);
        $this->assertSame('uuid-9', $dune['uuid']);
        $this->assertSame(['Frank Herbert'], $dune['authors']);
        $this->assertSame(['Science Fiction'], $dune['tags']);
        $this->assertSame('Dune description.', $dune['description']);
        $this->assertSame('Cycle', $dune['series']);
        $this->assertSame(2021, $dune['year']);
        $this->assertSame('/opds/download/9/epub/', $dune['epub_href']);
        $this->assertSame('/opds/cover/9', $dune['cover_href']);
        $this->assertNull($page['entries'][1]['epub_href']);
    }

    public function test_import_stores_the_isbn_of_the_epub(): void
    {
        $this->fakeCalibre([0 => self::feed([
            ['id' => 9, 'title' => 'Dune', 'author' => 'Frank Herbert', 'lang' => 'eng'],
            ['id' => 8, 'title' => 'Emma', 'author' => 'Jane Austen', 'lang' => 'eng'],
        ])]);
        [$dune, $emma] = app(CalibreWeb::class)->recent()['entries'];

        $this->isbn = '9780306406157';
        $this->assertSame('9780306406157', app(CalibreImport::class)->import($dune)['novel']->fresh()->isbn);
        $this->isbn = null;
        $this->assertNull(app(CalibreImport::class)->import($emma)['novel']->fresh()->isbn);
    }

    public function test_import_uses_calibres_metadata_and_keeps_the_original_outside_the_uploads(): void
    {
        $this->fakeCalibre([0 => self::feed([['id' => 9, 'title' => 'Dune', 'author' => 'Frank Herbert', 'lang' => 'eng', 'tags' => ['Science Fiction']]])]);
        $entry = app(CalibreWeb::class)->recent()['entries'][0];

        $outcome = app(CalibreImport::class)->import($entry);

        $this->assertSame(CalibreImport::IMPORTED, $outcome['result']);
        $book = $outcome['novel']->fresh(['file']);
        $this->assertSame('Dune', $book->name);
        $this->assertSame('Frank Herbert', $book->author);
        $this->assertSame('Dune description.', $book->description);
        $this->assertSame('calibre:uuid-9', $book->source_ref);
        $this->assertSame(['Science Fiction'], $book->tags()->pluck('name')->all());
        $this->assertNotNull($book->file);
        $this->assertStringStartsWith($this->booksDir . '/calibre/', BookLibrary::path($book));
        $this->assertFileExists(BookLibrary::path($book));
        Http::assertSent(fn($r) => $r->hasHeader('Authorization', 'Basic ' . base64_encode('novarr:secret')));

        // Never twice.
        $this->assertSame(CalibreImport::SKIPPED, app(CalibreImport::class)->import($entry)['result']);
    }

    public function test_sync_starts_from_now_then_imports_only_new_books(): void
    {
        $old = [['id' => 5, 'title' => 'Old Book', 'author' => 'A', 'lang' => 'eng']];
        $this->fakeCalibre([0 => self::feed($old)]);

        $first = app(CalibreImport::class)->sync();
        $this->assertTrue($first['mark_set']);
        $this->assertSame(0, $first['imported']);
        $this->assertSame('5', (string) Setting::get(CalibreImport::MARK));

        $this->fakeCalibre([
            0 => self::feed([['id' => 7, 'title' => 'Newer', 'author' => 'B', 'lang' => 'eng'], ['id' => 6, 'title' => 'New', 'author' => 'C']], 2),
            2 => self::feed($old),
        ]);
        $second = app(CalibreImport::class)->sync();

        $this->assertSame(2, $second['imported']);
        $this->assertSame(['New', 'Newer'], Novel::books()->orderBy('name')->pluck('name')->all());
        $this->assertSame('7', (string) Setting::get(CalibreImport::MARK));
    }

    public function test_all_walks_every_page_and_skips_what_is_in(): void
    {
        $this->fakeCalibre([
            0 => self::feed([['id' => 3, 'title' => 'Three', 'author' => 'A', 'lang' => 'eng'], ['id' => 2, 'title' => 'Two', 'author' => 'A', 'epub' => false]], 2),
            2 => self::feed([['id' => 1, 'title' => 'One', 'author' => 'A', 'lang' => 'eng']]),
        ]);

        $this->artisan('books:calibre-import', ['--all' => true])->assertSuccessful();
        $this->assertSame(['One', 'Three'], Novel::books()->orderBy('name')->pluck('name')->all());

        $this->artisan('books:calibre-import', ['--all' => true])->expectsOutputToContain('Imported 0')->assertSuccessful();
    }

    public function test_a_web_novel_already_in_the_library_is_not_imported_as_a_book(): void
    {
        Novel::create(['name' => 'Shadow Slave', 'translator_url' => 'https://novelfull.com/shadow-slave.html', 'group_id' => 1]);
        Novel::create(['name' => 'Lord of the Mysteries', 'translator_url' => 'https://novelfull.com/lotm.html', 'group_id' => 1]);
        $this->fakeCalibre([0 => self::feed([
            ['id' => 6, 'title' => 'Shadow Slave Vol. 3', 'author' => 'Guiltythree', 'lang' => 'eng'],
            ['id' => 5, 'title' => 'Book 2: The Fool', 'author' => 'Cuttlefish', 'lang' => 'eng'],
            ['id' => 4, 'title' => 'Dune', 'author' => 'Frank Herbert', 'lang' => 'eng'],
        ])]);
        // Entry 5's Calibre series is the web novel's title.
        $page = app(CalibreWeb::class)->recent();
        $page['entries'][1]['series'] = 'Lord of the Mysteries';

        $import = app(CalibreImport::class);
        $results = array_map(fn($e) => $import->import($e), $page['entries']);

        $this->assertSame([CalibreImport::SKIPPED, CalibreImport::SKIPPED, CalibreImport::IMPORTED], array_column($results, 'result'));
        $this->assertStringContainsString('web novel in the library: Shadow Slave', $results[0]['message']);
        $this->assertSame(['Dune'], Novel::books()->pluck('name')->all());
        // Nothing was downloaded for the skipped ones.
        Http::assertNotSent(fn($r) => str_contains($r->url(), '/opds/download/6/') || str_contains($r->url(), '/opds/download/5/'));
    }

    public function test_near_misses_of_a_web_novel_are_caught_but_short_words_are_not(): void
    {
        Novel::create(['name' => 'Sacrificial Artifact System From Bell-Ringer to the Ancestral Patriarch of the Sect', 'translator_url' => 'https://novelfull.com/a.html', 'group_id' => 1]);
        Novel::create(['name' => 'Lord of Mysteries 2 Circle of Inevitability', 'translator_url' => 'https://novelfull.com/b.html', 'group_id' => 1]);
        Novel::create(['name' => 'Xyrin Empire', 'translator_url' => 'https://novelfull.com/c.html', 'group_id' => 1]);
        $import = app(CalibreImport::class);

        $this->assertNotNull($import->webNovelFor(['title' => 'Sacrificial Artifact System From Bell-Ringer to the Ancestral Patriach of the Sect']));
        $this->assertNotNull($import->webNovelFor(['title' => 'Circle of Inevitability']));
        $this->assertNull($import->webNovelFor(['title' => 'Empire']));
        $this->assertNull($import->webNovelFor(['title' => 'The Lord of the Rings']));
    }

    public function test_a_tag_list_packed_into_one_tag_is_split_and_overlong_tags_dropped(): void
    {
        $packed = 'Dragons;Fantasy Academy;Fantasy Romance;' . str_repeat('x', 300) . ';Enemies To Lovers';
        $tags = \App\Books\BookLibrary::cleanTags([$packed, 'War, Epic', '']);

        $this->assertSame(['Dragons', 'Fantasy Academy', 'Fantasy Romance', 'Enemies To Lovers', 'War', 'Epic'], $tags);
        $this->assertCount(\App\Books\BookLibrary::MAX_TAGS, \App\Books\BookLibrary::cleanTags([implode(';', range(1, 40))]));
    }

    public function test_title_variants_drop_volume_numbering_but_keep_real_titles(): void
    {
        $this->assertContains('Shadow Slave', CalibreImport::titleVariants(['title' => 'Shadow Slave Vol. 3']));
        $this->assertContains('Solo Leveling', CalibreImport::titleVariants(['title' => 'Solo Leveling, Volume Two']));
        $this->assertContains('Overgeared', CalibreImport::titleVariants(['title' => 'Overgeared (Chapters 1-200)']));
        $this->assertContains('Mother of Learning', CalibreImport::titleVariants(['title' => 'Mother of Learning: Arc 1']));
        $this->assertContains('The Wandering Inn', CalibreImport::titleVariants(['title' => 'The Wandering Inn #4']));
        $this->assertSame(['The Book Thief'], CalibreImport::titleVariants(['title' => 'The Book Thief']));
    }

    public function test_dry_run_lists_without_importing(): void
    {
        Setting::put(CalibreImport::MARK, '1');
        $this->fakeCalibre([0 => self::feed([['id' => 3, 'title' => 'Three', 'author' => 'A', 'lang' => 'eng']])]);

        $this->artisan('books:calibre-import', ['--all' => true, '--dry-run' => true])->expectsOutputToContain('Three')->assertSuccessful();

        $this->assertSame(0, Novel::books()->count());
        $this->assertSame('1', (string) Setting::get(CalibreImport::MARK));
    }

    /** Calibre with books 1..$newest ("Book 1", …), newest first, two a page. */
    private function fakeNumbered(int $newest): void
    {
        $pages = [];
        foreach (array_chunk(range($newest, 1), 2) as $i => $ids) {
            $books = array_map(fn($id) => ['id' => $id, 'title' => "Volume of {$this->word($id)}", 'author' => 'A', 'lang' => 'eng'], $ids);
            $pages[$i * 2] = self::feed($books, end($ids) > 1 ? ($i + 1) * 2 : null);
        }
        $this->fakeCalibre($pages);
    }

    private function word(int $id): string
    {
        return ['', 'Amber', 'Birch', 'Cedar', 'Dusk', 'Ember', 'Frost', 'Grove', 'Harbour', 'Iris'][$id];
    }

    /** @return int[] Calibre ids in the library */
    private function importedIds(): array
    {
        return Novel::books()->pluck('source_ref')->map(fn($ref) => (int) substr($ref, strlen('calibre:uuid-')))->sort()->values()->all();
    }

    public function test_a_failed_import_is_tried_again_on_the_next_run(): void
    {
        Setting::put(CalibreImport::MARK, '3');
        $this->fakeNumbered(6);
        $this->broken = [4];

        $first = app(CalibreImport::class)->sync();
        $this->assertSame([2, 1], [$first['imported'], $first['failed']]);
        $this->assertSame('6', (string) Setting::get(CalibreImport::MARK));
        $this->assertSame([4 => 1], CalibreImport::retryList());

        // Calibre grew meanwhile: the failed book is found below the mark, nothing older is touched.
        $this->broken = [];
        $this->fakeNumbered(7);
        $tried = [];
        $second = app(CalibreImport::class)->sync(progress: function (array $entry) use (&$tried) {
            $tried[] = $entry['id'];
        });
        $this->assertSame(2, $second['imported']);
        $this->assertSame([4, 7], $tried);
        $this->assertSame([4, 5, 6, 7], $this->importedIds());
        $this->assertSame([], CalibreImport::retryList());

        $this->assertSame(0, app(CalibreImport::class)->sync()['imported']);
    }

    public function test_a_limited_run_leaves_the_rest_for_the_next_one(): void
    {
        Setting::put(CalibreImport::MARK, '3');
        $this->fakeNumbered(7);

        $this->assertSame(1, app(CalibreImport::class)->sync(limit: 1)['imported']);
        $this->assertSame([4], $this->importedIds());
        $this->assertSame('4', (string) Setting::get(CalibreImport::MARK));

        // --all goes newest first: the new books it did not reach stay new too.
        $this->assertSame(1, app(CalibreImport::class)->sync(all: true, limit: 1)['imported']);
        $this->assertSame([4, 7], $this->importedIds());

        $this->assertSame(2, app(CalibreImport::class)->sync()['imported']);
        $this->assertSame([4, 5, 6, 7], $this->importedIds());
        $this->assertSame('7', (string) Setting::get(CalibreImport::MARK));
    }

    public function test_a_book_that_keeps_failing_is_given_up_and_the_owner_told_once(): void
    {
        $alert = $this->mock(AdminAlert::class);
        $alert->shouldReceive('send')->once()
            ->withArgs(fn($subject, $message) => $subject === 'Calibre books not imported' && str_contains($message, 'Volume of Dusk'));
        Setting::put(CalibreImport::MARK, '3');
        $this->fakeNumbered(4);
        $this->broken = [4];

        for ($i = 1; $i <= CalibreImport::MAX_ATTEMPTS + 2; $i++) {
            $this->artisan('books:calibre-import')->run();
        }

        Http::assertSentCount(count(Http::recorded(fn($r) => !str_contains($r->url(), '/opds/download/'))) + CalibreImport::MAX_ATTEMPTS);
        $this->assertSame([], CalibreImport::retryList());
    }

    public function test_a_book_whose_tries_all_killed_the_run_is_given_up_untried(): void
    {
        Setting::put(CalibreImport::MARK, '4');
        Setting::put(CalibreImport::RETRY, json_encode([4 => CalibreImport::MAX_ATTEMPTS]));
        $this->fakeNumbered(5);

        $counts = app(CalibreImport::class)->sync();

        $this->assertSame(['Volume of Dusk'], $counts['gave_up']);
        $this->assertSame([5], $this->importedIds());
        $this->assertSame([], CalibreImport::retryList());
    }

    public function test_a_failed_book_no_longer_in_calibre_is_forgotten(): void
    {
        Setting::put(CalibreImport::MARK, '5');
        Setting::put(CalibreImport::RETRY, json_encode([9 => 1, 3 => 1]));
        $this->fakeNumbered(5);

        $this->assertSame(1, app(CalibreImport::class)->sync()['imported']);
        $this->assertSame([3], $this->importedIds());
        $this->assertSame([], CalibreImport::retryList());
    }

    public function test_a_page_without_a_listed_language_does_not_end_the_walk(): void
    {
        Setting::put(CalibreImport::MARK, '1');
        $this->fakeCalibre([
            0 => self::feed([['id' => 3, 'title' => 'Ningen Shikkaku', 'author' => 'Dazai', 'lang' => 'jpn']], 1),
            1 => self::feed([['id' => 2, 'title' => 'Two', 'author' => 'A', 'lang' => 'eng']]),
        ]);

        $this->assertSame(1, app(CalibreImport::class)->sync()['imported']);
    }

    public function test_a_plain_dry_run_stores_nothing(): void
    {
        $this->fakeNumbered(5);
        $this->assertFalse(app(CalibreImport::class)->sync(dryRun: true)['mark_set']);
        $this->assertNull(Setting::get(CalibreImport::MARK));

        Setting::put(CalibreImport::MARK, '4');
        $retry = json_encode([3 => 2, 9 => CalibreImport::MAX_ATTEMPTS]);
        Setting::put(CalibreImport::RETRY, $retry);
        $this->assertSame(2, app(CalibreImport::class)->sync(dryRun: true)['imported']);

        $this->assertSame(0, Novel::books()->count());
        $this->assertSame('4', (string) Setting::get(CalibreImport::MARK));
        $this->assertSame($retry, Setting::get(CalibreImport::RETRY));
    }

    public function test_import_keeps_calibres_series_over_the_epubs(): void
    {
        // The downloaded ePub says "Orchard Cycle" #2 (EpubBuilder); Calibre says "Cycle" #2.
        $this->fakeCalibre([0 => self::feed([
            ['id' => 9, 'title' => 'Dune', 'author' => 'Frank Herbert', 'lang' => 'eng', 'series' => 'Dune Chronicles [1.00]'],
            ['id' => 8, 'title' => 'Loose', 'author' => 'Frank Herbert', 'lang' => 'eng', 'series' => false],
        ])]);
        $entries = app(CalibreWeb::class)->recent()['entries'];

        $dune = app(CalibreImport::class)->import($entries[0])['novel']->fresh();
        $this->assertSame('Dune Chronicles', $dune->series);
        $this->assertSame(1.0, $dune->series_index);
        $this->assertSame('calibre', $dune->series_source);

        // No series in Calibre: the ePub's own.
        $loose = app(CalibreImport::class)->import($entries[1])['novel']->fresh();
        $this->assertSame('Orchard Cycle', $loose->series);
        $this->assertSame(2.0, $loose->series_index);
        $this->assertSame('epub', $loose->series_source);
    }

    public function test_books_series_calibre_backfills_imported_books_but_never_the_owners_choice(): void
    {
        $this->fakeCalibre([0 => self::feed([
            ['id' => 9, 'title' => 'Dune', 'author' => 'Frank Herbert', 'lang' => 'eng', 'series' => 'Dune Chronicles [1.00]'],
            ['id' => 8, 'title' => 'Messiah', 'author' => 'Frank Herbert', 'lang' => 'eng', 'series' => 'Dune Chronicles [2.00]'],
        ], 2), 2 => self::feed([
            ['id' => 7, 'title' => 'Mine', 'author' => 'Frank Herbert', 'lang' => 'eng', 'series' => 'Dune Chronicles [3.00]'],
        ])]);
        $make = fn(string $name, string $uuid, array $attrs = []) => Novel::create(array_merge([
            'name' => $name, 'author' => 'Frank Herbert', 'medium' => Novel::MEDIUM_BOOK, 'group_id' => 0, 'status' => 1,
            'no_of_chapters' => 1, 'source_ref' => BookLibrary::CALIBRE_REF . $uuid,
        ], $attrs));
        // Imported before series were stored.
        $dune = $make('Dune', 'uuid-9');
        $messiah = $make('Messiah', 'uuid-8', ['series' => 'Orchard Cycle', 'series_index' => 2, 'series_source' => 'epub']);
        $mine = $make('Mine', 'uuid-7', ['series' => '', 'series_source' => 'manual']);

        $this->artisan('books:series', ['--calibre' => true, '--dry-run' => true])
            ->expectsOutputToContain('[dry run] Calibre: 3 books read, 3 in the library, 2 series set')
            ->assertSuccessful();
        $this->assertNull($dune->fresh()->series);

        $this->artisan('books:series', ['--calibre' => true])->assertSuccessful();

        $this->assertSame(['Dune Chronicles', 1.0, 'calibre'], [$dune->fresh()->series, $dune->fresh()->series_index, $dune->fresh()->series_source]);
        // Calibre's series wins over the ePub's.
        $this->assertSame(['Dune Chronicles', 2.0, 'calibre'], [$messiah->fresh()->series, $messiah->fresh()->series_index, $messiah->fresh()->series_source]);
        // The owner said "no series": it stays so.
        $this->assertSame(['', 'manual'], [$mine->fresh()->series, $mine->fresh()->series_source]);
    }

    public function test_wrong_credentials_are_reported(): void
    {
        config(['novarr.calibre_web.username' => '']);
        $this->fakeCalibre([]);

        $this->artisan('books:calibre-import')->expectsOutputToContain('refused the username or password')->assertFailed();
    }

    public function test_off_without_a_url(): void
    {
        config(['novarr.calibre_web.url' => '']);

        $this->artisan('books:calibre-import')->expectsOutputToContain('not set up')->assertSuccessful();
        Http::assertNothingSent();
    }
}
