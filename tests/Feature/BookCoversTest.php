<?php

namespace Tests\Feature;

use App\Books\BookCovers;
use App\Jobs\PushBookToCalibre;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EpubBuilder;
use Tests\TestCase;

/**
 * Better covers for the Books library (App\Books\BookCovers, `books:covers`,
 * "Find a better cover"): placeholder detection (missing, tiny, generated
 * text cards), candidates only of the same book, the largest portrait one,
 * the replace / upgrade rules, the owner's covers left alone, Calibre told;
 * the automatic choice's stricter rules (title with subtitle, edition words,
 * language, own ISBN first, a series sibling's cover).
 * Images are made with GD; every catalogue is faked.
 */
class BookCoversTest extends TestCase
{
    use RefreshDatabase;

    private const OL_COVER = 'https://covers.openlibrary.org/b/id/42-L.jpg';

    private const GOOGLE_COVER = 'https://books.google.com/books/content?id=g1&printsec=frontcover&img=1&zoom=1';

    /** The ISBN of EpubBuilder's ePubs. */
    private const ISBN = '9780306406157';

    /** url => image bytes the fake answers. */
    private array $images = [];

    /** Where this test's ePubs are, when it made any. */
    private ?string $booksDir = null;

    protected function tearDown(): void
    {
        if ($this->booksDir !== null) {
            \Illuminate\Support\Facades\File::deleteDirectory($this->booksDir);
            EpubBuilder::cleanup();
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        Bus::fake([PushBookToCalibre::class]);
        config(['novarr.books.sources' => ['google', 'openlibrary']]);
    }

    // --- Images ----------------------------------------------------------------

    /** A photo-like image: noise over a gradient (hundreds of colours). */
    public static function photo(int $w, int $h, string $type = 'jpeg'): string
    {
        $im = imagecreatetruecolor($w, $h);
        mt_srand($w * 7 + $h);
        for ($y = 0; $y < $h; $y += 4) {
            for ($x = 0; $x < $w; $x += 4) {
                $c = imagecolorallocate($im, (int) ($x * 255 / $w + mt_rand(0, 80)) % 256, (int) ($y * 255 / $h + mt_rand(0, 80)) % 256, mt_rand(0, 255));
                imagefilledrectangle($im, $x, $y, $x + 3, $y + 3, $c);
            }
        }
        ob_start();
        $type === 'png' ? imagepng($im) : imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    /** A generated title card: a flat background, a band and some text (Calibre / FanFicFare style). */
    public static function textCard(int $w = 600, int $h = 900): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 60, 120));
        imagefilledrectangle($im, 0, (int) ($h * 0.3), $w, (int) ($h * 0.45), imagecolorallocate($im, 240, 240, 240));
        $ink = imagecolorallocate($im, 10, 10, 10);
        for ($i = 0; $i < 4; $i++) {
            imagestring($im, 5, 40, (int) ($h * 0.32) + $i * 20, 'A Very Long Title Of A Fanfic ' . $i, $ink);
        }
        imagestring($im, 5, 40, (int) ($h * 0.8), 'by Some Author', imagecolorallocate($im, 255, 255, 255));
        ob_start();
        imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    /**
     * A real cover with a flat, type-led design (Yellowface-like): one flat
     * colour and few colours overall, but fine line-work in the artwork.
     */
    public static function flatDesignCover(int $w = 600, int $h = 900): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 245, 205, 20));
        $ink = imagecolorallocate($im, 15, 15, 15);
        // Artwork detail at a scale that survives downsampling: alternating bands.
        $band = max(2, intdiv($w, 48));
        for ($x = (int) ($w * 0.15); $x < (int) ($w * 0.85); $x += 2 * $band) {
            imagefilledrectangle($im, $x, (int) ($h * 0.2), $x + $band - 1, (int) ($h * 0.7), $ink);
        }
        imagestring($im, 5, 40, (int) ($h * 0.8), 'A Novel', $ink);
        ob_start();
        imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    /**
     * Calibre's "Banner" generated cover as a picture: a pale flat
     * background, a ribbon holding the title in large bold type, the author
     * below. Drawn like series 4893's on production (2026-12-27), whose big
     * type has more edges than CARD_MAX_EDGES allows. No Calibre mark: add it
     * with withJpegComment() / withPngText().
     */
    public static function calibreBanner(int $w = 600, int $h = 800, string $type = 'jpeg'): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 212, 219, 243));
        $ribbon = imagecolorallocate($im, 130, 160, 226);
        $ink = imagecolorallocate($im, 0, 50, 100);
        $u = fn(float $x) => (int) round($x * $w);
        $v = fn(float $y) => (int) round($y * $h);
        // The ribbon's tails, then its face, each outlined.
        foreach ([[$u(0.08), $v(0.11), $u(0.16), $v(0.10), $u(0.15), $v(0.48), $u(0.05), $v(0.48)],
            [$u(0.92), $v(0.11), $u(0.84), $v(0.10), $u(0.85), $v(0.48), $u(0.95), $v(0.48)],
            [$u(0.15), $v(0.07), $u(0.85), $v(0.07), $u(0.88), $v(0.44), $u(0.12), $v(0.44)]] as $points) {
            imagefilledpolygon($im, $points, $ribbon);
            imagesetthickness($im, 2);
            imagepolygon($im, $points, $ink);
        }
        $font = resource_path('fonts/PlayfairDisplay.ttf');
        foreach (['After the', 'Energists:', 'Rebooted Teen', 'Years'] as $i => $line) {
            $box = imagettfbbox($w * 0.085, 0, $font, $line);
            imagettftext($im, $w * 0.085, 0, (int) (($w - ($box[2] - $box[0])) / 2), $v(0.145 + $i * 0.085), $ink, $font, $line);
        }
        $box = imagettfbbox($w * 0.05, 0, $font, 'AL-Canadian');
        imagettftext($im, $w * 0.05, 0, (int) (($w - ($box[2] - $box[0])) / 2), $v(0.92), imagecolorallocate($im, 0, 70, 140), $font, 'AL-Canadian');
        ob_start();
        $type === 'png' ? imagepng($im) : imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    /** A JPEG with a comment segment added right after its start (what Calibre's covers carry). */
    public static function withJpegComment(string $jpeg, string $comment = 'Generated cover: calibre 2.42.0'): string
    {
        return substr($jpeg, 0, 2) . "\xFF\xFE" . pack('n', strlen($comment) + 2) . $comment . substr($jpeg, 2);
    }

    /** A PNG with a text chunk added after its header chunk. */
    public static function withPngText(string $png, string $keyword = 'Generated cover', string $text = 'calibre 7.4.0'): string
    {
        $data = $keyword . "\0" . $text;
        $chunk = pack('N', strlen($data)) . 'tEXt' . $data . pack('N', crc32('tEXt' . $data));

        return substr($png, 0, 33) . $chunk . substr($png, 33);
    }

    public function test_a_cover_calibre_generated_is_a_placeholder_whatever_it_looks_like(): void
    {
        // The banner's large type has too many edges for the text-card test: as a
        // picture it passes for a real, type-led cover (how series 4893 was missed).
        $banner = self::calibreBanner();
        $stats = BookCovers::colourStats($banner);
        $this->assertGreaterThan(BookCovers::CARD_MAX_EDGES, $stats['edges']);
        $this->assertFalse(BookCovers::calibreGenerated($banner));
        $this->assertFalse(BookCovers::textCard($banner), 'unsigned, it is judged as a picture');

        // What gives it away is in the file: the text Calibre writes into its covers.
        $signed = self::withJpegComment($banner);
        $this->assertSame('Generated cover: calibre 2.42.0', BookCovers::embeddedText($signed)[0], 'GD adds a comment of its own after it');
        $this->assertTrue(BookCovers::calibreGenerated($signed));
        $this->assertTrue(BookCovers::textCard($signed));
        $this->assertNotFalse(@imagecreatefromstring($signed), 'still a picture');
        $png = self::withPngText(self::calibreBanner(300, 400, 'png'));
        $this->assertNotFalse(@imagecreatefromstring($png));
        $this->assertTrue(BookCovers::calibreGenerated($png), 'a PNG text chunk');
        // …at any size, and before the size is looked at.
        $covers = app(BookCovers::class);
        $this->assertSame([true, 'a generated text cover'], array_values(array_intersect_key($covers->current($this->book('Banner', 'X', $signed)), array_flip(['placeholder', 'reason']))));
        $this->assertSame('a generated text cover', $covers->current($this->book('Small banner', 'X', self::withJpegComment(self::calibreBanner(150, 200))))['reason']);

        // A real cover is never one: other comments, the words elsewhere in the file, a broken file.
        $photo = self::photo(600, 900);
        $this->assertFalse(BookCovers::calibreGenerated($photo));
        $this->assertFalse(BookCovers::calibreGenerated(self::withJpegComment($photo, 'Created with GIMP')));
        $this->assertFalse(BookCovers::calibreGenerated(self::withJpegComment($photo, 'Cover of "Generated cover: calibre", a novel')), 'only at the start of the comment');
        $this->assertFalse(BookCovers::calibreGenerated(self::withJpegComment($photo, 'Generated cover')), 'Calibre names itself');
        $this->assertFalse(BookCovers::calibreGenerated($photo . 'Generated cover: calibre 2.42.0'), 'not text after the pixels');
        $this->assertFalse(BookCovers::calibreGenerated(self::withPngText(self::photo(300, 450, 'png'), 'Software', 'Adobe ImageReady')));
        $this->assertFalse($covers->current($this->book('Photo', 'X', self::withJpegComment($photo, 'Created with GIMP')))['placeholder']);
        foreach (['', "\xFF\xD8", "\xFF\xD8\xFF\xFE", "\xFF\xD8\xFF\xFE\x00\x00", "\xFF\xD8\xFF\xFE\xFF\xFFGenerated", "\x89PNG\r\n\x1a\n\xFF\xFF\xFF\xFFtEXt", substr($signed, 0, 20), 'Generated cover: calibre 2.42.0'] as $broken) {
            $this->assertFalse(BookCovers::calibreGenerated($broken));
        }
        $this->assertSame([], BookCovers::embeddedText('not an image'));
    }

    public function test_a_catalogue_cover_that_calibre_generated_is_not_offered(): void
    {
        $this->fakeCatalogues([
            self::GOOGLE_COVER => self::withJpegComment(self::calibreBanner(1200, 1600)),
            self::OL_COVER => self::photo(400, 600),
        ]);
        $candidates = app(BookCovers::class)->candidates($this->book());

        // The larger one is Calibre's: only the real one is left.
        $this->assertSame([[400, 600]], array_map(fn($c) => [$c['width'], $c['height']], $candidates));
    }

    public function test_a_flat_type_led_real_cover_is_not_a_text_card(): void
    {
        $this->assertTrue(BookCovers::textCard(self::textCard()), 'a generated card');
        $this->assertFalse(BookCovers::textCard(self::flatDesignCover()), 'flat colours with fine artwork');
        $this->assertFalse(BookCovers::textCard(self::photo(600, 900)));
        $stats = BookCovers::colourStats(self::flatDesignCover());
        $this->assertGreaterThan(BookCovers::CARD_MAX_EDGES, $stats['edges']);
        $this->assertLessThanOrEqual(BookCovers::CARD_MAX_COLOURS, $stats['colours'], 'the colour rule alone would have called it a card');
    }

    // --- Fixtures --------------------------------------------------------------

    private function book(string $name = 'Dune', ?string $author = 'Frank Herbert', ?string $cover = null, ?string $coverSource = null): Novel
    {
        $book = Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name . $author . microtime()),
        ]);
        if ($cover !== null) {
            Storage::disk('public')->put("old-{$book->id}.jpg", $cover);
            $book->attachCover("old-{$book->id}.jpg");
        }
        if ($coverSource !== null) {
            $book->forceFill(['cover_source' => $coverSource])->save();
        }

        return $book->fresh('file');
    }

    /** Give a book its ePub (ISBN self::ISBN). */
    private function withEpub(Novel $book, string $language = 'en'): Novel
    {
        $this->booksDir ??= sys_get_temp_dir() . '/novarr-covers-' . uniqid();
        @mkdir($this->booksDir, 0777, true);
        config(['novarr.books.path' => $this->booksDir]);
        copy(EpubBuilder::epub3(['isbn' => self::ISBN, 'language' => $language]), "{$this->booksDir}/{$book->id}.epub");

        return $book;
    }

    /** A Google Books answer's item: its cover is at googleCover($id). */
    private static function googleItem(string $id, string $title, string $author, array $info = []): array
    {
        return ['id' => $id, 'volumeInfo' => ['title' => $title, 'authors' => [$author], 'imageLinks' => ['thumbnail' => self::googleCover($id)]] + $info];
    }

    private static function googleCover(string $id): string
    {
        return "https://books.google.com/books/content?id={$id}&zoom=1";
    }

    /**
     * Google and Open Library know "Dune" by Frank Herbert (and a "Dune" by
     * someone else), or the given items / docs; covers from $this->images.
     */
    private function fakeCatalogues(array $images, ?array $googleItems = null, ?array $openLibraryDocs = null): void
    {
        $this->images = $images;
        Http::fake(function (HttpRequest $r) use ($googleItems, $openLibraryDocs) {
            $url = $r->url();
            if (str_starts_with($url, 'https://www.googleapis.com/')) {
                return Http::response(['items' => $googleItems ?? [
                    ['id' => 'g1', 'volumeInfo' => ['title' => 'Dune', 'authors' => ['Frank Herbert'], 'imageLinks' => ['thumbnail' => 'http://books.google.com/books/content?id=g1&printsec=frontcover&img=1&zoom=1&edge=curl']]],
                    ['id' => 'g2', 'volumeInfo' => ['title' => 'Dune', 'authors' => ['Somebody Else'], 'imageLinks' => ['thumbnail' => 'https://books.google.com/books/content?id=g2&zoom=1']]],
                ]]);
            }
            if (str_starts_with($url, 'https://openlibrary.org/search.json')) {
                return Http::response(['docs' => $openLibraryDocs ?? [['key' => '/works/OL1W', 'title' => 'Dune', 'author_name' => ['Frank Herbert'], 'cover_i' => 42]]]);
            }
            foreach ($this->images as $prefix => $bytes) {
                if (str_starts_with($url, $prefix)) {
                    return $bytes === null ? Http::response('', 404) : Http::response($bytes, 200, ['Content-Type' => 'image/jpeg']);
                }
            }

            return Http::response('', 404);
        });
    }

    /** Open Library's cover of the edition self::ISBN. */
    private static function isbnCover(): string
    {
        return 'https://covers.openlibrary.org/b/isbn/' . self::ISBN . '-L.jpg';
    }

    private function coverSize(Novel $book): array
    {
        $file = $book->fresh()->file()->first();
        $info = getimagesizefromstring(Storage::disk('public')->get(\App\Services\CoverThumbnails::relative($file->file_path)));

        return [$info[0], $info[1]];
    }

    // --- Placeholders ----------------------------------------------------------

    public function test_generated_text_cards_are_told_from_real_covers(): void
    {
        $this->assertTrue(BookCovers::textCard(self::textCard()));
        $this->assertTrue(BookCovers::textCard(self::textCard(400, 640)));
        $this->assertFalse(BookCovers::textCard(self::photo(600, 900)));
        $this->assertFalse(BookCovers::textCard(self::photo(300, 450, 'png')));
        $this->assertFalse(BookCovers::textCard('not an image'));

        $flat = BookCovers::colourStats(self::textCard());
        $photo = BookCovers::colourStats(self::photo(600, 900));
        $this->assertLessThanOrEqual(BookCovers::CARD_MAX_COLOURS, $flat['colours']);
        $this->assertGreaterThanOrEqual(BookCovers::FLAT_BACKGROUND_SHARE, $flat['background_share']);
        $this->assertGreaterThan(BookCovers::CARD_MAX_COLOURS, $photo['colours']);
    }

    public function test_the_current_cover_is_a_placeholder_when_missing_tiny_or_a_card(): void
    {
        $covers = app(BookCovers::class);
        $this->assertSame([false, true, 'no cover'], array_values(array_intersect_key($covers->current($this->book('A', 'X')), array_flip(['exists', 'placeholder', 'reason']))));
        $this->assertTrue($covers->current($this->book('B', 'X', self::photo(120, 180)))['placeholder']);
        $this->assertSame('a generated text cover', $covers->current($this->book('C', 'X', self::textCard()))['reason']);
        $real = $covers->current($this->book('D', 'X', self::photo(400, 600)));
        $this->assertSame([true, 400, 600, false], [$real['exists'], $real['width'], $real['height'], $real['placeholder']]);
    }

    // --- books:covers ----------------------------------------------------------

    public function test_a_book_without_a_cover_gets_the_largest_portrait_cover_of_the_same_book(): void
    {
        $this->fakeCatalogues([
            self::OL_COVER => self::photo(500, 750),
            // Google's zoom=0 is larger but landscape: refused; zoom=1 too small.
            'https://books.google.com/books/content?id=g1&printsec=frontcover&img=1&zoom=0' => self::photo(1200, 800),
            self::GOOGLE_COVER => self::photo(128, 192),
            // Another author's "Dune": never downloaded.
            'https://books.google.com/books/content?id=g2' => self::photo(2000, 3000),
        ]);
        $book = $this->book();

        $this->artisan('books:covers')->expectsOutputToContain('1 new covers')->assertSuccessful();

        $this->assertSame([500, 750], $this->coverSize($book));
        $fresh = $book->fresh();
        $this->assertSame(BookCovers::SOURCE_CATALOGUE, $fresh->cover_source);
        $this->assertNotNull($fresh->cover_checked_at);
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), 'id=g2'));
        Bus::assertNotDispatched(PushBookToCalibre::class, "Calibre is not set up");

        // Checked once: the next run asks nothing.
        $sent = count(Http::recorded());
        $this->artisan('books:covers')->expectsOutputToContain('0 books')->assertSuccessful();
        $this->assertCount($sent, Http::recorded());
    }

    public function test_a_text_card_cover_is_replaced_and_a_calibre_book_is_pushed(): void
    {
        config(['novarr.calibre_web.url' => 'http://calibre.test', 'novarr.calibre_web.username' => 'novarr']);
        $this->fakeCatalogues([self::OL_COVER => self::photo(500, 750)]);
        $book = $this->book('Dune', 'Frank Herbert', self::textCard());

        $result = app(BookCovers::class)->check($book);

        $this->assertSame(['replaced', 'a generated text cover'], [$result['action'], $result['reason']]);
        $this->assertSame([500, 750], $this->coverSize($book));
        Bus::assertDispatched(PushBookToCalibre::class, fn($job) => $job->novelId === $book->id);
    }

    public function test_a_real_cover_is_upgraded_only_by_a_much_larger_one(): void
    {
        // Unknown origin: needs 2× the area.
        $this->fakeCatalogues([self::OL_COVER => self::photo(400, 600)]);
        $book = $this->book('Dune', 'Frank Herbert', self::photo(320, 480));
        $this->assertSame('kept', app(BookCovers::class)->check($book)['action'], '1.56× is not enough for a cover of unknown origin');

        // Nor for a catalogue's cover…
        $book->forceFill(['cover_source' => BookCovers::SOURCE_CATALOGUE])->save();
        $this->assertSame('kept', app(BookCovers::class)->check($book->fresh('file'))['action']);

        // …but the book's own edition needs only 1.5×.
        $this->images[self::isbnCover()] = self::photo(400, 604);
        $this->assertSame('replaced', app(BookCovers::class)->check($this->withEpub($book->fresh('file')))['action']);
        $this->assertSame([400, 604], $this->coverSize($book));

        // 2× and more replaces one of unknown origin.
        Cache::flush();
        $this->fakeCatalogues([self::OL_COVER => self::photo(800, 1200)]);
        $other = $this->book('Dune', 'Frank Herbert', self::photo(320, 480));
        $this->assertSame('replaced', app(BookCovers::class)->check($other)['action']);
    }

    public function test_the_owners_cover_is_never_replaced_and_modes_and_dry_runs_change_nothing(): void
    {
        $this->fakeCatalogues([self::OL_COVER => self::photo(800, 1200)]);
        $manual = $this->book('Dune', 'Frank Herbert', self::photo(120, 180), BookCovers::SOURCE_MANUAL);
        $this->assertSame(['skipped', 'the owner chose this cover'], array_slice(array_values(app(BookCovers::class)->check($manual)), 0, 2));

        $real = $this->book('Dune', 'Frank Herbert', self::photo(320, 480));
        $this->assertSame('skipped', app(BookCovers::class)->check($real, 'missing')['action']);
        $none = $this->book('Dune', 'Frank Herbert');
        $this->assertSame('skipped', app(BookCovers::class)->check($none, 'upgrade')['action']);

        $this->artisan('books:covers --dry-run')->expectsOutputToContain('[dry run]')->assertSuccessful();
        $this->assertNull($none->fresh()->file()->first());
        $this->assertNull($none->fresh()->cover_checked_at);

        // --missing leaves the real cover due for a full run.
        $this->artisan('books:covers --missing')->assertSuccessful();
        $this->assertNotNull($none->fresh()->file()->first());
        $this->assertNull($real->fresh()->cover_checked_at);
        $this->artisan('books:covers --id=' . $real->id)->assertSuccessful();
        $this->assertSame([800, 1200], $this->coverSize($real));
        $this->assertSame([120, 180], $this->coverSize($manual));
    }

    public function test_without_an_author_only_the_same_isbn_is_trusted(): void
    {
        $this->fakeCatalogues([self::OL_COVER => self::photo(500, 750)]);
        $book = $this->book('Dune', null);
        $this->assertSame(['kept', 'no catalogue cover of this book'], array_slice(array_values(app(BookCovers::class)->check($book)), 0, 2));
    }

    // --- The automatic choice ---------------------------------------------------

    private function verdict(string $ours, string $theirs, ?string $series = null, array $entry = [], bool $isbn = false, ?string $language = 'en'): ?string
    {
        $book = (new Novel())->forceFill(['name' => $ours, 'series' => $series]);

        return BookCovers::autoVerdict($book, ['title' => $theirs] + $entry, $isbn, $language);
    }

    public function test_the_automatic_choice_compares_titles_with_their_subtitles(): void
    {
        $different = BookCovers::REFUSED_TITLE;
        $this->assertSame('a different title', $different);
        $this->assertSame($different, $this->verdict('The Land: Founding', 'The Land: Monsters'));
        $this->assertSame($different, $this->verdict('The Land: Founding', 'The Land'));
        $this->assertNull($this->verdict('The Land: Founding', 'The Land: Founding'));
        $this->assertNull($this->verdict('The Land: Founding', 'The Land: Founding: A LitRPG Saga'));
        $this->assertSame($different, $this->verdict('Hyperion', 'The Fall of Hyperion'));
        $this->assertSame($different, $this->verdict('Dune', 'Dune Messiah'));
        $this->assertNull($this->verdict('Leviathan Wakes', 'Leviathan Wakes: The Expanse, Book 1', 'The Expanse'));
        $this->assertNull($this->verdict('Dune', 'Dune (Dune #1)'));

        // The same ISBN needs no title.
        $this->assertNull($this->verdict('Dune', 'Dune Messiah', isbn: true));
    }

    public function test_a_generic_subtitle_is_the_same_title(): void
    {
        $this->assertNull($this->verdict('Dune', 'Dune: A Novel'));
        $this->assertNull($this->verdict('Dune: A Science Fiction Novel', 'Dune'));
        $this->assertNull($this->verdict('Leviathan Wakes', 'Leviathan Wakes: The Expanse, Book 1'), 'a place in a series, the series unknown');
        $this->assertSame(BookCovers::REFUSED_TITLE, $this->verdict('Dune', 'Dune: The Battle of Arrakis'));
        $this->assertSame(BookCovers::REFUSED_TITLE, $this->verdict('The Land: Founding', 'The Land: Chaos Seeds, Book 8'), 'a generic subtitle does not stand for ours');
        $this->assertNull($this->verdict('Chapterhouse: Dune', 'Chapterhouse Dune'), 'the same words without the colon');
    }

    public function test_the_automatic_choice_refuses_box_sets_and_companion_editions(): void
    {
        $edition = 'a box set, collection or companion edition';
        $this->assertSame($edition, $this->verdict('Throne of Glass', 'Throne of Glass Box Set'));
        $this->assertSame($edition, $this->verdict('The Hunger Games', 'The Hunger Games: Movie Tie-in Edition'));
        $this->assertSame($edition, $this->verdict('Dune', 'Dune: The Graphic Novel, Book 1'));
        $this->assertSame($edition, $this->verdict('The Expanse', 'The Expanse: Books 1-3'));
        $this->assertSame($edition, $this->verdict('Throne of Glass', 'Throne of Glass Box Set', isbn: true), 'the ISBN does not excuse it');
        $this->assertNull($this->verdict('The Farseer Trilogy', 'The Farseer Trilogy'), 'the book is one itself');
    }

    public function test_the_automatic_choice_refuses_another_language(): void
    {
        $language = 'another language';
        $this->assertSame($language, $this->verdict('Dune', 'Dune', entry: ['language' => 'it']));
        $this->assertSame($language, $this->verdict('Dune', 'Dune', entry: ['language' => 'it'], isbn: true));
        $this->assertNull($this->verdict('Dune', 'Dune', entry: ['languages' => ['en', 'ko']]));
        $this->assertNull($this->verdict('Dune', 'Dune', entry: ['language' => null, 'languages' => []]));
        $this->assertNull($this->verdict('Dune', 'Dune', entry: ['language' => 'it'], language: null));
        $this->assertSame($language, $this->verdict('Dune', '듄', isbn: true, language: null), 'another script, whatever the languages say');
        $this->assertNull($this->verdict('듄', '듄', language: null));
    }

    public function test_the_language_is_read_from_the_epub(): void
    {
        $this->assertSame('it', BookCovers::languageOf($this->withEpub($this->book(), 'it-IT')));
        $this->assertNull(BookCovers::languageOf($this->book('No file')));
    }

    public function test_a_smaller_cover_of_the_right_title_beats_a_larger_one_of_the_series(): void
    {
        $this->fakeCatalogues([
            self::googleCover('monsters') => self::photo(1000, 1500),
            self::googleCover('founding') => self::photo(400, 600),
        ], [
            self::googleItem('monsters', 'The Land: Monsters', 'Aleron Kong'),
            self::googleItem('founding', 'The Land: Founding', 'Aleron Kong'),
        ], []);
        $book = $this->book('The Land: Founding', 'Aleron Kong');

        $this->assertSame('replaced', app(BookCovers::class)->check($book)['action']);
        $this->assertSame([400, 600], $this->coverSize($book));
    }

    public function test_the_books_own_edition_wins_when_it_is_tall_enough(): void
    {
        $this->fakeCatalogues([self::GOOGLE_COVER => self::photo(800, 1200), self::isbnCover() => self::photo(330, 500)]);
        $book = $this->withEpub($this->book());
        $this->assertSame('replaced', app(BookCovers::class)->check($book)['action']);
        $this->assertSame([330, 500], $this->coverSize($book));

        $this->images[self::isbnCover()] = self::photo(290, 440);
        $other = $this->withEpub($this->book());
        $this->assertSame('replaced', app(BookCovers::class)->check($other)['action']);
        $this->assertSame([800, 1200], $this->coverSize($other), 'its own is too small');
    }

    public function test_a_cover_a_series_sibling_wears_is_not_taken(): void
    {
        $bytes = self::photo(500, 750);
        $this->fakeCatalogues([self::OL_COVER => $bytes]);
        $sibling = $this->book('Dune Messiah');
        $name = "cover-{$sibling->id}-" . substr(sha1($bytes), 0, 16) . '.jpg';
        Storage::disk('public')->put($name, $bytes);
        $sibling->attachCover($name);
        $sibling->forceFill(['series' => 'Dune Chronicles'])->save();
        $book = $this->book();
        $book->forceFill(['series' => 'Dune Chronicles'])->save();

        $result = app(BookCovers::class)->check($book);
        $this->assertSame(['kept', 'no catalogue cover sure to be this edition'], [$result['action'], $result['reason']]);
        $this->assertNull($book->fresh()->file()->first());

        // Another series: nothing to do with it.
        $book->forceFill(['series' => 'Other'])->save();
        $this->assertSame('replaced', app(BookCovers::class)->check($book)['action']);
    }

    public function test_only_the_direct_isbn_cover_of_open_library_is_the_books_edition(): void
    {
        $this->fakeCatalogues([self::OL_COVER => self::photo(500, 750), self::isbnCover() => self::photo(330, 500)], [], [
            ['key' => '/works/OL1W', 'title' => 'Dune', 'author_name' => ['Frank Herbert'], 'cover_i' => 42, 'isbn' => [self::ISBN], 'language' => ['eng', 'kor']],
        ]);
        $candidates = app(BookCovers::class)->candidates($this->withEpub($this->book()));

        $this->assertSame([[750, false, true], [500, true, true]], array_map(fn($c) => [$c['height'], $c['isbn_match'], $c['auto']], $candidates));
        $this->assertSame(['Dune', null, ['en', 'ko']], [$candidates[0]['title'], $candidates[0]['language'], $candidates[0]['languages']]);
        $this->assertSame(['', null, []], [$candidates[1]['title'], $candidates[1]['language'], $candidates[1]['languages']]);
    }

    public function test_an_open_library_work_found_by_isbn_must_have_the_books_title(): void
    {
        $this->fakeCatalogues([self::OL_COVER => self::photo(500, 750), self::isbnCover() => self::photo(330, 500)], [], [
            ['key' => '/works/OL2W', 'title' => 'Arrakis', 'author_name' => ['Frank Herbert'], 'cover_i' => 42, 'isbn' => [self::ISBN]],
        ]);
        $candidates = app(BookCovers::class)->candidates($this->withEpub($this->book()));

        $this->assertSame([
            ['Arrakis', false, false, 'a different title'],
            ['', true, true, null],
        ], array_map(fn($c) => [$c['title'], $c['isbn_match'], $c['auto'], $c['auto_reason']], $candidates));
    }

    public function test_the_same_picture_twice_is_listed_once_with_the_better_verdict(): void
    {
        $bytes = self::photo(500, 750);
        $this->fakeCatalogues([self::googleCover('italian') => $bytes, self::googleCover('english') => $bytes], [
            self::googleItem('italian', 'Dune', 'Frank Herbert', ['language' => 'it', 'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => self::ISBN]]]),
            self::googleItem('english', 'Dune: A Novel', 'Frank Herbert', ['language' => 'en']),
        ], []);
        $candidates = app(BookCovers::class)->candidates($this->withEpub($this->book()));

        $this->assertCount(1, $candidates);
        $this->assertSame(self::googleCover('italian'), $candidates[0]['url'], 'the first is kept');
        $this->assertSame(['Dune: A Novel', 'en', [], true, true, null], array_map(
            fn($key) => $candidates[0][$key],
            ['title', 'language', 'languages', 'isbn_match', 'auto', 'auto_reason'],
        ));
    }

    // --- "Find a better cover" -------------------------------------------------

    public function test_the_owner_picks_a_cover_from_the_book_page(): void
    {
        $this->fakeCatalogues([self::OL_COVER => self::photo(500, 750), self::GOOGLE_COVER => self::photo(300, 450)]);
        $book = $this->book('Dune', 'Frank Herbert', self::photo(320, 480));

        $this->get(route('novels.show', $book->id))->assertOk()->assertSee(route('novels.covers', $book->id), false);
        $page = $this->get(route('novels.covers', $book->id))->assertOk();
        $page->assertSee('Open Library · 500×750')->assertSee('Google Books · 300×450')->assertSee('320×480');

        $this->post(route('novels.covers.choose', $book->id), ['choice' => 1])->assertRedirect(route('novels.show', $book->id));
        $this->assertSame([300, 450], $this->coverSize($book));
        $this->assertSame(BookCovers::SOURCE_MANUAL, $book->fresh()->cover_source, 'the owner\'s choice: never replaced by books:covers');

        $this->post(route('novels.covers.choose', $book->id), ['choice' => 9])->assertRedirect(route('novels.covers', $book->id))->assertSessionHas('error');
        $web = Novel::create(['name' => 'A Web Novel', 'status' => 0, 'group_id' => 1]);
        $this->get(route('novels.covers', $web->id))->assertNotFound();
    }

    public function test_the_chooser_still_offers_what_the_automatic_choice_refuses(): void
    {
        $this->fakeCatalogues([
            self::googleCover('messiah') => self::photo(800, 1200),
            self::googleCover('box') => self::photo(600, 900),
            self::googleCover('italian') => self::photo(400, 600),
        ], [
            self::googleItem('messiah', 'Dune Messiah', 'Frank Herbert', ['language' => 'en']),
            self::googleItem('box', 'Dune Box Set', 'Frank Herbert', ['language' => 'en']),
            self::googleItem('italian', 'Dune', 'Frank Herbert', ['language' => 'it']),
        ], []);
        $book = $this->withEpub($this->book());

        $this->assertSame([
            ['Dune Messiah', false, 'a different title'],
            ['Dune Box Set', false, 'a box set, collection or companion edition'],
            ['Dune', false, 'another language'],
        ], array_map(fn($c) => [$c['title'], $c['auto'], $c['auto_reason']], app(BookCovers::class)->chooserCandidates($book)));
        $this->assertSame(['kept', 'no catalogue cover sure to be this edition'], array_slice(array_values(app(BookCovers::class)->check($book)), 0, 2));

        $this->post(route('novels.covers.choose', $book->id), ['choice' => 1])->assertRedirect(route('novels.show', $book->id));
        $this->assertSame([600, 900], $this->coverSize($book));
        $this->assertSame(BookCovers::SOURCE_MANUAL, $book->fresh()->cover_source);
    }

    public function test_an_uploaded_cover_on_the_edit_page_is_the_owners(): void
    {
        $book = $this->book('Dune', 'Frank Herbert');
        $this->put(route('novels.update', $book->id), [
            'name' => 'Dune',
            'image' => \Illuminate\Http\UploadedFile::fake()->image('mine.jpg', 400, 600),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(BookCovers::SOURCE_MANUAL, $book->fresh()->cover_source);
    }
}
