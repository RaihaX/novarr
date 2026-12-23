import Foundation
import os

struct PendingWrite: Codable, Sendable, Identifiable, Equatable {
    enum Kind: Codable, Sendable, Equatable {
        case progress(chapterId: Int, progress: Int?, read: Bool)
        case setRead(chapterId: Int, read: Bool)
        case bulkRead(BulkReadRequest)
        /// A new highlight. Added after the read-state kinds: queues persisted
        /// before it still decode, since each case is keyed by its own name.
        case highlight(HighlightDraft)
        /// The read mark for a chapter opened as a look-up (from a highlight):
        /// sent as progress 100 with `lookup: true`, so the server marks it
        /// read without moving the series' latest position. Added last, like
        /// `highlight`, so older persisted queues still decode.
        case lookupRead(chapterId: Int)
        /// A new audiobook bookmark. Added last, like the others above.
        case audiobookBookmark(BookmarkWrite)
    }

    var id: UUID
    var kind: Kind
    /// Device wall-clock time when the write was recorded. Only differences
    /// against the same clock are sent (`age`), so clock skew doesn't matter.
    var recordedAt: Date
    /// The series this write belongs to, when known (for the "latest position"
    /// check); never sent. Older persisted queues decode it as nil.
    var novelId: Int? = nil
    /// When something other than Novarr (a proxy, a captive portal) first
    /// refused this write; see `QueuedReplyRule`. Never sent. Queues from
    /// before it decode it as nil.
    var foreignSince: Date? = nil
    /// On how many flushes that has happened; nil with a `foreignSince` (a
    /// queue from before the count) means once.
    var foreignCount: Int? = nil

    /// Milliseconds since this write was recorded, never negative.
    func age(at now: Date) -> Int {
        let ms = now.timeIntervalSince(recordedAt) * 1000
        guard ms.isFinite, ms > 0 else { return 0 }
        return Int(min(ms, Double(Int.max / 2)).rounded())
    }

    /// Whether `writes` hold an unsent progress or read/unread write for this
    /// one chapter. Bulk marking and highlights don't count: they say nothing
    /// about where the reader stopped inside the chapter.
    static func containsChapterWrite(_ writes: [PendingWrite], chapterId: Int) -> Bool {
        writes.contains {
            switch $0.kind {
            case .progress(let id, _, _), .setRead(let id, _), .lookupRead(let id): id == chapterId
            case .bulkRead, .highlight, .audiobookBookmark: false
            }
        }
    }

    /// Highlights still waiting to be sent for one chapter, oldest first.
    static func highlightDrafts(_ writes: [PendingWrite], chapterId: Int) -> [HighlightDraft] {
        writes.compactMap {
            if case .highlight(let draft) = $0.kind, draft.chapterId == chapterId { return draft }
            return nil
        }
    }

    /// Bookmarks still waiting to be sent for one audiobook, oldest first.
    static func bookmarks(_ writes: [PendingWrite], audiobookId: Int) -> [BookmarkWrite] {
        writes.compactMap {
            if case .audiobookBookmark(let write) = $0.kind, write.audiobookId == audiobookId { return write }
            return nil
        }
    }
}

/// Which writes must reach the server in the order they were made, so that
/// one held back (refused by something other than Novarr) keeps only those
/// behind it, not the whole queue. Pure, so it can be tested on its own.
enum WriteOrder {
    /// The oldest write that may go out now: not one of `refused` (this
    /// flush), and not one for the same target as a write held back before
    /// it. A write that waits holds back later ones for its own targets too.
    static func next(in items: [PendingWrite], refused: Set<UUID>) -> PendingWrite? {
        var held: [PendingWrite] = []
        for item in items {
            guard refused.contains(item.id) || held.contains(where: { sameTarget($0, item) }) else { return item }
            held.append(item)
        }
        return nil
    }

    /// Whether the later of the two overwrites something the earlier one
    /// wrote. When the queue can't tell (which chapters "up to here" covers,
    /// a write without its series), they count as the same: waiting a little
    /// longer is safe, arriving in the wrong order isn't.
    static func sameTarget(_ a: PendingWrite, _ b: PendingWrite) -> Bool {
        switch (target(a), target(b)) {
        case (.nothing, _), (_, .nothing):
            return false
        case (.highlight(let one), .highlight(let other)):
            // The server keeps one highlight per passage of a chapter; it isn't read state.
            return one.chapterId == other.chapterId && one.excerpt == other.excerpt
        case (.highlight, _), (_, .highlight):
            return false
        case (.chapters(let one), .chapters(let other)):
            return !one.isDisjoint(with: other)
        case (.series(let one), .chapters), (.chapters, .series(let one)):
            // The chapters' own series is on the write, when it is known.
            let other = if case .chapters = target(a) { a.novelId } else { b.novelId }
            return one == nil || other == nil || one == other
        case (.series(let one), .series(let other)):
            return one == nil || other == nil || one == other
        }
    }

    private enum Target {
        case chapters(Set<Int>)
        /// Chapters of this series (nil: unknown), without saying which.
        case series(Int?)
        case highlight(HighlightDraft)
        /// It only adds (an audiobook bookmark): it never waits and holds nothing back.
        case nothing
    }

    private static func target(_ write: PendingWrite) -> Target {
        switch write.kind {
        case .progress(let id, _, _), .setRead(let id, _), .lookupRead(let id): .chapters([id])
        case .bulkRead(let request):
            if request.scope == .ids { .chapters(Set(request.ids ?? [])) } else { .series(request.novelId ?? write.novelId) }
        case .highlight(let draft): .highlight(draft)
        case .audiobookBookmark: .nothing
        }
    }
}

/// A persistent FIFO of read-state writes (and new highlights and audiobook bookmarks). Every write goes through here:
/// it is persisted first, then sent; it leaves the queue only when the server
/// accepted it (or rejected it permanently), so nothing is lost offline.
actor WriteQueue {
    enum FlushOutcome: Equatable, Sendable {
        /// Queue emptied. `dropped` counts writes the server rejected permanently.
        case drained(sent: Int, dropped: Int)
        /// Stopped at a retryable failure; the remaining writes stay queued.
        case stalled(sent: Int, remaining: Int)
        /// Everything that could go out did. The remaining writes were refused
        /// by something other than Novarr, or wait behind one that was
        /// (`WriteOrder`): no sign that the server can't be reached.
        case held(sent: Int, dropped: Int, remaining: Int)
        /// The request was called off here, not failed; the remaining writes stay queued.
        case interrupted(sent: Int, remaining: Int)
        /// The server said the sign-in is gone (401). Nothing is dropped: the
        /// remaining writes wait for the user to sign in again.
        case unauthenticated(sent: Int, remaining: Int)
        /// Another flush was already running.
        case busy
    }

    private(set) var items: [PendingWrite] = []
    private let fileURL: URL
    private let now: @Sendable () -> Date
    private var isFlushing = false
    private let log = Logger(subsystem: "au.com.atomicinsights.novarr", category: "WriteQueue")

    init(fileURL: URL, now: @escaping @Sendable () -> Date = { Date() }) {
        self.fileURL = fileURL
        self.now = now
        if let data = try? Data(contentsOf: fileURL) {
            if let stored = try? Self.decoder().decode([PendingWrite].self, from: data) {
                items = stored
            } else {
                CorruptFile.setAside(fileURL, now: now())
            }
        }
    }

    var count: Int { items.count }

    func enqueue(_ kind: Kind, novelId: Int? = nil) {
        // A newer scroll position supersedes an older unsent one for the same
        // chapter; read flags and explicit read/unread writes are never merged.
        if case .progress(let chapterId, _, false) = kind {
            items.removeAll {
                if case .progress(chapterId, _, false) = $0.kind { return true }
                return false
            }
        }
        items.append(PendingWrite(id: UUID(), kind: kind, recordedAt: now(), novelId: novelId))
        persist()
    }

    typealias Kind = PendingWrite.Kind

    /// Sends queued writes oldest-first through `send`, stopping at the first
    /// retryable failure so ordering is preserved. One refused by something
    /// other than Novarr stays, with those that must wait behind it
    /// (`WriteOrder`), and the others still go. The queue is read again after
    /// every answer, so a write added meanwhile goes out too. `send` returns
    /// the answer it got (`QueuedReplyRule` says what that means for the
    /// write) and throws when there was none, or on a 401.
    func flush(send: @Sendable (PendingWrite.Kind, Int) async throws -> QueuedReply) async -> FlushOutcome {
        guard !isFlushing else { return .busy }
        isFlushing = true
        defer { isFlushing = false }

        var sent = 0
        var dropped = 0
        var refused: Set<UUID> = []
        while let next = WriteOrder.next(in: items, refused: refused) {
            noteTried(next)
            do {
                let reply = try await send(next.kind, next.age(at: now()))
                switch QueuedReplyRule.decide(status: reply.status, contentType: reply.contentType,
                                              foreignSince: next.foreignSince, foreignCount: next.foreignCount,
                                              now: now()) {
                case .delivered:
                    sent += 1
                    remove(next.id)
                case .retryLater:
                    return .stalled(sent: sent, remaining: items.count)
                case .hold(let foreignSince, let foreignCount):
                    noteForeign(next.id, since: foreignSince, count: foreignCount)
                    refused.insert(next.id)
                case .drop:
                    log.error("Dropping a write refused with \(reply.status, privacy: .public) (\(reply.contentType ?? "no type", privacy: .public)): \(reply.message ?? "", privacy: .public)")
                    dropped += 1
                    remove(next.id)
                }
            } catch {
                let apiError = APIError.from(error)
                if apiError == .cancelled {
                    return .interrupted(sent: sent, remaining: items.count)
                }
                if apiError.isUnauthenticated {
                    return .unauthenticated(sent: sent, remaining: items.count)
                }
                if apiError.isRetryable {
                    return .stalled(sent: sent, remaining: items.count)
                }
                log.error("Dropping write the server rejected: \(String(describing: apiError), privacy: .public)")
                dropped += 1
                remove(next.id)
            }
        }
        return items.isEmpty ? .drained(sent: sent, dropped: dropped)
            : .held(sent: sent, dropped: dropped, remaining: items.count)
    }

    func flush(using client: APIClient) async -> FlushOutcome {
        await flush { kind, age in try await client.send(kind, age: age) }
    }

    /// Takes an unsent bookmark off the queue (deleted before it was sent); false when it isn't there.
    @discardableResult
    func discardBookmark(_ localId: Int) -> Bool {
        let before = items.count
        items.removeAll {
            if case .audiobookBookmark(let write) = $0.kind { return write.localId == localId }
            return false
        }
        guard items.count != before else { return false }
        persist()
        return true
    }

    func removeAll() {
        items.removeAll()
        persist()
    }

    // Millisecond timestamps so `age` survives a relaunch precisely.
    private static func encoder() -> JSONEncoder {
        let encoder = JSONEncoder()
        encoder.dateEncodingStrategy = .millisecondsSince1970
        return encoder
    }

    private static func decoder() -> JSONDecoder {
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .millisecondsSince1970
        return decoder
    }

    private func remove(_ id: UUID) {
        items.removeAll { $0.id == id }
        persist()
    }

    /// Before a bookmark's first send, on disk: if its answer is lost (or the
    /// app dies first), the next send knows the server may have it. `write`
    /// itself goes out as it was.
    private func noteTried(_ write: PendingWrite) {
        guard case .audiobookBookmark(var bookmark) = write.kind, !bookmark.tried,
              let index = items.firstIndex(where: { $0.id == write.id }) else { return }
        bookmark.tried = true
        items[index].kind = .audiobookBookmark(bookmark)
        persist()
    }

    /// Remembers on the write when it was first refused by something other than Novarr, and how often.
    private func noteForeign(_ id: UUID, since: Date, count: Int) {
        // It may have been superseded while it was on the wire.
        guard let index = items.firstIndex(where: { $0.id == id }) else { return }
        items[index].foreignSince = since
        items[index].foreignCount = count
        persist()
    }

    private func persist() {
        do {
            try FileManager.default.createDirectory(
                at: fileURL.deletingLastPathComponent(), withIntermediateDirectories: true)
            let data = try Self.encoder().encode(items)
            try data.write(to: fileURL, options: .atomic)
        } catch {
            log.error("Could not persist write queue: \(error.localizedDescription, privacy: .public)")
        }
    }
}
