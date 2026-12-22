<?php

namespace App\Http\Controllers;

use App\Bookmark;
use App\NovelChapter;
use App\Support\CurrentReader;
use Illuminate\Http\Request;

class BookmarkController extends Controller
{
    /**
     * The reader's bookmarks, grouped by novel, newest first within each group.
     */
    public function index(CurrentReader $reader)
    {
        $bookmarks = Bookmark::with(['novel:id,name', 'chapter:id,chapter,label'])
            ->where('user_id', $reader->id())
            ->orderByDesc('created_at')
            ->get()
            ->filter(fn($b) => $b->novel !== null && $b->chapter !== null);

        return view('bookmarks.index', [
            'grouped' => $bookmarks->groupBy(fn($b) => $b->novel->name),
        ]);
    }

    /** The page's old address (/bookmarks): a permanent redirect, query kept. */
    public function legacyIndex(Request $request)
    {
        $query = $request->getQueryString();

        return redirect()->to(route('bookmarks.index') . ($query ? '?' . $query : ''), 301);
    }

    /**
     * Save a highlight from the reader.
     */
    public function store(Request $request, CurrentReader $reader)
    {
        $data = $request->validate([
            'chapter_id' => 'required|integer|exists:novel_chapters,id',
            'excerpt' => 'required|string|max:2000',
            'note' => 'nullable|string|max:2000',
        ]);

        $chapter = NovelChapter::findOrFail($data['chapter_id']);
        $excerpt = trim($data['excerpt']);
        $note = trim($data['note'] ?? '') ?: null;

        // Sent twice (the page replays a save whose answer it never saw): the
        // same passage in the same chapter is the same highlight, as in the
        // apps' API (Api\V1\HighlightController), not a second copy.
        $existing = Bookmark::where('user_id', $reader->id())->where('novel_chapter_id', $chapter->id)->where('excerpt', $excerpt)->orderBy('id')->first();
        if ($existing !== null) {
            if ($request->has('note') && $note !== $existing->note) {
                $existing->update(['note' => $note]);
            }

            return response()->json(['success' => true, 'id' => $existing->id]);
        }

        $bookmark = Bookmark::create([
            'user_id' => $reader->id(),
            'novel_id' => $chapter->novel_id,
            'novel_chapter_id' => $chapter->id,
            'excerpt' => $excerpt,
            'note' => $note,
        ]);

        return response()->json(['success' => true, 'id' => $bookmark->id]);
    }

    public function destroy(CurrentReader $reader, $id)
    {
        Bookmark::where('user_id', $reader->id())->findOrFail($id)->delete();

        return response()->json(['success' => true]);
    }
}
