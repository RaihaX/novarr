import SwiftUI

/// The Library: medium tabs (Web Novels · Manga · Comics · Books), the
/// category tabs (All · each category in order · Uncategorised), one Filters
/// control (status, genre, origin…, in a sheet) with chips for the choices in
/// effect, search and sort, and the multi-select (a context menu's
/// "Select", then taps) with Set categories, Mark read / unread (with Undo)
/// and Download. On Books, a book series' books share one tile; on Comics, a
/// collection's comics do (`LibraryModel.grouping`). Mirrors android ui/library/LibraryScreen.kt.
struct LibraryView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.horizontalSizeClass) private var sizeClass
    @State private var model = LibraryModel()
    @State private var showFilters = false

    private var columns: [GridItem] {
        [GridItem(.adaptive(minimum: sizeClass == .regular ? 150 : 104, maximum: 200),
                  spacing: sizeClass == .regular ? 22 : 14, alignment: .top)]
    }

    private var comics: Bool { app.serverMeta?.comics == true }
    private var listsOffered: Bool { app.serverMeta?.lists == true }

    /// Without categories on the server (or the chosen one deleted elsewhere): all series.
    private var tab: Categories.Tab {
        listsOffered ? (model.tab(app.lists.lists) ?? .all) : .all
    }

    private var list: ReadingList? { Categories.asList(tab, lists: app.lists.lists, novels: model.novels) }

    var body: some View {
        @Bindable var model = model
        let list = list
        let visible = model.visible(list: list, comics: comics)
        let selection = model.selection
        ScrollView {
            VStack(alignment: .leading, spacing: sizeClass == .regular ? 12 : 8) {
                // The filters sit behind one Filters control at the end of
                // the last tab row, so the covers start near the top (they took a row of their own).
                let categories = listsOffered && !app.lists.lists.isEmpty
                let choices = model.activeChoices(comics: comics)
                HStack(spacing: 12) {
                    shelfTabs(list: list).fadesTrailingEdge(!categories)
                    if !categories { FiltersButton(count: choices.count) { showFilters = true } }
                }
                if categories {
                    HStack(spacing: 12) {
                        categoryTabs.fadesTrailingEdge()
                        FiltersButton(count: choices.count) { showFilters = true }
                    }
                }
                if !choices.isEmpty {
                    ActiveFilterChips(choices: choices, title: { $0.title(unit) }) {
                        model.clear($0, comics: comics)
                    }
                }
                if SavedCopy.showsOfflinePill(showingSaved: model.isShowingCache, fetchFailed: model.retry.fetchFailed, reachable: app.isReachable) {
                    OfflinePill().frame(maxWidth: .infinity)
                }
                content(visible: visible, list: list)
            }
            .padding(.horizontal, sizeClass == .regular ? 24 : 16)
            .padding(.bottom, 24)
            // Very wide windows: a centred shelf instead of one huge row.
            .frame(maxWidth: 1400)
            .frame(maxWidth: .infinity)
        }
        .brandBackground()
        .navigationTitle("Library")
        // Phone: a small title, so the first covers start in the top third of the screen
        // (the tab bar already says Library).
        .navigationBarTitleDisplayMode(sizeClass == .regular ? .automatic : .inline)
        // Kept in view under the small title (it would otherwise start hidden).
        .searchable(text: $model.search, placement: .navigationBarDrawer(displayMode: .always), prompt: "Title or author")
        .toolbar {
            if !selection.active {
                if sizeClass == .regular {
                    // iPad: the sidebar lists Highlights too; this layout stays as it was.
                    ToolbarItem(placement: .topBarLeading) {
                        NavigationLink(value: HighlightsRoute(novelId: nil, novelName: nil)) {
                            Label("Highlights", systemImage: "highlighter")
                        }
                    }
                    if offersSeriesByAuthor { ToolbarItem(placement: .topBarLeading) { seriesByAuthorLink } }
                    ToolbarItem(placement: .topBarTrailing) {
                        Menu {
                            sortPicker
                            if listsOffered {
                                Divider()
                                NavigationLink(value: CategoriesRoute()) {
                                    Label("Manage categories", systemImage: "tag")
                                }
                            }
                        } label: { sortLabel }
                    }
                } else {
                    // Phone: sorting alone under the sort button; the rest under one labelled "More"
                    // (an icon-only highlighter read as Edit).
                    ToolbarItemGroup(placement: .topBarTrailing) {
                        Menu { sortPicker } label: { sortLabel }
                        Menu {
                            NavigationLink(value: HighlightsRoute(novelId: nil, novelName: nil)) {
                                Label("Highlights", systemImage: "highlighter")
                            }
                            if offersSeriesByAuthor { seriesByAuthorLink }
                            if listsOffered {
                                NavigationLink(value: CategoriesRoute()) {
                                    Label("Manage categories", systemImage: "tag")
                                }
                            }
                        } label: {
                            Label("More", systemImage: "ellipsis.circle")
                        }
                    }
                }
            }
        }
        .seriesSelection(selection, shown: visible, categorise: listsOffered) { read in model.markRead(read) }
        .sheet(isPresented: $showFilters) { filtersSheet(list: list) }
        .refreshable { await model.load(app: app) }
        .task {
            await model.refreshIfStale(app: app)
            #if DEBUG
            // Debug builds only: `-debugLibraryFilters YES` opens the Filters sheet, for simulator screenshots.
            if UserDefaults.standard.bool(forKey: "debugLibraryFilters") { showFilters = true }
            #endif
        }
        .onChange(of: app.readStateRevision) { Task { await model.refreshIfStale(app: app) } }
        .reloadsSavedCopy(model.retry, showingSaved: model.isShowingCache) { await model.load(app: app) }
        // The remembered category was deleted elsewhere: back to All.
        .onChange(of: app.lists.lists) {
            if app.lists.loaded, listsOffered, model.tab(app.lists.lists) == nil { model.select(.all) }
        }
    }

    /// Book series are the Books shelf's; only on servers with the list.
    private var offersSeriesByAuthor: Bool { model.shelf(comics: comics) == .books && app.seriesAuthorsOffered }

    /// Every book series under its authors.
    private var seriesByAuthorLink: some View {
        NavigationLink(value: SeriesByAuthorRoute()) {
            Label(SeriesByAuthor.title, systemImage: "list.bullet.indent")
        }
    }

    private var sortPicker: some View {
        Picker("Sort by", selection: $model.sort) {
            ForEach(LibraryFilter.Sort.allCases) { Text($0.title).tag($0) }
        }
    }

    private var sortLabel: some View {
        Label("Sort by \(model.sort.title)", systemImage: "arrow.up.arrow.down")
    }

    // MARK: Tabs and filters

    private func shelfTabs(list: ReadingList?) -> some View {
        let current = model.shelf(comics: comics)
        return TabStrip(
            items: model.shelves(comics: comics).map { shelf in
                TabStrip.Item(id: shelf.rawValue,
                              title: model.novels.isEmpty ? shelf.title : "\(shelf.title) (\(model.count(shelf, list: list)))")
            },
            selected: current.rawValue
        ) { id in
            if let shelf = LibraryFilter.Shelf(rawValue: id) { model.shelfChoice = shelf }
        }
    }

    /// The category tabs (Mihon style): All · each category in the reader's order · Uncategorised.
    private var categoryTabs: some View {
        let lists = app.lists.lists
        return TabStrip(
            items: Categories.tabs(lists).map { option in
                let count = model.novels.isEmpty ? nil
                    : model.count(model.shelf(comics: comics), list: Categories.asList(option, lists: lists, novels: model.novels))
                return TabStrip.Item(id: option.key, title: Categories.title(option) + (count.map { " (\($0))" } ?? ""))
            },
            selected: tab.key,
            small: true
        ) { key in
            if let option = Categories.Tab.from(key, lists: lists) { model.select(option) }
        }
    }

    /// Every filter the shelf has, with their counts (of the category shown), "Clear all" and "Done".
    private func filtersSheet(list: ReadingList?) -> some View {
        let shelf = model.shelf(comics: comics)
        let onShelf = model.onShelf(comics: comics)
        let listed = ReadingLists.filter(onShelf, list: list)
        let origin = model.origin(comics: comics)
        let choices = model.choices(comics: comics)
        /// The count with one of the shelf's own filters changed.
        func count(_ changed: LibraryFilter.Choices) -> Int {
            LibraryFilter.count(listed, list: nil, filter: model.filter, origin: origin, choices: changed)
        }
        func offered(_ kind: LibraryFilter.Choices.Kind) -> Bool {
            LibraryFilter.Choices.offered(kind, on: shelf, onShelf)
        }
        return FiltersSheet(count: model.activeChoices(comics: comics).count,
                            clearAll: { model.clearFilters(comics: comics) }) {
            FilterSection(title: "Status", options: LibraryFilter.Filter.allCases, selection: $model.filter,
                          label: { $0.title(unit) },
                          count: { model.novels.isEmpty ? nil
                              : LibraryFilter.count(listed, list: nil, filter: $0, origin: origin, choices: choices) })
            if model.originOffered(comics: comics) {
                FilterSection(title: "Origin", options: SeriesOrigin.Filter.allCases,
                              selection: $model.originChoice, label: \.title,
                              count: { LibraryFilter.count(listed, list: nil, filter: model.filter, origin: $0, choices: choices) })
            }
            if offered(.seriesStatus) {
                FilterSection(title: "Series status", options: SeriesStatusFilter.allCases,
                              selection: $model[chosenOn: shelf].seriesStatus, label: \.title,
                              count: { count(choices.with(\.seriesStatus, $0)) })
            }
            if offered(.fiction) {
                FilterSection(title: "Fiction or non-fiction", options: FictionFilter.allCases,
                              selection: $model[chosenOn: shelf].fiction, label: \.title,
                              count: { count(choices.with(\.fiction, $0)) })
            }
            if offered(.audiobook) {
                FilterSection(title: "Audiobook", options: HasAudiobookFilter.allCases,
                              selection: $model[chosenOn: shelf].audiobook, label: \.title,
                              count: { count(choices.with(\.audiobook, $0)) })
            }
            if offered(.inSeries) {
                FilterSection(title: "Series", options: InSeriesFilter.allCases,
                              selection: $model[chosenOn: shelf].inSeries, label: \.title,
                              count: { count(choices.with(\.inSeries, $0)) })
            }
            if offered(.publisher) {
                let counts = LibraryFilter.publisherCounts(listed, filter: model.filter, origin: origin, choices: choices)
                FilterNamesRow(title: "Publisher", names: LibraryFilter.publishers(onShelf), chosen: choices.publisher,
                               count: { counts[FilterOptions.key($0)] ?? 0 }) { model[chosenOn: shelf].publisher = $0 }
            }
            if offered(.genre) {
                let counts = LibraryFilter.genreCounts(listed, filter: model.filter, origin: origin, choices: choices)
                FilterGenresSection(genres: FilterOptions.genres(onShelf.map(\.genres)), chosen: choices.genres,
                                    count: { counts[$0] ?? 0 }) { model[chosenOn: shelf].toggle(genre: $0) }
            }
        }
    }

    // MARK: The grid

    @ViewBuilder
    private func content(visible: [NovelSummary], list: ReadingList?) -> some View {
        if model.novels.isEmpty, case .failed(let message) = model.phase {
            LoadFailedView(title: "Library unavailable", message: message) { await model.load(app: app) }
                .padding(.top, 40)
        } else if model.novels.isEmpty, model.phase != .loaded {
            ProgressView().frame(maxWidth: .infinity).padding(.top, 80)
        } else if visible.isEmpty {
            emptyState(list: list).padding(.top, 40)
        } else {
            LazyVGrid(columns: columns, alignment: .leading, spacing: 20) {
                if let kind = model.grouping(comics: comics) {
                    // Books of one series, or comics of one collection (two or more listed), share a tile that opens it.
                    ForEach(kind.entries(visible)) { entry in
                        switch entry {
                        case .single(let novel):
                            cell(novel)
                        case .group(let name, let members):
                            switch kind {
                            case .bookSeries:
                                groupTile(kind, name, members, opens: BookSeriesRoute(name: name, books: members))
                            case .comicCollection:
                                groupTile(kind, name, members, opens: ComicCollectionRoute(name: name, library: model))
                            }
                        }
                    }
                } else {
                    ForEach(visible) { novel in cell(novel) }
                }
            }
        }
    }

    private func groupTile(_ kind: LibraryGroupKind, _ name: String, _ members: [NovelSummary],
                           opens route: some Hashable) -> some View {
        LibraryGroupTile(kind: kind, name: name, books: members, route: route, selection: model.selection,
                         categorise: listsOffered) { ids, read in
            model.markRead(read, ids: ids)
        }
    }

    private func cell(_ novel: NovelSummary) -> some View {
        SelectableSeriesCell(novel: novel, selection: model.selection, categorise: listsOffered) { ids, read in
            model.markRead(read, ids: ids)
        }
    }

    @ViewBuilder
    private func emptyState(list: ReadingList?) -> some View {
        let shelf = model.shelf(comics: comics)
        let onShelf = model.onShelf(comics: comics)
        let reason = list.map { ReadingLists.emptyReason($0, library: model.novels, shelf: onShelf) }
        if !model.search.trimmingCharacters(in: .whitespaces).isEmpty {
            let plain = model.activeChoices(comics: comics).isEmpty
            ContentUnavailableView("No results", systemImage: "magnifyingglass", description: Text(plain
                ? "Nothing on this shelf matches “\(model.search)”."
                : "Nothing on this shelf matches “\(model.search)” with “\(filtersText)”."))
        } else if let list, list.id == Categories.uncategorisedId, reason == .noSeries {
            ContentUnavailableView("Everything has a category", systemImage: "tag",
                                   description: Text("Every series in your library is in at least one category."))
        } else if let list, reason == .noSeries {
            ContentUnavailableView("“\(list.name)” is empty", systemImage: "tag", description: Text(
                list.isWantToRead ? "Open a series and tap Want to read, or select series under All and choose Set categories."
                    : list.isFavourites ? "Open a series and tap the heart, or select series under All and choose Set categories."
                    : "Select series under All (touch and hold a cover) and choose Set categories to put them here."))
        } else if let list, case .otherShelf(let count)? = reason {
            ContentUnavailableView("No \(shelf.noun) in “\(list.name)”", systemImage: "tag", description: Text(
                "Its \(seriesCount(count)) \(count == 1 ? "is" : "are") on \(otherShelves(list))."))
        } else if onShelf.isEmpty {
            ContentUnavailableView("No \(shelf.noun) yet", systemImage: "books.vertical",
                                   description: Text("Add series on your Novarr server and they'll show up here."))
        } else if let list {
            ContentUnavailableView("Nothing here", systemImage: "line.3.horizontal.decrease.circle",
                                   description: Text("Nothing in “\(list.name)” matches “\(filtersText)”."))
        } else {
            ContentUnavailableView("Nothing here", systemImage: "line.3.horizontal.decrease.circle",
                                   description: Text("Nothing matches “\(filtersText)”."))
        }
    }

    /// "the Manga tab", or "the Manga and Books tabs": the other shelves holding `list`'s series.
    private func otherShelves(_ list: ReadingList) -> String {
        let current = model.shelf(comics: comics)
        var others = model.shelves(comics: comics).filter { $0 != current && model.count($0, list: list) > 0 }.map(\.title)
        if others.isEmpty { others = ["other"] }
        if others.count == 1 { return "the \(others[0]) tab" }
        return "the \(others.dropLast().joined(separator: ", ")) and \(others.last!) tabs"
    }

    /// Chapters, or issues on the Comics tab.
    private var unit: ChapterUnit { model.shelf(comics: comics).unit }

    /// "Reading", "Korean", or "Reading · Korean": the filters in effect, for the empty state.
    private var filtersText: String {
        let choices = model.activeChoices(comics: comics)
        return choices.isEmpty ? LibraryFilter.Filter.all.title
            : choices.map { $0.title(unit) }.joined(separator: " · ")
    }
}

private extension View {
    /// A strip beside the Filters control fades out at its right edge
    /// (rather than running under the control), which also says it scrolls.
    @ViewBuilder
    func fadesTrailingEdge(_ fades: Bool = true) -> some View {
        if fades {
            mask(LinearGradient(stops: [.init(color: .black, location: 0), .init(color: .black, location: 0.85),
                                        .init(color: .clear, location: 1)],
                                startPoint: .leading, endPoint: .trailing))
        } else {
            self
        }
    }
}

/// A filter chip's capsule.
struct Chip<Label: View>: View {
    let selected: Bool
    @ViewBuilder let label: Label

    var body: some View {
        HStack(spacing: 4) { label }
            .font(.ui(.subheadline, .medium))
            .padding(.horizontal, 12)
            .padding(.vertical, 7)
            .foregroundStyle(selected ? Color.onAccent : Color.primary)
            .background(selected ? Color.brandAccent : Color(.secondarySystemFill), in: Capsule())
    }
}

/// A row of underlined tabs that scrolls sideways when they don't fit
/// (the Library's shelves and categories).
struct TabStrip: View {
    struct Item: Identifiable, Hashable {
        var id: String
        var title: String
    }

    let items: [Item]
    let selected: String
    var small = false
    let onSelect: (String) -> Void

    var body: some View {
        ScrollViewReader { proxy in
            ScrollView(.horizontal, showsIndicators: false) {
                HStack(spacing: small ? 18 : 22) {
                    ForEach(items) { item in
                        let isSelected = item.id == selected
                        Button { onSelect(item.id) } label: {
                            VStack(spacing: 6) {
                                Text(item.title)
                                    .font(.ui(small ? .subheadline : .body, isSelected ? .semibold : .regular))
                                    .foregroundStyle(isSelected ? Color.primary : Color.secondary)
                                    .lineLimit(1)
                                Capsule()
                                    .fill(isSelected ? Color.brandAccent : Color.clear)
                                    .frame(height: 3)
                            }
                            .fixedSize(horizontal: true, vertical: false)
                            .contentShape(Rectangle())
                        }
                        .buttonStyle(.plain)
                        .id(item.id)
                        .accessibilityAddTraits(isSelected ? [.isSelected, .isButton] : .isButton)
                    }
                }
                .padding(.top, 4)
            }
            .scrollClipDisabled()
            // Through the page's margin (24 points at most) but no further: not
            // under the clock and buttons a foldable iPhone keeps on one side.
            .mask { Rectangle().padding(.horizontal, -24) }
            .onAppear { proxy.scrollTo(selected, anchor: .center) }
            .onChange(of: selected) { _, id in withAnimation { proxy.scrollTo(id, anchor: .center) } }
        }
    }
}

/// A series in a grid (Library, a category, Want to read): its cover with
/// progress, the unread count (new ones in the accent colour), the origin,
/// and — in a multi-select — the selected mark.
struct LibraryCell: View {
    let novel: NovelSummary
    var selected = false
    /// A status line in place of the cell's own (Want to read's "STARTED"), in the accent colour.
    var status: String?
    /// A shorter title to show (a comic on its collection's screen); nil: the
    /// series' name. VoiceOver reads the full name either way.
    var title: String?

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            CoverView(url: novel.coverUrl, title: novel.name)
                .overlay(alignment: .bottom) {
                    if novel.chaptersRead > 0 && !novel.finished {
                        ProgressLine(fraction: novel.readFraction, tint: .brandAmber,
                                     track: .black.opacity(0.35), height: 4)
                            .padding(6)
                    }
                }
                .overlay(alignment: .topTrailing) { badge }
                .overlay(alignment: .bottomTrailing) {
                    if let country = SeriesOrigin.country(novel) {
                        Text(country.short)
                            .font(.ui(.caption2, .semibold))
                            .foregroundStyle(.white)
                            .padding(.horizontal, 5)
                            .padding(.vertical, 1)
                            .background(Color.black.opacity(0.6), in: RoundedRectangle(cornerRadius: 4))
                            .padding(.trailing, 6)
                            .padding(.bottom, 16)
                            .accessibilityLabel(SeriesOrigin.label(novel) ?? country.short)
                    }
                }
                .overlay { SelectedMark(selected: selected) }
                .shadow(color: .black.opacity(0.12), radius: 4, y: 2)
            Text(title ?? novel.name)
                .font(.ui(.subheadline, .medium))
                .lineLimit(2)
                .multilineTextAlignment(.leading)
                .accessibilityLabel(novel.name)
            Text(status ?? novel.caption)
                .font(.ui(.caption2, .semibold))
                .tracking(0.5)
                .foregroundStyle(status != nil || novel.chaptersNew > 0 ? Color.brandAccent : Color.secondary)
        }
        .contentShape(Rectangle())
        .accessibilityElement(children: .combine)
        .accessibilityValue(selected ? "Selected" : "")
    }

    @ViewBuilder
    private var badge: some View {
        let unread = Categories.unread(novel)
        if novel.chaptersRead > 0 && unread > 0 {
            // Started series: how many chapters are left (Mihon's unread badge); new ones in the accent colour.
            Text(unread > 999 ? "999+" : "\(unread)")
                .font(.ui(.caption2, .semibold))
                .foregroundStyle(novel.chaptersNew > 0 ? Color.onAccent : .white)
                .padding(.horizontal, 5)
                .padding(.vertical, 1)
                .background(novel.chaptersNew > 0 ? Color.brandAccent : Color.black.opacity(0.65),
                            in: RoundedRectangle(cornerRadius: 6))
                .padding(5)
                .accessibilityLabel("\(unread) unread")
        } else if novel.chaptersNew > 0 {
            Circle().fill(Color.brandAccent)
                .frame(width: 10, height: 10)
                .overlay(Circle().strokeBorder(.white, lineWidth: 1.5))
                .padding(6)
        }
    }
}
