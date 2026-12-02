<?php

namespace App\Http\Controllers;

use App\Audiobooks\UploadRefused;
use App\ComicUpload;
use App\Comics\ComicLibrary;
use App\Comics\ComicUploads;
use App\Downloads\ComicIssueFinder;
use App\Support\CurrentReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The owner uploads comic files (App\Comics\ComicUploads), owner only
 * (RouteAccess default: readers get 403); the chunk transport is the
 * audiobook upload's (App\Support\ChunkedFile, resources/js/comic-upload.js
 * on the logic of audiobook-upload-logic.js):
 *
 *   GET    /comics/upload                         "Upload a comic" (not bound to a series)
 *   POST   /comics/uploads                        {name, size, novel_id?} → 201 {upload}
 *   PUT    /comics/uploads/{id}/chunks/{n}        raw bytes (Content-Range optional) → 204
 *   POST   /comics/uploads/{id}/complete          → {upload} (in the inbox, its scan queued; or failed: why)
 *   GET    /comics/uploads/{id}                   → {upload} (waiting / imported / failed)
 *   DELETE /comics/uploads/{id}                   → 204 (cancelled: its bytes deleted)
 *   POST   /comics/{id}/uploads/check             {names: [...]} → {files: [{name, verdict, text, warning}]}
 *
 * Refusals are {message, code} with the status, as the audiobook upload's.
 */
class ComicUploadController extends Controller
{
    public function __construct(private ComicUploads $uploads)
    {
    }

    public function create(): View
    {
        return view('comics.upload', [
            'config' => self::config(null),
            'recent' => ComicUpload::whereNull('novel_id')->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    /** The upload widget's settings (comics/_upload.blade.php's data-config). */
    public static function config(?int $novelId): array
    {
        return [
            'endpoint' => '/comics/uploads',
            'novel_id' => $novelId,
            'check_url' => $novelId !== null ? route('comics.uploads.check', $novelId) : null,
            'max_file' => ComicUploads::maxBytes(),
            'formats' => ComicLibrary::EXTENSIONS,
            'concurrency' => 2, // files sent at once
        ];
    }

    public function store(Request $request, CurrentReader $reader): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:1000'],
            'size' => ['required', 'integer', 'min:1'],
            'novel_id' => ['nullable', 'integer', 'min:1'],
        ]);
        try {
            $upload = $this->uploads->create($reader->isGuest() ? \App\User::find(CurrentReader::ownerId()) : $reader->user(), (string) $data['name'], (int) $data['size'], isset($data['novel_id']) ? (int) $data['novel_id'] : null);
        } catch (UploadRefused $e) {
            return $e->toResponse();
        }

        return response()->json(['upload' => $upload->toPayload()], 201);
    }

    public function chunk(Request $request, int $id, int $n): Response|JsonResponse
    {
        $upload = $this->find($id);
        try {
            $this->uploads->putChunk($upload, $n, $request->getContent(true), $request->header('Content-Range'));
        } catch (UploadRefused $e) {
            return $e->toResponse();
        }

        return response()->noContent();
    }

    public function complete(int $id): JsonResponse
    {
        $upload = $this->find($id);
        try {
            $upload = $this->uploads->complete($upload);
        } catch (UploadRefused $e) {
            return $e->toResponse();
        }

        return response()->json(['upload' => $upload->toPayload()], $upload->status === ComicUpload::STATUS_FAILED && $upload->entry_name === null ? 422 : 200);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['upload' => $this->find($id)->toPayload()]);
    }

    public function destroy(int $id): Response|JsonResponse
    {
        try {
            $this->uploads->cancel($this->find($id));
        } catch (UploadRefused $e) {
            return $e->toResponse();
        }

        return response()->noContent();
    }

    /** What each chosen file's name says against the series, before uploading (ComicUploads::checkName()). */
    public function check(Request $request, int $id): JsonResponse
    {
        $novel = ComicLibrary::series()->findOrFail($id);
        $names = $request->validate([
            'names' => ['required', 'array', 'min:1', 'max:200'],
            'names.*' => ['required', 'string', 'max:1000'],
        ])['names'];
        $context = ComicIssueFinder::context($novel);

        return response()->json(['files' => array_map(fn(string $name) => ComicUploads::checkName($novel, $name, $context), array_values($names))]);
    }

    private function find(int $id): ComicUpload
    {
        $upload = ComicUpload::find($id);
        abort_if($upload === null, 404);

        return $upload;
    }
}
