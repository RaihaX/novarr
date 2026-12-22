<?php

namespace App\Books;

/**
 * Keeps entity bombs away from the XML parser. A document of a few hundred
 * bytes can declare entities that name each other ("billion laughs") and
 * grow to gigabytes when its text is read; an ePub comes from any reader or
 * any email, so a document that declares an entity at all is never parsed
 * as XML (App\Books\Epub refuses it, App\Books\EpubHtml reads it as HTML,
 * where declarations are ignored).
 *
 * Only the text before the root element is looked at, as the parser would
 * read it. What cannot be read here with certainty (an unusual encoding,
 * which could hide a declaration) counts as declaring one. Pure.
 */
final class XmlGuard
{
    /** Encodings in which "<", "!", "[" and letters are the ASCII bytes, so the text can be searched as it is. */
    private const ASCII_BASED = '/^(?:utf-?8|(?:us-)?ascii|iso-?8859-\d{1,2}|iso_8859-\d{1,2}|latin-?\d{1,2}|(?:windows|cp)-?(?:125\d|874|93[26]|949|950)|windows-31j|macintosh|koi8-[ru]|tis-620|shift[_-]?jis|sjis|euc-(?:jp|kr|cn|tw)|gb2312|gbk|gb18030|big5)$/i';

    /**
     * Does its DOCTYPE declare entities ("<!DOCTYPE x [ <!ENTITY … ]>",
     * parameter entities included)? A plain "<!DOCTYPE html>" or one that
     * only names a public DTD does not.
     */
    public static function declaresEntities(string $xml): bool
    {
        $text = self::utf8($xml);
        if ($text === null) {
            return true;
        }
        $at = self::doctype($text);
        // Past the name and any quoted ids: "[" opens declarations, ">" ends a plain doctype.
        if ($at === null || (preg_match(self::DOCTYPE_HEAD, $text, $m, 0, $at) === 1 && str_ends_with($m[0], '>'))) {
            return false;
        }

        // To the end of the text, not to the "]": a literal "<!ENTITY" can only
        // follow in a comment or CDATA, and guessing where the "]" is could be fooled.
        return stripos($text, '<!ENTITY', $at) !== false;
    }

    /**
     * The document (as UTF-8) without its DOCTYPE, for the HTML parser: that
     * one ends a DOCTYPE at the first ">", and would show the rest of the
     * declarations ("]>") as a paragraph of the chapter.
     */
    public static function withoutDoctype(string $xml): string
    {
        $text = self::utf8($xml) ?? $xml;
        $at = self::doctype($text);
        if ($at === null || preg_match(self::DOCTYPE_HEAD, $text, $head, 0, $at) !== 1) {
            return $text;
        }
        $end = $at + strlen($head[0]);
        if (str_ends_with($head[0], '[')) {
            if (preg_match('/\G(?:[^\]"\'<]++|"[^"]*+"|\'[^\']*+\'|<!--.*?-->|<)*+\]\s*>/s', $text, $body, 0, $end) !== 1) {
                return $text;
            }
            $end += strlen($body[0]);
        }

        return substr($text, 0, $at) . substr($text, $end);
    }

    private const DOCTYPE_HEAD = '/\G<!DOCTYPE(?:[^\[>"\']++|"[^"]*+"|\'[^\']*+\')*+[\[>]/i';

    /** Where the DOCTYPE starts: after white space, comments and processing instructions; null when there is none. */
    private static function doctype(string $text): ?int
    {
        $at = 0;
        while (true) {
            $at += strspn($text, " \t\r\n", $at);
            $close = match (true) {
                substr_compare($text, '<?', $at, 2) === 0 => '?>',
                substr_compare($text, '<!--', $at, 4) === 0 => '-->',
                default => null,
            };
            if ($close === null) {
                return substr_compare($text, '<!DOCTYPE', $at, 9, true) === 0 ? $at : null;
            }
            $end = strpos($text, $close, $at + ($close === '-->' ? 4 : 2));
            if ($end === false) {
                return null; // never closed: no parser reads past it
            }
            $at = $end + strlen($close);
        }
    }

    /** The text in a form that can be searched (UTF-16 converted, a byte order mark dropped), or null when it cannot be vouched for. */
    private static function utf8(string $xml): ?string
    {
        $head = substr($xml, 0, 4);
        $utf16 = match (true) {
            str_starts_with($head, "\xFF\xFE") && $head !== "\xFF\xFE\0\0" => ['UTF-16LE', 2],
            str_starts_with($head, "\xFE\xFF") => ['UTF-16BE', 2],
            $head === "<\0?\0" => ['UTF-16LE', 0],
            $head === "\0<\0?" => ['UTF-16BE', 0],
            default => null,
        };
        if ($utf16 !== null) {
            $xml = mb_convert_encoding(substr($xml, $utf16[1]), 'UTF-8', $utf16[0]);
        } elseif (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        // UTF-32, EBCDIC and the like.
        if (str_contains(substr($xml, 0, 4), "\0") || str_starts_with($xml, "\x4C\x6F\xA7\x94")) {
            return null;
        }

        // The parser changes to the encoding the declaration names (UTF-7 writes "<" as "+ADw-").
        $declaration = str_starts_with($xml, '<?xml') ? substr($xml, 0, (int) strpos($xml, '?>')) : '';
        preg_match_all('/encoding\s*=\s*["\']([^"\']*)/i', $declaration, $m);
        foreach ($m[1] as $encoding) {
            $encoding = trim($encoding);
            if (!preg_match(self::ASCII_BASED, $encoding) && !($utf16 !== null && preg_match('/^utf-?16(?:le|be)?$/i', $encoding))) {
                return null;
            }
        }

        return $xml;
    }
}
