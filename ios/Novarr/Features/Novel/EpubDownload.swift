import SwiftUI

/// "Download ePub" for a web novel or a book: ask the server for the file's
/// state, have it built when there is none or it is out of date (web novels
/// only), wait for the build, then fetch the file. The steps are here, free of
/// UI, so they are unit-tested.
///
/// A book is never built: its ePub is the uploaded original, which a build
/// from its chapter text could replace.
enum EpubDownload {
    static let label = "Download ePub"
    static let checking = "Checking the ePub…"
    static let building = "Building the ePub…"
    static let buildingNote = "A long series can take a few minutes. If you close this, the server carries on: choose Download ePub again later."
    static let saving = "Saving the ePub…"
    static let saved = "ePub saved."
    static let bookFileMissing = "This book's file is missing from the library."

    /// How long to wait before asking about a running build again, `elapsed` seconds in.
    static func pollDelay(elapsed: TimeInterval) -> TimeInterval { elapsed < 60 ? 3 : 10 }
    /// The server counts a build as running for at most this long.
    static let giveUpAfter: TimeInterval = 30 * 60

    static let failedFallback = "The ePub could not be made. Try again later."
    static let stillBuilding = "The ePub is still being made. Try again in a while."
    static let notAnEpub = "The server's answer was not an ePub."
    static let notSaved = "The ePub could not be saved on this device."

    struct Failure: Error, Equatable { var message: String }

    enum Stage: Equatable {
        case checking, building
        /// Fetching the file: how much of it is here (0–1), nil while unknown.
        case saving(Double?)
    }

    enum Step: Equatable {
        case build, wait, download
        case failed(String)
    }

    /// What to do about `state`. `waited`: a build was started or waited for
    /// here, so its outcome is taken as it is and never started a second time.
    /// A book: the file the server names, or none; never a build.
    static func next(_ state: EpubState, waited: Bool, isBook: Bool) -> Step {
        if isBook { return state.downloadUrl == nil ? .failed(bookFileMissing) : .download }
        switch state.status.trimmingCharacters(in: .whitespaces).lowercased() {
        case "ready":
            return waited || !state.stale ? .download : .build
        case "missing", "failed", "":
            guard waited else { return .build }
            let message = state.message?.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
            return .failed(message.isEmpty ? failedFallback : message)
        default:
            return .wait
        }
    }

    /// The file's address on the server the app is signed in to: the path the
    /// server named, never another host (the request carries the sign-in token).
    static func fileURL(_ named: URL?, on base: URL) -> URL? {
        guard let named, let from = URLComponents(url: named, resolvingAgainstBaseURL: true), !from.path.isEmpty,
              var url = URLComponents(url: base, resolvingAgainstBaseURL: false) else { return nil }
        url.percentEncodedPath = from.percentEncodedPath
        url.percentEncodedQuery = from.percentEncodedQuery
        return url.url
    }

    /// The server's name for the file, safe as a file name here.
    static func filename(_ raw: String?) -> String {
        let unsafe = CharacterSet(charactersIn: "/\\:").union(.controlCharacters)
        var stem = (raw ?? "").components(separatedBy: unsafe).joined(separator: " ")
            .trimmingCharacters(in: .whitespaces)
        if stem.lowercased().hasSuffix(".epub") { stem.removeLast(5) }
        // File systems take 255 bytes.
        while stem.utf8.count > 200 { stem.removeLast() }
        // Never a hidden file.
        stem = String(stem.drop { $0 == "." || $0.isWhitespace }).trimmingCharacters(in: .whitespaces)
        return (stem.isEmpty ? "Book" : stem) + ".epub"
    }

    /// The whole flow: the downloaded file. `isActive`: the screen is in front;
    /// a running build is only asked about while it is.
    static func fetch(novelId: Int, isBook: Bool, client: APIClient,
                      pollDelay: @Sendable (TimeInterval) -> TimeInterval = { EpubDownload.pollDelay(elapsed: $0) },
                      giveUpAfter: TimeInterval = giveUpAfter,
                      isActive: @MainActor () -> Bool = { true },
                      stage: @escaping @MainActor (Stage) -> Void) async throws -> URL {
        await stage(.checking)
        var state = try await client.epubState(novelId: novelId)
        var isBook = isBook
        var waited = false
        let began = Date()
        while true {
            try Task.checkCancellation()
            switch next(state, waited: waited, isBook: isBook) {
            case .build:
                // The series as the server has it now, not this device's copy: only a web novel may be built.
                let now = try await client.freshSummary(novelId: novelId)
                guard !now.isBook else { isBook = true; continue }
                guard !now.isPaged else { throw Failure(message: failedFallback) }
                await stage(.building)
                state = try await client.buildEpub(novelId: novelId)
                waited = true
            case .wait:
                let elapsed = Date().timeIntervalSince(began)
                guard elapsed < giveUpAfter else { throw Failure(message: stillBuilding) }
                await stage(.building)
                waited = true
                repeat {
                    try await Task.sleep(for: .seconds(pollDelay(elapsed)))
                } while await !isActive()
                do {
                    state = try await client.epubState(novelId: novelId)
                } catch let error as APIError where error.isConnectivity {
                    // Offline for a moment: the build goes on on the server; keep asking.
                    continue
                }
            case .download:
                await stage(.saving(nil))
                return try await client.downloadEpub(state) { fraction in
                    Task { @MainActor in stage(.saving(fraction)) }
                }
            case .failed(let message):
                throw Failure(message: message)
            }
        }
    }

    static func message(_ error: Error) -> String {
        (error as? Failure)?.message ?? Requests.message(error)
    }
}

/// Tells how much of a download is here. The async download calls no
/// progress methods on its delegate, so the task's own progress is watched.
final class DownloadProgressWatcher: NSObject, URLSessionTaskDelegate, @unchecked Sendable {
    private let onProgress: @Sendable (Double) -> Void
    /// Set once, before the task starts.
    private var observation: NSKeyValueObservation?

    init(_ onProgress: @escaping @Sendable (Double) -> Void) { self.onProgress = onProgress }

    func urlSession(_ session: URLSession, didCreateTask task: URLSessionTask) {
        observation = task.progress.observe(\.fractionCompleted) { [onProgress] progress, _ in
            if !progress.isIndeterminate { onProgress(progress.fractionCompleted) }
        }
    }
}

/// One series' ePub download, shown in a sheet over the series screen, which
/// stops it on going away (a build already started goes on on the server).
@MainActor
@Observable
final class EpubDownloadModel {
    enum Phase: Equatable {
        case running(EpubDownload.Stage)
        case failed(String)
        /// Downloaded: where to put it is the reader's choice.
        case ready(URL)
    }

    /// Nil when the sheet is closed.
    private(set) var phase: Phase?
    /// "ePub saved.", for the screen's toast.
    var notice: String?
    /// The app is in front.
    @ObservationIgnored var isActive = true
    @ObservationIgnored private var task: Task<Void, Never>?
    @ObservationIgnored private var run = 0

    func start(novelId: Int, isBook: Bool, app: AppModel) {
        guard let client = app.client, phase == nil else { return }
        phase = .running(.checking)
        run += 1
        let run = run
        task = Task { [weak self] in
            do {
                let url = try await EpubDownload.fetch(novelId: novelId, isBook: isBook, client: client,
                                                       isActive: { self?.isActive ?? false }) { stage in
                    // Late progress never replaces the end, nor shows in a later download.
                    if let self, run == self.run, case .running = self.phase { self.phase = .running(stage) }
                }
                if Task.isCancelled { return }
                app.noteSuccess()
                self?.phase = .ready(url)
            } catch {
                if Task.isCancelled { return }
                if !(error is EpubDownload.Failure) { app.noteFailure(APIError.from(error)) }
                let message = EpubDownload.message(error)
                self?.phase = .failed(message)
                UIAccessibility.post(notification: .announcement, argument: message)
            }
        }
    }

    /// Cancel, Close, OK, or the screen went away.
    func stop() {
        task?.cancel()
        task = nil
        phase = nil
    }

    /// The share sheet is done; `completed`: the file went somewhere.
    func shared(completed: Bool) {
        stop()
        if completed { notice = EpubDownload.saved }
    }
}

/// "Download ePub": what is going on, then where to put the file.
struct EpubDownloadSheet: View {
    let phase: EpubDownloadModel.Phase
    let model: EpubDownloadModel

    var body: some View {
        switch phase {
        case .ready(let url):
            FileShareSheet(url: url) { model.shared(completed: $0) }
                .ignoresSafeArea()
                .presentationDetents([.medium, .large])
        case .running, .failed:
            VStack(alignment: .leading, spacing: 18) {
                Text(EpubDownload.label).font(.ui(.headline, .semibold))
                content
                    .font(.ui(.body))
                    .fixedSize(horizontal: false, vertical: true)
                HStack {
                    Spacer()
                    Button(buttonTitle) { model.stop() }.buttonStyle(.borderedProminent)
                }
            }
            .padding(24)
            .presentationDetents([.height(260), .large])
        }
    }

    @ViewBuilder
    private var content: some View {
        switch phase {
        case .running(.checking):
            waiting(EpubDownload.checking)
        case .running(.building):
            waiting(EpubDownload.building)
            Text(EpubDownload.buildingNote).font(.ui(.footnote)).foregroundStyle(.secondary)
        case .running(.saving(let fraction)):
            if let fraction {
                Text(EpubDownload.saving)
                ProgressView(value: min(max(fraction, 0), 1))
            } else {
                waiting(EpubDownload.saving)
            }
        case .failed(let message):
            Text(message).foregroundStyle(.red)
        case .ready:
            EmptyView()
        }
    }

    private func waiting(_ text: String) -> some View {
        HStack(spacing: 12) {
            ProgressView()
            Text(text)
        }
        .accessibilityElement(children: .combine)
    }

    private var buttonTitle: String {
        switch phase {
        case .running(.building): "Close"
        case .running: "Cancel"
        case .failed, .ready: "OK"
        }
    }
}

/// The system share sheet for a file: Save to Files, Books, AirDrop…
private struct FileShareSheet: UIViewControllerRepresentable {
    let url: URL
    let onDone: (_ completed: Bool) -> Void

    func makeUIViewController(context: Context) -> UIActivityViewController {
        let sheet = UIActivityViewController(activityItems: [url], applicationActivities: nil)
        // Not a place to keep a book: "ePub saved." would not be true of it.
        sheet.excludedActivityTypes = [.copyToPasteboard]
        sheet.completionWithItemsHandler = { [onDone] _, completed, _, _ in onDone(completed) }
        return sheet
    }

    func updateUIViewController(_ sheet: UIActivityViewController, context: Context) {}
}
