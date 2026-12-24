import SwiftUI

struct NovelView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.horizontalSizeClass) private var sizeClass
    @State private var model: NovelModel
    @State private var synopsisExpanded = false
    @State private var confirmRemove = false
    @State private var bulkConfirmation: BulkReadRequest?
    @Environment(ScreenStack.self) private var stack: ScreenStack?
    /// "Continue reading" where there is no section's stack to push it on
    /// (the full player's own): pushed through `navigationDestination(item:)`.
    @State private var openReader: ReaderRoute?
    /// A book's author, likewise.
    @State private var openAuthor: AuthorRoute?
    @Environment(\.openURL) private var openURL
    @Environment(\.scenePhase) private var scenePhase
    @State private var epub = EpubDownloadModel()
    @State private var rowsOnScreen = NovelRowsOnScreen()
    @State private var searchPresented = false

    init(route: NovelRoute) {
        _model = State(initialValue: NovelModel(route: route))
    }

    var body: some View {
        @Bindable var model = model
        ScrollViewReader { proxy in
            List {
                if offersText { searchInTextToggle }
                if inText {
                    ChapterSearchResults(model: model.textSearch, typed: model.chapterSearch, showsSeries: false)
                        .listRowBackground(Color.appBackground)
                } else if let summary = model.summary {
                    Section {
                        NovelHeader(summary: summary, detail: model.detail, synopsisExpanded: $synopsisExpanded) { route in
                            if let stack { stack.path.append(route) } else { openAuthor = route }
                        }
                            .onScreen { rowsOnScreen.header(.title, shown: $0) }
                            .listRowSeparator(.hidden)
                        progressBlock(summary)
                            .listRowSeparator(.hidden)
                        primaryButton(summary)
                            .onScreen { rowsOnScreen.header(.primary, shown: $0) }
                            .listRowSeparator(.hidden)
                        // 2.0: each area's controls (categories, audiobook, book).
                        NovelCategoryActions(summary: summary)
                            .listRowSeparator(.hidden)
                        NovelAudiobookActions(summary: summary)
                            .listRowSeparator(.hidden)
                        NovelBookActions(summary: summary, detail: model.detail)
                            .listRowSeparator(.hidden)
                        // A book is complete on arrival: nothing to check for.
                        if !summary.isBook {
                            CheckForChaptersControl(novelId: model.novelId, unit: model.unit)
                                .listRowSeparator(.hidden)
                        }
                        downloadBlock
                            .onScreen { rowsOnScreen.header(.downloads, shown: $0) }
                            .listRowSeparator(.hidden)
                        if let unavailable = model.detail?.sourceUnavailable, unavailable.count > 0 {
                            Label(unavailable.message.isEmpty
                                  ? "\(model.unit.count(unavailable.count)) can't be fetched from the source."
                                  : unavailable.message,
                                  systemImage: "exclamationmark.triangle")
                                .font(.ui(.footnote))
                                .foregroundStyle(.orange)
                                .listRowSeparator(.hidden)
                        }
                    }
                    .listRowBackground(Color.clear)
                } else if case .failed(let message) = model.phase {
                    LoadFailedView(title: "Couldn't open this novel", message: message) { await model.load(app: app) }
                        .listRowSeparator(.hidden)
                } else {
                    ProgressView().frame(maxWidth: .infinity).padding(.vertical, 60)
                        .listRowSeparator(.hidden)
                }

                if !inText {
                    highlightsSection
                    chaptersSection(proxy: proxy)
                }
            }
            .listStyle(.plain)
            .brandBackground()
            // On iPad a readable column, not rows stretched across the screen.
            .frame(maxWidth: sizeClass == .regular ? 860 : .infinity)
            .frame(maxWidth: .infinity)
            .searchable(text: $model.chapterSearch, isPresented: $searchPresented, placement: .navigationBarDrawer(displayMode: .automatic),
                        prompt: inText ? ChapterSearch.inTheText : "Search \(model.unit.plural)")
            .onSubmit(of: .search) { if inText { model.textSearch.submit(model.chapterSearch, app: app) } }
            .toolbar { toolbarContent(proxy: proxy) }
            .overlay(alignment: .bottom) {
                JumpToPlaceButton(target: jumpTarget, rows: rowsOnScreen) { id in
                    withAnimation { proxy.scrollTo(RowID.chapter(id), anchor: .center) }
                }
                // Above the "Offline" note when that is shown.
                .padding(.bottom, model.isShowingCache ? 52 : 16)
            }
            #if DEBUG
            // Debug builds only: `-debugScrollToLast YES` scrolls to the end of the list.
            .task(id: model.visibleChapters.last?.id) {
                guard UserDefaults.standard.bool(forKey: "debugScrollToLast"), let last = model.visibleChapters.last else { return }
                try? await Task.sleep(for: .seconds(1))
                proxy.scrollTo("c\(last.id)", anchor: .bottom)
            }
            #endif
        }
        .navigationTitle(model.summary?.name ?? "")
        .navigationBarTitleDisplayMode(.inline)
        .navigationDestination(item: $openReader) { route in ReaderDestination(route: route) }
        .navigationDestination(item: $openAuthor) { route in AuthorView(route: route) }
        .refreshable { await model.load(app: app) }
        .sheet(isPresented: Binding(get: { epub.phase != nil }, set: { if !$0 { epub.stop() } })) {
            if let phase = epub.phase { EpubDownloadSheet(phase: phase, model: epub) }
        }
        .toast($epub.notice)
        .onChange(of: scenePhase) { _, now in epub.isActive = now == .active }
        .onDisappear { epub.stop() }
        .task {
            await model.load(app: app)
            #if DEBUG
            // Debug builds only: starts a check on open, for simulator screenshots.
            if UserDefaults.standard.bool(forKey: "debugStartCheck") { app.startCheck(novelId: model.novelId) }
            // Debug builds only: `-debugDownloadAll YES` downloads every chapter on open.
            if UserDefaults.standard.bool(forKey: "debugDownloadAll") { await model.download(.all, app: app) }
            #endif
        }
        .task(id: app.downloads.revision) { await model.refreshCachedIDs(app: app) }
        // A check listed or downloaded chapters: show them.
        .onChange(of: app.checks.revision(for: model.novelId)) {
            Task { await model.load(app: app) }
        }
        .reloadsSavedCopy(model.retry, showingSaved: model.isShowingCache && model.phase == .loaded) { await model.load(app: app) }
        .overlay(alignment: .bottom) {
            if model.isShowingCache && model.phase == .loaded {
                OfflinePill().padding(.bottom, 12)
            }
        }
        .confirmationDialog("Remove offline \(model.unit.plural)?", isPresented: $confirmRemove, titleVisibility: .visible) {
            Button("Remove Downloaded \(model.unit.titlePlural)", role: .destructive) { Task { await model.removeDownloads(app: app) } }
        } message: {
            Text("\(model.unit.titlePlural) stay on your server; only this device's copies are removed.")
        }
        .confirmationDialog(bulkTitle, isPresented: Binding(
            get: { bulkConfirmation != nil }, set: { if !$0 { bulkConfirmation = nil } }
        ), titleVisibility: .visible) {
            if let request = bulkConfirmation {
                Button(request.read ? "Mark Read" : "Mark Unread") {
                    Task { await model.bulk(request, app: app) }
                }
            }
        }
    }

    /// List row ids: highlight and chapter ids are both plain Ints.
    private enum RowID: Hashable {
        case highlight(Int)
        case chapter(Int)
    }

    private var bulkTitle: String {
        guard let request = bulkConfirmation else { return "" }
        return "Mark every \(model.unit.noun) as \(request.read ? "read" : "unread")?"
    }

    /// The chapter "Jump to where I am" goes to, when the list has it.
    private var jumpTarget: Int? {
        ChapterJump.target(model.continueAction, searching: inText || !model.chapterSearch.isEmpty)
            .flatMap { id in model.chapters.contains { $0.id == id } ? id : nil }
    }

    /// The search's other scope, the series' text: while searching, on servers
    /// that offer it, for a series that has text.
    private var offersText: Bool {
        app.serverMeta?.search == true && model.summary != nil && !model.isPaged
            && (searchPresented || !model.chapterSearch.isEmpty)
    }

    private var inText: Bool { offersText && model.searchesText }

    // MARK: Sections

    /// First in the list, where a search starts; the results take the page's place under it.
    private var searchInTextToggle: some View {
        Toggle(ChapterSearch.inTheText, systemImage: model.searchesText ? "checkmark" : "text.magnifyingglass", isOn: Bindable(model).searchesText)
            .toggleStyle(.button)
            .buttonStyle(.bordered)
            .buttonBorderShape(.capsule)
            .font(.ui(.subheadline, .medium))
            .tint(.brandAccent)
            .frame(minHeight: 44)
            .listRowSeparator(.hidden)
            .listRowBackground(Color.clear)
    }

    @ViewBuilder
    private func progressBlock(_ summary: NovelSummary) -> some View {
        VStack(alignment: .leading, spacing: 10) {
            VStack(alignment: .leading, spacing: 4) {
                HStack {
                    Text("Read").font(.ui(.footnote, .semibold))
                    Spacer()
                    Text("\(summary.chaptersRead.formatted()) / \(summary.chaptersTotal.formatted()) · \(summary.readPercent)%")
                        .font(.ui(.footnote).monospacedDigit())
                        .foregroundStyle(.secondary)
                }
                ProgressLine(fraction: summary.readFraction)
            }
            VStack(alignment: .leading, spacing: 4) {
                HStack {
                    Text("On server").font(.ui(.footnote, .semibold))
                    Spacer()
                    Text("\(summary.chaptersDownloaded.formatted()) / \(summary.chaptersTotal.formatted()) · \(summary.downloadPercent)%")
                        .font(.ui(.footnote).monospacedDigit())
                        .foregroundStyle(.secondary)
                }
                ProgressLine(fraction: Double(summary.downloadPercent) / 100, tint: .secondary)
            }
        }
        .accessibilityElement(children: .combine)
    }

    @ViewBuilder
    private func primaryButton(_ summary: NovelSummary) -> some View {
        if let action = model.continueAction {
            // A real button (not an invisible link) so VoiceOver can activate
            // it; the destination is pushed on this stack.
            Button {
                let route = model.readerRoute(chapterId: action.chapterId, offerLatest: !action.again)
                if let stack { stack.path.append(route) } else { openReader = route }
            } label: {
                // A long chapter title ends in an ellipsis rather than a second line.
                Text(action.label)
                    .font(.ui(.headline))
                    .lineLimit(1)
                    .padding(.horizontal, 12)
                    .frame(maxWidth: .infinity)
                    .padding(.vertical, 12)
                    .foregroundStyle(Color.onAccent)
                    .background(Color.brandAccent, in: RoundedRectangle(cornerRadius: 12, style: .continuous))
            }
            .buttonStyle(.plain)
            .accessibilityHint("Opens the reader")
        } else {
            Text(summary.finished ? "You've read everything here." : "No \(model.unit.plural) downloaded on the server yet.")
                .font(.ui(.callout))
                .foregroundStyle(.secondary)
                .frame(maxWidth: .infinity)
                .padding(.vertical, 8)
        }
    }

    @ViewBuilder
    private var downloadBlock: some View {
        let offline = model.cachedIDs.count
        if let job = app.downloads.jobs[model.novelId] {
            VStack(alignment: .leading, spacing: 6) {
                HStack {
                    Text(job.waitingForWifi ? DownloadManager.waitingForWifi
                         : "Saving for offline… \(job.done + job.failed) of \(job.total)")
                        .font(.ui(.footnote))
                    Spacer()
                    Button("Cancel") { app.downloads.cancel(novelId: model.novelId) }
                        .font(.ui(.footnote, .semibold))
                        .buttonStyle(.borderless)
                }
                ProgressView(value: job.fraction)
            }
        } else {
            HStack {
                Label(offline == 0 ? "Not available offline" : "\(model.unit.count(offline)) on this device",
                      systemImage: offline == 0 ? "icloud" : "arrow.down.circle.fill")
                    .font(.ui(.footnote))
                    .foregroundStyle(.secondary)
                Spacer()
                Menu {
                    downloadMenuItems
                } label: {
                    Label("Download", systemImage: "arrow.down.circle")
                        .font(.ui(.footnote, .semibold))
                }
                .disabled(model.chapters.isEmpty || !app.isReachable)
            }
            if let message = app.downloads.lastMessage[model.novelId] {
                Text(message).font(.ui(.caption)).foregroundStyle(.secondary)
            }
        }
    }

    @ViewBuilder
    private var downloadMenuItems: some View {
        Button("Download All \(model.unit.titlePlural)", systemImage: "arrow.down.circle") {
            Task { await model.download(.all, app: app) }
        }
        Button("Download Unread \(model.unit.titlePlural)", systemImage: "arrow.down.circle.dotted") {
            Task { await model.download(.unread, app: app) }
        }
        if !model.cachedIDs.isEmpty {
            Button("Remove Downloaded \(model.unit.titlePlural)", systemImage: "trash", role: .destructive) { confirmRemove = true }
        }
    }

    @ViewBuilder
    private var highlightsSection: some View {
        if !model.highlights.isEmpty && model.chapterSearch.isEmpty {
            Section {
                ForEach(model.highlights) { highlight in
                    NavigationLink(value: ReaderRoute(novelId: model.novelId, chapterId: highlight.chapterId,
                                                     highlight: highlight)) {
                        HighlightRow(highlight: highlight, showsNovel: false)
                    }
                    // Highlights and chapters share this List: their ids must not collide.
                    .id(RowID.highlight(highlight.id))
                    .listRowBackground(Color.appBackground)
                }
                if model.hasMoreHighlights {
                    NavigationLink(value: HighlightsRoute(novelId: model.novelId, novelName: model.summary?.name)) {
                        Text("All highlights")
                            .font(.ui(.callout, .semibold))
                            .foregroundStyle(Color.brandAccent)
                    }
                }
            } header: {
                Text("Highlights")
                    .font(.ui(.subheadline, .semibold))
                    .textCase(nil)
            }
        }
    }

    @ViewBuilder
    private func chaptersSection(proxy: ScrollViewProxy) -> some View {
        let visible = model.visibleChapters
        Section {
            if model.chapters.isEmpty && model.phase == .loaded {
                Text("No \(model.unit.plural) yet.").foregroundStyle(.secondary)
            } else if visible.isEmpty && !model.chapterSearch.isEmpty {
                Text("No \(model.unit.plural) match “\(model.chapterSearch)”.").foregroundStyle(.secondary)
            }
            // A comic's skipped issues sit in their place in the list (not while searching).
            ForEach(model.chapterSearch.isEmpty ? IssueList.rows(visible, missing: model.detail?.missingIssues ?? []) : visible.map(IssueList.Row.chapter)) { row in
                switch row {
                case .missing(let run):
                    Text(IssueList.text(run))
                        .font(.ui(.footnote))
                        .foregroundStyle(.secondary)
                        .padding(.leading, 17)
                        .listRowBackground(Color.appBackground)
                case .chapter(let chapter):
                    chapterRow(chapter)
                }
            }
        } header: {
            HStack {
                Text(model.unit.titlePlural)
                Spacer()
                if !model.chapters.isEmpty {
                    Text("\(model.readCount.formatted()) of \(model.chapters.count.formatted()) read")
                        .font(.ui(.footnote).monospacedDigit())
                }
            }
            .font(.ui(.subheadline, .semibold))
            .textCase(nil)
        }
    }

    private func chapterRow(_ chapter: ChapterListItem) -> some View {
        NavigationLink(value: model.readerRoute(chapterId: chapter.id)) {
            ChapterRow(chapter: chapter, isOffline: model.cachedIDs.contains(chapter.id), unit: model.unit)
        }
        .id(RowID.chapter(chapter.id))
        .onScreen { rowsOnScreen.chapter(chapter.id, shown: $0) }
        .listRowBackground(Color.appBackground)
        .swipeActions(edge: .leading) {
            Button {
                Task { await model.setRead(chapter, read: !chapter.read, app: app) }
            } label: {
                Label(chapter.read ? "Unread" : "Read", systemImage: chapter.read ? "circle" : "checkmark.circle")
            }
            .tint(chapter.read ? .gray : .brandAccent)
        }
        .contextMenu { chapterMenu(chapter) }
    }

    @ViewBuilder
    private func chapterMenu(_ chapter: ChapterListItem) -> some View {
        Button(chapter.read ? "Mark as Unread" : "Mark as Read",
               systemImage: chapter.read ? "circle" : "checkmark.circle") {
            Task { await model.setRead(chapter, read: !chapter.read, app: app) }
        }
        Button("Mark Read Up to Here", systemImage: "text.badge.checkmark") {
            Task { await model.bulk(.upTo(chapter.id, novelId: model.novelId, read: true), app: app) }
        }
        Button("Mark Unread From Here", systemImage: "text.badge.xmark") {
            Task { await model.bulk(.from(chapter.id, novelId: model.novelId, read: false), app: app) }
        }
    }

    @ToolbarContentBuilder
    private func toolbarContent(proxy: ScrollViewProxy) -> some ToolbarContent {
        ToolbarItem(placement: .topBarTrailing) {
            Menu {
                if let unread = model.firstUnread {
                    Button("Jump to First Unread", systemImage: "arrow.down.to.line") {
                        model.chapterSearch = ""
                        model.searchesText = false
                        withAnimation { proxy.scrollTo(RowID.chapter(unread.id), anchor: .center) }
                    }
                }
                if !model.isBook {
                    Button("Check for New \(model.unit.titlePlural)", systemImage: "arrow.clockwise") {
                        app.startCheck(novelId: model.novelId)
                    }
                    .disabled(app.checks.isRunning(model.novelId))
                }
                if let source = model.detail?.sourceUrl {
                    Button("Open Source Page", systemImage: "safari") { openURL(source) }
                }
                Divider()
                Button("Mark All Read", systemImage: "checkmark.circle") {
                    bulkConfirmation = .all(novelId: model.novelId, read: true)
                }
                Button("Mark All Unread", systemImage: "circle") {
                    bulkConfirmation = .all(novelId: model.novelId, read: false)
                }
                Divider()
                downloadMenuItems
                    .disabled(model.chapters.isEmpty || !app.isReachable)
                // Chapter text or a book's own file: not manga or comics.
                if let summary = model.summary, !summary.isPaged {
                    Button(EpubDownload.label, systemImage: "square.and.arrow.down") {
                        epub.start(novelId: summary.id, isBook: summary.isBook, app: app)
                    }
                    .disabled(!app.isReachable)
                }
            } label: {
                Label("More", systemImage: "ellipsis.circle")
            }
        }
    }
}

private struct NovelHeader: View {
    let summary: NovelSummary
    let detail: NovelDetail?
    @Binding var synopsisExpanded: Bool
    /// Opens a book's author's page (the other media have none).
    let onAuthor: (AuthorRoute) -> Void
    @Environment(\.horizontalSizeClass) private var sizeClass
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize

    var body: some View {
        VStack(alignment: .leading, spacing: 14) {
            // At accessibility text sizes the title gets the full width under the cover.
            let layout = dynamicTypeSize.isAccessibilitySize
                ? AnyLayout(VStackLayout(alignment: .leading, spacing: 14))
                : AnyLayout(HStackLayout(alignment: .top, spacing: 16))
            layout {
                CoverView(url: summary.coverLargeUrl ?? summary.coverUrl, title: summary.name,
                          cornerRadius: 8, targetWidth: coverWidth)
                    .frame(width: coverWidth)
                    .shadow(color: .black.opacity(0.2), radius: 10, y: 5)
                VStack(alignment: .leading, spacing: 8) {
                    // A very long title clamps (tap for all of it), keeping Continue reading on the first screen.
                    ClampedTitle(title: summary.name, lines: 3,
                                 font: .literata(sizeClass == .regular ? .largeTitle : .title2, .semibold))
                    if let author = summary.author, summary.isBook {
                        AuthorLine(author: author, open: onAuthor)
                    } else if let author = summary.author {
                        Text(author).font(.ui(.headline)).foregroundStyle(.secondary)
                    }
                    HStack(spacing: 6) {
                        StateBadge(state: summary.state)
                        // Manga, comics and books say what they are; web novels are the default.
                        if summary.isPaged || summary.isBook {
                            Text(Medium.label(summary.medium).uppercased())
                                .font(.ui(.caption2, .semibold))
                                .tracking(0.6)
                                .foregroundStyle(.secondary)
                        }
                        // Books carry no origin (no source or translation info).
                        if let origin = summary.origin, !summary.isBook {
                            Text(origin).font(.ui(.caption)).foregroundStyle(.secondary).lineLimit(1)
                        }
                    }
                    if let names = detail?.altNames, !names.isEmpty {
                        Text(names.joined(separator: " · "))
                            .font(.ui(.caption))
                            .foregroundStyle(.tertiary)
                            .lineLimit(2)
                    }
                    CatalogueLinksLine(detail?.catalogueLinks ?? [])
                }
            }
            if !summary.tags.isEmpty {
                ScrollView(.horizontal, showsIndicators: false) {
                    HStack(spacing: 6) {
                        ForEach(summary.tags) { tag in
                            Text(tag.name)
                                .font(.ui(.caption))
                                .padding(.horizontal, 9)
                                .padding(.vertical, 4)
                                .background(Color(.secondarySystemFill), in: Capsule())
                        }
                    }
                }
                .scrollClipDisabled()
            }
            if let synopsis = detail?.description {
                VStack(alignment: .leading, spacing: 4) {
                    Text(synopsis)
                        .font(.literata(.callout))
                        .lineLimit(synopsisExpanded ? nil : 4)
                        .fixedSize(horizontal: false, vertical: true)
                    Button(synopsisExpanded ? "Less" : "More") {
                        withAnimation(.easeInOut(duration: 0.2)) { synopsisExpanded.toggle() }
                    }
                    .font(.ui(.footnote, .semibold))
                    .buttonStyle(.borderless)
                }
            }
        }
        .padding(.top, 8)
    }

    private var coverWidth: CGFloat { sizeClass == .regular ? 180 : 120 }
}

/// One chapter: the unread dot, its title, a second line (a note, "Not
/// downloaded yet", its length), the part-read percentage and whether it is
/// on this device. The reader's chapter list marks the chapter being read
/// (`isCurrent`: emphasised, "Reading now", selected for VoiceOver).
struct ChapterRow: View {
    let chapter: ChapterListItem
    let isOffline: Bool
    var isCurrent = false
    /// A comic's default labels read "Issue N".
    var unit: ChapterUnit = .chapter

    var body: some View {
        HStack(spacing: 10) {
            Circle()
                .fill(chapter.read || !chapter.downloaded ? Color.clear : Color.brandAccent)
                .frame(width: 7, height: 7)
            VStack(alignment: .leading, spacing: 2) {
                Text(unit.label(chapter.label, number: chapter.chapter))
                    .font(isCurrent ? .ui(.body, .semibold) : .ui(.body))
                    .foregroundStyle(chapter.read && !isCurrent ? Color.secondary : Color.primary)
                    .lineLimit(2)
                if let subtitle {
                    Text(subtitle)
                        .font(.ui(.caption))
                        .foregroundStyle(.secondary)
                        .lineLimit(1)
                }
            }
            Spacer(minLength: 4)
            if let progress = chapter.readProgress, progress > 0, progress < 100, !chapter.read {
                Text("\(progress)%")
                    .font(.ui(.caption).monospacedDigit())
                    .foregroundStyle(.secondary)
            }
            if isOffline {
                Image(systemName: "arrow.down.circle.fill")
                    .font(.ui(.caption))
                    .foregroundStyle(.secondary)
                    .accessibilityLabel("Available offline")
            }
        }
        .accessibilityElement(children: .combine)
        .accessibilityValue(chapter.read ? "Read" : "Unread")
        .accessibilityAddTraits(isCurrent ? .isSelected : [])
    }

    private var subtitle: String? {
        var parts: [String] = []
        if isCurrent { parts.append("Reading now") }
        if chapter.note { parts.append("Note") }
        if !chapter.downloaded { parts.append(chapter.reason ?? "Not downloaded yet") }
        if let words = chapter.wordCount, words > 0 { parts.append("\(words.formatted()) words") }
        return parts.isEmpty ? nil : parts.joined(separator: " · ")
    }
}
