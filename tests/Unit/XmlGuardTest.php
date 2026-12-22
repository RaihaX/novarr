<?php

namespace Tests\Unit;

use App\Books\XmlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which documents App\Books\XmlGuard keeps from the XML parser. */
class XmlGuardTest extends TestCase
{
    private const DECLARED = '<!DOCTYPE a [<!ENTITY e "x">]><a>&e;</a>';

    public static function documents(): array
    {
        $utf16 = fn(string $xml, string $to = 'UTF-16LE') => mb_convert_encoding($xml, $to, 'UTF-8');

        return [
            'no doctype' => [false, '<?xml version="1.0" encoding="UTF-8"?><a/>'],
            'html doctype' => [false, "\xEF\xBB\xBF<?xml version=\"1.0\"?>\n<!DOCTYPE html>\n<html/>"],
            'public doctype' => [false, '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd"><html/>'],
            'a subset without entities' => [false, '<!DOCTYPE a [<!ELEMENT a ANY>]><a/>'],
            'the words in the text only' => [false, '<!DOCTYPE html><html><![CDATA[<!DOCTYPE a [<!ENTITY e "x">]]]></html>'],
            'a doctype in a comment only' => [false, '<!-- ' . self::DECLARED . ' --><a/>'],
            'utf-16 without one' => [false, "\xFF\xFE" . $utf16('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE html><a/>')],
            'windows-1252' => [false, '<?xml version="1.0" encoding="windows-1252"?><a/>'],
            'empty' => [false, ''],
            'not xml' => [false, 'hello'],

            'an entity' => [true, self::DECLARED],
            'a parameter entity' => [true, "<!DOCTYPE a [\n<!ENTITY\t% p 'x'>\n%p;]><a/>"],
            'after a system id with a bracket' => [true, '<!DOCTYPE a SYSTEM "a>b" [<!ENTITY e "x">]><a/>'],
            'after a comment that looks like the root' => [true, '<?xml version="1.0"?><!-- <a> --><?pi <a>?>' . self::DECLARED],
            'after a very long comment' => [true, '<!--' . str_repeat(' ', 300_000) . '-->' . self::DECLARED],
            'after a very long subset' => [true, '<!DOCTYPE a [' . str_repeat(' ', 300_000) . '<!ENTITY e "x">]><a/>'],
            'after a bracket in a declaration' => [true, '<!DOCTYPE a [<!ATTLIST a b CDATA "]>"><!ENTITY e "x">]><a/>'],
            'utf-16 with a mark' => [true, "\xFF\xFE" . $utf16(self::DECLARED)],
            'utf-16 without a mark' => [true, $utf16('<?xml version="1.0"?>' . self::DECLARED, 'UTF-16BE')],
            'utf-7 hides it' => [true, '<?xml version="1.0" encoding="UTF-7"?>+ADwAIQ-DOCTYPE a +AFs-+ADwAIQ-ENTITY e +ACI-x+ACIAPgBdAD4-<a/>'],
            'ebcdic hides it' => [true, "\x4C\x6F\xA7\x94\x93"],
        ];
    }

    #[DataProvider('documents')]
    public function test_declares_entities(bool $expected, string $xml): void
    {
        $this->assertSame($expected, XmlGuard::declaresEntities($xml));
    }

    public function test_without_doctype_drops_the_declarations_only(): void
    {
        $this->assertSame('<?xml version="1.0"?><a>&e;</a>', XmlGuard::withoutDoctype('<?xml version="1.0"?>' . self::DECLARED));
        $this->assertSame('<a>[x]></a>', XmlGuard::withoutDoctype('<!DOCTYPE a [<!-- it\'s ]> --><!ENTITY e "]>"> ] ><a>[x]></a>'));
        $this->assertSame('<html/>', XmlGuard::withoutDoctype('<!DOCTYPE html><html/>'));
        $this->assertSame('<a/>', XmlGuard::withoutDoctype('<a/>'));
        $long = '<!DOCTYPE a [' . str_repeat("<!ENTITY e 'x'>\n", 50_000) . ']><a/>';
        $this->assertSame('<a/>', XmlGuard::withoutDoctype($long));
    }
}
