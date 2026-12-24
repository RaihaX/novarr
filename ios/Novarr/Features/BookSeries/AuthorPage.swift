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
    static let uncertainNote = "Hardcover's author was picked by name alone and may be another writer of that name."
    static let addAllOff = "Add all is off until the author is confirmed: open this author's page on the Novarr website and choose “This is the right author”."
    static let addedAll = "Added to the wanted list."
    static let addAllNoAnswer = "No answer from the server. Some of the books may have been added."

    /// Whether an HTTP `status` is Novarr's own answer. A gateway's is not
    /// (502, 504, and 520 to 527 of the tunnel in front of it): the request
    /// may have reached the server and run all the same.
    static func isAnswer(status: Int) -> Bool {
        status != 502 && status != 504 && !(520...527).contains(status)
    }
    static let unsupported = "This server can't show authors' pages yet — update Novarr."

    /// The refusal of an author the library has nothing by; any other 404 is a server from before the page.
    static let unknownAuthorCode = "unknown_author"
    /// The refusal of an Add for a book the library has by now.
    static let inLibraryCode = "in_library"
    /// The refusal of an Add all for an author picked by name alone.
    static let uncertainCode = "author_uncertain"

    /// What Add all costs, when the server doesn't say.
    private static let defaultAddAllNote = "They are searched one after another."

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
        /// Found by the name alone: maybe another writer's list, so no Add all.
        var uncertain: Bool
        /// The owner, while requests are on: Add, Search and Add all.
        var canAdd: Bool
        /// What Add all costs, in the server's words.
        var addAllNote: String?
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
        /// How many of the missing books the library holds inside a set.
        var inSets: Int
        /// What Add all would add: the missing books in no set and with no open request.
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
        /// The library's set that holds it, when the library lacks the book by itself.
        var inSet: HeldSet?
        /// The owner's open request for it ("On the wanted list"); nil when there is none.
        var asked: String?
    }

    struct HeldSet: Hashable, Sendable {
        var novelID: Int?
        var title: String?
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
        /// In place of Add all while the author is uncertain: why there is none.
        case addAllOff(Card)
        /// The fold over the series hardly anyone has.
        case minor(count: Int, expanded: Bool)

        var id: String {
            switch self {
            case .heading(let text): "heading:\(text)"
            case .library(let held, _): held.id
            case .series(let card, _): card.id
            case .books(let card, _): "\(card.id)/books"
            case .book(_, let entry): entry.id
            case .addAll(let card), .addAllOff(let card): "\(card.id)/all"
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
        let state = State(sent: answer.catalogue?.state)
        return Page(name: name, also: also, state: state,
                    catalogueName: answer.catalogue?.name ?? name,
                    catalogueURL: answer.catalogue?.url.flatMap(CatalogueLinks.webURL),
                    uncertain: state == .found && answer.catalogue?.uncertain == true,
                    canAdd: answer.canAdd, addAllNote: answer.addAllNote,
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
                inSet: book.inSet.map { (set: CatalogueSet) -> HeldSet in HeldSet(novelID: set.novelId, title: set.title) },
                asked: book.wanted.map { $0 ? onWantedList : waitingForReview }))
        }
        return Card(id: id, hardcoverID: one.hardcoverId, name: name, url: one.url.flatMap(CatalogueLinks.webURL),
                    description: one.description, complete: one.completed == true,
                    years: one.years.count == 2 ? Years(from: one.years[0], until: one.years[1]) : nil,
                    coverURL: one.coverUrl,
                    held: one.held ?? entries.filter(\.inLibrary).count,
                    missing: one.missing ?? entries.filter { !$0.inLibrary }.count,
                    inSets: max(one.inSets ?? entries.filter { $0.inSet != nil }.count, 0),
                    toAdd: max(one.toAdd ?? entries.filter { !$0.inLibrary && $0.inSet == nil && $0.asked == nil }.count, 0),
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
                if page.canAdd, card.toAdd > 0, card.hardcoverID != nil {
                    rows.append(page.uncertain ? .addAllOff(card) : .addAll(card))
                }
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
    /// place of the buttons, as does every other row of the same title and
    /// author (the server goes by those, not by the series), and each series
    /// has that many less to add (a book a set holds was never counted). The
    /// same page when that book is gone from it or already said so.
    static func added(_ page: Page, entryID: String, label: String?) -> Page {
        guard let book = (page.more + page.minor).lazy.flatMap(\.entries).first(where: { $0.id == entryID }),
              book.asked == nil else { return page }
        let title = SeriesByAuthor.fold(book.title)
        let author = book.author.trimmingCharacters(in: .whitespacesAndNewlines)
        let said = BookSeriesDetail.text(label) ?? onWantedList
        func isIt(_ entry: Entry) -> Bool {
            !entry.inLibrary && entry.asked == nil
                && entry.author.trimmingCharacters(in: .whitespacesAndNewlines).caseInsensitiveCompare(author) == .orderedSame
                && SeriesByAuthor.fold(entry.title) == title
        }
        func update(_ cards: [Card]) -> [Card] {
            cards.map { (card: Card) -> Card in
                var card = card
                for index in card.entries.indices where isIt(card.entries[index]) {
                    if card.entries[index].inSet == nil { card.toAdd = max(card.toAdd - 1, 0) }
                    card.entries[index].asked = said
                }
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

    /// Said under `stateNote` while the author is uncertain.
    static func uncertainLine(_ page: Page) -> String? { page.uncertain ? uncertainNote : nil }

    /// "In a set you have: Sea Omnibus"; nil for a book in no set.
    static func setNote(_ entry: Entry) -> String? {
        entry.inSet.map { (set: HeldSet) -> String in
            set.title.map { "In a set you have: \($0)" } ?? "In a set you have"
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

    /// "1 of 5 in the library · 2 in a set of the library · 1 asked for · 2010–2014 · Complete".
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
        if card.inSets > 0 { parts.append("\(card.inSets.formatted()) in a set of the library") }
        let asked = card.missing - card.inSets - card.toAdd
        if canAdd, asked > 0 { parts.append("\(asked.formatted()) asked for") }
        if let years = card.years {
            parts.append(years.from == years.until ? "\(years.from)" : "\(years.from)\(to)\(years.until)")
        }
        if card.complete { parts.append("Complete") }
        return parts
    }

    /// "Add all 3 missing", or "Add the other 2" when some are asked for already.
    static func addAllLabel(_ card: Card) -> String {
        card.toAdd == card.missing - card.inSets ? "Add all \(card.toAdd.formatted()) missing" : "Add the other \(card.toAdd.formatted())"
    }

    /// What Add all asks before it does it; `note` is what it costs (`Page.addAllNote`).
    static func addAllText(_ card: Card, note: String?) -> String {
        "Add \(books(card.toAdd)) of “\(card.name)” to the wanted list? \(note ?? defaultAddAllNote)"
    }

    /// "7 more that hardly anyone on Hardcover has".
    static func minorLabel(_ count: Int) -> String { "\(count.formatted()) more that hardly anyone on Hardcover has" }

    private static func books(_ count: Int) -> String { "\(count.formatted()) \(count == 1 ? "book" : "books")" }
}
