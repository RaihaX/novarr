import Foundation
import Observation

/// Owner only: matching an audiobook Novarr could not link to a book
/// ("unmatched") to one in the library, as the website's "Match to a book"
/// panel does (audiobooks/manage.blade.php). The wording and the rules here
/// are pure, for the views and the tests.
enum AudiobookMatching {
    /// Whether an audiobook still waits for the owner to choose its book: no
    /// book and not left on its own (`status` `ready` with no book is a
    /// standalone audiobook). An older server sends no status: no book is enough.
    static func needsMatch(_ audiobook: AudiobookSummary) -> Bool {
        audiobook.novelId == nil && audiobook.status != "ready"
    }

    /// Whether "Match to a book" is offered at all: any audiobook without a
    /// book, a standalone one included (the owner may still find its book).
    static func canMatch(_ audiobook: AudiobookSummary) -> Bool { audiobook.novelId == nil }

    static let screenTitle = "Match to a book"
    static let notMatchedLine = "Not matched to a book"
    static let notMatchedBadge = "Not matched"
    static let ebookAskedLine = "Ebook asked for. It is matched when the ebook arrives."
    static let closestHeader = "Closest matches"
    static let noMatches = "No book in the library matches."
    static let itsThisOne = "It’s this one"
    static let hasAudiobook = "Has an audiobook"
    static let askEbook = "Ask for the ebook"
    static let askFootnote = "Asks for this book using the title and author above. The audiobook is matched to it when it arrives."
    static let keepOnItsOwn = "Keep it on its own"
    static let keepFootnote = "It plays with its own title, author and cover."
    static let unsupported = "This Novarr server can't match audiobooks from the app yet. Update the server."
    static let missing = "This audiobook is no longer in the library."
    static let missingTitle = "Audiobook removed"
    static let askedDefault = "Asked for the ebook. The audiobook is matched to it when it arrives."

    /// "Ebook asked for: “The Way of Shadows”. It is matched when it arrives."
    static func askedLine(_ asked: AskedEbook) -> String {
        "Ebook asked for: “\(asked.title)”. It is matched when it arrives."
    }

    /// The short confirmation after a match.
    static func matchedMessage(_ bookTitle: String) -> String { "Matched to “\(bookTitle)”" }

    /// The short confirmation after "Keep it on its own".
    static func keptMessage(_ audiobookTitle: String) -> String { "“\(audiobookTitle)” is kept on its own." }

    /// The books are only the closest ones (no book has every word).
    static func isClosest(_ matches: BookMatches) -> Bool { !matches.exact && !matches.books.isEmpty }

    /// "Ask for the ebook" is the prominent button when no book matches exactly.
    static func askProminent(_ matches: BookMatches) -> Bool { matches.books.isEmpty || !matches.exact }

    /// "A. Writer · 6 h 12 min" under the audiobook's title; the parts it has.
    static func audiobookLine(_ audiobook: AudiobookSummary) -> String {
        [audiobook.authorOrNil ?? "No author in its tags",
         audiobook.durationMs > 0 ? ListeningSync.length(audiobook.durationMs) : nil]
            .compactMap { $0 }.joined(separator: " · ")
    }

    /// What VoiceOver reads for a result row.
    static func rowAccessibilityLabel(_ book: BookMatch) -> String {
        [book.title, book.author.map { "by \($0)" }, book.seriesLabel, book.hasAudiobook ? hasAudiobook : nil]
            .compactMap { $0 }.joined(separator: ", ")
    }

    /// The audiobook was removed from the library: 404 `audiobook_missing`.
    static func isMissing(_ error: APIError) -> Bool {
        error.status == 404 && error.code == "audiobook_missing"
    }

    /// An older server has neither endpoint: a 404 that is not a missing audiobook.
    static func isUnsupported(_ error: APIError) -> Bool { error.status == 404 && !isMissing(error) }

    /// The server's own sentence (a 422's `message`), else the app's usual wording.
    static func message(_ error: APIError) -> String {
        if isMissing(error) { return missing }
        if isUnsupported(error) { return unsupported }
        return error.serverMessage ?? error.errorDescription ?? "Something went wrong."
    }
}

/// The "Match to a book" sheet's state: the search (the server fills the two
/// fields on the first open), asking for the ebook, and the match itself.
/// Never queued: offline the sheet says so and the buttons wait.
@MainActor
@Observable
final class AudiobookMatchModel {
    enum Phase: Equatable {
        case loading
        case loaded
        /// The first search failed (nothing to show): a title and a message, with Retry.
        case failed(title: String, message: String)
        /// An older server without the endpoints.
        case unsupported
    }

    /// How it ended: the sheet closes with a confirmation.
    enum Outcome: Equatable {
        case matched(bookId: Int, bookTitle: String)
        case keptOnItsOwn
    }

    let audiobook: AudiobookSummary
    /// The two fields (filled from the server's first answer).
    var title = ""
    var author = ""
    private(set) var phase: Phase = .loading
    private(set) var matches: BookMatches?
    /// A new search is running over the results shown.
    private(set) var searching = false
    private(set) var asking = false
    /// The book being matched (`keepId` for "Keep it on its own").
    private(set) var busyId: Int?
    /// The ask's answer, good or bad (`askFailed`), under the button.
    private(set) var askMessage: String?
    private(set) var askFailed = false
    /// A search or match that failed while results are shown.
    private(set) var actionError: String?
    private(set) var outcome: Outcome?

    static let keepId = -1

    @ObservationIgnored var client: APIClient?
    /// Each answer (nil) or failure, for the app's reachability.
    @ObservationIgnored var report: ((APIError?) -> Void)?

    init(audiobook: AudiobookSummary) {
        self.audiobook = audiobook
    }

    var busy: Bool { asking || busyId != nil }

    // MARK: Search

    /// The first open: no query, so the server searches the audiobook's own title and author.
    func start() async {
        guard matches == nil else { return }
        await load(title: nil, author: nil)
    }

    /// Retry after a failed first open.
    func retry() async {
        phase = .loading
        await load(title: nil, author: nil)
    }

    /// The fields as they are: both sent, an empty author meaning by title alone.
    func search() async {
        await load(title: title.trimmingCharacters(in: .whitespacesAndNewlines),
                   author: author.trimmingCharacters(in: .whitespacesAndNewlines))
    }

    /// Search is offered once there is something to search for.
    var canSearch: Bool {
        !(title.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
          && author.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
    }

    private func load(title: String?, author: String?, showFirst: Int? = nil) async {
        guard let client else {
            fail(.unreachable("Not connected."))
            return
        }
        searching = matches != nil
        defer { searching = false }
        do {
            var answer = try await client.audiobookBookMatches(id: audiobook.id, title: title, author: author)
            report?(nil)
            if title == nil {
                // What the server searched goes into the fields.
                self.title = answer.q
                self.author = answer.author
            }
            if let showFirst, let index = answer.books.firstIndex(where: { $0.id == showFirst }), index > 0 {
                answer.books.insert(answer.books.remove(at: index), at: 0)
            }
            matches = answer
            actionError = nil
            phase = .loaded
        } catch {
            if Task.isCancelled { return }
            let apiError = APIError.from(error)
            report?(apiError)
            fail(apiError)
        }
    }

    private func fail(_ error: APIError) {
        if matches != nil {
            // Results stay on screen; the line says why the new search did not run.
            actionError = AudiobookMatching.message(error)
        } else if AudiobookMatching.isUnsupported(error) {
            phase = .unsupported
        } else {
            // A removed audiobook is not an old server: the usual failure, with its own title and sentence.
            let missing = AudiobookMatching.isMissing(error)
            phase = .failed(title: missing ? AudiobookMatching.missingTitle : error.failureTitle,
                            message: missing ? AudiobookMatching.missing : (error.errorDescription ?? "Couldn't search the library."))
        }
    }

    // MARK: Ask for the ebook

    func askEbook() async {
        guard let client, !busy else { return }
        let title = title.trimmingCharacters(in: .whitespacesAndNewlines)
        let author = author.trimmingCharacters(in: .whitespacesAndNewlines)
        asking = true
        defer { asking = false }
        askMessage = nil
        do {
            let answer = try await client.askAudiobookEbook(id: audiobook.id, title: title, author: author)
            report?(nil)
            askFailed = false
            askMessage = answer.message ?? AudiobookMatching.askedDefault
            // The request as the server made it; the fields when it sent none.
            if let request = answer.request {
                matches?.askedEbook = AskedEbook(requestId: request.id, title: request.title.isEmpty ? title : request.title,
                                                 author: request.author.flatMap { $0.isEmpty ? nil : $0 })
            } else {
                matches?.askedEbook = AskedEbook(title: title, author: author.isEmpty ? nil : author)
            }
        } catch {
            if Task.isCancelled { return }
            let apiError = APIError.from(error)
            report?(apiError)
            askFailed = true
            askMessage = AudiobookMatching.message(apiError)
            // The library has that book already: search again so it shows, first, to be chosen.
            if apiError.code == "in_library", let novelId = Self.novelId(in: apiError) {
                await load(title: title, author: author, showFirst: novelId)
            }
        }
    }

    /// `novel_id` of a 422 `in_library` (only sometimes sent).
    nonisolated static func novelId(in error: APIError) -> Int? {
        guard case .rejected(let failure) = error,
              let object = try? JSONSerialization.jsonObject(with: failure.body) as? [String: Any] else { return nil }
        if let id = object["novel_id"] as? Int { return id }
        if let raw = object["novel_id"] as? String { return Int(raw) }
        return nil
    }

    // MARK: Matching

    /// "It's this one". True when it is done (the sheet closes).
    @discardableResult
    func match(_ book: BookMatch) async -> Bool {
        await send(novelId: book.id, busy: book.id, outcome: .matched(bookId: book.id, bookTitle: book.title))
    }

    /// "Keep it on its own": no book.
    @discardableResult
    func keepOnItsOwn() async -> Bool {
        await send(novelId: nil, busy: Self.keepId, outcome: .keptOnItsOwn)
    }

    private func send(novelId: Int?, busy id: Int, outcome: Outcome) async -> Bool {
        guard let client, !busy else { return false }
        busyId = id
        defer { busyId = nil }
        actionError = nil
        do {
            try await client.matchAudiobook(id: audiobook.id, novelId: novelId)
            report?(nil)
            self.outcome = outcome
            return true
        } catch {
            let apiError = APIError.from(error)
            report?(apiError)
            actionError = AudiobookMatching.message(apiError)
            return false
        }
    }

    /// The confirmation for how it ended.
    var outcomeMessage: String? {
        switch outcome {
        case .matched(_, let bookTitle): AudiobookMatching.matchedMessage(bookTitle)
        case .keptOnItsOwn: AudiobookMatching.keptMessage(audiobook.title)
        case nil: nil
        }
    }

    #if DEBUG
    /// Debug builds only (`-debugRoute matchsheet`): a made-up audiobook and answer, for simulator screenshots.
    static let debugAudiobook = AudiobookSummary(id: 9001, title: "The Way of Shadows", author: "Brent Weeks",
                                                 durationMs: 22_380_000, status: "unmatched")

    func showDebugSample() {
        title = "The Way of Shadows"
        author = "Brent Weeks"
        matches = BookMatches(q: title, author: author, exact: false, books: [
            BookMatch(id: 5026, title: "The Way of Shadows", author: "Brent Weeks", series: "Night Angel", seriesIndex: 1),
            BookMatch(id: 5027, title: "Shadow's Edge", author: "Brent Weeks", series: "Night Angel", seriesIndex: 2,
                      hasAudiobook: true),
            BookMatch(id: 5028, title: "Perfect Shadow", author: "Brent Weeks", series: "Night Angel", seriesIndex: 0.5),
        ])
        phase = .loaded
    }
    #endif
}
