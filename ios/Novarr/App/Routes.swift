import SwiftUI

// Push destinations added in 2.0 (Android parity). Each feature area owns
// the view behind its routes and registers them in its own
// `…Destinations()` modifier (Features/<Area>/<Area>Destinations.swift),
// chained by `novarrDestinations()` (NovarrApp.swift).

/// The reader's whole "Want to read" (Home's shelf "See all").
struct WantToReadRoute: Hashable {}

/// One category (a reading list) as a grid of covers (Home's "See all").
struct FolderRoute: Hashable {
    var id: Int
}

/// Manage categories: create, rename, reorder, hide on Home, delete.
struct CategoriesRoute: Hashable {}

/// Settings › Home: which sections Home shows, and the tab the app starts on.
struct HomeSettingsRoute: Hashable {}

/// The Library pushed on another section's stack (Home's "Open the Library").
struct LibraryRoute: Hashable {}

/// The screens Settings opens. Routes, not links to a view, so an open one
/// is part of the stack's path (`ScreenStack`).
enum SettingsRoute: Hashable {
    case reader, downloads, downloadedAudiobooks, fontLicences
}

/// The reader's own stats (Settings › Your stats, Home's stats card).
struct StatsRoute: Hashable {}

/// Reader requests, opened on a section.
struct RequestsRoute: Hashable {
    enum Section: String, Hashable, CaseIterable {
        /// Search / paste a link / Discover.
        case search
        /// My requests (and my audiobook uploads).
        case mine
        /// The owner's review queue (admins only).
        case review
        /// Everyone's requests already decided (the owner, where the server lets them decide).
        case decided
    }

    var section: Section = .search
    /// Search for this at once (on Search, for books): a series' missing book's Request button.
    var query: String? = nil
}

/// "Send ePubs to Novarr": files picked here, or opened from Files / the Share sheet.
struct BookUploadRoute: Hashable {
    /// Files already copied into the app (from `onOpenURL`); empty: pick here.
    var files: [URL] = []
}

/// Settings › Home › "Start on": the tab the app opens on, once per launch.
enum StartOn: String, CaseIterable, Identifiable, Sendable {
    case home, library, listen
    static let defaultsKey = "homeStartOn"
    var id: String { rawValue }
    var title: String {
        switch self {
        case .home: "Home"
        case .library: "Library"
        case .listen: "Listen"
        }
    }
}

/// Files handed to the app by Files or the Share sheet ("Open in Novarr"),
/// taken into the app; ePubs go to the book upload, audio to the audiobook upload.
struct IncomingFiles: Identifiable, Hashable {
    enum Kind: Hashable { case books, audio }
    var id = UUID()
    var kind: Kind
    var files: [URL]

    static let audioExtensions: Set<String> = ["m4b", "m4a", "mp4", "mp3", "aac", "ogg", "opus", "flac"]

    /// Takes an opened file into Caches/Incoming and says what it is; nil for
    /// anything else. iOS hands a file over as a copy in Documents/Inbox that
    /// the app has to delete: that one is moved, or removed when it can't be
    /// used. A file from anywhere else is copied, and stays as it is.
    static func receive(_ url: URL, documents: URL = .documentsDirectory, caches: URL = .cachesDirectory) -> IncomingFiles? {
        let inbox = isInInbox(url, documents: documents)
        // Moved away by now, unless something went wrong.
        defer { if inbox { try? FileManager.default.removeItem(at: url) } }
        let ext = url.pathExtension.lowercased()
        let kind: Kind
        if ext == "epub" { kind = .books } else if audioExtensions.contains(ext) { kind = .audio } else { return nil }
        let scoped = url.startAccessingSecurityScopedResource()
        defer { if scoped { url.stopAccessingSecurityScopedResource() } }
        let fm = FileManager.default
        let folder = caches.appending(path: "Incoming/\(UUID().uuidString)", directoryHint: .isDirectory)
        do {
            try fm.createDirectory(at: folder, withIntermediateDirectories: true)
            let copy = folder.appending(path: url.lastPathComponent)
            if inbox { try fm.moveItem(at: url, to: copy) } else { try fm.copyItem(at: url, to: copy) }
            return IncomingFiles(kind: kind, files: [copy])
        } catch {
            try? fm.removeItem(at: folder)
            return nil
        }
    }

    private static func isInInbox(_ url: URL, documents: URL) -> Bool {
        guard url.isFileURL else { return false }
        let inbox = documents.appending(path: "Inbox").resolvingSymlinksInPath().path
        return url.resolvingSymlinksInPath().path.hasPrefix(inbox + "/")
    }

    /// Younger files are left alone at launch: the app may have been started to open one.
    static let leftoverAge: TimeInterval = 60 * 60

    /// At launch: deletes opened files that were never taken in (opened while
    /// signed out, or before the app removed them itself) and copies whose
    /// upload never started.
    static func sweepLeftovers(documents: URL = .documentsDirectory, caches: URL = .cachesDirectory, now: Date = Date()) {
        let fm = FileManager.default
        for folder in [documents.appending(path: "Inbox"), caches.appending(path: "Incoming")] {
            // The change date is when the file got here; its modification date can be the original's.
            let key = URLResourceKey.attributeModificationDateKey
            for url in (try? fm.contentsOfDirectory(at: folder, includingPropertiesForKeys: [key])) ?? [] {
                guard let arrived = try? url.resourceValues(forKeys: [key]).attributeModificationDate,
                      now.timeIntervalSince(arrived) > leftoverAge else { continue }
                try? fm.removeItem(at: url)
            }
        }
    }
}

/// Every audiobook (the Listen tab's content, also pushable).
struct AudiobooksRoute: Hashable {}

/// The full-screen audiobook player, opening audiobook `id` if another is loaded.
struct PlayerRoute: Hashable, Identifiable {
    var id: Int
}

/// "Upload an audiobook": for book `novelId` (nil: none chosen, matched later),
/// with files already picked or shared in (empty: pick on the screen).
struct AudiobookUploadRoute: Hashable {
    var novelId: Int?
    var title: String = ""
    var files: [URL] = []
}

/// A BOOK series' page (Skyward, Mistborn …), not a work's ("series" in
/// much of the app means any work). Opens at once with the members the
/// list already has, in series order, then loads the full series.
struct BookSeriesRoute: Hashable {
    var name: String
    var books: [NovelSummary] = []
    var audiobooks: [AudiobookSummary] = []
}

/// A comic COLLECTION's screen (Library › Comics): related comic series the
/// owner put together. It shows what `library` has loaded, and follows it
/// (a reload, a mark), so the route holds the model and not a copy.
struct ComicCollectionRoute: Hashable {
    var name: String
    var library: LibraryModel

    static func == (a: ComicCollectionRoute, b: ComicCollectionRoute) -> Bool {
        a.name == b.name && a.library === b.library
    }

    func hash(into hasher: inout Hasher) {
        hasher.combine(name)
        hasher.combine(ObjectIdentifier(library))
    }
}

/// "Series by author": every BOOK series of the library under its authors.
struct SeriesByAuthorRoute: Hashable {}

/// An author's page. `author`: as a book or a series names them, maybe
/// several people (the page is the first one's).
struct AuthorRoute: Hashable {
    var author: String
}
