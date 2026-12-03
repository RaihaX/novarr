<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Polling endpoints that answer a page's panel (GET /readers/now: an HTML
 * fragment; GET /activity/downloads: JSON) look broken when someone opens
 * them in the address bar. This tells the two apart, erring on the side of
 * the panel: only a request the browser marks as a top-level navigation
 * (Sec-Fetch-Mode: navigate or Sec-Fetch-Dest: document) and that carries
 * none of the background markers counts as a person's visit. A browser too
 * old to send Sec-Fetch-* headers gets the panel, as before.
 */
final class PanelRequest
{
    /** Sent by partials/refresh-sections.blade.php with every refresh. */
    public const HEADER = 'X-Novarr-Panel';

    public static function isDirectVisit(Request $request): bool
    {
        if ($request->hasHeader(self::HEADER) || $request->ajax() || $request->wantsJson()) {
            return false;
        }

        return strtolower((string) $request->header('Sec-Fetch-Mode')) === 'navigate'
            || strtolower((string) $request->header('Sec-Fetch-Dest')) === 'document';
    }
}
