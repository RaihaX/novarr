import Foundation

// A BOOK series (Skyward, Mistborn …): `GET /series?name=…`. Not the app's
// "series", which is any work. Every field is optional on the wire: null,
// missing or the wrong type never fails the decode (an entry without a
// title is "Untitled"), and fields a newer server adds are ignored.

/// `{"series": {…}}`.
struct BookSeriesEnvelope: Decodable, Sendable {
    var series: BookSeriesDetail
}

/// A book series as the server knows it: what it is, how many books it has,
/// and each book in order with what the library has of it.
struct BookSeriesDetail: Codable, Hashable, Sendable {
    var name: String
    var author: String?
    var description: String?
    /// How many books the series has (nil: not known).
    var booksCount: Int?
    /// True: complete; false: ongoing; nil: not known.
    var completed: Bool?
    /// How many of its books the library has (nil: count the entries).
    var inLibrary: Int?
    /// Where the series came from ("hardcover"), and its page there.
    var source: String?
    var url: URL?
    var entries: [BookSeriesEntry]
    /// Its pages on the catalogues (empty when none, or an older server); shown by `CatalogueLinks.shown`.
    var catalogueLinks: [CatalogueLink]

    enum CodingKeys: String, CodingKey {
        case name, author, description, booksCount, completed, inLibrary, source, url, entries
        case catalogueLinks
    }

    init(name: String, author: String? = nil, description: String? = nil, booksCount: Int? = nil,
         completed: Bool? = nil, inLibrary: Int? = nil, source: String? = nil, url: URL? = nil,
         entries: [BookSeriesEntry] = [], catalogueLinks: [CatalogueLink] = []) {
        self.name = name
        self.author = author
        self.description = description
        self.booksCount = booksCount
        self.completed = completed
        self.inLibrary = inLibrary
        self.source = source
        self.url = url
        self.entries = entries
        self.catalogueLinks = catalogueLinks
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        name = Self.text(c.lenientString(.name)) ?? ""
        author = Self.text(c.lenientString(.author))
        description = Self.text(c.lenientString(.description))
        booksCount = c.lenientInt(.booksCount)
        completed = c.lenientBool(.completed)
        inLibrary = c.lenientInt(.inLibrary)
        source = Self.text(c.lenientString(.source))
        url = c.lenientURL(.url)
        entries = c.lossyArray(BookSeriesEntry.self, .entries)
        catalogueLinks = c.lossyArray(CatalogueLink.self, .catalogueLinks)
    }

    /// Trimmed, nil when blank.
    static func text(_ raw: String?) -> String? {
        guard let trimmed = raw?.trimmingCharacters(in: .whitespacesAndNewlines), !trimmed.isEmpty else { return nil }
        return trimmed
    }

    /// "3 in your library": the server's count, else the entries the library has.
    var inLibraryCount: Int { inLibrary ?? entries.filter(\.inLibrary).count }
}

/// One book of the series: in the library (its book and/or audiobooks), or missing (with what to request).
struct BookSeriesEntry: Codable, Hashable, Sendable {
    var position: Double?
    var title: String
    var author: String?
    var year: Int?
    var coverUrl: URL?
    var inLibrary: Bool
    /// The library's book (a novel summary as in the library list); nil when
    /// the library has only the audiobook, or nothing.
    var novel: NovelSummary?
    /// The library's audiobooks of it (summaries as in the Listen list), in listening order.
    var audiobooks: [AudiobookSummary]
    /// What to search Requests for when it is missing; nil for one the library has.
    var requestQuery: String?

    enum CodingKeys: String, CodingKey {
        case position, title, author, year, coverUrl, inLibrary, novel, audiobooks, requestQuery
    }

    init(position: Double? = nil, title: String, author: String? = nil, year: Int? = nil, coverUrl: URL? = nil,
         inLibrary: Bool, novel: NovelSummary? = nil, audiobooks: [AudiobookSummary] = [],
         requestQuery: String? = nil) {
        self.position = position
        self.title = title
        self.author = author
        self.year = year
        self.coverUrl = coverUrl
        self.inLibrary = inLibrary
        self.novel = novel
        self.audiobooks = audiobooks
        self.requestQuery = requestQuery
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        position = c.lenientDouble(.position).flatMap { $0.isFinite ? $0 : nil }
        novel = try? c.decodeIfPresent(NovelSummary.self, forKey: .novel)
        audiobooks = c.lossyArray(AudiobookSummary.self, .audiobooks)
        title = BookSeriesDetail.text(c.lenientString(.title)) ?? novel?.name ?? audiobooks.first?.title ?? "Untitled"
        author = BookSeriesDetail.text(c.lenientString(.author))
        year = c.lenientInt(.year)
        coverUrl = c.lenientURL(.coverUrl)
        // Missing `in_library`: in it when it came with a book or an audiobook.
        inLibrary = c.lenientBool(.inLibrary) ?? (novel != nil || !audiobooks.isEmpty)
        requestQuery = BookSeriesDetail.text(c.lenientString(.requestQuery))
    }

    /// The cover to show: the entry's own, else its book's or audiobook's.
    var cover: URL? { coverUrl ?? novel?.coverUrl ?? audiobooks.first?.coverUrl }
}
