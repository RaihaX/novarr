import Foundation

/// What was read last on this device, kept per account beside its cache: the
/// saved Home is only as new as the last time the server sent it, and a write
/// that was sent has left the queue, so between the two what was just read
/// would be forgotten. Holds the last series' latest read-state writes, for
/// the shared rule (`ResumeRule`) to say where it continues. Dropped once the
/// server has answered with everything in it.
struct RecentReading: Codable, Equatable, Sendable {
    var novelId: Int?
    /// Oldest first.
    var writes: [PendingWrite] = []
    /// When the series was read here, of writes the server has since answered
    /// with: its own time for a series is that of the last chapter finished,
    /// so a place inside a chapter would count as older than it is.
    var settledAt: Date?

    static let key = OfflineStore.Key.custom("recent-reading.json")
    /// Enough to know what is read around the place; older ones have reached the server long since.
    static let limit = 20

    /// Reading in another series starts over; a hand mark counts only for the
    /// series already here (it isn't reading).
    mutating func add(_ kind: PendingWrite.Kind, novelId: Int, at: Date) {
        switch kind {
        case .progress(let chapter, _, let read):
            if self.novelId != novelId { self = RecentReading(novelId: novelId) }
            // As the queue does: the newest position in a chapter replaces the one before.
            if !read {
                writes.removeAll {
                    if case .progress(chapter, _, false) = $0.kind { return true }
                    return false
                }
            }
        case .setRead, .bulkRead:
            guard self.novelId == novelId else { return }
        case .highlight, .lookupRead, .audiobookBookmark:
            return
        }
        writes.append(PendingWrite(id: UUID(), kind: kind, recordedAt: at, novelId: novelId))
        writes = Array(writes.suffix(Self.limit))
    }

    /// When something was really read (a chapter only opened, at 0 %, is not).
    var readAt: Date? {
        writes.last {
            if case .progress(_, let progress, let read) = $0.kind { return read || (progress ?? 0) >= 1 }
            return false
        }?.recordedAt
    }

    /// What stays once the server knows all of it.
    var settled: RecentReading {
        RecentReading(novelId: novelId, settledAt: [settledAt, readAt].compactMap { $0 }.max())
    }

    /// When the reader last read `reading`'s series: here, if that was later
    /// than the server's time for it.
    func dated(_ reading: ContinueRule.Reading?) -> ContinueRule.Reading? {
        guard var reading, reading.item.novel.id == novelId else { return reading }
        reading.at = [reading.at, settledAt, readAt].compactMap { $0 }.max()
        return reading
    }

    /// Where it continues. `item`: as the saved Home has it, when it does;
    /// `novel`: as the saved library has it. Nil when this device doesn't know the series.
    func item(_ item: ContinueItem?, novel: NovelSummary?, chapters: [ChapterListItem]) -> ContinueItem? {
        var base = item
        if base == nil, let novel, let start = chapters.first(where: { $0.id == novel.resumeChapterId }) ?? chapters.first {
            base = ContinueItem(novel: novel, chapter: ChapterRef(id: start.id, label: start.label, chapter: start.chapter,
                                                                  book: start.book, downloaded: start.downloaded))
        }
        return base.map { HomeModel.adjusted($0, chapters: chapters, unsent: writes) }
    }
}
