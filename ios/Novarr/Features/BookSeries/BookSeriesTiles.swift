import SwiftUI

// The tiles of a BOOK series grouped in a list (Library › Books, the Listen
// tab): the first member's cover on a visible stack, the series name and how
// many there are. Tapping one opens the series' page.

extension View {
    /// The series' page, every series under its authors, and an author's page.
    func bookSeriesDestinations() -> some View {
        navigationDestination(for: BookSeriesRoute.self) { route in
            BookSeriesView(route: route)
        }
        .navigationDestination(for: SeriesByAuthorRoute.self) { _ in
            SeriesByAuthorView()
        }
        .navigationDestination(for: AuthorRoute.self) { route in
            AuthorView(route: route)
        }
    }
}

/// A cover with two card edges peeking out behind it, saying "several".
struct StackedCover: View {
    let url: URL?
    let title: String
    var targetWidth: CGFloat = 160

    var body: some View {
        CoverView(url: url, title: title, targetWidth: targetWidth)
            .background {
                // Drawn behind the cover, nudged up and right: the books beneath it.
                ZStack {
                    edge.offset(x: 8, y: -8).opacity(0.45)
                    edge.offset(x: 4, y: -4).opacity(0.75)
                }
            }
            .padding(.top, 8)
            .padding(.trailing, 8)
    }

    private var edge: some View {
        RoundedRectangle(cornerRadius: 6, style: .continuous)
            .fill(Color(.systemGray3))
            .overlay {
                RoundedRectangle(cornerRadius: 6, style: .continuous)
                    .strokeBorder(Color.primary.opacity(0.12), lineWidth: 0.5)
            }
    }
}

/// A count on a stacked cover's corner: "4" with a stack symbol.
private struct StackCountBadge: View {
    let count: Int

    var body: some View {
        Label("\(count)", systemImage: "square.stack.fill")
            .labelStyle(.titleAndIcon)
            .font(.ui(.caption2, .semibold))
            .foregroundStyle(.white)
            .padding(.horizontal, 5)
            .padding(.vertical, 2)
            .background(Color.black.opacity(0.65), in: RoundedRectangle(cornerRadius: 6))
            .padding(5)
            .accessibilityHidden(true)
    }
}

/// Library › Books: a series of two or more books as one tile, with reading
/// progress over all of them. Selecting is per book: the grid ungroups while
/// selecting, and "Select" here selects the series' books. Library › Comics:
/// the same for a collection of comics (`kind`), which opens its own screen.
struct LibraryGroupTile<Route: Hashable>: View {
    let kind: LibraryGroupKind
    let name: String
    /// The listed books or comics, in order.
    let books: [NovelSummary]
    /// The screen it opens.
    let route: Route
    let selection: SeriesSelection
    var categorise: Bool = true
    var markRead: (Set<Int>, Bool) -> Void = { _, _ in }

    var body: some View {
        NavigationLink(value: route) {
            tile
        }
        .buttonStyle(.plain)
        .contextMenu {
            let ids = books.map(\.id)
            Button {
                // Starts selecting with the first book, then adds the rest (the grid shows them one by one).
                guard let first = ids.first else { return }
                selection.longPress(first)
                selection.selectAll(ids)
            } label: {
                Label(kind.selectTitle, systemImage: "checkmark.circle")
            }
            Divider()
            if categorise {
                Button { selection.openCategories(ids) } label: {
                    Label("Set categories…", systemImage: "tag")
                }
            }
            Button { markRead(Set(ids), true) } label: {
                Label("Mark as read", systemImage: "checkmark.circle")
            }
            Button { markRead(Set(ids), false) } label: {
                Label("Mark as unread", systemImage: "circle.dashed")
            }
            Button { selection.download(books) } label: {
                Label("Download", systemImage: "arrow.down.circle")
            }
        }
        .accessibilityAction(named: kind.selectTitle) {
            guard let first = books.first?.id else { return }
            selection.longPress(first)
            selection.selectAll(books.map(\.id))
        }
    }

    private var tile: some View {
        let fraction = BookSeriesGrouping.readFraction(books)
        let started = books.contains { $0.chaptersRead > 0 }
        let allFinished = books.allSatisfy(\.finished)
        return VStack(alignment: .leading, spacing: 6) {
            StackedCover(url: books.first?.coverUrl, title: books.first?.name ?? name)
                .overlay(alignment: .bottom) {
                    if started && !allFinished {
                        ProgressLine(fraction: fraction, tint: .brandAmber, track: .black.opacity(0.35), height: 4)
                            .padding(6)
                            .padding(.trailing, 8)
                    }
                }
                .overlay(alignment: .topLeading) { StackCountBadge(count: books.count).padding(.top, 8) }
                .shadow(color: .black.opacity(0.12), radius: 4, y: 2)
            Text(name)
                .font(.ui(.subheadline, .medium))
                .lineLimit(2)
                .multilineTextAlignment(.leading)
            Text(kind.caption(books.count, finished: allFinished))
                .font(.ui(.caption2, .semibold))
                .tracking(0.5)
                .foregroundStyle(Color.secondary)
        }
        .contentShape(Rectangle())
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(kind.label(name, count: books.count))
        .accessibilityValue(allFinished ? "Finished"
                            : started ? "\(Int((fraction * 100).rounded())) percent read" : "Not started")
        .accessibilityHint(kind.hint)
    }
}

/// The Listen tab: a series of two or more audiobooks as one tile, with their total length.
struct BookSeriesAudiobookTile: View {
    let name: String
    let audiobooks: [AudiobookSummary]
    /// Starts selecting with the series' audiobooks (the grid then shows them one by one).
    let select: () -> Void

    var body: some View {
        let total = audiobooks.reduce(Int64(0)) { $0 + max($1.durationMs, 0) }
        let caption = total > 0 ? "\(audiobooks.count) audiobooks · \(ListeningSync.length(total))"
            : "\(audiobooks.count) audiobooks"
        NavigationLink(value: BookSeriesRoute(name: name, audiobooks: audiobooks)) {
            VStack(alignment: .leading, spacing: 6) {
                StackedCover(url: audiobooks.first?.coverUrl, title: audiobooks.first?.title ?? name, targetWidth: 130)
                    .overlay(alignment: .topLeading) { StackCountBadge(count: audiobooks.count).padding(.top, 8) }
                Text(name)
                    .font(.ui(.subheadline, .medium))
                    .lineLimit(2)
                    .multilineTextAlignment(.leading)
                Text(caption)
                    .font(.ui(.caption2, .medium))
                    .foregroundStyle(.secondary)
                    .lineLimit(1)
            }
            .contentShape(Rectangle())
            .accessibilityElement(children: .ignore)
            .accessibilityLabel("\(name), series, \(caption)")
            .accessibilityHint("Opens the series")
        }
        .buttonStyle(.plain)
        .contextMenu {
            Button("Select these audiobooks", systemImage: "checkmark.circle", action: select)
        }
        .accessibilityAction(named: "Select these audiobooks", select)
    }
}
