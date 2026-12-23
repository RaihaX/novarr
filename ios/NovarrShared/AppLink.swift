import Foundation

/// The app's own links (`novarr://`): what the Continue widget opens and what
/// the Shortcuts actions do. Small and strict: anything that isn't exactly
/// one of these is no link (nil), so a page that makes one up gets nothing.
///
///     novarr://continue                        what is being read, as Home's Continue
///     novarr://continue/<series>/<chapter>     that chapter
///     novarr://continue/<series>/<chapter>/pages   the same, in the page reader (manga, comics)
///     novarr://listen                          the audiobook last listened to, playing
///     novarr://listen/<audiobook>              its player, paused where it was
enum AppLink: Equatable, Sendable {
    case continueReading
    case read(novelId: Int, chapterId: Int, paged: Bool)
    case resumeAudiobook
    case player(audiobookId: Int)

    static let scheme = "novarr"
    private static let pages = "pages"

    /// One of the app's links, known or not (nothing else may handle it).
    static func isOurs(_ url: URL) -> Bool { url.scheme?.lowercased() == scheme }

    init?(_ url: URL) {
        guard Self.isOurs(url), let parts = URLComponents(url: url, resolvingAgainstBaseURL: false),
              parts.user == nil, parts.password == nil, parts.port == nil, parts.query == nil, parts.fragment == nil
        else { return nil }
        // "/40/1203" is ["", "40", "1203"]; no path at all is [""].
        let path = parts.percentEncodedPath.components(separatedBy: "/")
        guard path.first == "" else { return nil }
        let rest = Array(path.dropFirst())
        switch (parts.host?.lowercased(), rest.count) {
        case ("continue", 0):
            self = .continueReading
        case ("continue", 2), ("continue", 3):
            guard let novel = Self.id(rest[0]), let chapter = Self.id(rest[1]) else { return nil }
            if rest.count == 3, rest[2] != Self.pages { return nil }
            self = .read(novelId: novel, chapterId: chapter, paged: rest.count == 3)
        case ("listen", 0):
            self = .resumeAudiobook
        case ("listen", 1):
            guard let id = Self.id(rest[0]) else { return nil }
            self = .player(audiobookId: id)
        default:
            return nil
        }
    }

    var url: URL {
        let text = switch self {
        case .continueReading: "continue"
        case .read(let novel, let chapter, let paged): "continue/\(novel)/\(chapter)" + (paged ? "/\(Self.pages)" : "")
        case .resumeAudiobook: "listen"
        case .player(let id): "listen/\(id)"
        }
        // Letters, digits and slashes only: always a URL.
        return URL(string: "\(Self.scheme)://\(text)") ?? URL(fileURLWithPath: "/")
    }

    /// A positive whole number in plain digits (no sign, spaces or other scripts' digits).
    private static func id(_ text: String) -> Int? {
        guard !text.isEmpty, text.utf8.allSatisfy({ (48...57).contains($0) }), let id = Int(text), id > 0 else { return nil }
        return id
    }
}
