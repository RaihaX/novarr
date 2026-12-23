import SwiftUI

/// When a screen showing its saved copy says "Offline · showing saved copy",
/// and when it asks the server again. Mirrors android domain/SavedCopy.kt.
enum SavedCopy {
    /// A saved copy shown first, while the fetch runs, is not offline: only
    /// once a fetch failed, or when the server is known to be unreachable.
    static func showsOfflinePill(showingSaved: Bool, fetchFailed: Bool, reachable: Bool) -> Bool {
        showingSaved && (fetchFailed || !reachable)
    }

    /// Whether the screen loads again now: it shows a saved copy because its
    /// fetch failed, isn't loading already, and the server has answered
    /// something since that load began (`answers` against `answersSeen`).
    static func reloads(showingSaved: Bool, fetchFailed: Bool, loading: Bool, answers: Int, answersSeen: Int) -> Bool {
        showingSaved && fetchFailed && !loading && answers != answersSeen
    }

    /// Set for the requests of a reload a `SavedCopyRetry` started. Their
    /// answers are not counted in `AppModel.serverAnswers`: screens with one
    /// part that keeps failing and one that works would set themselves, or
    /// each other, off for ever. Here and not in that main-actor class: the
    /// storage `@TaskLocal` generates took the class's isolation on some
    /// compilers, which then refused it.
    @TaskLocal static var isReloading = false
}

/// One screen's loads, watched so that a screen left with its saved copy
/// loads again when the server answers (`reloadsSavedCopy`). A load calls
/// `began` and `ended`, and sets `fetchFailed`.
@MainActor
@Observable
final class SavedCopyRetry {
    /// The last fetch failed (kept while the next one runs).
    var fetchFailed = false
    private var running = 0
    private var answersSeen = 0

    func began(_ app: AppModel) {
        // Loads that overlap count from the first one's start: an answer during either is worth one more try.
        if running == 0 { answersSeen = app.serverAnswers }
        running += 1
    }

    func ended() { running -= 1 }

    func isDue(showingSaved: Bool, app: AppModel) -> Bool {
        SavedCopy.reloads(showingSaved: showingSaved, fetchFailed: fetchFailed, loading: running > 0,
                          answers: app.serverAnswers, answersSeen: answersSeen)
    }

    func reload(_ load: @MainActor () async -> Void) async {
        await SavedCopy.$isReloading.withValue(true) { await load() }
    }
}

extension View {
    /// Loads the screen again, once, when the server answers any request
    /// while the screen shows its saved copy because its own fetch failed.
    /// Only while it is on screen; one further back catches up when it returns.
    func reloadsSavedCopy(_ retry: SavedCopyRetry, showingSaved: Bool,
                          load: @escaping @MainActor () async -> Void) -> some View {
        modifier(SavedCopyReloader(retry: retry, showingSaved: showingSaved, load: load))
    }
}

private struct SavedCopyReloader: ViewModifier {
    let retry: SavedCopyRetry
    let showingSaved: Bool
    let load: @MainActor () async -> Void

    @Environment(AppModel.self) private var app
    @State private var onScreen = false

    /// The answer to act on; nil when there is nothing to do.
    private var dueAnswer: Int? {
        onScreen && retry.isDue(showingSaved: showingSaved, app: app) ? app.serverAnswers : nil
    }

    func body(content: Content) -> some View {
        content
            .onAppear { onScreen = true }
            .onDisappear { onScreen = false }
            .onChange(of: dueAnswer) { _, due in
                guard due != nil else { return }
                Task {
                    // The screen's own load may have started meanwhile.
                    guard retry.isDue(showingSaved: true, app: app) else { return }
                    await retry.reload(load)
                }
            }
    }
}
