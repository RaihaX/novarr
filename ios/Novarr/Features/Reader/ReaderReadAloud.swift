import SwiftUI

/// What a reader keeps for read-aloud.
struct ReaderReadAloud {
    weak var app: AppModel?
    /// The chapter read-aloud is going on into; any other one opened ends it.
    var openingId: Int?
    /// Chapters read aloud in this go ("previous" on the lock screen goes back through them).
    var chaptersRead: Set<Int> = []
}

/// Read-aloud's side of the text reader. It moves the position and opens
/// chapters here in the model, not through the views: with the screen locked
/// those aren't drawn.
extension ReaderModel: ReadAloudReader {
    /// "Read aloud": from the first paragraph on screen (or `paragraph`).
    func readAloud(from paragraph: Int? = nil, app: AppModel) {
        guard let chapter = chapterForSpeech else { return }
        aloud.app = app
        aloud.chaptersRead = []
        app.readAloud.start(self, chapter: chapter, paragraph: paragraph ?? offsets.paragraphAt(anchorOffset))
    }

    /// Reads on in this reader when it opened with the chapter being read
    /// aloud in the one it replaced.
    func takeOverReadAloud(app: AppModel) {
        guard hasLoadedText else { return }
        aloud.app = app
        app.readAloud.adopt(self, chapterId: chapterId)
    }

    private var chapterForSpeech: ReadAloudModel.Chapter? {
        guard hasLoadedText, let content else { return nil }
        return ReadAloudModel.Chapter(id: content.id, title: content.label, series: content.novelName,
                                      paragraphs: content.paragraphs)
    }

    func spoken(_ paragraph: Int) {
        if let app = aloud.app { moved(toParagraph: paragraph, app: app) }
    }

    func readToEnd() {
        // As when the end comes on screen: no lower position follows the read mark.
        if let app = aloud.app { endVisible(true, finished: true, app: app) }
    }

    func fellSilent() {
        // iOS suspends the app soon after the sound stops.
        guard backgroundedAt != nil, let app = aloud.app else { return }
        showPlace()
        app.withBackgroundTime("Send reading position") {
            await self.leave(app: app)
            await app.flushBeforeSuspension()
        }
    }

    func tell(_ message: String) { show(message) }

    /// The next chapter, when turning past the last page would open it.
    private var readyNext: ChapterRef? { content?.next.flatMap { $0.downloaded == false ? nil : $0 } }

    var nextReady: Bool { readyNext != nil }

    var previousRead: Bool { content?.prev.map { aloud.chaptersRead.contains($0.id) } ?? false }

    func openNext() { readOn(readyNext) }

    func openPrevious() { readOn(content?.prev) }

    private func readOn(_ ref: ChapterRef?) {
        guard let app = aloud.app else { return }
        guard let ref else { return app.readAloud.leave(self) }
        aloud.chaptersRead.insert(chapterId)
        // Nothing is heard meanwhile, so in the background only this keeps the app running.
        app.withBackgroundTime("Open the next chapter") {
            await self.readOn(into: ref, app: app)
            guard self.chapterId == ref.id else { return } // the reader went elsewhere, and read-aloud ended with that
            guard let chapter = self.chapterForSpeech else { return app.readAloud.leave(self) }
            // The view turns this on once it shows the chapter, which it may not do now.
            self.isTracking = true
            app.readAloud.chapterReady(self, chapter: chapter)
        }
    }
}

/// Read-aloud's controls, at the foot of the text reader for as long as it is
/// on (also while the other bars are hidden).
struct ReadAloudBar: View {
    let state: ReadAloudModel.State
    let model: ReadAloudModel
    let theme: ReaderTheme
    let onSettings: () -> Void

    /// The bar's usual height, until it is measured.
    static let height: CGFloat = 52

    var body: some View {
        HStack(spacing: 0) {
            Text(state.status)
                .font(.ui(.caption).monospacedDigit())
                .foregroundStyle(theme.secondaryText)
                .lineLimit(2)
                .frame(maxWidth: .infinity, alignment: .leading)
            control("Previous paragraph", "backward.end.fill") { model.previousParagraph() }
            control(state.playing ? "Pause read-aloud" : "Resume read-aloud", state.playing ? "pause.fill" : "play.fill") {
                model.togglePlay()
            }
            control("Next paragraph", "forward.end.fill") { model.nextParagraph() }
            Button(action: onSettings) {
                Text(ReadAloud.speedLabel(model.speed))
                    .font(.ui(.callout, .semibold).monospacedDigit())
                    .lineLimit(1)
                    .fixedSize()
                    .frame(minWidth: 48, minHeight: 44)
                    .contentShape(Rectangle())
            }
            .accessibilityLabel("Voice speed and voice, \(ReadAloud.speedLabel(model.speed))")
            control("Stop read-aloud", "stop.fill") { model.stop() }
        }
        .buttonStyle(.plain)
        .foregroundStyle(theme.text)
        .padding(.leading, 16)
        .padding(.trailing, 6)
        .frame(maxWidth: 680, minHeight: Self.height)
        .frame(maxWidth: .infinity)
        .background { theme.background.ignoresSafeArea(edges: [.bottom, .horizontal]) }
        .overlay(alignment: .top) { theme.text.opacity(0.12).frame(height: 1) }
        // Between the buttons it is still the bar: a tap must not turn the page under it.
        .contentShape(Rectangle())
        .onTapGesture {}
        .accessibilityElement(children: .contain)
        .accessibilityLabel("Read aloud")
    }

    private func control(_ name: String, _ image: String, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Image(systemName: image)
                .font(.system(size: 17))
                .frame(width: 44, height: 44)
                .contentShape(Rectangle())
        }
        .accessibilityLabel(name)
    }
}

/// "Voice speed" (the website's choices) and the voice.
struct ReadAloudSheet: View {
    @Environment(\.dismiss) private var dismiss
    let model: ReadAloudModel
    @State private var voices: [SpeechVoice] = []

    var body: some View {
        NavigationStack {
            Form {
                Section("Voice speed") {
                    Picker("Voice speed", selection: Binding(get: { model.speed }, set: { model.setSpeed($0) })) {
                        ForEach(ReadAloud.speeds, id: \.self) { Text(ReadAloud.speedLabel($0)).tag($0) }
                    }
                    .pickerStyle(.segmented)
                }
                Section("Voice") {
                    row("System default", detail: nil, id: nil)
                    ForEach(voices) { row($0.name, detail: $0.detail, id: $0.id) }
                }
            }
            .navigationTitle("Read aloud")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .confirmationAction) { Button("Done") { dismiss() } }
            }
        }
        .presentationDetents([.medium, .large])
        .task { voices = await SystemSpeechEngine.voices(ReadAloud.language) }
    }

    /// A remembered voice that is gone is read as the default, so that is what shows.
    private var chosen: String? { voices.first { $0.id == model.voice }?.id }

    private func row(_ name: String, detail: String?, id: String?) -> some View {
        Button {
            model.setVoice(id)
        } label: {
            HStack {
                VStack(alignment: .leading, spacing: 2) {
                    Text(name).font(.ui(.body))
                    if let detail {
                        Text(detail).font(.ui(.caption)).foregroundStyle(.secondary)
                    }
                }
                Spacer()
                if chosen == id {
                    Image(systemName: "checkmark").foregroundStyle(Color.brandAccent)
                }
            }
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityAddTraits(chosen == id ? .isSelected : [])
    }
}

/// Runs `follow` whenever what `key` makes of the voice's place in this
/// chapter changes. A view of its own, so the words going by redraw this and
/// not the chapter's text. Not in the background: nobody sees it, and the
/// scrolled chapter's lazy list was once caught laying itself out without end
/// there, which silenced the voice. Coming back brings the place up to date.
struct ReadAloudFollower<Key: Equatable & Sendable>: View {
    @Environment(\.scenePhase) private var scenePhase
    let model: ReadAloudModel
    let chapterId: Int
    let key: (ReadAloudModel.Place) -> Key?
    let follow: (Key) async -> Void

    var body: some View {
        // Typed, and in two steps: older compilers could not infer it from one expression.
        let place = scenePhase == .background ? nil : model.place
        let current: Key? = place.flatMap { $0.chapterId == chapterId ? key($0) : nil }
        Color.clear
            .allowsHitTesting(false)
            .accessibilityHidden(true)
            .task(id: current) {
                if let current { await follow(current) }
            }
    }
}

extension ReaderTheme {
    /// Behind the paragraph being read aloud: the website's faint accent.
    var spokenTint: UIColor { UIColor(Color.brandAccent).withAlphaComponent(0.18) }
}
