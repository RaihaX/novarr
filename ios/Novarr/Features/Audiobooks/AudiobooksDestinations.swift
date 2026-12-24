import SwiftUI

// The audiobooks area: the Listen tab, the player, uploads and their
// controls elsewhere (series screen, Settings, the mini-player).

extension View {
    /// Every audiobook, the player and the upload screen.
    func audiobooksDestinations() -> some View {
        navigationDestination(for: AudiobooksRoute.self) { _ in
            AudiobooksView()
        }
        .navigationDestination(for: PlayerRoute.self) { route in
            PlayerView(audiobookId: route.id)
        }
        .navigationDestination(for: AudiobookUploadRoute.self) { route in
            AudiobookUploadView(route: route)
        }
    }
}

extension View {
    /// Owner only: the "Match to a book" sheet for `audiobook` (nil: closed).
    /// `onMatched` gets the confirmation ("Matched to “…”"); `onClose` runs
    /// whenever the sheet goes away (matched, asked for the ebook, or
    /// cancelled), for the screen to load the audiobook again.
    func audiobookMatchSheet(_ audiobook: Binding<AudiobookSummary?>, onMatched: @escaping (String) -> Void,
                             onClose: @escaping () -> Void) -> some View {
        modifier(AudiobookMatchSheetPresenter(audiobook: audiobook, onMatched: onMatched, onClose: onClose))
    }
}

private struct AudiobookMatchSheetPresenter: ViewModifier {
    @Environment(AppModel.self) private var app
    @Binding var audiobook: AudiobookSummary?
    let onMatched: (String) -> Void
    let onClose: () -> Void

    func body(content: Content) -> some View {
        content.sheet(item: $audiobook, onDismiss: onClose) { item in
            AudiobookMatchSheet(audiobook: item, onMatched: onMatched)
                .environment(app)
        }
    }
}

/// The series screen's audiobook controls: Listen (when the book has one),
/// one Listen row per audiobook when it has several, and, for a book without
/// one, Upload the audiobook. ("Ask for the audiobook" belongs to the Requests area.)
struct NovelAudiobookActions: View {
    @Environment(AppModel.self) private var app
    let summary: NovelSummary

    var body: some View {
        if app.serverMeta?.audiobooks == true {
            let parts = summary.audiobookParts
            if parts.count > 1 {
                VStack(alignment: .leading, spacing: 8) {
                    Text("Audiobook · \(parts.count) parts")
                        .font(.ui(.subheadline, .semibold))
                        .foregroundStyle(.secondary)
                        .accessibilityAddTraits(.isHeader)
                    ForEach(Array(parts.enumerated()), id: \.element.id) { offset, part in
                        NavigationLink(value: PlayerRoute(id: part.id)) {
                            HStack(spacing: 8) {
                                Label(AudiobookRef.partLabel(title: part.title, durationMs: part.durationMs,
                                                             position: offset + 1),
                                      systemImage: "headphones")
                                if let language = part.foreignLanguage { LanguageBadge(name: language) }
                            }
                            .font(.ui(.subheadline, .semibold))
                            .frame(maxWidth: .infinity, minHeight: 44)
                        }
                        .buttonStyle(.bordered)
                        .accessibilityLabel([
                            AudiobookRef.partAccessibilityLabel(title: part.title, durationMs: part.durationMs,
                                                                position: offset + 1),
                            part.foreignLanguage.map(ForeignLanguage.accessibilityLabel),
                        ].compactMap { $0 }.joined(separator: ", "))
                    }
                }
            } else if let audiobook = parts.first {
                NavigationLink(value: PlayerRoute(id: audiobook.id)) {
                    HStack(spacing: 8) {
                        Label(audiobook.durationMs > 0 ? "Listen · \(ListeningSync.length(audiobook.durationMs))" : "Listen",
                              systemImage: "headphones")
                        if let language = audiobook.foreignLanguage { LanguageBadge(name: language) }
                    }
                    .font(.ui(.subheadline, .semibold))
                    .frame(maxWidth: .infinity, minHeight: 44)
                }
                .buttonStyle(.bordered)
            } else if summary.isBook {
                NavigationLink(value: AudiobookUploadRoute(novelId: summary.id, title: summary.name)) {
                    Label("Upload the audiobook", systemImage: "square.and.arrow.up")
                        .font(.ui(.subheadline))
                        .frame(maxWidth: .infinity, minHeight: 44)
                }
                .buttonStyle(.borderless)
            }
        }
    }
}

/// The mini-player shown at the bottom of every tab while an audiobook is
/// loaded (not over a full player or a reader): tap for the full player, play / pause, close (when paused).
struct MiniPlayerBar: View {
    /// Where its background goes on to the edge of the window.
    var bleeds: Edge.Set = .all
    @Environment(AppModel.self) private var app
    @State private var presented: PlayerRoute?

    var body: some View {
        let listening = app.listening
        // One stable container, so the full player stays up while the bar hides under it.
        VStack(spacing: 0) {
            if ListeningModel.showsMiniPlayer(loaded: listening.nowPlaying != nil,
                                              playerScreens: listening.playerScreens,
                                              readerScreens: listening.readerScreens),
               let now = listening.nowPlaying {
                MiniPlayerContent(now: now, listening: listening, bleeds: bleeds) { presented = PlayerRoute(id: now.id) }
            }
        }
        // The widget or a Shortcuts action opens something else: out of its way.
        .onChange(of: ContinueCenter.shared.arrival) { _, arrival in
            if let route = arrival?.route, let open = presented, route != .player(open.id) { presented = nil }
        }
        .fullScreenCover(item: $presented) { route in
            NavigationStack {
                PlayerView(audiobookId: route.id, closable: true)
                    .novarrDestinations()
            }
            .environment(app)
        }
    }
}

private struct MiniPlayerContent: View {
    let now: NowPlaying
    let listening: ListeningModel
    let bleeds: Edge.Set
    let open: () -> Void

    var body: some View {
        let total = now.timeline.totalMs
        VStack(spacing: 0) {
            ProgressLine(fraction: total > 0 ? Double(now.positionMs) / Double(total) : 0, tint: .brandAccent,
                         track: .clear, height: 2)
            HStack(spacing: 12) {
                Button(action: open) {
                    HStack(spacing: 12) {
                        CoverView(url: now.detail.summary.coverUrl, title: now.detail.summary.title, cornerRadius: 4,
                                  targetWidth: 36)
                            .frame(width: 34)
                        VStack(alignment: .leading, spacing: 2) {
                            Text(now.detail.summary.title)
                                .font(.ui(.subheadline, .semibold))
                                .lineLimit(1)
                            if let chapter = now.chapterTitle {
                                Text(chapter)
                                    .font(.ui(.caption))
                                    .foregroundStyle(.secondary)
                                    .lineLimit(1)
                            }
                        }
                        Spacer(minLength: 0)
                    }
                    .contentShape(Rectangle())
                }
                .buttonStyle(.plain)
                .accessibilityElement(children: .combine)
                .accessibilityHint("Opens the player")

                Button { listening.togglePlay() } label: {
                    Group {
                        if now.buffering {
                            ProgressView()
                        } else {
                            Image(systemName: now.playing ? "pause.fill" : "play.fill")
                                .font(.title3)
                        }
                    }
                    .frame(width: 44, height: 44)
                }
                .buttonStyle(.plain)
                .accessibilityLabel(now.playing ? "Pause" : "Play")

                if !now.playing {
                    Button { listening.close() } label: {
                        Image(systemName: "xmark")
                            .font(.body)
                            .foregroundStyle(.secondary)
                            .frame(width: 36, height: 44)
                    }
                    .buttonStyle(.plain)
                    .accessibilityLabel("Close the player")
                }
            }
            .padding(.leading, 12)
            .padding(.trailing, 6)
            .padding(.vertical, 6)
            Divider()
        }
        .background(.bar, ignoresSafeAreaEdges: bleeds)
    }
}
