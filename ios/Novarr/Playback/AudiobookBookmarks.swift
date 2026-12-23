import Foundation

/// A new audiobook bookmark, queued (`PendingWrite.Kind.audiobookBookmark`)
/// until the server has it: `POST /audiobooks/{id}/bookmarks`. Position and
/// note are what the server will store (`AudiobookBookmarks.write`).
struct BookmarkWrite: Codable, Hashable, Sendable {
    /// Names it in the list until the server's id does. Negative: the server's are positive.
    var localId: Int
    var audiobookId: Int
    /// Whole-book position.
    var positionMs: Int64
    var note: String?
    /// Device time, epoch ms.
    var madeAt: Int64
    /// A send was started before, so the server may have it already.
    var tried = false
}

/// Audiobook bookmarks made on this device before the server has them, pure:
/// the list to show, and which server bookmark is one of ours. The server
/// can't recognise a repeated create, so one that was tried before without a
/// clear answer is first looked for among the server's bookmarks (`deliver`).
/// Mirrors android domain/AudiobookBookmarks.kt.
enum AudiobookBookmarks {
    /// The server's limits (AudiobookBookmark::MAX_NOTE, MAX_PER_AUDIOBOOK).
    static let maxNote = 500
    static let maxPerAudiobook = 500
    static let fullMessage = "You have \(maxPerAudiobook) bookmarks in this audiobook already: delete some first."

    /// How far this device's clock may be ahead of the server's before a bookmark is no longer recognised as ours.
    static let clockToleranceMs: Int64 = 10 * 60 * 1000

    static func isLocal(_ id: Int) -> Bool { id < 0 }

    static func newLocalId() -> Int { Int.random(in: Int(Int32.min)...(-1)) }

    /// `text` within the note limit, cut between whole characters. The server
    /// counts code points, of which an emoji can have many.
    static func clip(_ text: String) -> String {
        guard text.unicodeScalars.count > maxNote else { return text }
        var length = 0
        return String(text.prefix {
            length += $0.unicodeScalars.count
            return length <= maxNote
        })
    }

    /// A new bookmark as queued: never past the book's end (when its length is
    /// known), the note trimmed and within its limit, nil when empty.
    static func write(localId: Int = newLocalId(), audiobookId: Int, positionMs: Int64, durationMs: Int64,
                      note: String?, madeAt: Int64) -> BookmarkWrite {
        let note = trimmed(clip(trimmed(note ?? "")))
        return BookmarkWrite(localId: localId, audiobookId: audiobookId,
                             positionMs: min(max(positionMs, 0), durationMs > 0 ? durationMs : .max),
                             note: note.isEmpty ? nil : note, madeAt: madeAt)
    }

    private static func trimmed(_ text: String) -> String { text.trimmingCharacters(in: .whitespacesAndNewlines) }

    /// An unsent bookmark as the list shows it.
    static func local(_ write: BookmarkWrite) -> AudiobookBookmark {
        AudiobookBookmark(id: write.localId, positionMs: write.positionMs, note: write.note,
                          createdAt: ListeningSync.isoOf(write.madeAt))
    }

    /// Whether `server` is `write`, delivered by a send whose answer was lost:
    /// the same position and note, and not created before `write` was made
    /// (the server's time is when it arrived, so any time later fits).
    static func isSame(_ server: AudiobookBookmark, _ write: BookmarkWrite) -> Bool {
        guard server.positionMs == write.positionMs, server.noteOrNil.map(trimmed) == write.note else { return false }
        guard let createdAt = server.createdAt.flatMap(ListeningSync.parseInstant) else { return true }
        return createdAt >= write.madeAt - clockToleranceMs
    }

    /// Which of `unsent` the server turns out to have already, by local id.
    /// Only ones that were tried can be there, and each server bookmark stands
    /// for one of them at most.
    static func landed(_ server: [AudiobookBookmark], _ unsent: [BookmarkWrite]) -> [Int: AudiobookBookmark] {
        var free = server
        var found: [Int: AudiobookBookmark] = [:]
        for write in unsent where write.tried {
            guard let index = free.firstIndex(where: { isSame($0, write) }) else { continue }
            found[write.localId] = free.remove(at: index)
        }
        return found
    }

    /// The list to show: `server`'s bookmarks and the `unsent` ones it doesn't
    /// have, by position. At the same position the server's come first (oldest
    /// first), then the unsent ones as made: a sent one gets the server's
    /// highest id, so it keeps its place when that replaces the local one.
    /// `answered`: local ids the server has answered for, still in the queue
    /// for a moment.
    static func shown(_ server: [AudiobookBookmark], _ unsent: [BookmarkWrite], answered: Set<Int> = []) -> [AudiobookBookmark] {
        let waiting = unsent.filter { !answered.contains($0.localId) }
        let landed = landed(server, waiting)
        let all = unique(server.sorted { $0.id < $1.id } + waiting.filter { landed[$0.localId] == nil }.map(local))
        return all.enumerated()
            .sorted { ($0.element.positionMs, $0.offset) < ($1.element.positionMs, $1.offset) }
            .map(\.element)
    }

    /// The server's list as just fetched, corrected for what happened while it
    /// was on its way: `sentSince` were accepted after it was asked for, and
    /// `deleted` are gone.
    static func refreshed(_ fresh: [AudiobookBookmark], sentSince: [AudiobookBookmark], deleted: Set<Int>) -> [AudiobookBookmark] {
        unique(fresh + sentSince).filter { !deleted.contains($0.id) }
    }

    private static func unique(_ list: [AudiobookBookmark]) -> [AudiobookBookmark] {
        var seen: Set<Int> = []
        return list.filter { seen.insert($0.id).inserted }
    }

    /// Sends `write` and answers the server's bookmark (nil: accepted, but the
    /// answer couldn't be read). One tried before is looked for first in what
    /// the server has (`onServer`), and only created when it isn't there.
    static func deliver(_ write: BookmarkWrite, isolation: isolated (any Actor)? = #isolation,
                        onServer: () async throws -> [AudiobookBookmark],
                        create: () async throws -> AudiobookBookmark?) async throws -> AudiobookBookmark? {
        if write.tried, let found = try await onServer().first(where: { isSame($0, write) }) { return found }
        return try await create()
    }
}
