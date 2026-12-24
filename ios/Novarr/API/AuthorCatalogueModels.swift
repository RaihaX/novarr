import Foundation

// An author's page: `GET /authors/catalogue?author=…`, and the owner's Add
// and Add all on it. As in BookSeriesModels.swift, null, missing or the wrong
// type never fails the decode. What is shown of it is `AuthorPage`.

/// 404 `unknown_author` when the library has no work by that author, 404
/// without that code from a server before the route.
struct AuthorCatalogueAnswer: Codable, Hashable, Sendable {
    var author: CatalogueAuthor?
    /// The other people the field asked for names, each with a page of their own.
    var also: [String]
    var catalogue: AuthorCatalogueState?
    /// The caller is the owner and requests are on: Add, Search and Add all.
    var canAdd: Bool
    /// What Add all costs, in the server's words; nil from an older server.
    var addAllNote: String?
    /// The library's series of theirs.
    var library: [AuthorLibrarySeries]
    /// What Hardcover lists that the library lacks, or has only part of.
    var more: [CatalogueSeries]
    /// As `more`: the ones hardly anyone on Hardcover has.
    var minor: [CatalogueSeries]

    enum CodingKeys: String, CodingKey {
        case author, also, catalogue, canAdd, addAllNote, library, more, minor
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        author = try? c.decodeIfPresent(CatalogueAuthor.self, forKey: .author)
        also = c.lossyArray(String.self, .also)
        catalogue = try? c.decodeIfPresent(AuthorCatalogueState.self, forKey: .catalogue)
        canAdd = c.lenientBool(.canAdd) ?? false
        addAllNote = BookSeriesDetail.text(c.lenientString(.addAllNote))
        library = c.lossyArray(AuthorLibrarySeries.self, .library)
        more = c.lossyArray(CatalogueSeries.self, .more)
        minor = c.lossyArray(CatalogueSeries.self, .minor)
    }
}

struct CatalogueAuthor: Codable, Hashable, Sendable {
    var name: String?
    var key: String?

    enum CodingKeys: String, CodingKey { case name, key }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        name = BookSeriesDetail.text(c.lenientString(.name))
        key = c.lenientString(.key)
    }
}

/// Hardcover's list of the author's series.
struct AuthorCatalogueState: Codable, Hashable, Sendable {
    /// `found`, `none`, `looking` (queued: ask again later), `hidden` (by the owner) or `off`.
    var state: String?
    var name: String?
    /// As sent: checked when it is shown.
    var url: String?
    var checkedAt: String?
    var linkedByOwner: Bool
    /// Picked by the name alone: maybe another writer of that name.
    var uncertain: Bool

    enum CodingKeys: String, CodingKey { case state, name, url, checkedAt, linkedByOwner, uncertain }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        state = c.lenientString(.state)
        name = BookSeriesDetail.text(c.lenientString(.name))
        url = c.lenientString(.url)
        checkedAt = c.lenientString(.checkedAt)
        linkedByOwner = c.lenientBool(.linkedByOwner) ?? false
        uncertain = c.lenientBool(.uncertain) ?? false
    }
}

/// One of the library's series: the figures of the Series by author list,
/// with what its card shows. Refused without a name, as `AuthorSeries` is.
struct AuthorLibrarySeries: Codable, Hashable, Sendable {
    var series: AuthorSeries
    var description: String?
    var completed: Bool?
    var coverUrl: URL?
    /// Hardcover's name for it, when it differs.
    var hardcoverName: String?

    enum CodingKeys: String, CodingKey { case description, completed, coverUrl, hardcoverName }

    init(from decoder: Decoder) throws {
        series = try AuthorSeries(from: decoder)
        let c = try decoder.container(keyedBy: CodingKeys.self)
        description = BookSeriesDetail.text(c.lenientString(.description))
        completed = c.lenientBool(.completed)
        coverUrl = c.lenientURL(.coverUrl)
        hardcoverName = BookSeriesDetail.text(c.lenientString(.hardcoverName))
    }

    /// The series' own fields beside the card's, as the server sends them.
    func encode(to encoder: Encoder) throws {
        try series.encode(to: encoder)
        var c = encoder.container(keyedBy: CodingKeys.self)
        try c.encodeIfPresent(description, forKey: .description)
        try c.encodeIfPresent(completed, forKey: .completed)
        try c.encodeIfPresent(coverUrl, forKey: .coverUrl)
        try c.encodeIfPresent(hardcoverName, forKey: .hardcoverName)
    }
}

/// A series Hardcover lists.
struct CatalogueSeries: Codable, Hashable, Sendable {
    var hardcoverId: Int?
    var name: String?
    /// As sent: checked when it is shown.
    var url: String?
    var description: String?
    var booksCount: Int?
    var completed: Bool?
    /// `[from, to]`; empty when unknown.
    var years: [Int]
    var coverUrl: URL?
    /// How many of `entries` the library has, how many it lacks, how many of
    /// those it holds inside a set, and how many of the rest have no open request.
    var held: Int?
    var missing: Int?
    var inSets: Int?
    var toAdd: Int?
    var entries: [CatalogueEntry]

    enum CodingKeys: String, CodingKey {
        case hardcoverId, name, url, description, booksCount, completed, years, coverUrl, held, missing, inSets, toAdd, entries
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        hardcoverId = c.lenientInt(.hardcoverId)
        name = BookSeriesDetail.text(c.lenientString(.name))
        url = c.lenientString(.url)
        description = BookSeriesDetail.text(c.lenientString(.description))
        booksCount = c.lenientInt(.booksCount)
        completed = c.lenientBool(.completed)
        years = c.lossyArray(Int.self, .years)
        coverUrl = c.lenientURL(.coverUrl)
        held = c.lenientInt(.held)
        missing = c.lenientInt(.missing)
        inSets = c.lenientInt(.inSets)
        toAdd = c.lenientInt(.toAdd)
        entries = c.lossyArray(CatalogueEntry.self, .entries)
    }
}

/// A book of a `CatalogueSeries`.
struct CatalogueEntry: Codable, Hashable, Sendable {
    var position: Double?
    var title: String?
    var authors: [String]
    var year: Int?
    var coverUrl: URL?
    var inLibrary: Bool
    var novelId: Int?
    /// The library's set that holds it, when the library lacks the book by itself.
    var inSet: CatalogueSet?
    /// For the owner: on the wanted list (true), an upload waiting for review (false), no open request (nil).
    var wanted: Bool?

    enum CodingKeys: String, CodingKey { case position, title, authors, year, coverUrl, inLibrary, novelId, inSet, wanted }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        position = c.lenientDouble(.position)
        title = BookSeriesDetail.text(c.lenientString(.title))
        authors = c.lossyArray(String.self, .authors)
        year = c.lenientInt(.year)
        coverUrl = c.lenientURL(.coverUrl)
        inLibrary = c.lenientBool(.inLibrary) ?? false
        novelId = c.lenientInt(.novelId)
        inSet = try? c.decodeIfPresent(CatalogueSet.self, forKey: .inSet)
        // Not `lenientBool`: a word it doesn't know would read as "waiting for review".
        wanted = try? c.decodeIfPresent(Bool.self, forKey: .wanted)
    }
}

/// A set of the library (an omnibus of books 1 to 3). An object without usable fields is still a set
/// ("In a set you have"), as on Android and the Kindle; anything that is not an object is none.
struct CatalogueSet: Codable, Hashable, Sendable {
    var novelId: Int?
    var title: String?

    enum CodingKeys: String, CodingKey { case novelId, title }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        novelId = c.lenientInt(.novelId)
        title = BookSeriesDetail.text(c.lenientString(.title))
    }
}

/// `POST /wanted`: the book is on the wanted list ("added"), or had an open request ("already").
struct WantedAnswer: Decodable, Sendable {
    var state: String?
    var message: String?
    /// What to show in place of Add ("On the wanted list").
    var label: String?
    var requestId: Int?

    enum CodingKeys: String, CodingKey { case state, message, label, requestId }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        state = c.lenientString(.state)
        message = BookSeriesDetail.text(c.lenientString(.message))
        label = BookSeriesDetail.text(c.lenientString(.label))
        requestId = c.lenientInt(.requestId)
    }
}

/// `POST /wanted/series`: what became of the series' missing books.
struct WantedSeriesAnswer: Decodable, Sendable {
    struct Refused: Decodable, Sendable {
        var title: String?
        var message: String?
        var code: String?
    }

    var added: Int
    var already: Int
    var refused: [Refused]
    var message: String?
    var lastSearchAt: String?

    enum CodingKeys: String, CodingKey { case added, already, refused, message, lastSearchAt }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        added = c.lenientInt(.added) ?? 0
        already = c.lenientInt(.already) ?? 0
        refused = c.lossyArray(Refused.self, .refused)
        message = BookSeriesDetail.text(c.lenientString(.message))
        lastSearchAt = c.lenientString(.lastSearchAt)
    }
}
