import Foundation
import Observation

/// Fetches chapters into the offline store, a few at a time, per novel.
/// App-wide so a download keeps going when the user leaves the novel screen.
/// Text chapters (web novels, books) are saved as JSON; page chapters
/// (manga, comics: `manga: true`) as their page images (fetched from the
/// pre-signed URLs, without headers) plus the pages index.
@MainActor
@Observable
final class DownloadManager {
    struct Job: Equatable {
        var total: Int
        var done = 0
        var failed = 0
        /// Held back until the device is on Wi-Fi (`wifiOnly`).
        var waitingForWifi = false
        var fraction: Double { total == 0 ? 1 : Double(done + failed) / Double(total) }
    }

    private(set) var jobs: [Int: Job] = [:]
    /// Bumped whenever offline content changes, so screens can re-read what's cached.
    private(set) var revision = 0
    private(set) var lastMessage: [Int: String] = [:]
    @ObservationIgnored private var tasks: [Int: Task<Void, Never>] = [:]

    private static let concurrency = 4
    nonisolated static let waitingForWifi = "Waiting for Wi-Fi"

    /// Settings: chapters and manga are fetched on Wi-Fi only (a network that
    /// isn't expensive, as for audiobooks). Off by default.
    var wifiOnly: Bool {
        didSet {
            guard wifiOnly != oldValue else { return }
            defaults.set(wifiOnly, forKey: Self.wifiOnlyKey)
            network.wakeAll()
        }
    }
    static let wifiOnlyKey = "downloads.wifiOnlyChapters"

    @ObservationIgnored private let network: NetworkConditions
    @ObservationIgnored private let defaults: UserDefaults
    /// The wait before another attempt; injectable for tests.
    @ObservationIgnored var retrySleep: @Sendable (Duration) async throws -> Void = { try await Task.sleep(for: $0) }

    init(network: NetworkConditions, defaults: UserDefaults = .standard) {
        self.network = network
        self.defaults = defaults
        wifiOnly = defaults.bool(forKey: Self.wifiOnlyKey)
    }

    func isDownloading(_ novelId: Int) -> Bool { jobs[novelId] != nil }

    func start(novelId: Int, chapterIds: [Int], manga: Bool = false, client: APIClient, store: OfflineStore) {
        guard jobs[novelId] == nil else { return }
        lastMessage[novelId] = nil
        guard !chapterIds.isEmpty else {
            lastMessage[novelId] = "Everything is already on this device."
            return
        }
        jobs[novelId] = Job(total: chapterIds.count)

        tasks[novelId] = Task { [weak self] in
            await withTaskGroup(of: Bool.self) { group in
                var pending = chapterIds.makeIterator()

                func addNext() -> Bool {
                    guard let id = pending.next() else { return false }
                    group.addTask { [weak self] in
                        await self?.fetch(novelId: novelId) { wifiOnly in
                            if manga {
                                return try await Self.saveManga(try await client.mangaPages(id: id), novelId: novelId,
                                                                store: store, session: client.session, wifiOnly: wifiOnly)
                            }
                            var chapter = try await client.chapter(id: id)
                            if chapter.novelId == 0 { chapter.novelId = novelId }
                            await store.saveChapter(chapter)
                            // Only a chapter with text is kept (and counts as saved).
                            return chapter.downloaded && !chapter.paragraphs.isEmpty
                        } ?? false
                    }
                    return true
                }

                for _ in 0..<Self.concurrency { if !addNext() { break } }
                while let ok = await group.next() {
                    if Task.isCancelled { group.cancelAll(); break }
                    self?.record(novelId: novelId, ok: ok)
                    _ = addNext()
                }
            }
            self?.finish(novelId: novelId, cancelled: Task.isCancelled)
        }
    }

    /// One chapter: `save` up to `ChapterRetry.attempts` times, each once the
    /// network allows it. `save` says whether the chapter was kept.
    private func fetch(novelId: Int, _ save: @Sendable (_ wifiOnly: Bool) async throws -> Bool) async -> Bool {
        var attempt = 1
        while true {
            await waitForWifi(novelId: novelId)
            guard !Task.isCancelled else { return false }
            do {
                return try await save(wifiOnly)
            } catch {
                guard !Task.isCancelled, let delay = ChapterRetry.delay(afterAttempt: attempt, APIError.from(error)) else { return false }
                try? await retrySleep(delay)
                // Cut off by leaving Wi-Fi: it waits for it, and that attempt doesn't count.
                if !isHeldBack { attempt += 1 }
            }
        }
    }

    private var isHeldBack: Bool { wifiOnly && !network.allows(wifiOnly: true) }

    private func waitForWifi(novelId: Int) async {
        guard isHeldBack else { return }
        jobs[novelId]?.waitingForWifi = true
        await network.wait { !self.isHeldBack }
        if !isHeldBack { jobs[novelId]?.waitingForWifi = false }
    }

    /// Every page image first, then the index that marks the chapter
    /// complete. Pages already on disk are kept. False when the chapter has
    /// no pages yet or can't be written; throws when an image can't be fetched.
    /// `wifiOnly`: images aren't fetched over an expensive network.
    nonisolated static func saveManga(_ pages: MangaPages, novelId: Int, store: OfflineStore,
                                      session: URLSession, wifiOnly: Bool = false) async throws -> Bool {
        guard !pages.pages.isEmpty else { return false }
        let fm = FileManager.default
        for page in pages.pages {
            guard !Task.isCancelled, let url = page.url else { return false }
            let target = store.pageFile(novelId: novelId, chapterId: pages.chapter.id, page: page.page)
            if let size = (try? fm.attributesOfItem(atPath: target.path))?[.size] as? Int, size > 0 { continue }
            // Pre-signed: a plain GET, no token or other header.
            var request = URLRequest(url: url, timeoutInterval: 60)
            request.setValue("image/*", forHTTPHeaderField: "Accept")
            request.allowsExpensiveNetworkAccess = !wifiOnly
            let (data, response) = try await session.data(for: request)
            guard let http = response as? HTTPURLResponse else { return false }
            guard (200..<300).contains(http.statusCode) else { throw APIError.http(status: http.statusCode, message: nil) }
            guard !data.isEmpty else { return false }
            do {
                try fm.createDirectory(at: target.deletingLastPathComponent(), withIntermediateDirectories: true)
                try data.write(to: target, options: .atomic)
            } catch {
                return false
            }
        }
        await store.saveMangaIndex(pages, novelId: novelId)
        return true
    }

    func cancel(novelId: Int) {
        tasks[novelId]?.cancel()
    }

    /// Stops every download, e.g. when the account or server changes.
    func cancelAll() {
        for task in tasks.values { task.cancel() }
    }

    func remove(novelId: Int, store: OfflineStore) async {
        cancel(novelId: novelId)
        await store.removeChapters(novelId: novelId)
        lastMessage[novelId] = nil
        revision += 1
    }

    func contentChanged() { revision += 1 }

    private func record(novelId: Int, ok: Bool) {
        guard var job = jobs[novelId] else { return }
        if ok { job.done += 1 } else { job.failed += 1 }
        jobs[novelId] = job
        // Refresh "available offline" counts as we go, but not on every chapter.
        if job.done % 25 == 0 { revision += 1 }
    }

    private func finish(novelId: Int, cancelled: Bool) {
        if let job = jobs[novelId] {
            if cancelled {
                lastMessage[novelId] = "Download cancelled after \(job.done) chapters."
            } else if job.failed > 0 {
                lastMessage[novelId] = "Saved \(job.done) chapters; \(job.failed) couldn't be fetched."
            } else {
                lastMessage[novelId] = "Saved \(job.done) chapters for offline reading."
            }
        }
        jobs[novelId] = nil
        tasks[novelId] = nil
        revision += 1
    }
}

/// When a chapter that couldn't be fetched is tried again: the connection
/// failed or the server had a problem (5xx). An answer that says no (4xx)
/// stands, and so does one that makes no sense.
enum ChapterRetry {
    static let attempts = 3

    /// The wait after failed attempt `attempt` (1 for the first); nil: no more.
    static func delay(afterAttempt attempt: Int, _ error: APIError) -> Duration? {
        guard attempt < attempts, error.isConnectivity || (error.status ?? 0) >= 500 else { return nil }
        return attempt == 1 ? .seconds(1) : .seconds(3)
    }
}
