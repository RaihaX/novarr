<?php

namespace App\Support;

/**
 * A series' synopsis on the edit form: stored as HTML (shown raw after
 * sanitizeSynopsisHtml()), edited as plain text. The form shows readable
 * paragraphs; on save an untouched text keeps the stored HTML byte for byte
 * (its inline tags included), and an edited one is stored as escaped
 * paragraphs, so nothing typed there can become markup.
 */
final class SynopsisText
{
    /** Block tags whose start or end begins a new paragraph. */
    private const BLOCKS = 'p|div|li|ul|ol|h[1-6]|blockquote|section|article|tr';

    /**
     * The stored synopsis as the text the form shows: one paragraph per
     * block, a blank line between them, line breaks kept, entities decoded.
     * Plain text (no tags) keeps its own line breaks; in HTML they are
     * spacing only, as on the series page.
     */
    public static function toPlain(?string $html): string
    {
        $text = self::lines((string) $html);
        if (trim($text) === '') {
            return '';
        }

        if (preg_match('/<\/?[a-z!][^>]*>/i', $text)) {
            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
            $text = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1\s*>/is', '', $text) ?? $text;
            $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
            $text = preg_replace('/<\/?(?:' . self::BLOCKS . ')\b[^>]*>/i', "\n\n", $text) ?? $text;
            $text = strip_tags($text);
        }

        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        // Each line trimmed of spacing, runs of blank lines down to one.
        $lines = array_map(fn ($line) => trim(preg_replace('/[ \t]+/u', ' ', $line) ?? $line), explode("\n", $text));
        $text = preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '';

        return trim($text);
    }

    /**
     * Plain text as stored HTML: a <p> per paragraph (paragraphs split by a
     * blank line), a <br> per line break inside one, every character
     * escaped. '' for nothing.
     */
    public static function toHtml(?string $text): string
    {
        $text = trim(self::lines((string) $text));
        if ($text === '') {
            return '';
        }

        $paragraphs = preg_split("/\n[ \t]*\n\s*/", $text) ?: [];

        return implode("\n", array_map(function (string $paragraph) {
            $lines = array_map(fn ($line) => htmlspecialchars(trim($line), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), explode("\n", trim($paragraph)));

            return '<p>' . implode('<br>', $lines) . '</p>';
        }, $paragraphs));
    }

    /**
     * What to store for the form's text: the stored value itself when the
     * owner left the text as shown (null stays null), else the new text as
     * paragraphs (null when it was cleared).
     */
    public static function fromForm(?string $posted, ?string $stored): ?string
    {
        if (self::same($posted, self::toPlain($stored))) {
            return $stored;
        }
        $html = self::toHtml($posted);

        return $html === '' ? null : $html;
    }

    /** The same text once line endings and surrounding space are set aside (a browser sends \r\n). */
    private static function same(?string $a, string $b): bool
    {
        return trim(self::lines((string) $a)) === trim(self::lines($b));
    }

    private static function lines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
