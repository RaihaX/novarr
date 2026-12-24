import SwiftUI

/// "Details  Comic Vine ↗ · Search MangaUpdates ↗": a title's pages on its
/// catalogues, each opening in the system browser. Wraps to further lines
/// rather than cutting a label; nothing at all without links.
struct CatalogueLinksLine: View {
    let links: [CatalogueLinks.Shown]
    var alignment: HorizontalAlignment = .leading
    @Environment(\.openURL) private var openURL

    init(_ links: [CatalogueLink], alignment: HorizontalAlignment = .leading) {
        self.links = CatalogueLinks.shown(links)
        self.alignment = alignment
    }

    var body: some View {
        if !links.isEmpty {
            WrappingLine(spacing: 5, alignment: alignment) {
                Text("Details")
                    .foregroundStyle(.secondary)
                    .padding(.vertical, 4)
                ForEach(Array(links.enumerated()), id: \.offset) { offset, link in
                    // The separator stays with the link before it, so no line starts with one.
                    HStack(alignment: .firstTextBaseline, spacing: 5) {
                        Button { openURL(link.url) } label: {
                            // The symbol, not the "↗" character: iOS draws that one as a coloured emoji.
                            Text("\(link.label) \(Image(systemName: "arrow.up.right"))")
                                .font(.ui(.footnote, .semibold))
                                .multilineTextAlignment(.leading)
                                .padding(.vertical, 4)
                                .contentShape(Rectangle())
                        }
                        // Borderless: in a List row each link takes only its own taps.
                        .buttonStyle(.borderless)
                        .foregroundStyle(Color.brandAccent)
                        .accessibilityLabel(link.label)
                        .accessibilityHint("Opens in your browser")
                        .accessibilityRemoveTraits(.isButton)
                        .accessibilityAddTraits(.isLink)
                        if offset < links.count - 1 {
                            Text("·").foregroundStyle(.secondary).accessibilityHidden(true)
                        }
                    }
                }
            }
            .font(.ui(.footnote))
        }
    }
}

/// Lays its views out left to right, going to a new line when the next one
/// does not fit; one wider than the whole line wraps within itself.
struct WrappingLine: Layout {
    var spacing: CGFloat
    var alignment: HorizontalAlignment = .leading

    private struct Row {
        var items: [(index: Int, size: CGSize)] = []
        var width: CGFloat = 0
        var height: CGFloat = 0
    }

    func sizeThatFits(proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) -> CGSize {
        let rows = rows(subviews, width: proposal.width ?? .infinity)
        return CGSize(width: rows.map(\.width).max() ?? 0, height: rows.reduce(0) { $0 + $1.height })
    }

    func placeSubviews(in bounds: CGRect, proposal: ProposedViewSize, subviews: Subviews, cache: inout ()) {
        var y = bounds.minY
        for row in rows(subviews, width: bounds.width) {
            var x = alignment == .center ? bounds.minX + (bounds.width - row.width) / 2 : bounds.minX
            for item in row.items {
                subviews[item.index].place(at: CGPoint(x: x, y: y), proposal: ProposedViewSize(item.size))
                x += item.size.width + spacing
            }
            y += row.height
        }
    }

    private func rows(_ subviews: Subviews, width: CGFloat) -> [Row] {
        // Half a point of slack: the bounds may be the measured width rounded to pixels.
        let limit = width + 0.5
        var rows: [Row] = []
        var row = Row()
        for (index, subview) in subviews.enumerated() {
            var size = subview.sizeThatFits(.unspecified)
            if size.width > limit { size = subview.sizeThatFits(ProposedViewSize(width: width, height: nil)) }
            if !row.items.isEmpty, row.width + spacing + size.width > limit {
                rows.append(row)
                row = Row()
            }
            row.width += (row.items.isEmpty ? 0 : spacing) + size.width
            row.height = max(row.height, size.height)
            row.items.append((index, size))
        }
        if !row.items.isEmpty { rows.append(row) }
        return rows
    }
}
