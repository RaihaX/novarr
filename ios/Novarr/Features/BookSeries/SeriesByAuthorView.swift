import SwiftUI

/// Every BOOK series of the library under its authors, with how much of each
/// the library has; a find field over both. Opened from a series' author it
/// shows only that author's (each person's, when the field names several),
/// with "All authors" to the whole list.
struct SeriesByAuthorView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.horizontalSizeClass) private var sizeClass
    @State private var model: SeriesByAuthorModel

    init(route: SeriesByAuthorRoute) {
        _model = State(initialValue: SeriesByAuthorModel(route: route))
    }

    var body: some View {
        @Bindable var model = model
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 0) { content }
                .padding(.horizontal, sizeClass == .regular ? 24 : 16)
                .padding(.vertical, 12)
                // On iPad a readable column, as on a series' page.
                .frame(maxWidth: 860)
                .frame(maxWidth: .infinity)
        }
        .findField($model.search, offered: model.offersFind)
        .brandBackground()
        .navigationTitle(SeriesByAuthor.title)
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            if model.answer?.filtered == true {
                ToolbarItem(placement: .topBarTrailing) {
                    NavigationLink("All authors", value: SeriesByAuthorRoute())
                }
            }
        }
        .refreshable { await model.load(app: app) }
        .task { await model.load(app: app) }
        .reloadsSavedCopy(model.retry, showingSaved: model.retry.fetchFailed) { await model.load(app: app) }
    }

    @ViewBuilder
    private var content: some View {
        if let answer = model.answer {
            if SavedCopy.showsOfflinePill(showingSaved: model.fromCache, fetchFailed: model.retry.fetchFailed,
                                          reachable: app.isReachable) {
                BookSeriesOfflineNote().padding(.bottom, 12)
            }
            if answer.totals.series == 0 {
                ContentUnavailableView(SeriesByAuthor.emptyLibrary, systemImage: "books.vertical")
                    .padding(.top, 40)
            } else {
                if let name = model.notFound {
                    Text(SeriesByAuthor.notFound(name))
                        .font(.ui(.body))
                        .padding(.bottom, 8)
                }
                if !answer.filtered {
                    Text(SeriesByAuthor.totalsLine(answer.totals))
                        .font(.ui(.subheadline, .medium))
                        .foregroundStyle(.secondary)
                }
                if model.rows.isEmpty {
                    Text(SeriesByAuthor.nothingMatches)
                        .font(.ui(.body))
                        .foregroundStyle(.secondary)
                        .padding(.top, 24)
                        .onAppear { AccessibilityNotification.Announcement(SeriesByAuthor.nothingMatches).post() }
                }
                ForEach(model.rows) { row in SeriesByAuthorRow(content: row.content) }
            }
        } else if model.failure == SeriesByAuthor.unsupported {
            ContentUnavailableView("No series by author on this server", systemImage: "books.vertical",
                                   description: Text(SeriesByAuthor.unsupported))
                .padding(.top, 40)
        } else if let failure = model.failure {
            LoadFailedView(title: "Can't load your series", message: failure) { await model.load(app: app) }
                .padding(.top, 40)
        } else {
            ProgressView().frame(maxWidth: .infinity).padding(.vertical, 60)
        }
    }
}

private extension View {
    /// The find field, kept in view under the small title as the Library's is.
    @ViewBuilder
    func findField(_ text: Binding<String>, offered: Bool) -> some View {
        if offered {
            searchable(text: text, placement: .navigationBarDrawer(displayMode: .always),
                       prompt: "Find an author or a series…")
        } else {
            self
        }
    }
}

/// An author's heading, or one of their series (opens its page).
private struct SeriesByAuthorRow: View {
    let content: SeriesByAuthor.Row.Content

    var body: some View {
        // One view per row, whatever it is: the lazy stack counts them without building them.
        VStack(alignment: .leading, spacing: 0) {
            switch content {
            case .author(let name, let count):
                heading(name, count)
            case .series(let series, let last):
                NavigationLink(value: BookSeriesRoute(name: series.name)) { row(series) }
                    .buttonStyle(.plain)
                    .accessibilityHint("Opens the series")
                if !last { Divider() }
            }
        }
    }

    private func heading(_ name: String, _ count: Int) -> some View {
        HStack(alignment: .firstTextBaseline, spacing: 8) {
            Text(name)
                .font(.ui(.title3, .semibold))
                .fixedSize(horizontal: false, vertical: true)
            Spacer(minLength: 0)
            Text(SeriesByAuthor.seriesCount(count))
                .font(.ui(.footnote).monospacedDigit())
                .foregroundStyle(.secondary)
                .fixedSize()
        }
        .padding(.top, 24)
        .padding(.bottom, 4)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel("\(name), \(SeriesByAuthor.seriesCount(count))")
        .accessibilityAddTraits(.isHeader)
    }

    private func row(_ series: AuthorSeries) -> some View {
        HStack(spacing: 12) {
            VStack(alignment: .leading, spacing: 3) {
                Text(series.name)
                    .font(.ui(.body, .medium))
                    .multilineTextAlignment(.leading)
                    .fixedSize(horizontal: false, vertical: true)
                // The accent for a complete one, as a finished audiobook's caption.
                Text(SeriesByAuthor.line(series))
                    .font(.ui(.subheadline).monospacedDigit())
                    .foregroundStyle(SeriesByAuthor.isComplete(series) ? Color.brandAccent : Color.secondary)
            }
            Spacer(minLength: 0)
            Image(systemName: "chevron.right")
                .font(.ui(.footnote, .semibold))
                .foregroundStyle(.tertiary)
        }
        .padding(.vertical, 10)
        .contentShape(Rectangle())
        .accessibilityElement(children: .ignore)
        .accessibilityLabel("\(series.name), \(SeriesByAuthor.spokenLine(series))")
    }
}
