import Foundation

/// The links of a "Details" line, free of UI so they are unit-tested.
/// Mirrors `catalogueLinks()` in the web's requests-logic.js. The server
/// already decided who sees which link and their order: nothing is filtered
/// by kind or catalogue here.
enum CatalogueLinks {
    /// The most links one line shows (the web's MAX_CATALOGUE_LINKS).
    static let maxLinks = 4

    /// A link that can be opened.
    struct Shown: Hashable, Sendable {
        /// Exactly as the server sent it.
        var label: String
        var url: URL
        var exact: Bool
    }

    /// The links to show, in the server's order: those with a label and an
    /// absolute http(s) URL with a host, at most `maxLinks`.
    static func shown(_ links: [CatalogueLink]) -> [Shown] {
        let usable = links.compactMap { link -> Shown? in
            guard !link.label.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty,
                  let url = webURL(link.url) else { return nil }
            return Shown(label: link.label, url: url, exact: link.exact)
        }
        return Array(usable.prefix(maxLinks))
    }

    /// `raw` when it can be opened in a browser: an absolute http(s) address with a host.
    static func webURL(_ raw: String) -> URL? {
        guard let url = URL(string: raw.trimmingCharacters(in: .whitespacesAndNewlines)),
              let scheme = url.scheme?.lowercased(), scheme == "http" || scheme == "https",
              let host = url.host(), !host.isEmpty else { return nil }
        return url
    }
}
