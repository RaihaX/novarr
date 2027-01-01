import SwiftUI

/// Every audiobook (paged, searchable, filtered here) and "Continue
/// listening"; the first page is saved for offline. Mirrors android AudiobooksViewModel.
@MainActor
@Observable
final class AudiobooksModel {
    /// A list as far as its pages were fetched.
    private struct Paged {
        var items: [AudiobookSummary] = []
        var page = 1
        var hasMore = false
        /// What was searched for; nil: every audiobook.
        var query: String?
        /// Told apart from the same list loaded anew, which a late page must not land in.
        var id = UUID()

        init() {}

        init(_ first: AudiobooksPage, query: String? = nil) {
            items = first.audiobooks
            page = max(first.page, 1)
            hasMore = first.hasMore
            self.query = query
        }

        mutating func append(_ next: AudiobooksPage) {
            var seen = Set(items.map(\.id))
            items += next.audiobooks.filter { seen.insert($0.id).inserted }
            hasMore = next.hasMore
            page = max(next.page, page + 1)
        }
    }

    /// Every audiobook: what the filters offer comes from these, also while searching.
    private var library = Paged()
    /// What the search found; nil when not searching.
    private var results: Paged?
    private(set) var continueItems: [AudiobookSummary] = []
    private(set) var loaded = false
    private(set) var loadingMore = false
    private(set) var failure: String?
    private(set) var fromCache = false
    /// Loads again when the server answers after a failed fetch.
    let retry = SavedCopyRetry()
    var search = ""
    /// The filters' choices, remembered; see `filter` for those in effect.
    var filterChoice = AudiobookFilter.stored(.standard) {
        didSet { filterChoice.store(.standard) }
    }
    /// The multi-select, over audiobook ids (categories and book marks go to each one's book).
    let selection = SeriesSelection()
    /// Loads that are fetching every page for the filters.
    private var completing = 0
    @ObservationIgnored private var searchTask: Task<Void, Never>?

    static let listKey = OfflineStore.Key.custom("audiobooks/list.json")
    static let continueKey = OfflineStore.Key.custom("audiobooks/continue.json")

    /// The audiobooks listed: what the search found, or all of them (before the filters).
    var items: [AudiobookSummary] { (results ?? library).items }
    var hasMore: Bool { (results ?? library).hasMore }
    /// Every audiobook fetched so far, whatever is searched for.
    var allItems: [AudiobookSummary] { library.items }
    /// The rest of the list is being fetched for the filters: what they match may still come.
    var isCompleting: Bool { completing > 0 && (library.hasMore || hasMore) }

    /// The choices in effect: one the audiobooks can't answer is ignored, but
    /// only once all of them are here (its narrator may be on a later page).
    var filter: AudiobookFilter {
        completing > 0 && library.hasMore ? filterChoice : filterChoice.effective(library.items)
    }

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        selection.attach(app)
        // The server searches but doesn't filter: with a filter on, every page is needed.
        let filtering = filterChoice.isActive
        if filtering { completing += 1 }
        defer { if filtering { completing -= 1 } }
        let query = search.trimmingCharacters(in: .whitespaces)
        if !loaded, query.isEmpty {
            if let cached = await app.cached(AudiobooksPage.self, Self.listKey) {
                show(Paged(cached))
                fromCache = true
            }
            if let cached = await app.cached([AudiobookSummary].self, Self.continueKey) { continueItems = cached }
        }
        if query.isEmpty {
            let result = await app.load(Self.listKey) { try await $0.audiobooks(page: 1) }
            guard !result.wasCancelled else { return }
            if let value = result.value {
                var fresh = Paged(value)
                // Asked again: a filter may have been chosen while the first page was on its way.
                if filterChoice.isActive, !result.fromCache, let client = app.client {
                    if library.items.isEmpty { show(fresh) }
                    // A list already shown stays until the new one is whole, instead of shrinking meanwhile.
                    fresh = await completed(fresh, client)
                    guard !Task.isCancelled else { return }
                }
                show(fresh)
            }
            fromCache = result.fromCache || (result.error != nil && loaded)
            retry.fetchFailed = result.error != nil
            failure = loaded ? nil : (result.error?.errorDescription ?? "Couldn't load audiobooks.")
            let more = await app.load(Self.continueKey) { try await $0.continueListening() }
            if let value = more.value { continueItems = value }
        } else {
            guard let client = app.client else { return }
            do {
                show(Paged(try await client.audiobooks(page: 1, search: query), query: query))
                failure = nil
                fromCache = false
                retry.fetchFailed = false
            } catch {
                guard !Task.isCancelled else { return }
                failure = APIError.from(error).errorDescription
                return
            }
            if filterChoice.isActive { await completeLists(client) }
        }
    }

    private func show(_ list: Paged) {
        if list.query == nil {
            library = list
            // A search begun while this was loading keeps its results.
            if search.trimmingCharacters(in: .whitespaces).isEmpty { results = nil }
        } else {
            results = list
        }
        loaded = true
    }

    func loadMore(app: AppModel) async {
        let list = results ?? library
        guard !loadingMore, list.hasMore, let client = app.client else { return }
        loadingMore = true
        defer { loadingMore = false }
        guard let next = try? await client.audiobooks(page: list.page + 1, search: list.query) else { return }
        var longer = list
        longer.append(next)
        put(longer)
    }

    /// Fetches the pages not here yet: the filters' options and matches are
    /// worked out on this device (the sheet was opened, or something chosen).
    func loadAll(app: AppModel) async {
        guard completing == 0, library.hasMore || hasMore, let client = app.client else { return }
        completing += 1
        defer { completing -= 1 }
        await completeLists(client)
    }

    private func completeLists(_ client: APIClient) async {
        put(await completed(library, client))
        if let results { put(await completed(results, client)) }
    }

    /// `list` with every further page, or as many as could be fetched.
    private func completed(_ list: Paged, _ client: APIClient) async -> Paged {
        var list = list
        while list.hasMore, let next = try? await client.audiobooks(page: list.page + 1, search: list.query) {
            list.append(next)
        }
        return list
    }

    /// Puts a list with more pages in place, unless it was loaded anew, searched
    /// again or got further meanwhile.
    private func put(_ list: Paged) {
        if list.id == library.id {
            if list.page > library.page { library = list }
        } else if let current = results, list.id == current.id, list.page > current.page {
            results = list
        }
    }

    /// Searches as the reader types (a short pause first).
    func searchChanged(app: AppModel) {
        searchTask?.cancel()
        searchTask = Task { [weak self] in
            try? await Task.sleep(for: .milliseconds(350))
            guard !Task.isCancelled else { return }
            await self?.load(app: app)
        }
    }
}

/// The Listen tab's root: search, this device's uploads, Continue listening and every
/// audiobook, behind the Library's Filters control (a book series' audiobooks
/// as one tile, except while searching or filtering).
struct AudiobooksView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.horizontalSizeClass) private var sizeClass
    @State private var model = AudiobooksModel()
    /// Owner only: the audiobook in the "Match to a book" sheet, and its confirmation.
    @State private var matching: AudiobookSummary?
    @State private var notice: String?
    @State private var showFilters = false

    var body: some View {
        @Bindable var model = model
        let wide = sizeClass == .regular
        // This device's marks over the server's lists (shown at once, before any reload).
        let continueItems = app.listening.marks.continuing(model.continueItems)
        let filter = model.filter
        let visible = filter.apply(app.listening.marks.applied(model.items))
        ScrollView {
            LazyVStack(alignment: .leading, spacing: 20) {
                if SavedCopy.showsOfflinePill(showingSaved: model.fromCache, fetchFailed: model.retry.fetchFailed, reachable: app.isReachable) {
                    OfflinePill().frame(maxWidth: .infinity)
                }
                // Above the whole list only, not a narrowed one (searched or filtered).
                if model.search.isEmpty, !filter.isActive {
                    AudiobookUploadsList(inset: 0)
                    if !continueItems.isEmpty {
                        VStack(alignment: .leading, spacing: 12) {
                            Text("Continue listening")
                                .font(.ui(.title3, .semibold))
                                .accessibilityAddTraits(.isHeader)
                            ScrollView(.horizontal, showsIndicators: false) {
                                LazyHStack(alignment: .top, spacing: 14) {
                                    ForEach(continueItems) { item in
                                        NavigationLink(value: PlayerRoute(id: item.id)) {
                                            AudiobookTile(item: item, notMatched: app.isOwner && AudiobookMatching.needsMatch(item))
                                        }
                                        .buttonStyle(.plain)
                                        .frame(width: wide ? 130 : 108)
                                        .contextMenu { AudiobookTileMenu(item: item, match: matchAction(item)) }
                                    }
                                }
                            }
                            // Not part of a selection: a tap here must not leave it for the player.
                            .disabled(model.selection.active)
                            .opacity(model.selection.active ? 0.4 : 1)
                        }
                    }
                }
                // Nothing to filter by: no control.
                if AudiobookFilter.Kind.allCases.contains(where: { AudiobookFilter.offered($0, model.allItems) }) || filter.isActive {
                    let choices = filter.activeChoices
                    VStack(alignment: .leading, spacing: wide ? 12 : 8) {
                        HStack(spacing: 12) {
                            Text(model.search.isEmpty && !filter.isActive ? "All audiobooks" : "Audiobooks")
                                .font(.ui(.title3, .semibold))
                                .accessibilityAddTraits(.isHeader)
                            Spacer(minLength: 0)
                            FiltersButton(count: choices.count) { showFilters = true }
                        }
                        if !choices.isEmpty {
                            ActiveFilterChips(choices: choices, title: \.title) { model.filterChoice.clear($0) }
                        }
                    }
                }
                content(visible, filter: filter, wide: wide)
            }
            .padding(.horizontal, wide ? 24 : 16)
            .padding(.vertical, 12)
        }
        .brandBackground()
        .navigationTitle("Listen")
        .searchable(text: $model.search, placement: .section(wide: sizeClass == .regular), prompt: "Search audiobooks")
        .onChange(of: model.search) { _, _ in model.searchChanged(app: app) }
        .toolbar {
            if !model.selection.active {
                ToolbarItem(placement: .primaryAction) {
                    // Readers can upload an audiobook they have (the owner approves it).
                    NavigationLink(value: AudiobookUploadRoute()) {
                        Image(systemName: "square.and.arrow.up")
                    }
                    .accessibilityLabel("Upload an audiobook")
                }
            }
        }
        .audiobookSelection(model.selection, shown: visible) { matching = $0 }
        .audiobookMarkToast()
        .audiobookMatchSheet($matching, onMatched: { notice = $0 }) {
            Task { await model.load(app: app) }
        }
        .toast($notice)
        .sheet(isPresented: $showFilters) { filtersSheet }
        .refreshable {
            await model.load(app: app)
            await app.listening.uploads.refresh()
        }
        .task {
            await model.load(app: app)
            #if DEBUG
            // Debug builds only: `-debugAudiobookFilters YES` opens the Filters sheet, for simulator screenshots.
            if UserDefaults.standard.bool(forKey: "debugAudiobookFilters") { showFilters = true }
            #endif
        }
        // The sheet's options and counts, and a choice's matches, are about every page.
        .onChange(of: showFilters) { _, shown in
            if shown { Task { await model.loadAll(app: app) } }
        }
        .onChange(of: model.filterChoice) { _, choice in
            if choice.isActive { Task { await model.loadAll(app: app) } }
        }
        .reloadsSavedCopy(model.retry, showingSaved: model.fromCache) { await model.load(app: app) }
    }

    @ViewBuilder
    private func content(_ visible: [AudiobookSummary], filter: AudiobookFilter, wide: Bool) -> some View {
        if !model.loaded, let failure = model.failure {
            LoadFailedView(title: "Audiobooks unavailable", message: failure) { await model.load(app: app) }
        } else if !model.loaded {
            ProgressView().frame(maxWidth: .infinity).padding(.vertical, 60)
        } else if model.items.isEmpty {
            ContentUnavailableView(
                model.search.isEmpty ? "No audiobooks yet" : "No audiobooks match",
                systemImage: "headphones",
                description: Text(model.search.isEmpty
                                  ? "Audiobooks your server's owner adds show up here, and on the book's page."
                                  : "Try another title, author or narrator."))
        } else if visible.isEmpty, model.isCompleting {
            ProgressView().frame(maxWidth: .infinity).padding(.vertical, 60)
        } else if visible.isEmpty {
            let chosen = filter.activeChoices.map(\.title).joined(separator: " · ")
            let query = model.search.trimmingCharacters(in: .whitespaces)
            ContentUnavailableView("Nothing here", systemImage: "line.3.horizontal.decrease.circle",
                                   description: Text(query.isEmpty ? "Nothing matches “\(chosen)”."
                                                     : "Nothing matches “\(query)” with “\(chosen)”."))
        } else {
            LazyVGrid(columns: [GridItem(.adaptive(minimum: wide ? 150 : 104), spacing: wide ? 22 : 14, alignment: .top)],
                      alignment: .leading, spacing: 20) {
                if model.search.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty, !filter.isActive,
                   !model.selection.active {
                    // Audiobooks of one book series (two or more listed) share a tile that opens the series.
                    // Off while searching or filtering (the results are shown as found) and while selecting (one by one).
                    ForEach(BookSeriesGrouping.audiobooks(visible)) { entry in
                        switch entry {
                        case .single(let item): tile(item)
                        case .group(let name, let audiobooks):
                            BookSeriesAudiobookTile(name: name, audiobooks: audiobooks) {
                                guard let first = audiobooks.first else { return }
                                model.selection.longPress(first.id)
                                model.selection.selectAll(audiobooks.map(\.id))
                            }
                        }
                    }
                } else {
                    ForEach(visible) { item in tile(item) }
                }
            }
            if model.hasMore {
                Group {
                    if model.loadingMore || model.isCompleting {
                        ProgressView()
                    } else {
                        Button("Show more") { Task { await model.loadMore(app: app) } }
                    }
                }
                .frame(maxWidth: .infinity)
                .task(id: model.items.count) { if !model.isCompleting { await model.loadMore(app: app) } }
            }
        }
    }
}

extension AudiobooksView {
    /// Every filter the audiobooks can answer, with "Clear all" and "Done".
    /// The counts are of what is listed (what a search found, while searching).
    fileprivate var filtersSheet: some View {
        @Bindable var model = model
        let all = app.listening.marks.applied(model.allItems)
        let listed = app.listening.marks.applied(model.items)
        let filter = model.filter
        func offered(_ kind: AudiobookFilter.Kind) -> Bool { AudiobookFilter.offered(kind, all) }
        return FiltersSheet(count: filter.activeChoices.count, clearAll: { model.filterChoice = AudiobookFilter() }) {
            if offered(.progress) {
                FilterSection(title: "Progress", options: AudiobookFilter.Progress.allCases,
                              selection: $model.filterChoice.progress, label: \.title,
                              count: { filter.with(\.progress, $0).count(listed) })
            }
            if offered(.fiction) {
                FilterSection(title: "Fiction or non-fiction", options: FictionFilter.allCases,
                              selection: $model.filterChoice.fiction, label: \.title,
                              count: { filter.with(\.fiction, $0).count(listed) })
            }
            if offered(.length) {
                FilterSection(title: "Length", options: AudiobookFilter.Length.allCases,
                              selection: $model.filterChoice.length, label: \.title,
                              count: { filter.with(\.length, $0).count(listed) })
            }
            if offered(.narrator) {
                let counts = filter.narratorCounts(listed)
                FilterNamesRow(title: "Narrator", names: AudiobookFilter.narrators(in: all), chosen: filter.narrator,
                               count: { counts[FilterOptions.key($0)] ?? 0 }) { model.filterChoice.narrator = $0 }
            }
            if offered(.genre) {
                let counts = filter.genreCounts(listed)
                FilterGenresSection(genres: FilterOptions.genres(all.map(\.genres)), chosen: filter.genres,
                                    count: { counts[$0] ?? 0 }) { model.filterChoice.toggle(genre: $0) }
            }
        }
    }

    fileprivate func tile(_ item: AudiobookSummary) -> some View {
        let selection = model.selection
        let selected = selection.contains(item.id)
        let notMatched = app.isOwner && AudiobookMatching.needsMatch(item)
        return Group {
            if selection.active {
                Button { selection.tap(item.id) } label: {
                    AudiobookTile(item: item, notMatched: notMatched, selected: selected, hint: "Toggles the selection")
                }
                .accessibilityAddTraits(selected ? .isSelected : [])
            } else {
                NavigationLink(value: PlayerRoute(id: item.id)) {
                    AudiobookTile(item: item, notMatched: notMatched)
                }
            }
        }
        .buttonStyle(.plain)
        .contextMenu {
            if !selection.active {
                Button("Select", systemImage: "checkmark.circle") { selection.longPress(item.id) }
                Divider()
                AudiobookTileMenu(item: item, match: matchAction(item))
            }
        }
        .accessibilityAction(named: selection.active ? "Toggle selection" : "Select") { selection.longPress(item.id) }
    }

    /// Owner only: "Match to a book" in the menu of an audiobook without a book.
    fileprivate func matchAction(_ item: AudiobookSummary) -> (() -> Void)? {
        guard app.isOwner, AudiobookMatching.canMatch(item) else { return nil }
        return { matching = item }
    }
}

/// A long press on an audiobook: download it (or remove the download), open
/// its book (the owner: match one without a book to a book), or mark it unread / finished.
private struct AudiobookTileMenu: View {
    @Environment(AppModel.self) private var app
    let item: AudiobookSummary
    /// Owner only, for an audiobook without a book: opens "Match to a book".
    var match: (() -> Void)?

    var body: some View {
        let downloads = app.listening.downloads
        switch downloads.state(item.id) {
        case .done:
            Button("Remove download", systemImage: "trash", role: .destructive) { downloads.remove(item.id) }
        case .waiting, .running:
            Button("Cancel download", systemImage: "xmark") { downloads.cancel(item.id) }
        case .failed:
            // What it got is kept, to go on from.
            Button("Try the download again", systemImage: "arrow.down.circle") { downloads.start(item.id, title: item.title) }
            Button("Cancel download", systemImage: "xmark") { downloads.cancel(item.id) }
        case .none:
            Button("Download for offline", systemImage: "arrow.down.circle") { downloads.start(item.id, title: item.title) }
        }
        if let novelId = item.novelId {
            NavigationLink(value: NovelRoute(id: novelId, summary: nil)) {
                Label("Open the book", systemImage: "book")
            }
        }
        if let match {
            Button(AudiobookMatching.screenTitle, systemImage: "link", action: match)
        }
        Divider()
        AudiobookMarkButtons(audiobookId: item.id, progress: item.progress)
    }
}

/// A cover with the title, the length or time left, and progress along its bottom.
struct AudiobookTile: View {
    let item: AudiobookSummary
    /// Owner only: the audiobook waits for its book ("Not matched" badge).
    var notMatched = false
    /// In a multi-select: the selected mark.
    var selected = false
    var hint = "Listen"

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            CoverView(url: item.coverUrl, title: item.title, targetWidth: 130)
                .overlay(alignment: .bottom) {
                    if item.started, item.progress?.finished != true {
                        ProgressLine(fraction: item.fraction, tint: .white, track: .black.opacity(0.35))
                            .padding(6)
                    }
                }
                .overlay { SelectedMark(selected: selected) }
            Text(item.title)
                .font(.ui(.subheadline, .medium))
                .lineLimit(2)
                .multilineTextAlignment(.leading)
            if let language = item.foreignLanguage {
                LanguageBadge(name: language)
            }
            if notMatched {
                TextBadge(text: AudiobookMatching.notMatchedBadge)
            }
            if let series = item.seriesLabel {
                Text(series)
                    .font(.ui(.caption2))
                    .foregroundStyle(.secondary)
                    .lineLimit(1)
            }
            Text(Self.caption(item))
                .font(.ui(.caption2, .medium))
                .foregroundStyle(item.progress?.finished == true ? Color.brandAccent : .secondary)
                .lineLimit(1)
        }
        .contentShape(Rectangle())
        .accessibilityElement(children: .combine)
        .accessibilityValue(selected ? "Selected" : "")
        .accessibilityHint(hint)
    }

    /// "FINISHED", "3 h 12 min left" or the book's length.
    static func caption(_ item: AudiobookSummary) -> String {
        if item.progress?.finished == true { return "FINISHED" }
        if item.started, item.durationMs > 0, let progress = item.progress {
            return "\(ListeningSync.length(item.durationMs - progress.positionMs)) left"
        }
        if item.durationMs > 0 { return ListeningSync.length(item.durationMs) }
        return "AUDIOBOOK"
    }
}
