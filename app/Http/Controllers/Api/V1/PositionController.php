<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Novel;
use App\Services\ReadingPositions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A series' latest reading position across devices (App\Services\ReadingPositions),
 * for the clients' "read on another device more recently — go there?" prompt.
 * Never cached: it is asked right as a chapter opens.
 */
class PositionController extends Controller
{
    /**
     * GET /api/v1/novels/{id}/position[?chapter={chapter id}&progress={0-100}]
     * → {position: {…} | null, other: {…} | null, furthest: {…} | null}.
     * `other` (the position another device left; ReadingPositions::
     * latestWithOther()) only when `position` is the asking device's own.
     * `furthest`: the furthest place another device reached, with `ahead`
     * against `chapter` at `progress` (where the asker is now; without
     * them, its own stored place) — ReadingPositions::furthest(). The
     * clients' "Jump to latest" and prompt go by `furthest` when present.
     */
    public function show(Request $request, ReadingPositions $positions, $id): JsonResponse
    {
        abort_unless(Novel::whereKey($id)->exists(), 404);
        $deviceId = $positions->device($request)['id'];
        $chapter = filter_var($request->query('chapter'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $progress = filter_var($request->query('progress'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);

        return response()->json($positions->latestWithOther((int) $id, $deviceId) + [
            'furthest' => $positions->furthest((int) $id, $deviceId, $chapter, $progress === false ? null : $progress),
        ]);
    }
}
