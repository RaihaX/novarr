<?php

namespace App\Support;

use App\Sources\SuwayomiSource;

/**
 * A series' source as readers see it ("novelfire.net"): its URL's host
 * without "www.". A host on the owner's own network (an IP address, v4 or
 * v6, "localhost" or a name with no dot) is never printed: the source's own
 * name when the series' record gives one (the Suwayomi source it came
 * through, from the cached source list: no request), else "Local server".
 * The one place this is decided: the book page, Home and the new-chapters
 * email use it.
 */
final class SourceLabel
{
    public const LOCAL = 'Local server';

    /**
     * The label of a source URL: its host (no "www."), or for a local host
     * $localName, else LOCAL. Null when it is no web address (book://,
     * comic://: the library's own) or has no host. Pure.
     */
    public static function forUrl(?string $url, ?string $localName = null): ?string
    {
        $host = is_string($url) && preg_match('#^https?://#i', $url) ? parse_url($url, PHP_URL_HOST) : null;
        if (!is_string($host) || $host === '') {
            return null;
        }
        if (static::isLocalHost($host)) {
            $localName = trim((string) $localName);

            return $localName !== '' ? $localName : self::LOCAL;
        }

        return preg_replace('/^www\./i', '', $host);
    }

    /**
     * A host only the owner's network knows: an IP address (v4, or v6 with
     * or without its brackets), "localhost", or a single label ("nas",
     * "suwayomi"). Pure.
     */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim(trim($host), '[]'));
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        // "localhost." and other names with only a trailing dot are one label too.
        return !str_contains(rtrim($host, '.'), '.');
    }

    /** A series' source label: forUrl() of its URL, naming its Suwayomi source when the record says which. */
    public static function forNovel(object $novel): ?string
    {
        $ref = $novel->source_ref ?? null;
        $name = SuwayomiSource::validSourceId(is_scalar($ref) ? (string) $ref : null)
            ? SuwayomiSource::cachedSourceName((string) $ref)
            : null;

        return static::forUrl((string) ($novel->translator_url ?? ''), $name);
    }
}
