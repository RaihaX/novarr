import Observation
import SwiftUI

/// The book's chapter list as a reader knows it (the text and the manga
/// reader each keep one): the cached list at once, refreshed quietly the
/// first time the sheet opens, with the chapters finished in this reader
/// shown read. Android's chapter list state in `BaseReaderViewModel`.
@MainActor
@Observable
final class ReaderChapterList {
    let novelId: Int
    /// Every chapter in reading order, as the sheet shows them; nil until a
    /// list is loaded (cached or fetched).
    private(set) var chapters: [ChapterListItem]?
    /// Why the list couldn't be fetched, shown only when there is none to show.
    private(set) var failure: String?
    /// Chapters saved on this device (the row's "Available offline").
    private(set) var offlineIDs: Set<Int> = []
    /// The book's title, from the saved library listing or detail (the
    /// manga reader's chapters don't carry it).
    private(set) var bookTitle: String?
    /// A chapter opened in this reader had a previous or next chapter.
    private(set) var hasNeighbours = false

    /// The server's (or cache's) list, before read marks made here.
    @ObservationIgnored private var listed: [ChapterListItem]?
    /// Chapters marked read in this reader: shown read whatever the list says.
    @ObservationIgnored private var readHere: Set<Int> = []
    @ObservationIgnored private var cacheRead = false
    /// Fetched once per reader; a failure leaves it false so the next opening tries again.
    @ObservationIgnored private var refreshed = false
    @ObservationIgnored private var refreshing = false

    init(novelId: Int) {
        self.novelId = novelId
    }

    /// Whether the reader offers the Chapters button (`ChapterList.offered`).
    var offered: Bool { ChapterList.offered(hasNeighbours: hasNeighbours, listSize: chapters?.count) }

    /// A chapter was opened: its links say whether the book has others.
    func opened(prev: ChapterRef?, next: ChapterRef?) {
        if prev != nil || next != nil { hasNeighbours = true }
    }

    /// The saved list and title, read once (what "Chapter 12 of 323" counts).
    func loadCached(app: AppModel) async {
        guard !cacheRead else { return }
        cacheRead = true
        let id = novelId
        if listed == nil, let cached = await app.cached([ChapterListItem].self, .chapters(id)), listed == nil {
            show(cached)
        }
        if bookTitle == nil {
            if let listed = await app.cached([NovelSummary].self, .novels)?.first(where: { $0.id == id }) {
                bookTitle = listed.name
            } else if let detail = await app.cached(NovelDetail.self, .novel(id)) {
                bookTitle = detail.summary.name
            }
        }
    }

    /// The sheet opened: fetch the list from the server once per reader
    /// (saved for the book page and offline, as the book page does), and
    /// re-read which chapters are on this device. A failure keeps what is
    /// shown; with nothing to show it says why (and Retry calls this again).
    func refresh(app: AppModel) async {
        await loadCached(app: app)
        offlineIDs = await app.store?.cachedChapterIDs(novelId: novelId) ?? []
        guard !refreshed, !refreshing else { return }
        refreshing = true
        failure = nil
        let id = novelId
        let result = await app.load(.chapters(id)) { try await $0.chapters(novelId: id) }
        refreshing = false
        guard !result.wasCancelled else { return }
        if let value = result.value { show(value) }
        if result.error == nil {
            refreshed = true
        } else if listed == nil {
            failure = result.error?.localizedDescription ?? "Couldn't load the chapters."
        }
    }

    /// The open chapter was marked read here.
    func markedRead(_ chapterId: Int) {
        guard readHere.insert(chapterId).inserted, let listed else { return }
        chapters = ChapterList.withReadHere(listed, readHere: readHere)
    }

    private func show(_ list: [ChapterListItem]) {
        listed = list
        chapters = ChapterList.withReadHere(list, readHere: readHere)
    }
}

/// The reader's chapter list: the book's title, a search field, then every
/// chapter in reading order, opened scrolled so the chapter being read sits
/// in the middle. Choosing a chapter closes the sheet and opens it as
/// Next/Previous chapter do (without marking the one being left read);
/// choosing the open one just closes it. Presented like the reading settings.
struct ChapterListSheet: View {
    @Environment(\.dismiss) private var dismiss
    let source: ReaderChapterList
    let title: String
    /// The chapter being read.
    let current: Int
    /// Loads the list when the sheet opens, and again on Retry (the reader's
    /// own refresh: the text reader also updates "Chapter 12 of 323").
    let refresh: () async -> Void
    let onChoose: (Int) -> Void
    /// Issues for a comic.
    var unit: ChapterUnit = .chapter

    @State private var query = ""
    /// The list was scrolled to the current chapter (once: a quiet refresh mustn't move it).
    @State private var centred = false

    var body: some View {
        NavigationStack {
            content
                .navigationTitle(title.isEmpty ? unit.titlePlural : title)
                .navigationBarTitleDisplayMode(.inline)
                .toolbar {
                    ToolbarItem(placement: .confirmationAction) { Button("Done") { dismiss() } }
                }
        }
        .presentationDetents([.medium, .large])
        .task { await refresh() }
    }

    @ViewBuilder
    private var content: some View {
        if let chapters = source.chapters {
            if chapters.isEmpty {
                ContentUnavailableView("No \(unit.plural) yet", systemImage: "list.bullet")
            } else {
                rows(chapters)
            }
        } else if let failure = source.failure {
            VStack {
                HStack(spacing: 12) {
                    Text(failure)
                        .font(.ui(.callout))
                        .foregroundStyle(.secondary)
                        .lineLimit(1)
                    Spacer(minLength: 0)
                    Button("Retry") { Task { await refresh() } }
                        .font(.ui(.callout, .semibold))
                        .frame(minHeight: 44)
                }
                .padding(.horizontal, 20)
                .padding(.top, 8)
                Spacer()
            }
        } else {
            ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
        }
    }

    private func rows(_ chapters: [ChapterListItem]) -> some View {
        let visible = ChapterList.matching(chapters, query: query)
        let centreIndex = ChapterList.centreIndex(current: current, in: chapters)
        return ScrollViewReader { proxy in
            List {
                if visible.isEmpty {
                    Text("No \(unit.plural) match “\(query.trimmingCharacters(in: .whitespacesAndNewlines))”.")
                        .foregroundStyle(.secondary)
                        .listRowBackground(Color.clear)
                }
                ForEach(visible) { chapter in
                    let isCurrent = chapter.id == current
                    Button {
                        choose(chapter.id)
                    } label: {
                        ChapterRow(chapter: chapter, isOffline: source.offlineIDs.contains(chapter.id), isCurrent: isCurrent,
                                   unit: unit)
                            .frame(minHeight: 44)
                            .contentShape(Rectangle())
                    }
                    .listRowBackground(isCurrent ? Color.brandAccent.opacity(0.12) : Color.clear)
                }
            }
            .listStyle(.plain)
            .scrollDismissesKeyboard(.immediately)
            // Not focused on opening: the field waits for a tap (no keyboard over the list).
            .searchable(text: $query, placement: .navigationBarDrawer(displayMode: .always), prompt: "Search \(unit.plural)")
            // Centres on the chapter being read once it is in the list; never again after that.
            .task(id: centreIndex) {
                guard !centred, centreIndex != nil, query.isEmpty else { return }
                // Lets the list lay out its rows before scrolling among them.
                try? await Task.sleep(for: .milliseconds(30))
                proxy.scrollTo(current, anchor: .center)
                centred = true
            }
            .onChange(of: query) { _, value in
                let trimmed = value.trimmingCharacters(in: .whitespacesAndNewlines)
                if trimmed.isEmpty {
                    // Cleared: back to the whole list, centred on the chapter being read.
                    guard centreIndex != nil else { return }
                    Task {
                        try? await Task.sleep(for: .milliseconds(30))
                        proxy.scrollTo(current, anchor: .center)
                    }
                } else if let first = ChapterList.matching(chapters, query: trimmed).first {
                    // Results read from the top.
                    proxy.scrollTo(first.id, anchor: .top)
                }
            }
        }
    }

    private func choose(_ id: Int) {
        dismiss()
        if id != current { onChoose(id) }
    }
}
