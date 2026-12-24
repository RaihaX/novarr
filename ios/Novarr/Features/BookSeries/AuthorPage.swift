import Foundation

/// An author's page: the library's series of theirs, and the ones Hardcover
/// lists that the library lacks, as the website's page of that name. The
/// order is the server's. Pure, so it is unit tested. Mirrors android
/// domain/AuthorPage.kt.
enum AuthorPage {
    static let onWantedList = "On the wanted list"
    static let waitingForReview = "Waiting for review"
    static let inLibrary = "In the library"
    static let moreHeading = "More on Hardcover"
    static let addAllTitle = "Add the missing books?"
    static let addedAll = "Added to the wanted list."
    static let unsupported = "This server can't show authors' pages yet — update Novarr."

    /// The refusal of an author the library has nothing by; any other 404 is a server from before the page.
    static let unknownAuthorCode = "unknown_author"
    /// The refusal of an Add for a book the library has by now.
    static let inLibraryCode = "in_library"

    private static let defaultSpacingMinutes = 30

    /// What is known of the author on Hardcover. An answer this app doesn't know says nothing, like `off`.
    enum State: String, Sendable {
        case found, none, looking, hidden, off

        init(sent: String?) {
            let word = sent?.trimmingCharacters(in: .whitespacesAndNewlines).lowercased() ?? ""
            self = State(rawValue: word) ?? .off
        }
    }

    struct Page: Hashable, Sendable {
        var name: String
        /// The other people the field asked for names.
        var also: [String]
        var state: State
        /// Hardcover's name for the author (`name` when it gives none), and their page there.
        var catalogueName: String
        var catalogueURL: URL?
        /// The owner, while requests are on: Add, Search and Add all.
        var canAdd: Bool
        var spacingMinutes: Int
        var library: [Held]
        var more: [Card]
        var minor: [Card]
    }

    /// One of the library's series.
    struct Held: Hashable, Sendable {
        var id: String
        /// Its figures, as in the Series by author list.
        var series: AuthorSeries
        var description: String?
        var complete: Bool
        var coverURL: URL?
        var hardcoverName: String?
    }

    struct Years: Hashable, Sendable {
        var from: Int
        var until: Int
    }

    /// A series Hardcover lists. `id`: unique on the page, and the same after a reload.
    struct Card: Hashable, Sendable {
        var id: String
        var hardcoverID: Int?
        var name: String
        var url: URL?
        var description: String?
        var complete: Bool
        var years: Years?
        var coverURL: URL?
        var held: Int
        var missing: Int
        /// What Add all would add: the missing books with no open request.
        var toAdd: Int
        var entries: [Entry]
    }

    /// A book of a `Card`. `id` as for `Card`.
    struct Entry: Hashable, Sendable {
        var id: String
        /// Its number as shown; nil when it has none.
        var number: String?
        var title: String
        /// Who to look for it by: its first author, else the page's.
        var author: String
        var year: Int?
        var coverURL: URL?
        var inLibrary: Bool
        var novelID: Int?
        /// The owner's open request for it ("On the wanted list"); nil when there is none.
        var asked: String?
    }

    /// What a book's row offers.
    enum Offer: Hashable, Sendable {
        /// Nothing to do, only said.
        case said(String)
        /// The owner's Add and Search.
        case add
        case request
        case nothing
    }

    /// A row of the screen's list. Flat, so that a long page stays lazy.
    enum Row: Identifiable, Hashable, Sendable {
        case heading(String)
        /// `first`: no divider over it.
        case library(Held, first: Bool)
        case series(Card, first: Bool)
        /// The card's "Books", which folds its books away.
        case books(Card, expanded: Bool)
        case book(Card, Entry)
        case addAll(Card)
        /// The fold over the series hardly anyone has.
        case minor(count: Int, expanded: Bool)

        var id: String {
            switch self {
            case .heading(let text): "heading:\(text)"
            case .library(let held, _): held.id
            case .series(let card, _): card.id
            case .books(let card, _): "\(card.id)/books"
            case .book(_, let entry): entry.id
            case .addAll(let card): "\(card.id)/all"
            case .minor: "minor"
            }
        }
    }

    // MARK: The answer

    /// Row ids must be unique whatever the server sent: a repeated one is numbered.
    private struct UniqueIDs {
        private var used = Set<String>()

        mutating func unique(_ id: String) -> String {
            var candidate = id
            var number = 2
            while !used.insert(candidate).inserted {
                candidate = "\(id)#\(number)"
                number += 1
            }
            return candidate
        }
    }

    /// The page of an answer; `asked` names the author when the answer
    /// doesn't. A series or book without a name is left out.
    static func page(_ answer: AuthorCatalogueAnswer, asked: String) -> Page {
        var ids = UniqueIDs()
        let name = answer.author?.name ?? asked.trimmingCharacters(in: .whitespacesAndNewlines)
        var also: [String] = []
        for other in answer.also.compactMap(BookSeriesDetail.text) where !also.contains(other) { also.append(other) }
        let library = answer.library.map { (one: AuthorLibrarySeries) -> Held in
            Held(id: ids.unique("library:\(one.series.key)"), series: one.series, description: one.description,
                 complete: one.completed == true, coverURL: one.coverUrl, hardcoverName: one.hardcoverName)
        }
        let more = answer.more.compactMap { (one: CatalogueSeries) -> Card? in card(one, author: name, ids: &ids) }
        let minor = answer.minor.compactMap { (one: CatalogueSeries) -> Card? in card(one, author: name, ids: &ids) }
        return Page(name: name, also: also, state: State(sent: answer.catalogue?.state),
                    catalogueName: answer.catalogue?.name ?? name,
                    catalogueURL: answer.catalogue?.url.flatMap(CatalogueLinks.webURL),
                    canAdd: answer.canAdd,
                    spacingMinutes: max(answer.addAllSpacingMinutes ?? defaultSpacingMinutes, 0),
                    library: library, more: more, minor: minor)
    }

    private static func card(_ one: CatalogueSeries, author: String, ids: inout UniqueIDs) -> Card? {
        guard let name = one.name else { return nil }
        let id = ids.unique("series:\(one.hardcoverId.map(String.init) ?? name)")
        var entries: [Entry] = []
        for book in one.entries {
            guard let title = book.title else { continue }
            let number = BookSeriesGrouping.position(book.position)
            entries.append(Entry(
                id: ids.unique("\(id)/\(number ?? "")/\(title)"), number: number, title: title,
                author: book.authors.compactMap(BookSeriesDetail.text).first ?? author,
                year: book.year, coverURL: book.coverUrl, inLibrary: book.inLibrary, novelID: book.novelId,
                asked: book.wanted.map { $0 ? onWantedList : waitingForReview }))
        }
        return Card(id: id, hardcoverID: one.hardcoverId, name: name, url: one.url.flatMap(CatalogueLinks.webURL),
                    description: one.description, complete: one.completed == true,
                    years: one.years.count == 2 ? Years(from: one.years[0], until: one.years[1]) : nil,
                    coverURL: one.coverUrl,
                    held: one.held ?? entries.filter(\.inLibrary).count,
                    missing: one.missing ?? entries.filter { !$0.inLibrary }.count,
                    toAdd: max(one.toAdd ?? entries.filter { !$0.inLibrary && $0.asked == nil }.count, 0),
                    entries: entries)
    }

    // MARK: Rows

    /// The page as the list's rows: `expanded` are the cards (`Card.id`)
    /// whose books show, `minorShown` whether the minor ones do.
    static func rows(_ page: Page, expanded: Set<String>, minorShown: Bool) -> [Row] {
        var rows: [Row] = []
        func add(_ cards: [Card]) {
            for (offset, card) in cards.enumerated() {
                rows.append(.series(card, first: offset == 0))
                if !card.entries.isEmpty {
                    let open = expanded.contains(card.id)
                    rows.append(.books(card, expanded: open))
                    if open { rows += card.entries.map { (entry: Entry) -> Row in .book(card, entry) } }
                }
                if page.canAdd, card.toAdd > 0, card.hardcoverID != nil { rows.append(.addAll(card)) }
            }
        }
        if !page.library.isEmpty {
            rows.append(.heading(inLibrary))
            for (offset, held) in page.library.enumerated() { rows.append(.library(held, first: offset == 0)) }
        }
        if !page.more.isEmpty {
            rows.append(.heading(moreHeading))
            add(page.more)
        }
        if !page.minor.isEmpty {
            rows.append(.minor(count: page.minor.count, expanded: minorShown))
            if minorShown { add(page.minor) }
        }
        return rows
    }

    /// What the row of `entry` offers: the owner Add, everyone else Request while the server takes requests.
    static func offer(_ entry: Entry, canAdd: Bool, requestsOffered: Bool) -> Offer {
        if entry.inLibrary { return .said(inLibrary) }
        if canAdd {
            guard let asked = entry.asked else { return .add }
            return .said(asked)
        }
        return requestsOffered ? .request : .nothing
    }

    /// What Requests is searched for: "Undertow Ada Wren".
    static func query(_ entry: Entry) -> String {
        "\(entry.title) \(entry.author)".trimmingCharacters(in: .whitespacesAndNewlines)
    }

    /// The page once the book `entryID` was added: its row says `label` in
    /// place of the buttons, and its series has one less to add. The same
    /// page when that book is gone from it or already said so.
    static func added(_ page: Page, entryID: String, label: String?) -> Page {
        func update(_ cards: [Card]) -> [Card] {
            cards.map { (card: Card) -> Card in
                guard let index = card.entries.firstIndex(where: { $0.id == entryID && $0.asked == nil }) else { return card }
                var card = card
                card.toAdd = max(card.toAdd - 1, 0)
                card.entries[index].asked = BookSeriesDetail.text(label) ?? onWantedList
                return card
            }
        }
        var page = page
        page.more = update(page.more)
        page.minor = update(page.minor)
        return page
    }

    // MARK: Wording

    /// "3 series in the library · 12 more on Hardcover".
    static func totals(_ page: Page) -> String {
        let held = "\(SeriesByAuthor.seriesCount(page.library.count)) in the library"
        let others = page.more.count + page.minor.count
        return page.state == .found && others > 0 ? "\(held) · \(others.formatted()) more on Hardcover" : held
    }

    /// What is said about Hardcover's list; nil when there is nothing to say.
    static func stateNote(_ page: Page) -> String? {
        switch page.state {
        case .found: "Series list from Hardcover: \(page.catalogueName)"
        case .looking: "Looking this author up on Hardcover. Pull down to refresh in a minute."
        case .none: "Hardcover lists no series for this author."
        case .hidden, .off: nil
        }
    }

    /// "3 of 9 · 1 by this author · Complete · “Sea Saga” on Hardcover".
    static func libraryLine(_ held: Held) -> String {
        libraryParts(SeriesByAuthor.line(held.series), held).joined(separator: " · ")
    }

    /// The same for VoiceOver: "3 of 9 in your library, 1 by this author, …".
    static func spokenLibraryLine(_ held: Held) -> String {
        libraryParts(SeriesByAuthor.spokenLine(held.series), held).joined(separator: ", ")
    }

    private static func libraryParts(_ count: String, _ held: Held) -> [String] {
        [count, held.complete ? "Complete" : nil, held.hardcoverName.map { "“\($0)” on Hardcover" }].compactMap { $0 }
    }

    /// "1 of 3 in the library · 1 asked for · 2010–2012 · Complete".
    static func moreLine(_ card: Card, canAdd: Bool) -> String {
        moreParts(card, canAdd: canAdd, to: "–").joined(separator: " · ")
    }

    /// The same for VoiceOver: "…, 2010 to 2012, …".
    static func spokenMoreLine(_ card: Card, canAdd: Bool) -> String {
        moreParts(card, canAdd: canAdd, to: " to ").joined(separator: ", ")
    }

    private static func moreParts(_ card: Card, canAdd: Bool, to: String) -> [String] {
        let total = card.entries.count
        var parts = card.held > 0
            ? ["\(card.held.formatted()) of \(total.formatted()) in the library"]
            : [books(total), "none in the library"]
        let asked = card.missing - card.toAdd
        if canAdd, asked > 0 { parts.append("\(asked.formatted()) asked for") }
        if let years = card.years {
            parts.append(years.from == years.until ? "\(years.from)" : "\(years.from)\(to)\(years.until)")
        }
        if card.complete { parts.append("Complete") }
        return parts
    }

    /// "Add all 3 missing", or "Add the other 2" when some are asked for already.
    static func addAllLabel(_ card: Card) -> String {
        card.toAdd == card.missing ? "Add all \(card.toAdd.formatted()) missing" : "Add the other \(card.toAdd.formatted())"
    }

    /// What Add all asks before it does it.
    static func addAllText(_ card: Card, spacingMinutes: Int) -> String {
        let pace: String
        if spacingMinutes <= 0 {
            pace = "Each is searched at once."
        } else {
            let every = spacingMinutes == 1 ? "minute" : "\(spacingMinutes.formatted()) minutes"
            pace = "They are searched one every \(every), so they do not use up the day's searches."
        }
        return "Add \(books(card.toAdd)) of “\(card.name)” to the wanted list? \(pace)"
    }

    /// "7 more that hardly anyone on Hardcover has".
    static func minorLabel(_ count: Int) -> String { "\(count.formatted()) more that hardly anyone on Hardcover has" }

    private static func books(_ count: Int) -> String { "\(count.formatted()) \(count == 1 ? "book" : "books")" }
}
