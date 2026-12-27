import SwiftUI

/// A comic collection (Library › Comics, a shared tile): its comics in
/// collection order, as the Library's own cells, each opening its series,
/// with the same multi-select. Every comic of the collection in the library,
/// whichever category the Library is on. Made from what the Library has
/// loaded, so it opens offline and follows a reload; it asks the server
/// nothing of its own (the server's series pages are for books).
struct ComicCollectionView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.horizontalSizeClass) private var sizeClass
    /// Its own: the Library underneath shows the toasts and sheets of its selection.
    @State private var selection = SeriesSelection()

    let route: ComicCollectionRoute

    private var library: LibraryModel { route.library }
    private var listsOffered: Bool { app.serverMeta?.lists == true }

    /// The Library's grid.
    private var columns: [GridItem] {
        [GridItem(.adaptive(minimum: sizeClass == .regular ? 150 : 104, maximum: 200),
                  spacing: sizeClass == .regular ? 22 : 14, alignment: .top)]
    }

    var body: some View {
        let shown = BookSeriesGrouping.collection(route.name, in: library.novels)
        ScrollView {
            VStack(spacing: 14) {
                if SavedCopy.showsOfflinePill(showingSaved: library.isShowingCache, fetchFailed: library.retry.fetchFailed,
                                              reachable: app.isReachable) {
                    OfflinePill()
                }
                if shown.isEmpty {
                    ContentUnavailableView("This collection is empty", systemImage: "square.stack",
                                           description: Text("Its series may have been moved on your Novarr server."))
                        .padding(.top, 40)
                } else {
                    LazyVGrid(columns: columns, alignment: .leading, spacing: 20) {
                        ForEach(shown) { novel in
                            SelectableSeriesCell(novel: novel, selection: selection, categorise: listsOffered,
                                                 title: BookSeriesGrouping.collectionTitle(novel.name, in: route.name)) { ids, read in
                                library.markRead(read, ids: ids, on: selection)
                            }
                        }
                    }
                }
            }
            .padding(.horizontal, sizeClass == .regular ? 24 : 16)
            .padding(.vertical, 12)
            .frame(maxWidth: 1400)
            .frame(maxWidth: .infinity)
        }
        .brandBackground()
        .navigationTitle(route.name)
        .navigationBarTitleDisplayMode(.inline)
        .seriesSelection(selection, shown: shown, categorise: listsOffered) { read in
            library.markRead(read, on: selection)
        }
        .refreshable { await library.load(app: app) }
        .task {
            selection.attach(app)
            await library.refreshIfReadSince(app: app)
        }
        .onChange(of: app.readStateRevision) { Task { await library.refreshIfReadSince(app: app) } }
        .reloadsSavedCopy(library.retry, showingSaved: library.isShowingCache) { await library.load(app: app) }
    }
}
