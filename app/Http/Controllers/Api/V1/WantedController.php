<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Requests\OwnerAdd;
use App\Services\Requests\RequestRefused;
use App\Support\CurrentReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The owner's "Add" for the apps (App\Services\Requests\OwnerAdd): a book
 * straight on the wanted list, as POST /series/want does on the web. Admin
 * only, like every admin feature.
 */
class WantedController extends Controller
{
    /**
     * POST /api/v1/wanted {title, author?, cover_url?} → 200 {state: added |
     * already, message, label, request_id}: "already" when the title has an
     * open request, whoever made it (request_id is that one). Refusals:
     * 403 forbidden, 404 requests_disabled, 409 in_library {novel_id}, 422
     * invalid_title, 503 busy.
     */
    public function store(Request $request, OwnerAdd $add): JsonResponse
    {
        if ($off = RequestController::disabled()) {
            return $off;
        }
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'author' => 'nullable|string|max:255',
            'cover_url' => 'nullable|string|max:2000',
        ]);

        try {
            return response()->json($add->one(app(CurrentReader::class)->user(), $data['title'], $data['author'] ?? null, $data['cover_url'] ?? null));
        } catch (RequestRefused $refused) {
            return $refused->toResponse();
        }
    }
}
