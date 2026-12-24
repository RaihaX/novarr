import SwiftUI

/// An author's page: the library's series of theirs (each opens its page),
/// then the ones Hardcover lists that the library lacks, with their books.
/// The owner adds a missing book, or a series' missing books, to the wanted
/// list; a reader requests one. Mirrors android ui/series/AuthorScreen.kt.
struct AuthorView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.horizontalSizeClass) private var sizeClass
    @State private var model: AuthorModel

    init(route: AuthorRoute) {
        _model = State(initialValue: AuthorModel(route: route))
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
        .brandBackground()
        .navigationTitle(model.title)
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            ToolbarItem(placement: .topBarTrailing) {
                NavigationLink("All authors", value: SeriesByAuthorRoute())
            }
        }
        .toast($model.notice)
        // The button that was tapped is gone or changed: say what became of it.
        .onChange(of: model.notice) { _, notice in
            if let notice { AccessibilityNotification.Announcement(notice).post() }
        }
        .alert(AuthorPage.addAllTitle,
               isPresented: Binding(get: { model.confirming != nil }, set: { if !$0 { model.confirming = nil } }),
               presenting: model.confirming) { card in
            Button("Add all") { Task { await model.addAll(card, app: app) } }
            Button("Cancel", role: .cancel) {}
        } message: { card in
            Text(AuthorPage.addAllText(card, note: model.page?.addAllNote))
        }
        .refreshable { await model.load(app: app) }
        // Also on coming back: from Requests, something may have been asked for.
        .task { await model.load(app: app) }
        .reloadsSavedCopy(model.retry, showingSaved: model.retry.fetchFailed) { await model.load(app: app) }
    }

    @ViewBuilder
    private var content: some View {
        if let page = model.page {
            if SavedCopy.showsOfflinePill(showingSaved: model.fromCache, fetchFailed: model.retry.fetchFailed,
                                          reachable: app.isReachable) {
                BookSeriesOfflineNote().padding(.bottom, 12)
            }
            AuthorHeader(page: page)
            ForEach(model.rows) { row in AuthorRow(row: row, canAdd: page.canAdd, model: model) }
        } else if let unknown = model.unknown {
            ContentUnavailableView(unknown, systemImage: "books.vertical")
                .padding(.top, 40)
        } else if model.failure == AuthorPage.unsupported {
            ContentUnavailableView("No authors' pages on this server", systemImage: "books.vertical",
                                   description: Text(AuthorPage.unsupported))
                .padding(.top, 40)
        } else if let failure = model.failure {
            LoadFailedView(title: "Couldn't load this author", message: failure) { await model.load(app: app) }
                .padding(.top, 40)
        } else {
            ProgressView().frame(maxWidth: .infinity).padding(.vertical, 60)
        }
    }
}

/// The totals, the field's other people, and where Hardcover's list comes from (or why there is none).
private struct AuthorHeader: View {
    let page: AuthorPage.Page

    var body: some View {
        VStack(alignment: .leading, spacing: 4) {
            Text(AuthorPage.totals(page))
                .font(.ui(.subheadline, .medium))
                .foregroundStyle(.secondary)
            if !page.also.isEmpty {
                WrappingLine(spacing: 12) {
                    Text("Also named:")
                        .foregroundStyle(.secondary)
                        .padding(.vertical, 8)
                    ForEach(page.also, id: \.self) { name in
                        NavigationLink(value: AuthorRoute(author: name)) {
                            Text(name)
                                .foregroundStyle(Color.brandAccent)
                                .multilineTextAlignment(.leading)
                                .padding(.vertical, 8)
                                .contentShape(Rectangle())
                        }
                        .buttonStyle(.plain)
                        .accessibilityHint("Opens the author's page")
                    }
                }
                .font(.ui(.subheadline))
            }
            if let note = AuthorPage.stateNote(page) {
                if page.state == .found, let url = page.catalogueURL {
                    BrowserLink(label: note, spoken: note, url: url)
                } else {
                    Text(note)
                        .font(.ui(.footnote))
                        .foregroundStyle(.secondary)
                        .padding(.vertical, 4)
                }
            }
            if let uncertain = AuthorPage.uncertainLine(page) {
                Text(uncertain)
                    .font(.ui(.footnote))
                    .foregroundStyle(.secondary)
                    .fixedSize(horizontal: false, vertical: true)
            }
        }
    }
}

/// A small link that opens in the system browser, as those of `CatalogueLinksLine`.
private struct BrowserLink: View {
    let label: String
    let spoken: String
    let url: URL
    @Environment(\.openURL) private var openURL

    var body: some View {
        Button { openURL(url) } label: {
            // The symbol, not the "↗" character: iOS draws that one as a coloured emoji.
            Text("\(label) \(Image(systemName: "arrow.up.right"))")
                .font(.ui(.footnote, .semibold))
                .multilineTextAlignment(.leading)
                .padding(.vertical, 4)
                .contentShape(Rectangle())
        }
        .buttonStyle(.borderless)
        .foregroundStyle(Color.brandAccent)
        .accessibilityLabel(spoken)
        .accessibilityHint("Opens in your browser")
        .accessibilityRemoveTraits(.isButton)
        .accessibilityAddTraits(.isLink)
    }
}

private struct AuthorRow: View {
    @Environment(AppModel.self) private var app
    let row: AuthorPage.Row
    let canAdd: Bool
    let model: AuthorModel

    var body: some View {
        // One view per row, whatever it is: the lazy stack counts them without building them.
        VStack(alignment: .leading, spacing: 0) {
            switch row {
            case .heading(let text):
                Text(text)
                    .font(.ui(.title3, .semibold))
                    .padding(.top, 24)
                    .padding(.bottom, 4)
                    .accessibilityAddTraits(.isHeader)
            case .library(let held, let first):
                if !first { Divider() }
                NavigationLink(value: BookSeriesRoute(name: held.series.name)) { AuthorLibraryCard(held: held) }
                    .buttonStyle(.plain)
                    .accessibilityHint("Opens the series")
            case .series(let card, let first):
                if !first { Divider() }
                AuthorCatalogueCard(card: card, canAdd: canAdd)
            case .books(let card, let expanded):
                AuthorFold(label: "Books", spoken: "Books of \(card.name)", expanded: expanded) { model.toggleBooks(card) }
            case .book(let card, let entry):
                AuthorBookRow(
                    entry: entry,
                    offer: AuthorPage.offer(entry, canAdd: canAdd, requestsOffered: app.serverMeta?.requests == true),
                    adding: model.adding.contains(entry.id) || model.adding.contains(card.id)
                ) { Task { await model.add(entry, app: app) } }
            case .addAll(let card):
                addAllButton(card)
            case .addAllOff:
                Text(AuthorPage.addAllOff)
                    .font(.ui(.footnote))
                    .foregroundStyle(.secondary)
                    .fixedSize(horizontal: false, vertical: true)
                    .padding(.top, 4)
                    .padding(.bottom, 12)
            case .minor(let count, let expanded):
                Divider().padding(.top, 12)
                AuthorFold(label: AuthorPage.minorLabel(count), spoken: AuthorPage.minorLabel(count),
                           expanded: expanded) { model.toggleMinor() }
            }
        }
    }

    private func addAllButton(_ card: AuthorPage.Card) -> some View {
        let adding = model.adding.contains(card.id)
        let label = AuthorPage.addAllLabel(card)
        return Button { model.confirming = card } label: {
            Text(adding ? "Adding…" : label)
                .font(.ui(.subheadline, .semibold))
                .frame(minHeight: 36)
        }
        .buttonStyle(.bordered)
        .disabled(adding)
        .accessibilityLabel(adding ? "Adding…" : "\(label): \(card.name)")
        .padding(.top, 4)
        .padding(.bottom, 12)
    }
}

/// A row that folds what is under it away. `spoken`: the label read out, when it alone doesn't say of what.
private struct AuthorFold: View {
    let label: String
    let spoken: String
    let expanded: Bool
    let toggle: () -> Void

    var body: some View {
        Button {
            withAnimation(.easeInOut(duration: 0.2)) { toggle() }
        } label: {
            HStack(spacing: 8) {
                Text(label)
                    .font(.ui(.subheadline, .semibold))
                    .multilineTextAlignment(.leading)
                Image(systemName: expanded ? "chevron.up" : "chevron.down")
                    .font(.ui(.footnote, .semibold))
                    .foregroundStyle(.secondary)
                Spacer(minLength: 0)
            }
            .frame(minHeight: 44)
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityLabel(spoken)
        .accessibilityValue(expanded ? "Expanded" : "Collapsed")
    }
}

/// A series' cover beside its name, line and description.
private struct AuthorSeriesCard<Line: View>: View {
    let name: String
    let coverURL: URL?
    let description: String?
    @ViewBuilder let line: Line
    @ScaledMetric(relativeTo: .body) private var coverWidth: CGFloat = 56

    var body: some View {
        HStack(alignment: .top, spacing: 12) {
            CoverView(url: coverURL, title: name, cornerRadius: 4, targetWidth: coverWidth)
                .frame(width: coverWidth)
            VStack(alignment: .leading, spacing: 4) {
                Text(name)
                    .font(.ui(.body, .medium))
                    .lineLimit(2)
                    .multilineTextAlignment(.leading)
                line
                if let description {
                    Text(description)
                        .font(.literata(.footnote))
                        .foregroundStyle(.secondary)
                        .lineLimit(3)
                        .multilineTextAlignment(.leading)
                }
            }
            Spacer(minLength: 0)
        }
        .padding(.vertical, 10)
    }
}

/// One of the library's series.
private struct AuthorLibraryCard: View {
    let held: AuthorPage.Held

    var body: some View {
        HStack(spacing: 12) {
            AuthorSeriesCard(name: held.series.name, coverURL: held.coverURL, description: held.description) {
                Text(AuthorPage.libraryLine(held))
                    .font(.ui(.subheadline).monospacedDigit())
                    // All of it in the library stands out, as in the Series by author list.
                    .foregroundStyle(SeriesByAuthor.isComplete(held.series) ? Color.brandAccent : Color.secondary)
                    .multilineTextAlignment(.leading)
            }
            Image(systemName: "chevron.right")
                .font(.ui(.footnote, .semibold))
                .foregroundStyle(.tertiary)
        }
        .contentShape(Rectangle())
        .accessibilityElement(children: .ignore)
        .accessibilityLabel([held.series.name, AuthorPage.spokenLibraryLine(held), held.description]
            .compactMap { $0 }.joined(separator: ", "))
    }
}

/// A series Hardcover lists; its books and Add all are rows of their own under it.
private struct AuthorCatalogueCard: View {
    let card: AuthorPage.Card
    let canAdd: Bool

    var body: some View {
        AuthorSeriesCard(name: card.name, coverURL: card.coverURL, description: card.description) {
            WrappingLine(spacing: 8) {
                Text(AuthorPage.moreLine(card, canAdd: canAdd))
                    .font(.ui(.subheadline).monospacedDigit())
                    .foregroundStyle(.secondary)
                    .padding(.vertical, 2)
                    .accessibilityLabel(AuthorPage.spokenMoreLine(card, canAdd: canAdd))
                if let url = card.url {
                    BrowserLink(label: "Hardcover", spoken: "\(card.name) on Hardcover", url: url)
                }
            }
        }
    }
}

/// A book of a series: its number, title and year, and at the end what
/// `offer` says. The owner's two buttons go under the title on a phone, where
/// they would leave it no room; at accessibility text sizes everything does.
private struct AuthorBookRow: View {
    @Environment(\.horizontalSizeClass) private var sizeClass
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize
    let entry: AuthorPage.Entry
    let offer: AuthorPage.Offer
    let adding: Bool
    let onAdd: () -> Void
    @ScaledMetric(relativeTo: .body) private var numberWidth: CGFloat = 30

    private var actionsBelow: Bool {
        dynamicTypeSize.isAccessibilitySize || (offer == .add && sizeClass != .regular)
    }

    var body: some View {
        if entry.inLibrary, let novelID = entry.novelID {
            NavigationLink(value: NovelRoute(id: novelID, summary: nil)) { row(opens: true) }
                .buttonStyle(.plain)
                .accessibilityHint("Opens the book")
        } else {
            row(opens: false)
        }
    }

    private func row(opens: Bool) -> some View {
        VStack(alignment: .leading, spacing: 6) {
            HStack(spacing: 12) {
                VStack(alignment: .leading, spacing: 2) {
                    about
                    setNote(link: !opens).padding(.leading, numberWidth + 12)
                }
                Spacer(minLength: 0)
                if !actionsBelow { actions }
                if opens {
                    Image(systemName: "chevron.right")
                        .font(.ui(.footnote, .semibold))
                        .foregroundStyle(.tertiary)
                        .accessibilityHidden(true)
                }
            }
            if actionsBelow { actions.padding(.leading, numberWidth + 12) }
        }
        .padding(.vertical, 6)
        .frame(minHeight: 44)
        .contentShape(Rectangle())
    }

    /// The set that holds the book; it opens the set, unless the row is a
    /// link itself. Outside `about`, which hides what is in it from VoiceOver.
    @ViewBuilder
    private func setNote(link: Bool) -> some View {
        if let note = AuthorPage.setNote(entry) {
            let text = Text(note)
                .font(.ui(.caption))
                .multilineTextAlignment(.leading)
                .fixedSize(horizontal: false, vertical: true)
            if link, let novelID = entry.inSet?.novelID {
                NavigationLink(value: NovelRoute(id: novelID, summary: nil)) {
                    text
                        .foregroundStyle(Color.brandAccent)
                        .padding(.vertical, 6)
                        .contentShape(Rectangle())
                }
                .buttonStyle(.plain)
                .accessibilityHint("Opens the set")
            } else {
                // Read out with the title.
                text
                    .foregroundStyle(.secondary)
                    .accessibilityHidden(true)
            }
        }
    }

    private var about: some View {
        HStack(alignment: .firstTextBaseline, spacing: 12) {
            Text(entry.number ?? "")
                .font(.ui(.subheadline, .semibold).monospacedDigit())
                .foregroundStyle(.secondary)
                .frame(minWidth: numberWidth, alignment: .trailing)
            VStack(alignment: .leading, spacing: 2) {
                Text(entry.title)
                    .font(.ui(.subheadline))
                    .multilineTextAlignment(.leading)
                    .fixedSize(horizontal: false, vertical: true)
                if let year = entry.year {
                    Text(String(year)).font(.ui(.caption)).foregroundStyle(.secondary)
                }
            }
        }
        .accessibilityElement(children: .ignore)
        .accessibilityLabel([entry.number.map { "Book \($0)" }, entry.title, entry.year.map { String($0) },
                             AuthorPage.setNote(entry)]
            .compactMap { $0 }.joined(separator: ", "))
    }

    @ViewBuilder
    private var actions: some View {
        switch offer {
        case .said(let text):
            Text(text)
                .font(.ui(.caption))
                .foregroundStyle(.secondary)
                .multilineTextAlignment(actionsBelow ? .leading : .trailing)
        case .add:
            ViewThatFits(in: .horizontal) {
                HStack(spacing: 8) { ownerButtons }
                VStack(alignment: .leading, spacing: 8) { ownerButtons }
            }
        case .request:
            requests("Request", spoken: "Request \(entry.title)")
        case .nothing:
            EmptyView()
        }
    }

    @ViewBuilder
    private var ownerButtons: some View {
        Button(action: onAdd) { buttonLabel(adding ? "Adding…" : "Add") }
            .buttonStyle(.bordered)
            .disabled(adding)
            .accessibilityLabel(adding ? "Adding \(entry.title)" : "Add \(entry.title) to the wanted list")
        requests("Search", spoken: "Search for \(entry.title)")
            .tint(.primary)
    }

    /// To Requests, searching for the book.
    private func requests(_ label: String, spoken: String) -> some View {
        NavigationLink(value: RequestsRoute(section: .search, query: AuthorPage.query(entry))) { buttonLabel(label) }
            .buttonStyle(.bordered)
            .accessibilityLabel(spoken)
    }

    private func buttonLabel(_ text: String) -> some View {
        Text(text)
            .font(.ui(.subheadline, .semibold))
            .lineLimit(1)
            .fixedSize()
            .frame(minHeight: 30)
    }
}
