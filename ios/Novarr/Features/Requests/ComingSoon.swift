import Foundation

/// "Coming soon": a pending request for a title that isn't out yet (any
/// medium). The server doesn't look for it until its release day, so My
/// requests shows these in their own group at the top, soonest first, and the
/// owner's review lists them below the requests that need a decision. The
/// rules are here, free of UI, so they are unit-tested.
extension Requests {
    /// My requests' header over the not-out-yet group.
    static let comingSoonHeader = "Coming soon"
    /// My requests' header over the rest, shown only under a Coming soon group.
    static let otherRequestsHeader = "Other requests"
    /// The review's header over the queue, shown only above a Coming soon group.
    static let reviewQueueHeader = "To review"

    /// "Coming soon (2)": the review's header over the not-out-yet group.
    static func comingSoonHeader(count: Int) -> String { "\(comingSoonHeader) (\(count))" }

    /// Whether a request belongs under Coming soon: the same rule as
    /// `unreleasedLine` (not out yet and still pending).
    static func isComingSoon(_ request: ReaderRequest) -> Bool {
        request.unreleased && status(request) == .pending
    }

    /// A list split for the screen: the Coming soon group, and the rest in the list's own order.
    struct ComingSoonSplit: Equatable, Sendable {
        var comingSoon: [ReaderRequest]
        var rest: [ReaderRequest]

        /// The groups get headers only when there is a Coming soon group: with
        /// nothing unreleased the list looks as it always did.
        var hasComingSoon: Bool { !comingSoon.isEmpty }
    }

    /// Takes the Coming soon requests out of `requests`: soonest release first,
    /// a missing or unreadable date last, the list's own order between equals.
    static func splitComingSoon(_ requests: [ReaderRequest]) -> ComingSoonSplit {
        var soon: [(index: Int, day: Date?, request: ReaderRequest)] = []
        var rest: [ReaderRequest] = []
        for (index, request) in requests.enumerated() {
            if isComingSoon(request) {
                soon.append((index, releaseDate(request.releaseDate), request))
            } else {
                rest.append(request)
            }
        }
        soon.sort { a, b in
            switch (a.day, b.day) {
            case let (x?, y?) where x != y: x < y
            case (.some, nil): true
            case (nil, .some): false
            default: a.index < b.index
            }
        }
        return ComingSoonSplit(comingSoon: soon.map(\.request), rest: rest)
    }

    /// The day of a `YYYY-MM-DD` release date; nil when there is none or it can't be read (as `releaseDay`).
    static func releaseDate(_ raw: String?) -> Date? {
        guard let text = raw?.trimmingCharacters(in: .whitespaces), text.count == 10 else { return nil }
        return StatsFormat.date(text)
    }

    // MARK: After requesting

    /// The sentence a confirmation adds for a request that came back not out
    /// yet: "It isn't out yet (out 12 Mar 2027), so it's under Coming soon and
    /// will be looked for from that day." `subject` names it among several
    /// ("the audiobook"); nil when it isn't Coming soon.
    static func comingSoonNote(_ request: ReaderRequest?, subject: String? = nil, locale: Locale = .current) -> String? {
        guard let request, isComingSoon(request) else { return nil }
        let day = releaseDay(request.releaseDate, locale: locale)
        let who = subject.map { $0.prefix(1).uppercased() + $0.dropFirst() } ?? "It"
        return "\(who) isn't out yet\(day.map { " (out \($0))" } ?? ""), so it's under Coming soon and "
            + (day == nil ? "will be looked for once it's out." : "will be looked for from that day.")
    }

    /// Several requests from one go that are all not out yet on the same day
    /// (a book and its audiobook): "They aren't out yet (out 12 Mar 2027), so
    /// they're under Coming soon and will be looked for from that day."
    static func comingSoonNote(together requests: [ReaderRequest], locale: Locale = .current) -> String? {
        guard requests.count > 1, requests.allSatisfy(isComingSoon) else { return nil }
        let days = Set(requests.map { releaseDay($0.releaseDate, locale: locale) })
        guard days.count == 1, let day = days.first else { return nil }
        return "They aren't out yet\(day.map { " (out \($0))" } ?? ""), so they're under Coming soon and "
            + (day == nil ? "will be looked for once they're out." : "will be looked for from that day.")
    }

    /// The confirmation after a single request (a search result, "Me too", the
    /// typed-in form): `requestedNotice` / `joinedNotice`, or, when it isn't
    /// out yet, "Requested." with the Coming soon sentence instead of the wait
    /// for the owner.
    static func createdNotice(_ created: CreatedRequest, locale: Locale = .current, isOwner: Bool = false) -> String {
        outcomeMessage([FormatOutcome(format: .book, result: .created(joined: created.joined), request: created.request)],
                       locale: locale, isOwner: isOwner)
    }

    /// The confirmation after a request made with categories ("Add to
    /// category" on a result not in the library yet); one not out yet says so
    /// before where it goes.
    static func categoriesNotice(_ created: CreatedRequest, locale: Locale = .current) -> String {
        guard let note = comingSoonNote(created.request, locale: locale) else {
            return created.joined
                ? "Me too: you'll be told when it's ready, and it goes into your categories."
                : "Requested. Once it's in the library it goes into your categories."
        }
        return (created.joined ? "Me too." : "Requested.") + " \(note) Once it's in the library it goes into your categories."
    }
}
