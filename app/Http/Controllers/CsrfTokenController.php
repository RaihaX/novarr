<?php

namespace App\Http\Controllers;

use App\Support\CurrentReader;
use Illuminate\Http\JsonResponse;

/**
 * GET /csrf-token — the session's current CSRF token, for a tab left open
 * longer than its session: a write answered 419 asks here once and is sent
 * again (resources/js/api.js). Signed-in readers only (401 otherwise).
 *
 * `reader` is whose session it is, so a page opened by one reader does not
 * send its writes as another who has signed in on this browser since.
 */
class CsrfTokenController extends Controller
{
    public function __invoke(CurrentReader $reader): JsonResponse
    {
        return response()
            ->json(['token' => csrf_token(), 'reader' => $reader->id()])
            ->header('Cache-Control', 'no-store');
    }
}
