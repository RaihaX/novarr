import SwiftUI

/// A one-line note over the reader ("Moved to Chapter 12 · 40%…"), set by
/// the reader's model. Each one is new, even with the same text, so tapping
/// twice shows (and announces) it twice.
struct ReaderNote: Equatable {
    var text: String
    var token = UUID()
}

/// Shows `note` near the top of the reader for a few seconds, then asks
/// `onExpire` to clear it. Not interactive: the text underneath stays
/// readable and scrollable. VoiceOver reads it out as it appears.
struct ReaderNoteView: View {
    let note: ReaderNote
    let onExpire: (ReaderNote) -> Void

    /// Long enough to read two lines.
    static let duration: Duration = .seconds(4)

    var body: some View {
        Text(note.text)
            .font(.ui(.footnote))
            .multilineTextAlignment(.center)
            .fixedSize(horizontal: false, vertical: true)
            .padding(.horizontal, 14)
            .padding(.vertical, 8)
            .background(.thinMaterial, in: Capsule())
            .frame(maxWidth: 520)
            .padding(.horizontal, 24)
            .padding(.top, 8)
            .allowsHitTesting(false)
            .task(id: note.token) {
                AccessibilityNotification.Announcement(note.text).post()
                try? await Task.sleep(for: Self.duration)
                guard !Task.isCancelled else { return }
                onExpire(note)
            }
    }
}

#Preview {
    ZStack(alignment: .top) {
        Color.gray.opacity(0.2).ignoresSafeArea()
        ReaderNoteView(note: ReaderNote(text: "Moved to Chapter 21: The Gate · 40%, from Kindle, 2 hours ago."),
                       onExpire: { _ in })
    }
}
