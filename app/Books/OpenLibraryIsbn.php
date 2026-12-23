<?php

namespace App\Books;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Does Open Library have a page for an ISBN? It does not know every one, and
 * the address of one it does not know (App\Support\CatalogueLink) is a "not
 * found" page. Asked by `books:check-isbn`, never while a page is shown.
 *
 * Not one of CatalogueHttp's calls: those answer null for a 404 and for a
 * failure alike, and here the difference is the answer.
 */
class OpenLibraryIsbn
{
    public const URL = 'https://openlibrary.org/isbn/';

    /**
     * True: it has one (it answers with the record, or a redirect to it,
     * which is not followed). False: it has none (404), or this is not a
     * valid ISBN (not asked). Null: it did not say (any other answer, a
     * timeout); ask again later. One request, nothing cached.
     */
    public function known(string $isbn): ?bool
    {
        if (!Epub::validIsbn($isbn)) {
            return false;
        }
        $url = self::URL . $isbn . '.json';
        try {
            $response = Http::timeout(CatalogueHttp::timeout())
                ->connectTimeout(min(5, CatalogueHttp::timeout()))
                ->acceptJson()
                ->withUserAgent(CatalogueHttp::USER_AGENT)
                ->withoutRedirecting()
                ->get($url);
        } catch (\Throwable $e) {
            Log::info('Open Library ISBN check failed: ' . $e->getMessage(), ['url' => $url]);

            return null;
        }
        if ($response->status() === 200 || $response->redirect()) {
            return true;
        }
        if ($response->status() === 404) {
            return false;
        }
        Log::info('Open Library ISBN check answered ' . $response->status(), ['url' => $url]);

        return null;
    }
}
