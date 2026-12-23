import AppIntents

// The Shortcuts, Siri and Spotlight actions. They run in the app itself (no
// extension) once iOS has brought it to the front. They speak up only when
// there is nothing to open: iOS shows an action's words over the app until
// they are dismissed, which would cover what was just opened.

struct ContinueReadingIntent: AppIntent {
    static let title: LocalizedStringResource = "Continue reading"
    static let description = IntentDescription("Opens what you are reading at the chapter you are on.")
    static let openAppWhenRun = true

    @MainActor
    func perform() async throws -> some IntentResult & ProvidesDialog {
        opened(await ContinueCenter.shared.continueReading() != nil)
    }
}

struct ResumeAudiobookIntent: AppIntent {
    static let title: LocalizedStringResource = "Resume audiobook"
    static let description = IntentDescription("Plays the audiobook you last listened to, from where you stopped.")
    static let openAppWhenRun = true

    @MainActor
    func perform() async throws -> some IntentResult & ProvidesDialog {
        opened(await ContinueCenter.shared.resumeAudiobook() != nil)
    }
}

/// Without words when something opened (an empty dialog still shows its box).
private func opened(_ something: Bool) -> some IntentResult & ProvidesDialog {
    var result: IntentResultContainer<Never, Never, Never, IntentDialog> = .result(dialog: "\(ContinueText.nothing)")
    if something { result.dialog = nil }
    return result
}

struct NovarrShortcuts: AppShortcutsProvider {
    static var appShortcuts: [AppShortcut] {
        AppShortcut(intent: ContinueReadingIntent(),
                    phrases: ["Continue reading in \(.applicationName)", "Continue reading with \(.applicationName)",
                              "Continue my book in \(.applicationName)"],
                    shortTitle: "Continue reading", systemImageName: "book")
        AppShortcut(intent: ResumeAudiobookIntent(),
                    phrases: ["Resume audiobook in \(.applicationName)", "Resume my audiobook in \(.applicationName)",
                              "Play my audiobook in \(.applicationName)"],
                    shortTitle: "Resume audiobook", systemImageName: "headphones")
    }
}
