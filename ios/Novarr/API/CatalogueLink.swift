import Foundation

/// One entry of `catalogue_links`: a title's page on a catalogue (Comic Vine,
/// NovelUpdates …) or its source, or a search there. The LAST key of a
/// request, a novel detail, an audiobook detail and a book series; an older
/// server sends none. An entry without a text `label` and `url` fails to
/// decode, so the lossy list around it drops just that entry. Which of them
/// can be shown is `CatalogueLinks.shown`.
struct CatalogueLink: Codable, Hashable, Sendable {
    var label: String
    /// As sent: checked when it is shown.
    var url: String
    /// The record itself; false: a search on the catalogue (its label says "Search …").
    var exact: Bool

    enum CodingKeys: String, CodingKey { case label, url, exact }

    init(label: String, url: String, exact: Bool = false) {
        self.label = label
        self.url = url
        self.exact = exact
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        label = try c.decode(String.self, forKey: .label)
        url = try c.decode(String.self, forKey: .url)
        exact = (try? c.decode(Bool.self, forKey: .exact)) ?? false
    }
}
