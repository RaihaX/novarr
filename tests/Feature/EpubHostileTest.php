<?php

namespace Tests\Feature;

use App\Books\Epub;
use App\Books\EpubException;
use App\NovelRequest;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EpubBuilder;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * ePubs made to fill the memory: a few hundred bytes of entities that name
 * each other (App\Books\XmlGuard), and documents that unpack to far more
 * than the file (novarr.books.max_text_mb / max_documents). They come from
 * any reader or email, so they are refused with a reason, never a 500.
 */
class EpubHostileTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private User $reader;
    private string $booksDir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        Http::fake(['*' => Http::response([])]);
        $this->booksDir = sys_get_temp_dir() . '/novarr-books-' . uniqid();
        config(['novarr.books.path' => $this->booksDir]);
        $this->enableSignIn();
        $this->reader = $this->makeReader();
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        File::deleteDirectory($this->booksDir);
        parent::tearDown();
    }

    /** Declarations that grow &g; to 100 million characters. */
    private static function bomb(): string
    {
        $out = '<!ENTITY a "' . str_repeat('a', 100) . '">';
        foreach (range('b', 'g') as $name) {
            $out .= "<!ENTITY {$name} \"" . str_repeat('&' . chr(ord($name) - 1) . ';', 10) . '">';
        }

        return $out;
    }

    /** The builder's ePub with entries rewritten: name => fn(old bytes): new bytes. */
    private function epub(array $changes): string
    {
        $path = EpubBuilder::epub3();
        $zip = new \ZipArchive();
        $zip->open($path);
        foreach ($changes as $name => $change) {
            $bytes = $change((string) $zip->getFromName($name));
            $zip->addFromString($name, $bytes);
        }
        $zip->close();

        return $path;
    }

    private function bombInTheOpf(): string
    {
        return $this->epub(['OEBPS/content.opf' => fn($xml) => str_replace(
            ['<package ', 'The Quiet Orchard'],
            ['<!DOCTYPE package [' . self::bomb() . ']><package ', '&g;'],
            $xml
        )]);
    }

    private function assertRefused(string $path, string $why): void
    {
        $before = memory_get_usage();
        memory_reset_peak_usage();
        try {
            $epub = Epub::open($path);
            $title = $epub->metadata()['title'];
            $epub->chapters();
            $this->fail('Not refused; the title has ' . strlen((string) $title) . ' characters.');
        } catch (EpubException $e) {
            $this->assertStringContainsString($why, $e->getMessage());
        }
        $this->assertLessThan(50 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    private function upload(string $file)
    {
        return $this->asSignedIn($this->reader)->from('/books/upload')->post('/books/upload', [
            'epub' => new UploadedFile($file, 'book.epub', 'application/epub+zip', null, true),
        ]);
    }

    public function test_an_entity_bomb_in_the_package_is_refused(): void
    {
        $this->assertRefused($this->bombInTheOpf(), 'no readable package document');
    }

    public function test_an_entity_bomb_in_the_container_or_the_contents_is_not_read(): void
    {
        $bomb = fn($root) => fn($xml) => preg_replace("/<{$root} /", "<!DOCTYPE {$root} [" . self::bomb() . "]><{$root} ", $xml, 1);
        $epub = Epub::open($this->epub(['META-INF/container.xml' => $bomb('container'), 'OEBPS/nav.xhtml' => $bomb('html')]));

        // The .opf is found by its name, and the chapters go by the documents' own headings.
        $this->assertSame('The Quiet Orchard', $epub->metadata()['title']);
        $this->assertNotContains('Part One — 1', array_column($epub->chapters(), 'label'));
    }

    public function test_an_entity_bomb_in_a_chapter_does_not_expand(): void
    {
        $path = $this->epub(['OEBPS/text/ch1.xhtml' => fn($xml) => str_replace(
            ['<!DOCTYPE html>', 'First '],
            ['<!DOCTYPE html [' . self::bomb() . ']>', 'First &g; '],
            $xml
        )]);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $chapters = Epub::open($path)->chapters();

        $html = implode('', array_column($chapters, 'html'));
        $this->assertStringContainsString('First', $html);
        $this->assertLessThan(10_000, strlen($html));
        $this->assertStringNotContainsString(']&gt;', $html, 'the declarations are not shown as text');
        $this->assertLessThan(50 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function test_a_plain_xhtml_doctype_still_imports(): void
    {
        $dtd = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">';
        $plain = Epub::open(EpubBuilder::epub3())->chapters();
        $epub = Epub::open($this->epub(array_fill_keys(
            ['OEBPS/text/ch1.xhtml', 'OEBPS/text/ch2-3.xhtml'],
            fn($xml) => str_replace('<!DOCTYPE html>', $dtd, $xml)
        )));

        $this->assertSame('The Quiet Orchard', $epub->metadata()['title']);
        $this->assertSame($plain, $epub->chapters());
        $this->assertGreaterThan(2, count($plain));
    }

    public function test_a_chapter_that_declares_a_harmless_entity_still_imports(): void
    {
        $plain = Epub::open(EpubBuilder::epub3())->chapters();
        $epub = Epub::open($this->epub(['OEBPS/text/ch1.xhtml' => fn($xml) => str_replace(
            ['<!DOCTYPE html>', 'First '],
            ['<!DOCTYPE html [<!-- it\'s one --><!ENTITY nbsp "&#160;"><!ENTITY gt2 "]>">]>', 'First&nbsp;'],
            $xml
        )]));

        $chapters = $epub->chapters();
        $this->assertSame(array_column($plain, 'label'), array_column($chapters, 'label'));
        $text = fn($list) => str_replace("\u{a0}", ' ', html_entity_decode(strip_tags(implode('', array_column($list, 'html'))), ENT_QUOTES | ENT_HTML5));
        $this->assertSame($text($plain), $text($chapters));
    }

    public function test_too_much_text_is_refused_by_the_sizes_the_zip_lists(): void
    {
        config(['novarr.books.max_text_mb' => 1]);
        $this->assertRefused($this->epub(['OEBPS/text/ch1.xhtml' => fn($xml) => $xml . str_repeat(' ', 2 * 1024 * 1024)]), 'too big to read here (more than 1 MB unpacked)');
    }

    public function test_a_zip_that_lies_about_its_sizes_is_stopped_while_reading(): void
    {
        config(['novarr.books.max_text_mb' => 1]);
        $path = $this->epub(['OEBPS/text/ch1.xhtml' => fn($xml) => $xml . str_repeat(' ', 2 * 1024 * 1024)]);
        // Every size listed (local headers and the directory) says 10 bytes for that entry.
        $bytes = file_get_contents($path);
        $size = pack('V', strlen((string) (function () use ($path) {
            $zip = new \ZipArchive();
            $zip->open($path);

            return $zip->getFromName('OEBPS/text/ch1.xhtml');
        })()));
        $this->assertGreaterThan(0, substr_count($bytes, $size));
        file_put_contents($path, str_replace($size, pack('V', 10), $bytes));

        $epub = Epub::open($path); // the listed sizes are small: opened
        $this->expectException(EpubException::class);
        $this->expectExceptionMessage('too big to read here');
        $epub->chapters();
    }

    public function test_too_many_documents_are_refused(): void
    {
        config(['novarr.books.max_documents' => 3]);
        $this->assertRefused(EpubBuilder::epub3(), 'too many files to read here (4; the limit is 3)');
    }

    public function test_a_bare_ampersand_in_the_package_or_the_contents_still_imports(): void
    {
        $epub = Epub::open($this->epub([
            'OEBPS/content.opf' => fn($xml) => str_replace('The Quiet Orchard', 'Facts & Figures &amp; R&D &#8212; x', $xml),
            'OEBPS/nav.xhtml' => fn($xml) => str_replace('>Two<', '>Two & a half<', $xml),
        ]));

        $this->assertSame("Facts & Figures & R&D \u{2014} x", $epub->metadata()['title']);
        $this->assertStringContainsString('Two & a half', implode('|', array_column($epub->chapters(), 'label')));
        $this->assertNull($epub->repeatedPlaceholder());
    }

    public function test_an_entity_bomb_with_a_bare_ampersand_is_still_refused(): void
    {
        $this->assertRefused($this->epub(['OEBPS/content.opf' => fn($xml) => str_replace(
            ['<package ', 'The Quiet Orchard'],
            ['<!DOCTYPE package [' . self::bomb() . ']><package ', 'A & B &g;'],
            $xml
        )]), 'no readable package document');
    }

    public function test_a_book_whose_pages_are_an_error_message_is_refused(): void
    {
        $error = fn() => 'sorry something went wrong loading your content. Try paging forward.';
        $this->upload($this->epub([
            'OEBPS/text/part1.xhtml' => $error,
            'OEBPS/text/ch1.xhtml' => $error,
            'OEBPS/text/ch2-3.xhtml' => $error,
        ]))->assertRedirect('/books/upload');

        $this->assertStringContainsString('something went wrong loading your content', implode(' ', session('errors')->all()));
        $this->assertSame(0, \App\NovelRequest::count());
    }

    public function test_picture_pages_that_share_the_books_title_are_not_an_error_message(): void
    {
        $page = fn() => '<html><head><title>A Long Title of Many Words</title></head><body><img src="../img/x.png"/></body></html>';
        $epub = Epub::open($this->epub(array_fill_keys(['OEBPS/text/title.xhtml', 'OEBPS/text/part1.xhtml', 'OEBPS/text/ch1.xhtml'], $page)));

        $this->assertNull($epub->repeatedPlaceholder());
    }

    public function test_the_upload_page_says_why_and_keeps_nothing(): void
    {
        $this->upload($this->bombInTheOpf())->assertRedirect('/books/upload')->assertSessionHasErrors('epub');

        config(['novarr.books.max_documents' => 3]);
        $this->upload(EpubBuilder::epub3())->assertRedirect('/books/upload')->assertSessionHasErrors('epub');
        $this->assertStringContainsString('too many files', session('errors')->first('epub'));
        $this->assertSame(0, NovelRequest::count());
    }

    public function test_the_upload_api_answers_422(): void
    {
        $response = $this->asToken($this->tokenFor($this->reader))->post('/api/v1/books/uploads', [
            'epub' => new UploadedFile($this->bombInTheOpf(), 'book.epub', 'application/epub+zip', null, true),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $this->assertStringContainsString('no readable package document', $response->getContent());
    }
}
