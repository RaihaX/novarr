import Foundation

/// UTF-16 units `start` up to `start + length` of a `ChapterHit.excerpt` (`NSRange` semantics).
struct TextMatch: Codable, Hashable, Sendable {
    var start: Int
    var length: Int
}

/// One chapter `GET /search` found.
struct ChapterHit: Hashable, Sendable, Identifiable {
    var chapter: ChapterListItem
    var novel: NovelSummary
    /// Plain text around the first match; empty for chapters without text.
    var excerpt: String = ""
    /// The parts to show in bold (`ChapterSearch.boldRanges`); none when only the title matched.
    var matches: [TextMatch] = []

    var id: Int { chapter.id }
}

extension ChapterHit: Decodable {
    enum CodingKeys: String, CodingKey { case chapter, novel, excerpt, matches }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        chapter = try c.decode(ChapterListItem.self, forKey: .chapter)
        novel = try c.decode(NovelSummary.self, forKey: .novel)
        excerpt = c.lenientString(.excerpt) ?? ""
        matches = c.lossyArray(TextMatch.self, .matches)
    }
}

/// `GET /search`: one page of chapters whose title, then whose text, matches.
struct ChapterHitsPage: Decodable, Sendable, Equatable {
    var query: String
    var page: Int
    var hasMore: Bool
    var results: [ChapterHit]

    enum CodingKeys: String, CodingKey { case query, page, hasMore, results }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        guard c.contains(.results) else {
            throw DecodingError.keyNotFound(
                CodingKeys.results, .init(codingPath: [], debugDescription: "Missing results"))
        }
        query = c.lenientString(.query) ?? ""
        page = c.lenientInt(.page) ?? 1
        hasMore = c.lenientBool(.hasMore) ?? false
        results = c.lossyArray(ChapterHit.self, .results)
    }
}
