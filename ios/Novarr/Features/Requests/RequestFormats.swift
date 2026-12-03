import Foundation

/// Asking for a book's audiobook instead of, or as well as, the book. Each
/// is its own request on the server (medium `audiobook`), so the app sends
/// one POST /requests per chosen format, book first. Only offered when the
/// server says `audiobook_requests: true`, and only for results of medium
/// book. Mirrors android domain/Requests.kt (the audiobook part).
extension Requests {
    /// A request's medium when it asks for an audiobook.
    static let audiobookMedium = "audiobook"

    /// What a reader can ask for from a book result, in the order sent.
    enum Format: String, CaseIterable, Identifiable, Sendable, Hashable {
        case book, audiobook

        var id: String { rawValue }

        /// The chip's label.
        var label: String {
            switch self {
            case .book: "Book"
            case .audiobook: "Audiobook"
            }
        }

        /// "the book" / "the audiobook" in the outcome sentences.
        var noun: String {
            switch self {
            case .book: "book"
            case .audiobook: "audiobook"
            }
        }

        /// POST /requests' `format`: none for the book (absent is the ePub, as
        /// before), "audiobook" for the audiobook.
        var wire: String? { self == .audiobook ? "audiobook" : nil }

        /// A typed-in request's `medium` for this format.
        var freeTextMedium: String { self == .audiobook ? Requests.audiobookMedium : RequestMedium.book.wire }
    }

    /// One chip of "What would you like?": disabled with a reason when it can't be asked for.
    struct FormatChoice: Equatable, Sendable {
        var format: Format
        var enabled: Bool
        /// Why it is disabled ("In the library", "Requested", "You asked for this").
        var reason: String?
        /// Someone else asked for it: asking joins their request ("Me too").
        var joins: Bool = false
    }

    /// The result offers the Book / Audiobook choice: the server takes
    /// audiobook requests and it is a book.
    static func offersAudiobook(_ result: SearchResult, audiobookRequests: Bool) -> Bool {
        audiobookRequests && RequestMedium.fromOrNil(result.medium) == .book
    }

    /// The free-text form offers the choice: the server takes audiobook requests and Book is picked.
    static func offersAudiobook(freeText medium: RequestMedium, audiobookRequests: Bool) -> Bool {
        audiobookRequests && medium == .book
    }

    /// Book and Audiobook, each enabled or not with its reason, from the
    /// result's own flags and its `audiobook` (absent: free).
    static func formatChoices(_ result: SearchResult, canJoin: Bool = true) -> [FormatChoice] {
        let audiobook = result.audiobook ?? ResultAudiobook()
        return [
            choice(.book, inLibrary: result.inLibrary || result.novelId != nil, requested: result.requested, canJoin: canJoin),
            choice(.audiobook, inLibrary: audiobook.inLibrary || audiobook.audiobookId != nil,
                   requested: audiobook.requested, canJoin: canJoin),
        ]
    }

    private static func choice(_ format: Format, inLibrary: Bool, requested: ResultRequested?, canJoin: Bool) -> FormatChoice {
        if inLibrary { return FormatChoice(format: format, enabled: false, reason: "In the library") }
        guard let requested else { return FormatChoice(format: format, enabled: true) }
        if requested.byMe { return FormatChoice(format: format, enabled: false, reason: "You asked for this") }
        if canJoin, joinableStatuses.contains(requested.status.lowercased()) {
            return FormatChoice(format: format, enabled: true, joins: true)
        }
        return FormatChoice(format: format, enabled: false, reason: "Requested")
    }

    /// Statuses of someone else's request that asking again joins.
    static let joinableStatuses: Set<String> = ["pending", "approved"]

    /// Book only when it can be asked for; else the first choice that can; else none.
    static func defaultFormats(_ choices: [FormatChoice]) -> Set<Format> {
        let enabled = choices.filter(\.enabled).map(\.format)
        if enabled.contains(.book) { return [.book] }
        return enabled.first.map { [$0] } ?? []
    }

    /// Tapping a chip: a disabled one changes nothing, and the last one selected stays.
    static func toggle(_ selection: Set<Format>, _ format: Format, choices: [FormatChoice]) -> Set<Format> {
        guard choices.first(where: { $0.format == format })?.enabled ?? true else { return selection }
        var next = selection
        if next.contains(format) {
            next.remove(format)
            return next.isEmpty ? selection : next
        }
        next.insert(format)
        return next
    }

    /// The formats to send, book first.
    static func ordered(_ selection: Set<Format>) -> [Format] { Format.allCases.filter(selection.contains) }

    /// "Request book", "Request audiobook", "Request both".
    static func confirmLabel(_ selection: Set<Format>) -> String {
        switch ordered(selection) {
        case [.book, .audiobook]: "Request both"
        case [.audiobook]: "Request audiobook"
        default: "Request book"
        }
    }

    // MARK: The outcome

    /// What the server answered for one format.
    enum FormatResult: Equatable, Sendable {
        case created(joined: Bool)
        case refused(message: String)
    }

    struct FormatOutcome: Equatable, Sendable {
        var format: Format
        var result: FormatResult
        /// The request the server answered with, when it did: one that isn't
        /// out yet adds the Coming soon sentence.
        var request: ReaderRequest? = nil

        var succeeded: Bool { if case .created = result { true } else { false } }
    }

    /// One line for every POST sent: what worked, then the refusal of what did
    /// not. A book alone reads as before ("Requested. You'll hear…"); a single
    /// refusal is the server's message as it is. A request that isn't out yet
    /// says so and that it is under Coming soon (`comingSoonNote`), in place
    /// of the wait for the owner when every request made is.
    /// The owner is told the request waits for their approval (`OwnerWording`).
    static func outcomeMessage(_ outcomes: [FormatOutcome], locale: Locale = .current, isOwner: Bool = false) -> String {
        if outcomes.count == 1, let only = outcomes.first {
            switch only.result {
            case .refused(let message): return message
            case .created(let joined) where only.format == .book:
                guard let note = comingSoonNote(only.request, locale: locale) else {
                    return joined ? joinedNotice : OwnerWording.text(.requested, isOwner: isOwner) ?? "Requested."
                }
                return (joined ? joinedNotice : "Requested.") + " " + note
            case .created: break
            }
        }
        var requested: [Format] = []
        var joined: [Format] = []
        var refusals: [String] = []
        for outcome in outcomes {
            switch outcome.result {
            case .created(let wasJoined):
                if wasJoined { joined.append(outcome.format) } else { requested.append(outcome.format) }
            case .refused(let message):
                let text = message.trimmingCharacters(in: .whitespacesAndNewlines)
                refusals.append("Couldn't request the \(outcome.format.noun)" + (text.isEmpty ? "." : ": \(sentence(text))"))
            }
        }
        func things(_ formats: [Format]) -> String { formats.map { "the \($0.noun)" }.joined(separator: " and ") }
        var clauses: [String] = []
        if !requested.isEmpty { clauses.append("requested \(things(requested))") }
        if !joined.isEmpty { clauses.append("joined the \(joined.count == 1 ? "request" : "requests") for \(things(joined))") }
        var sentences: [String] = []
        if let first = clauses.joined(separator: " and ").first {
            let worked = clauses.joined(separator: " and ")
            sentences.append(first.uppercased() + worked.dropFirst() + ".")
            let made = outcomes.filter(\.succeeded)
            let soon = made.filter { $0.request.map(isComingSoon) ?? false }
            if soon.count < made.count {
                sentences.append(requested.isEmpty ? "You'll be told when it's ready."
                                    : OwnerWording.text(.decisionComing, isOwner: isOwner) ?? "")
            }
            if made.count == 1, let note = comingSoonNote(soon.first?.request, locale: locale) {
                sentences.append(note)
            } else if soon.count == made.count, let note = comingSoonNote(together: soon.compactMap(\.request), locale: locale) {
                sentences.append(note)
            } else {
                sentences += soon.compactMap { comingSoonNote($0.request, subject: "the \($0.format.noun)", locale: locale) }
            }
        }
        return (sentences + refusals).joined(separator: " ")
    }

    /// Ends `text` with a full stop unless it already ends a sentence.
    private static func sentence(_ text: String) -> String {
        guard let last = text.last else { return text }
        return ".!?".contains(last) ? text : text + "."
    }

    // MARK: Book cards already taken

    /// The secondary action on a book card whose book is in the library or
    /// already requested: ask for its audiobook, or listen to it.
    enum AudiobookAction: Equatable {
        case none
        /// "Ask for the audiobook": POST with `format: "audiobook"`.
        case ask
        /// "Listen": the audiobook is in the library.
        case listen(audiobookId: Int)
        /// The audiobook is requested already (by this account, or someone's that can't be joined).
        case requested(byMe: Bool)
    }

    /// Nothing on a card whose book can still be requested (the sheet offers
    /// the audiobook) or without audiobook requests; an audiobook in the
    /// library without an id has nothing to open.
    static func audiobookAction(_ result: SearchResult, audiobookRequests: Bool, canJoin: Bool = true) -> AudiobookAction {
        guard offersAudiobook(result, audiobookRequests: audiobookRequests),
              cardAction(result, canJoin: canJoin) != .request else { return .none }
        let audiobook = result.audiobook ?? ResultAudiobook()
        if let id = audiobook.audiobookId { return .listen(audiobookId: id) }
        if audiobook.inLibrary { return .none }
        if let requested = audiobook.requested,
           requested.byMe || !canJoin || !joinableStatuses.contains(requested.status.lowercased()) {
            return .requested(byMe: requested.byMe)
        }
        return .ask
    }

    static func audiobookActionLabel(_ action: AudiobookAction) -> String {
        switch action {
        case .none: ""
        case .ask: "Ask for the audiobook"
        case .listen: "Listen"
        case .requested(let byMe): byMe ? "Audiobook requested by you" : "Audiobook requested"
        }
    }

    /// The status a card's audiobook gets when the server refused to let this
    /// account join it: not pending / approved, so nothing offers to ask again.
    static let notJoinableStatus = "requested"

    /// Marks `key`'s audiobook as requested (`byMe`: by this account); a joined
    /// request keeps its status. `joinable` false (a 409 `already_requested`):
    /// someone's request the card must not offer to join again.
    static func markAudiobookTaken(_ results: [SearchResult], key: String, byMe: Bool,
                                   joinable: Bool = true) -> [SearchResult] {
        results.map { result in
            guard result.key == key else { return result }
            var copy = result
            var audiobook = result.audiobook ?? ResultAudiobook()
            let status = joinable ? audiobook.requested?.status ?? "pending" : notJoinableStatus
            audiobook.requested = ResultRequested(status: status, byMe: byMe)
            copy.audiobook = audiobook
            return copy
        }
    }

    /// Marks `key`'s audiobook as in the library (409 `in_library` for the audiobook).
    static func markAudiobookInLibrary(_ results: [SearchResult], key: String, audiobookId: Int?) -> [SearchResult] {
        results.map { result in
            guard result.key == key else { return result }
            var copy = result
            var audiobook = result.audiobook ?? ResultAudiobook()
            audiobook.inLibrary = true
            audiobook.audiobookId = audiobookId ?? audiobook.audiobookId
            copy.audiobook = audiobook
            return copy
        }
    }

    // MARK: My requests

    /// What a request's primary action opens.
    enum OpenTarget: Equatable {
        case novel(Int)
        case audiobook(Int)
    }

    /// A book, web novel, manga or comic: the series once approved or available
    /// (`openableNovel`). An audiobook: once available, the audiobook, else
    /// the book; while approved, the audiobook only once it exists.
    static func openTarget(_ request: ReaderRequest) -> OpenTarget? {
        guard request.isAudiobook else { return openableNovel(request).map(OpenTarget.novel) }
        switch status(request) {
        case .available:
            if let id = request.audiobookId { return .audiobook(id) }
            return request.novelId.map(OpenTarget.novel)
        case .approved:
            return request.audiobookId.map(OpenTarget.audiobook)
        default:
            return nil
        }
    }

    static func openLabel(_ target: OpenTarget) -> String {
        switch target {
        case .novel: "Open"
        case .audiobook: "Listen"
        }
    }
}
