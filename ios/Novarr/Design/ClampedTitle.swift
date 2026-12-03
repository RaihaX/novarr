import SwiftUI

/// A header's title held to `lines` lines, so a very long one doesn't push
/// the screen's actions off the first screen. A cut title expands in place
/// on a tap and clamps again on the next; VoiceOver always reads it whole.
struct ClampedTitle: View {
    let title: String
    let lines: Int
    var font: Font
    var alignment: TextAlignment = .leading

    @State private var expanded = false
    @State private var fullHeight: CGFloat = 0
    @State private var shownHeight: CGFloat = 0

    /// Cut at `lines` (measured, so a title that fits is not a button).
    private var isCut: Bool { fullHeight > shownHeight + 1 }

    var body: some View {
        Text(title)
            .font(font)
            .multilineTextAlignment(alignment)
            .lineLimit(expanded ? nil : lines)
            .fixedSize(horizontal: false, vertical: true)
            .onGeometryChange(for: CGFloat.self) { $0.size.height } action: { shownHeight = $0 }
            // The whole title at the same width, measured unseen.
            .background(alignment: .top) {
                Text(title)
                    .font(font)
                    .multilineTextAlignment(alignment)
                    .fixedSize(horizontal: false, vertical: true)
                    .hidden()
                    .onGeometryChange(for: CGFloat.self) { $0.size.height } action: { fullHeight = $0 }
                    .accessibilityHidden(true)
            }
            .contentShape(Rectangle())
            .onTapGesture {
                guard isCut || expanded else { return }
                withAnimation(.easeInOut(duration: 0.2)) { expanded.toggle() }
            }
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(title)
            .accessibilityAddTraits(.isHeader)
    }
}
