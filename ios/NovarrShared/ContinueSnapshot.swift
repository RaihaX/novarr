import Foundation

/// What the Continue widget shows: written by the app, read by the widget.
/// Nothing else crosses over (no server address, no sign-in token).
struct ContinueSnapshot: Codable, Equatable, Sendable {
    enum Kind: String, Codable, Sendable { case reading, listening }

    var kind: Kind
    var title: String
    /// The chapter, or "42% · 3 h 10 min left" (`ContinueText`).
    var subtitle: String
    /// 0...1, for the progress line.
    var fraction: Double
    /// The series and chapter (reading), or the audiobook (listening).
    var novelId: Int?
    var chapterId: Int?
    /// Manga or comic: opens the page reader.
    var paged = false
    var audiobookId: Int?
    /// The cover's file name beside the snapshot; nil without one.
    var cover: String?
    /// Whose it is: a digest of the server and account, so that another
    /// account never finds this one's (`ContinueCenter`).
    var owner: String

    /// Where a tap goes.
    var link: AppLink? {
        switch kind {
        case .reading:
            guard let novelId, let chapterId else { return nil }
            return .read(novelId: novelId, chapterId: chapterId, paged: paged)
        case .listening:
            return audiobookId.map { .player(audiobookId: $0) }
        }
    }
}

extension ContinueSnapshot {
    /// The line above the title.
    var heading: String { kind == .listening ? ContinueText.continueListening : ContinueText.continueReading }
    /// "Continue reading: Skyward, Chapter 5".
    var spoken: String { "\(heading): \(title), \(subtitle)" }
}

/// The words the widget and the Shortcuts actions share (the same as on Android).
enum ContinueText {
    static let widgetName = "Continue"
    static let widgetDescription = "Go back to what you were reading or listening to."
    static let continueReading = "Continue reading"
    static let continueListening = "Continue listening"
    static let nothing = "Nothing in progress"
    static let spokenNothing = "Novarr. \(nothing)"
}

/// The snapshot's files, in the App Group's container: `snapshot.json` and
/// one small cover image. Without a container (the entitlement is missing)
/// there is never a snapshot, and writing does nothing.
struct ContinueSnapshotStore: Sendable {
    static let appGroup = "group.au.com.atomicinsights.novarr"
    /// The widget's kind, for reloading its timeline.
    static let widgetKind = "au.com.atomicinsights.novarr.continue"
    static let fileName = "snapshot.json"

    let directory: URL?

    init(directory: URL?) { self.directory = directory }

    static let shared = ContinueSnapshotStore(
        directory: FileManager.default.containerURL(forSecurityApplicationGroupIdentifier: appGroup)?
            .appending(path: "continue", directoryHint: .isDirectory))

    func read() -> ContinueSnapshot? {
        guard let file = directory?.appending(path: Self.fileName), let data = try? Data(contentsOf: file) else { return nil }
        return try? JSONDecoder().decode(ContinueSnapshot.self, from: data)
    }

    func coverData(_ snapshot: ContinueSnapshot) -> Data? {
        snapshot.cover.flatMap(coverFile).flatMap { try? Data(contentsOf: $0) }
    }

    func hasCover(_ name: String) -> Bool {
        coverFile(name).map { FileManager.default.fileExists(atPath: $0.path) } ?? false
    }

    /// Writes the snapshot (`cover`: its image, unless that is here already)
    /// and removes the covers of earlier ones. Throws when it couldn't.
    func write(_ snapshot: ContinueSnapshot, cover: Data?) throws {
        guard let directory else { return }
        let fm = FileManager.default
        try fm.createDirectory(at: directory, withIntermediateDirectories: true)
        // The image first: the widget may read at any moment.
        if let cover, let file = snapshot.cover.flatMap(coverFile) { try cover.write(to: file, options: .atomic) }
        try JSONEncoder().encode(snapshot).write(to: directory.appending(path: Self.fileName), options: .atomic)
        for name in (try? fm.contentsOfDirectory(atPath: directory.path)) ?? []
        where name != Self.fileName && name != snapshot.cover {
            try? fm.removeItem(at: directory.appending(path: name))
        }
    }

    /// Whether there was anything to remove.
    @discardableResult
    func remove() -> Bool {
        guard let directory, FileManager.default.fileExists(atPath: directory.path) else { return false }
        try? FileManager.default.removeItem(at: directory)
        return true
    }

    /// A plain file name only: never a path out of the folder.
    private func coverFile(_ name: String) -> URL? {
        guard !name.isEmpty, !name.contains("/"), name != "..", name != "." else { return nil }
        return directory?.appending(path: name)
    }
}
