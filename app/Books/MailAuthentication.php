<?php

namespace App\Books;

use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\IMessage;

/**
 * Did an email to the books address really come from its From address?
 *
 * Cloudflare Email Routing checks SPF, DKIM and DMARC before it runs the
 * Worker, and puts an Authentication-Results header (RFC 8601) above the
 * headers the email came with. The Worker posts the raw email, so the result
 * arrives here with it. Of the three only DMARC speaks for the From address:
 * SPF and DKIM can pass for a domain of the forger's own.
 *
 * Only the FIRST such header counts, and only when mx.cloudflare.net wrote
 * it. Any later one can be the sender's own invention.
 */
final class MailAuthentication
{
    private const AUTHSERV_ID = 'mx.cloudflare.net';

    /** One From address, and Cloudflare's DMARC check passed for its domain. */
    public static function fromIsVerified(IMessage $message): bool
    {
        $results = self::dmarcResults($message);
        $domain = self::fromDomain($message);
        if ($domain === null || $results === null || $results === []) {
            return false;
        }

        foreach ($results as $result) {
            if ($result['result'] !== 'pass') {
                return false;
            }
            // The domain checked, when it is named: the From one or the one above it.
            $checked = $result['from'];
            if ($checked !== null && $domain !== $checked && !str_ends_with($domain, '.' . $checked)) {
                return false;
            }
        }

        return true;
    }

    /** The DMARC result in one word for the log ("pass", "fail", "none"…); null without a result of Cloudflare's. */
    public static function dmarc(IMessage $message): ?string
    {
        $results = self::dmarcResults($message);

        return $results ? implode(',', array_unique(array_column($results, 'result'))) : null;
    }

    /**
     * The domain of the From address; null when the email has several From
     * headers or addresses (it is then unclear which one was checked).
     */
    private static function fromDomain(IMessage $message): ?string
    {
        $headers = array_filter($message->getRawHeaders(), fn($h) => strcasecmp(trim((string) $h[0]), 'From') === 0);
        $header = $message->getHeader('From');
        if (count($headers) !== 1 || !$header instanceof AddressHeader || count($header->getAddresses()) !== 1) {
            return null;
        }
        $email = strtolower((string) $header->getEmail());
        $at = strrpos($email, '@');

        return $at === false || $at === strlen($email) - 1 ? null : substr($email, $at + 1);
    }

    /**
     * @return array<int, array{result: string, from: ?string}>|null null = no readable header of Cloudflare's
     */
    private static function dmarcResults(IMessage $message): ?array
    {
        $value = null;
        foreach ($message->getRawHeaders() as $header) {
            if (strcasecmp(trim((string) $header[0]), 'Authentication-Results') === 0) {
                $value = (string) $header[1];
                break;
            }
        }
        $parts = $value === null ? null : self::split($value);
        if ($parts === null) {
            return null;
        }
        // "mx.cloudflare.net", or with the format's version: "mx.cloudflare.net 1".
        if (strtolower(strtok((string) array_shift($parts), " \t\r\n") ?: '') !== self::AUTHSERV_ID) {
            return null;
        }

        $results = [];
        foreach ($parts as $part) {
            if (preg_match('~^\s*dmarc\s*(?:/\s*\d+\s*)?=\s*([a-z]+)(?=\s|$)~i', $part, $m)) {
                $results[] = [
                    'result' => strtolower($m[1]),
                    'from' => preg_match('~\sheader\.from\s*=\s*(\S+)~i', $part, $d) ? strtolower(rtrim($d[1], '.')) : null,
                ];
            }
        }

        return $results;
    }

    /**
     * The header's parts between semicolons, comments removed. Text in
     * quotes or comments can come from the sender, so a semicolon there never
     * starts a part. Null when a quote or comment is left open.
     *
     * @return string[]|null
     */
    private static function split(string $value): ?array
    {
        $parts = [''];
        $depth = 0;
        $quoted = false;
        for ($i = 0, $length = strlen($value); $i < $length; $i++) {
            $char = $value[$i];
            if ($char === '\\' && ($quoted || $depth > 0)) {
                $i++;
            } elseif ($quoted) {
                if ($char === '"') {
                    $quoted = false;
                } else {
                    $parts[count($parts) - 1] .= preg_match('/[\w.@+-]/', $char) ? $char : '?';
                }
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                if (--$depth < 0) {
                    return null;
                }
                $parts[count($parts) - 1] .= ' ';
            } elseif ($depth > 0) {
                continue;
            } elseif ($char === '"') {
                $quoted = true;
            } elseif ($char === ';') {
                $parts[] = '';
            } else {
                $parts[count($parts) - 1] .= $char;
            }
        }

        return $quoted || $depth > 0 ? null : $parts;
    }
}
