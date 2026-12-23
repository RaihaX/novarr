import SwiftUI

/// The rows of a search inside chapters (`ChapterSearch.display`), or the
/// line that stands in for them. Goes in a List or a LazyVStack (the next
/// page is asked for as a row near the end appears). `showsSeries`: each row
/// names its series (off inside one).
struct ChapterSearchResults: View {
    @Environment(AppModel.self) private var app
    let model: ChapterSearchModel
    let typed: String
    var showsSeries = true

    var body: some View {
        switch ChapterSearch.display(model.state, typed: typed, offline: !app.isReachable) {
        case .note(let text, let retry):
            note(text, retry: retry)
        case .results(let hits, let loadingMore, let error):
            let page = model.state.hits.loadedPages
            let nearEnd = Set(hits.suffix(ChapterSearch.nearEnd).map(\.id))
            ForEach(hits) { hit in
                NavigationLink(value: ChapterSearch.readerRoute(hit)) {
                    ChapterHitRow(hit: hit, showsSeries: showsSeries)
                }
                .buttonStyle(.plain)
                .task(id: nearEnd.contains(hit.id) ? page : 0) {
                    if nearEnd.contains(hit.id) { model.loadMore(app: app) }
                }
            }
            if loadingMore {
                note(ChapterSearch.searching)
            } else if let error {
                note(error, retry: true)
            }
        }
    }

    private func note(_ text: String, retry: Bool = false) -> some View {
        VStack(alignment: .leading, spacing: 8) {
            Text(text).foregroundStyle(.secondary)
            if retry {
                Button("Try again") { model.retry(app: app) }
                    .font(.ui(.callout, .semibold))
                    .buttonStyle(.borderless)
                    .frame(minHeight: 44)
            }
        }
        .padding(.vertical, 16)
        .listRowSeparator(.hidden)
        .onChange(of: text) { _, now in AccessibilityNotification.Announcement(now).post() }
    }
}

/// Series, chapter and the text around the match; read and unread look as in a chapter list (`ChapterRow`).
private struct ChapterHitRow: View {
    let hit: ChapterHit
    let showsSeries: Bool

    var body: some View {
        let chapter = hit.chapter
        HStack(alignment: .firstTextBaseline, spacing: 10) {
            Circle()
                .fill(chapter.read || !chapter.downloaded ? Color.clear : Color.brandAccent)
                .frame(width: 7, height: 7)
                .alignmentGuide(.firstTextBaseline) { $0[.bottom] + 2 }
            VStack(alignment: .leading, spacing: 3) {
                if showsSeries {
                    Text(hit.novel.name)
                        .font(.ui(.caption, .medium))
                        .foregroundStyle(.secondary)
                        .lineLimit(1)
                }
                Text(ChapterUnit.of(hit.novel.medium).label(chapter.label, number: chapter.chapter))
                    .font(.ui(.body))
                    .foregroundStyle(chapter.read ? Color.secondary : Color.primary)
                    .lineLimit(2)
                if !hit.excerpt.isEmpty {
                    Text(ChapterSearch.excerptText(hit, bold: .ui(.footnote, .bold)))
                        .font(.ui(.footnote))
                        .foregroundStyle(.secondary)
                        .lineLimit(6)
                }
            }
            Spacer(minLength: 0)
        }
        .padding(.vertical, 8)
        .frame(minHeight: 56)
        .contentShape(Rectangle())
        .accessibilityElement(children: .combine)
        .accessibilityValue(chapter.read ? "Read" : "Unread")
    }
}
