import Foundation

/// "Decided": everyone's requests that are no longer pending, for the owner
/// (the web's Decided tab beside the review queue). Which rows are kept, how
/// pages join and what a row says are here, free of UI, so they are
/// unit-tested. Mirrors `decidedOnly()` and `loadDecided()` on the web.
extension Requests {
    /// The list when nothing has been decided (the web's words).
    static let nothingDecided = "Nothing decided yet"

    /// Approved, available and declined requests, in the server's order (newest request first).
    static func decidedOnly(_ requests: [ReaderRequest]) -> [ReaderRequest] {
        requests.filter { status($0) != .pending }
    }

    /// The decided requests loaded so far, page by page.
    struct DecidedList: Equatable, Sendable {
        private(set) var requests: [ReaderRequest] = []
        /// The last page loaded; 0: none yet.
        private(set) var page = 0
        /// The server has another page, which may hold only pending requests.
        private(set) var hasMore = false

        var loaded: Bool { page > 0 }
        var nextPage: Int { page + 1 }

        /// Adds the next page. A request made meanwhile moves the others down,
        /// so one already here can come again: it is kept once, where it was.
        mutating func add(_ next: RequestsPage) {
            var seen = Set(requests.map(\.id))
            requests += Requests.decidedOnly(next.requests).filter { seen.insert($0.id).inserted }
            page += 1
            hasMore = next.hasMore
        }
    }

    // MARK: The screen's sections

    /// Search and My requests; To review for the owner, and Decided where the
    /// server lets them decide (not on the public address, which refuses it).
    static func sections(isAdmin: Bool, canDecide: Bool, loaded: Bool) -> [RequestsRoute.Section] {
        if canDecide { return [.search, .mine, .review, .decided] }
        return loaded && decidesElsewhere(isAdmin: isAdmin, canDecide: canDecide) ? [.search, .mine, .review] : [.search, .mine]
    }

    /// The section shown when `wanted` was asked for. An owner's section asked
    /// for before the lists say whether this account may decide shows My
    /// requests; Decided on an address that can't decide shows To review.
    static func section(_ wanted: RequestsRoute.Section, in offered: [RequestsRoute.Section],
                        loaded: Bool) -> RequestsRoute.Section {
        if offered.contains(wanted) { return wanted }
        guard wanted == .review || wanted == .decided else { return .search }
        if !loaded { return .mine }
        return offered.contains(.review) ? .review : .search
    }

    /// The sections with a place in the screen's main switch: Decided is inside To review.
    static func tabs(_ sections: [RequestsRoute.Section]) -> [RequestsRoute.Section] { sections.filter { $0 != .decided } }

    /// The main switch's choice while `section` is shown.
    static func tab(of section: RequestsRoute.Section) -> RequestsRoute.Section { section == .decided ? .review : section }

    // MARK: A row

    /// What the row opens: the audiobook of an audiobook request, else the
    /// series, as soon as the server names one, whatever the status (the
    /// website's `openLink()`; My requests waits, see `openTarget`).
    static func decidedOpenTarget(_ request: ReaderRequest) -> OpenTarget? {
        if request.isAudiobook, let id = request.audiobookId { return .audiobook(id) }
        return request.novelId.map(OpenTarget.novel)
    }

    /// "Sam requested · 3 Nov 2026".
    static func requestedLine(_ request: ReaderRequest, zone: TimeZone = .current) -> String {
        let who = request.requestedBy?.name.flatMap { $0.isEmpty ? nil : $0 } ?? "A reader"
        return ["\(who) requested", date(request.createdAt, zone: zone)].compactMap { $0 }.joined(separator: " · ")
    }

    /// "Ann Author · Book · decided 3 days ago"; without the last part when the server gave no date.
    static func decidedByline(_ request: ReaderRequest, now: Date = Date()) -> String {
        [request.author, mediumLabel(request.medium), decidedAgo(request, now: now)]
            .compactMap { $0 }.filter { !$0.isEmpty }.joined(separator: " · ")
    }

    /// "decided 3 days ago"; nil while pending, or without a readable date.
    static func decidedAgo(_ request: ReaderRequest, now: Date = Date()) -> String? {
        guard status(request) != .pending, let at = instant(request.decidedAt) else { return nil }
        return "decided \(LatestPosition.relativeTime(ageSeconds: Int(now.timeIntervalSince(at))))"
    }
}
