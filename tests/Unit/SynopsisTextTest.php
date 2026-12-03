<?php

namespace Tests\Unit;

use App\Support\SynopsisText;
use PHPUnit\Framework\TestCase;

/**
 * The edit form's synopsis: stored HTML shown as plain paragraphs, and back.
 */
class SynopsisTextTest extends TestCase
{
    public function testStoredHtmlIsShownAsReadableParagraphs(): void
    {
        $html = "<p>The <em>last</em> heir &amp; her &quot;sword&quot;.</p>\n<p>Line one<br>line&nbsp;two</p>";

        $this->assertSame("The last heir & her \"sword\".\n\nLine one\nline two", SynopsisText::toPlain($html));
    }

    public function testPlainTextKeepsItsOwnLineBreaks(): void
    {
        $this->assertSame("First paragraph.\n\nSecond, a < b.", SynopsisText::toPlain("First paragraph.\r\n\r\n\r\n  Second, a &lt; b.  "));
    }

    public function testInHtmlSourceNewlinesAreOnlySpacing(): void
    {
        $this->assertSame('One sentence that wraps.', SynopsisText::toPlain("<p>One sentence\n that wraps.</p>"));
        $this->assertSame("A\n\nB", SynopsisText::toPlain('<div><h3>A</h3><ul><li>B</li></ul></div>'));
    }

    public function testUnchangedTextKeepsTheStoredHtmlByteForByte(): void
    {
        $stored = "<p>The <strong>sky</strong> &mdash; burns.</p>\n<p>Again<br/>and again</p>";
        $shown = SynopsisText::toPlain($stored);

        $this->assertSame($stored, SynopsisText::fromForm($shown, $stored));
        // As a browser sends it: \r\n line endings.
        $this->assertSame($stored, SynopsisText::fromForm(str_replace("\n", "\r\n", $shown) . "\r\n", $stored));
    }

    public function testEditedTextBecomesEscapedParagraphs(): void
    {
        $stored = '<p>Old synopsis.</p>';

        $this->assertSame("<p>New first line<br>and its second.</p>\n<p>A new paragraph.</p>", SynopsisText::fromForm("New first line\r\nand its second.\r\n\r\nA new paragraph.", $stored));
    }

    public function testEmptyStaysEmpty(): void
    {
        $this->assertNull(SynopsisText::fromForm(null, null));
        $this->assertNull(SynopsisText::fromForm('', null));
        $this->assertSame('', SynopsisText::fromForm('', ''));
        $this->assertSame('', SynopsisText::toPlain(null));
        $this->assertSame('', SynopsisText::toHtml("  \n "));
        $this->assertNull(SynopsisText::fromForm("  \r\n", '<p>Cleared by the owner.</p>'), 'cleared: no synopsis');
    }

    public function testNoScriptOrAttributeComesThrough(): void
    {
        $html = SynopsisText::fromForm("<script>alert(1)</script>\n\n<p onclick=\"x()\">Hi</p> <img src=x onerror=y>", '<p>Before.</p>');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<p onclick', $html);
        $this->assertSame("<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>\n<p>&lt;p onclick=&quot;x()&quot;&gt;Hi&lt;/p&gt; &lt;img src=x onerror=y&gt;</p>", $html);
        // A stored script is not shown as text to keep either.
        $this->assertSame('Shown.', SynopsisText::toPlain('<script>bad()</script><p>Shown.</p>'));
    }
}
