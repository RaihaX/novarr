import SwiftUI

/// A BOOK series' page: what it is (author, how many books, complete or
/// ongoing, how many are in the library, the description) and its books in
/// reading order. A book in the library opens as a library tile does, each
/// of its audiobooks has a Listen button, an audiobook on its own opens the
/// player; a missing book is muted, with Request (the Requests screen,
/// searching for it). Works offline from the members the list had.
struct BookSeriesView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.horizontalSizeClass) private var sizeClass
    @State private var model: BookSeriesModel
    @State private var descriptionExpanded = false

    init(route: BookSeriesRoute) {
        _model = State(initialValue: BookSeriesModel(route: route))
    }

    var body: some View {
        let detail = model.detail
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 0) {
                header(detail)
                    .padding(.bottom, 16)
                if model.unreachable {
                    BookSeriesOfflineNote().padding(.bottom, 12)
                }
                if detail.entries.isEmpty {
                    if model.loading {
                        ProgressView().frame(maxWidth: .infinity).padding(.vertical, 40)
                    } else {
                        ContentUnavailableView("No books to show", systemImage: "books.vertical",
                                               description: Text("None of this series' books are in your library."))
                    }
                } else {
                    ForEach(Array(detail.entries.enumerated()), id: \.offset) { offset, entry in
                        BookSeriesEntryRow(entry: entry, seriesAuthor: detail.author)
                        if offset < detail.entries.count - 1 { Divider() }
                    }
                }
            }
            .padding(.horizontal, sizeClass == .regular ? 24 : 16)
            .padding(.vertical, 12)
            // On iPad a readable column, as on a book's page.
            .frame(maxWidth: 860)
            .frame(maxWidth: .infinity)
        }
        .brandBackground()
        .navigationTitle(detail.name)
        .navigationBarTitleDisplayMode(.inline)
        .refreshable { await model.load(app: app) }
        .task { await model.load(app: app) }
        .reloadsSavedCopy(model.retry, showingSaved: model.unreachable) { await model.load(app: app) }
    }

    private func header(_ detail: BookSeriesDetail) -> some View {
        VStack(alignment: .leading, spacing: 8) {
            ClampedTitle(title: detail.name, lines: 3,
                         font: .literata(sizeClass == .regular ? .largeTitle : .title2, .semibold))
            if let author = detail.author { AuthorLine(author: author) }
            let inLibrary = detail.inLibraryCount
            let facts = [detail.factsLine, inLibrary > 0 ? "\(inLibrary) in your library" : nil].compactMap { $0 }
            if !facts.isEmpty {
                Text(facts.joined(separator: " · "))
                    .font(.ui(.subheadline, .medium))
                    .foregroundStyle(.secondary)
            }
            if let description = detail.description {
                VStack(alignment: .leading, spacing: 4) {
                    Text(description)
                        .font(.literata(.callout))
                        .lineLimit(descriptionExpanded ? nil : 4)
                        .fixedSize(horizontal: false, vertical: true)
                    Button(descriptionExpanded ? "Less" : "More") {
                        withAnimation(.easeInOut(duration: 0.2)) { descriptionExpanded.toggle() }
                    }
                    .font(.ui(.footnote, .semibold))
                    .buttonStyle(.borderless)
                    .accessibilityLabel(descriptionExpanded ? "Show less of the description" : "Show all of the description")
                }
                .padding(.top, 4)
            }
            CatalogueLinksLine(detail.catalogueLinks)
        }
        .padding(.top, 8)
    }
}

/// The author under a title: a link to their page while the server offers it
/// (several people, "Ada Wren, Bo Lark", go whole: the server tells them
/// apart), else plain text.
struct AuthorLine: View {
    @Environment(AppModel.self) private var app
    let author: String
    /// Opens the page where a navigation link can't be used (in a List it
    /// would take the whole row); nil: a navigation link.
    var open: ((AuthorRoute) -> Void)? = nil

    var body: some View {
        if !app.seriesAuthorsOffered {
            Text(author).font(.ui(.headline)).foregroundStyle(.secondary)
        } else if let open {
            Button { open(AuthorRoute(author: author)) } label: { link }
                // Borderless: in a List row it takes only its own taps.
                .buttonStyle(.borderless)
                .accessibilityHint("Opens the author's page")
        } else {
            NavigationLink(value: AuthorRoute(author: author)) { link }
                .buttonStyle(.plain)
                .accessibilityHint("Opens the author's page")
        }
    }

    private var link: some View {
        Text(author)
            .font(.ui(.headline))
            .foregroundStyle(Color.brandAccent)
            .multilineTextAlignment(.leading)
            .padding(.vertical, 4)
            .contentShape(Rectangle())
    }
}

/// The quiet line over a saved copy when the server can't be reached.
struct BookSeriesOfflineNote: View {
    var body: some View {
        Label("Couldn't reach your server: showing what this device has.", systemImage: "icloud.slash")
            .font(.ui(.footnote))
            .foregroundStyle(.secondary)
    }
}

/// One book of the series: its number, cover, title, author (when not the
/// series'), year; Listen buttons for its audiobooks, or Request when missing.
private struct BookSeriesEntryRow: View {
    @Environment(AppModel.self) private var app
    let entry: BookSeriesEntry
    let seriesAuthor: String?
    @ScaledMetric(relativeTo: .body) private var positionWidth: CGFloat = 30
    @ScaledMetric(relativeTo: .body) private var coverWidth: CGFloat = 52

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            if entry.inLibrary, let novel = entry.novel {
                NavigationLink(value: NovelRoute(id: novel.id, summary: novel)) { summary }
                    .buttonStyle(.plain)
                    .accessibilityHint("Opens the book")
            } else if entry.inLibrary, let novelId = entry.audiobooks.first?.novelId {
                NavigationLink(value: NovelRoute(id: novelId, summary: nil)) { summary }
                    .buttonStyle(.plain)
                    .accessibilityHint("Opens the book")
            } else if entry.inLibrary, let audiobook = entry.audiobooks.first {
                NavigationLink(value: PlayerRoute(id: audiobook.id)) { summary }
                    .buttonStyle(.plain)
                    .accessibilityHint("Listen")
            } else {
                summary
            }
            if entry.inLibrary {
                listenButtons
            } else if app.serverMeta?.requests == true {
                NavigationLink(value: RequestsRoute(section: .search, query: entry.requestText)) {
                    Label("Request", systemImage: "text.badge.plus")
                        .font(.ui(.subheadline, .semibold))
                        .frame(minHeight: 36)
                }
                .buttonStyle(.bordered)
                .padding(.leading, positionWidth + 12)
                .accessibilityLabel("Request \(entry.title)")
            }
        }
        .padding(.vertical, 10)
    }

    private var summary: some View {
        HStack(alignment: .top, spacing: 12) {
            Text(BookSeriesGrouping.position(entry.position) ?? "")
                .font(.ui(.subheadline, .semibold).monospacedDigit())
                .foregroundStyle(.secondary)
                .frame(minWidth: positionWidth, alignment: .trailing)
            CoverView(url: entry.cover, title: entry.title, cornerRadius: 4, targetWidth: coverWidth)
                .frame(width: coverWidth)
                .saturation(entry.inLibrary ? 1 : 0.2)
            VStack(alignment: .leading, spacing: 3) {
                Text(entry.title)
                    .font(.ui(.body, .medium))
                    .multilineTextAlignment(.leading)
                    .fixedSize(horizontal: false, vertical: true)
                if let author = entry.shownAuthor(seriesAuthor: seriesAuthor) {
                    Text(author).font(.ui(.subheadline)).foregroundStyle(.secondary)
                }
                let details = [entry.year.map(String.init), entry.inLibrary ? nil : "Not in your library"]
                    .compactMap { $0 }
                if !details.isEmpty {
                    Text(details.joined(separator: " · "))
                        .font(.ui(.caption))
                        .foregroundStyle(.secondary)
                }
                // An audiobook on its own (no Listen button to carry it) shows its language here.
                if let language = rowLanguage {
                    LanguageBadge(name: language)
                }
            }
            Spacer(minLength: 0)
            if entry.inLibrary, entry.novel != nil || entry.audiobooks.first?.novelId != nil {
                Image(systemName: "chevron.right")
                    .font(.ui(.footnote, .semibold))
                    .foregroundStyle(.tertiary)
                    .padding(.top, 4)
                    .accessibilityHidden(true)
            }
        }
        .opacity(entry.inLibrary ? 1 : 0.6)
        .contentShape(Rectangle())
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(accessibilityText)
    }

    /// "Book 2, Starsight, 2019, not in your library".
    private var accessibilityText: String {
        [
            BookSeriesGrouping.position(entry.position).map { "Book \($0)" },
            entry.title,
            entry.shownAuthor(seriesAuthor: seriesAuthor).map { "by \($0)" },
            entry.year.map(String.init),
            entry.inLibrary ? nil : "not in your library",
            rowLanguage.map(ForeignLanguage.accessibilityLabel),
        ].compactMap { $0 }.joined(separator: ", ")
    }

    /// The row itself opens the only audiobook: no Listen buttons under it.
    private var rowListens: Bool {
        entry.novel == nil && entry.audiobooks.first?.novelId == nil && entry.audiobooks.count == 1
    }

    /// The language of the audiobook the row opens, when it isn't the library's.
    private var rowLanguage: String? {
        rowListens ? entry.audiobooks.first?.foreignLanguage : nil
    }

    /// A Listen button per audiobook ("Listen · 6 h", or each part's name
    /// when there are several), when the entry has a book to open as well.
    @ViewBuilder
    private var listenButtons: some View {
        let audiobooks = entry.audiobooks
        // An audiobook on its own already opens from the row.
        if app.serverMeta?.audiobooks != false, !audiobooks.isEmpty, !rowListens {
            ViewThatFits(in: .horizontal) {
                HStack(spacing: 8) { listenLinks(audiobooks) }
                VStack(alignment: .leading, spacing: 8) { listenLinks(audiobooks) }
            }
            .padding(.leading, positionWidth + 12)
        }
    }

    @ViewBuilder
    private func listenLinks(_ audiobooks: [AudiobookSummary]) -> some View {
        ForEach(Array(audiobooks.enumerated()), id: \.element.id) { offset, audiobook in
            let several = audiobooks.count > 1
            NavigationLink(value: PlayerRoute(id: audiobook.id)) {
                HStack(spacing: 8) {
                    Label(several
                          ? AudiobookRef.partLabel(title: audiobook.title, durationMs: audiobook.durationMs, position: offset + 1)
                          : (audiobook.durationMs > 0 ? "Listen · \(ListeningSync.length(audiobook.durationMs))" : "Listen"),
                          systemImage: "headphones")
                        .lineLimit(1)
                    if let language = audiobook.foreignLanguage { LanguageBadge(name: language) }
                }
                .font(.ui(.subheadline, .semibold))
                .frame(minHeight: 36)
            }
            .buttonStyle(.bordered)
            .accessibilityLabel([
                several
                    ? AudiobookRef.partAccessibilityLabel(title: audiobook.title, durationMs: audiobook.durationMs,
                                                          position: offset + 1)
                    : AudiobookRef.partAccessibilityLabel(title: "the audiobook", durationMs: audiobook.durationMs,
                                                          position: 1),
                audiobook.foreignLanguage.map(ForeignLanguage.accessibilityLabel),
            ].compactMap { $0 }.joined(separator: ", "))
        }
    }
}
