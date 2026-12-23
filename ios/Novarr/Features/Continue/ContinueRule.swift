import CryptoKit
import Foundation

/// What there is to continue, pure. The chapter and the choice are Home's own
/// (`HomeModel.applyingUnsentReading`, `AudiobookMarkOverlay.continuing`,
/// `HomeShelves.quickResume`); this only adds when each was last used, to put
/// the latest first and to tell which of the two is the later one.
enum ContinueRule {
    struct Reading: Equatable, Sendable {
        var item: ContinueItem
        var at: Date?
    }

    struct Listening: Equatable, Sendable {
        var book: AudiobookSummary
        var at: Date?
    }

    /// Home's Continue for reading. `items`: Home's, with this device's unsent
    /// reading applied; `unsent`: when that was, for a series. A chapter half
    /// read on another device moved the place there and finished nothing, so
    /// both of the server's times count.
    static func reading(_ items: [ContinueItem], unsent: [Int: Date] = [:]) -> Reading? {
        guard case .reading(let item) = HomeShelves.quickResume(reading: items, listening: [],
                                                                showReading: true, showListening: true).first else { return nil }
        let times: [Date?] = [item.novel.lastReadAt, item.novel.positionAt, unsent[item.novel.id]]
        return Reading(item: item, at: times.compactMap { $0 }.max())
    }

    /// The audiobook last listened to: the server's Continue listening with
    /// this device's own positions over it (`records`: they may not be sent
    /// yet) and the one in the player (`loaded`: the server's list may not
    /// have it yet). Never one not started, or finished.
    static func listening(_ items: [AudiobookSummary], records: [ListeningRecord] = [], loaded: AudiobookSummary? = nil) -> Listening? {
        var items = items
        if let loaded, !items.contains(where: { $0.id == loaded.id }) { items.append(loaded) }
        var overlay = AudiobookMarkOverlay()
        records.forEach { overlay.set($0) }
        let current = overlay.applied(items)
            .filter { $0.started && $0.progress?.finished != true }
            .map { Listening(book: $0, at: listenedAt($0)) }
            .enumerated()
            // Latest first; those without a time after them, in the server's order.
            .sorted { a, b in
                let (x, y) = (a.element.at ?? .distantPast, b.element.at ?? .distantPast)
                return x == y ? a.offset < b.offset : x > y
            }
            .map(\.element)
        guard case .listening(let book) = HomeShelves.quickResume(reading: [], listening: current.map(\.book),
                                                                  showReading: true, showListening: true).first else { return nil }
        return Listening(book: book, at: listenedAt(book))
    }

    /// Whichever was used last (reading, when it can't be told).
    static func latest(_ reading: Reading?, _ listening: Listening?) -> HomeShelves.InProgress? {
        guard let reading else { return listening.map { .listening($0.book) } }
        guard let listening, (listening.at ?? .distantPast) > (reading.at ?? .distantPast) else { return .reading(reading.item) }
        return .listening(listening.book)
    }

    private static func listenedAt(_ book: AudiobookSummary) -> Date? {
        book.progress?.updatedAt.flatMap(ListeningSync.parseInstant).map { Date(timeIntervalSince1970: Double($0) / 1000) }
    }
}

extension ContinueText {
    /// A series' chapter as the chapter list names it ("Issue 4" for a comic).
    static func chapter(_ item: ContinueItem) -> String {
        ChapterUnit.of(item.novel.medium).label(item.chapter.label, number: item.chapter.chapter)
    }

    /// "42% · 3 h 10 min left". Never 100% while it isn't finished; just
    /// "Audiobook" when its length isn't known.
    static func place(_ book: AudiobookSummary) -> String {
        guard book.durationMs > 0 else { return "Audiobook" }
        return "\(min(Int(book.fraction * 100), 99))% · \(listeningCaption(book))"
    }
}

extension ContinueSnapshot {
    init(_ item: HomeShelves.InProgress, owner: String) {
        let cover = item.coverUrl.map { Self.coverName(item.key, $0) }
        switch item {
        case .reading(let reading):
            self.init(kind: .reading, title: item.title, subtitle: ContinueText.chapter(reading), fraction: item.fraction,
                      novelId: reading.novel.id, chapterId: reading.chapter.id, paged: reading.novel.isPaged,
                      cover: cover, owner: owner)
        case .listening(let book):
            self.init(kind: .listening, title: item.title, subtitle: ContinueText.place(book), fraction: item.fraction,
                      audiobookId: book.id, cover: cover, owner: owner)
        }
    }

    /// Another cover is another file, so a changed one is fetched again (the
    /// address itself stays out of the name).
    static func coverName(_ key: String, _ url: URL) -> String { "\(key)-\(digest(url.absoluteString)).jpg" }

    static func digest(_ text: String) -> String {
        SHA256.hash(data: Data(text.utf8)).prefix(8).map { String(format: "%02x", $0) }.joined()
    }
}
