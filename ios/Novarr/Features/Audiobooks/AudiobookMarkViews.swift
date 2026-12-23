import SwiftUI

/// "Mark as unread" / "Mark as finished" for one audiobook, as offered by
/// its state (`AudiobookMarks.offered`), for a context menu or the player's
/// menu. `progress` is the server's, as the screen has it.
struct AudiobookMarkButtons: View {
    @Environment(AppModel.self) private var app
    let audiobookId: Int
    let progress: AudiobookProgress?

    var body: some View {
        let listening = app.listening
        ForEach(AudiobookMarks.offered(listening.markState(audiobookId, server: progress)), id: \.self) { mark in
            Button {
                listening.mark(mark, audiobookId: audiobookId, server: progress)
            } label: {
                Label(mark.label, systemImage: mark.systemImage)
            }
        }
    }
}

extension View {
    /// The toast for an audiobook just marked ("Marked as unread · Undo"),
    /// for as long as the other marks keep their Undo.
    func audiobookMarkToast() -> some View {
        modifier(AudiobookMarkToast())
    }
}

private struct AudiobookMarkToast: ViewModifier {
    @Environment(AppModel.self) private var app
    @State private var notice: String?

    func body(content: Content) -> some View {
        let listening = app.listening
        content
            .overlay(alignment: .bottom) {
                VStack(spacing: 8) {
                    if let mark = listening.markNotice {
                        Toast(text: mark.message, action: "Undo") {
                            if !listening.undoMarks(mark) { notice = "Too late to undo: it was already played." }
                        }
                        .id(mark.id)
                        .task(id: mark.id) {
                            try? await Task.sleep(for: .seconds(Categories.undoSeconds))
                            if !Task.isCancelled, listening.markNotice?.id == mark.id { listening.markNotice = nil }
                        }
                    }
                    if let notice {
                        Toast(text: notice)
                            .id(notice)
                            .onTapGesture { self.notice = nil }
                            .task(id: notice) {
                                try? await Task.sleep(for: .seconds(4))
                                if !Task.isCancelled, self.notice == notice { self.notice = nil }
                            }
                    }
                }
                .padding(.horizontal, 16)
                .padding(.bottom, 12)
                .animation(.snappy, value: listening.markNotice?.id)
                .animation(.snappy, value: notice)
            }
    }
}
