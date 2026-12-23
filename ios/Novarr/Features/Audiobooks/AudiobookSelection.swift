import SwiftUI

/// What the Listen tab's multi-select offers for the selected audiobooks,
/// pure. Categories and "Mark book as read / unread" go to their matched
/// books; "Mark as unread / finished" is their own listening progress.
/// Mirrors android ui/audiobooks/AudiobooksScreen.kt (SelectionTopBar).
struct AudiobookSelection {
    /// The selected audiobooks still listed, with this device's marks applied.
    let chosen: [AudiobookSummary]
    /// The server has categories.
    var listsOffered = false
    var isOwner = false

    var title: String { "\(chosen.count) selected" }

    /// Their books, each once (an audiobook without a matched book has none).
    var books: [Int] {
        var seen = Set<Int>()
        return chosen.compactMap(\.novelId).filter { seen.insert($0).inserted }
    }

    var offersCategories: Bool { listsOffered && !books.isEmpty }
    var offersBookMarks: Bool { !books.isEmpty }

    /// The listening marks at least one of them takes.
    var marks: [AudiobookMark] {
        AudiobookMark.allCases.filter { !targets($0).isEmpty }
    }

    /// The ones `mark` changes: the others are left as they are.
    func targets(_ mark: AudiobookMark) -> [AudiobookSummary] {
        chosen.filter { AudiobookMarks.offered(Self.state($0)).contains(mark) }
    }

    /// Owner only: "Match to a book", for one audiobook without a book.
    var toMatch: AudiobookSummary? {
        guard isOwner, chosen.count == 1, let one = chosen.first, AudiobookMatching.canMatch(one) else { return nil }
        return one
    }

    /// Categories and book marks skip the audiobooks without a book, and the reader is told.
    var skippedNote: String? {
        switch chosen.filter({ $0.novelId == nil }).count {
        case 0: nil
        case 1: "1 audiobook has no matching book, so it was left out."
        case let count: "\(count) audiobooks have no matching book, so they were left out."
        }
    }

    private static func state(_ item: AudiobookSummary) -> AudiobookState {
        AudiobookState(positionMs: item.progress?.positionMs ?? 0, finished: item.progress?.finished ?? false)
    }
}

extension View {
    /// The Listen tab's selection toolbar in place of its own while
    /// selecting, laid out as the Library's (`seriesSelection`), with its
    /// toasts and the "Set categories" sheet. `selection` holds audiobook ids.
    func audiobookSelection(_ selection: SeriesSelection, shown: [AudiobookSummary],
                            match: @escaping (AudiobookSummary) -> Void) -> some View {
        modifier(AudiobookSelectionChrome(selection: selection, shown: shown, match: match))
    }
}

private struct AudiobookSelectionChrome: ViewModifier {
    @Environment(AppModel.self) private var app
    @Bindable var selection: SeriesSelection
    let shown: [AudiobookSummary]
    let match: (AudiobookSummary) -> Void

    func body(content: Content) -> some View {
        let shownIds = shown.map(\.id)
        let rules = AudiobookSelection(chosen: shown.filter { selection.contains($0.id) },
                                       listsOffered: app.serverMeta?.lists == true, isOwner: app.isOwner)
        content
            .toolbar(selection.active ? .hidden : .automatic, for: .tabBar)
            .hidesMiniPlayer(selection.active)
            .toolbar {
                if selection.active {
                    ToolbarItem(placement: .topBarLeading) {
                        Button("Cancel") { selection.exit() }
                            .accessibilityLabel("Stop selecting")
                    }
                    ToolbarItem(placement: .principal) {
                        Text(rules.title).font(.ui(.headline))
                    }
                    ToolbarItem(placement: .topBarTrailing) {
                        if !selection.allSelected(shownIds) {
                            Button("Select All") { selection.selectAll(shownIds) }
                        }
                    }
                    ToolbarItemGroup(placement: .bottomBar) { actions(rules) }
                }
            }
            .onChange(of: shownIds) { _, ids in selection.retain(ids) }
            .overlay(alignment: .bottom) { SelectionToasts(selection: selection) }
            .sheet(item: $selection.categoriesFor) { sheet in
                SetCategoriesSheet(novelIds: sheet.novelIds) { failure in
                    // Said once the sheet is gone (it would cover the toast).
                    selection.categoriesDone(failure ?? rules.skippedNote.map { "Categories saved. \($0)" })
                }
            }
    }

    @ViewBuilder
    private func actions(_ rules: AudiobookSelection) -> some View {
        if rules.offersCategories {
            Button { selection.openCategories(rules.books) } label: {
                Label("Set categories", systemImage: "tag")
            }
            Spacer()
        }
        if rules.offersBookMarks {
            Button { markBooks(rules, read: true) } label: {
                Label("Mark book as read", systemImage: "checkmark.circle")
            }
            Spacer()
            Button { markBooks(rules, read: false) } label: {
                Label("Mark book as unread", systemImage: "circle.dashed")
            }
        }
        Spacer()
        Menu {
            Button { selection.downloadAudiobooks(rules.chosen) } label: {
                Label("Download", systemImage: "arrow.down.circle")
            }
            Button(role: .destructive) { selection.removeAudiobookDownloads(rules.chosen) } label: {
                Label("Remove download", systemImage: "trash")
            }
            Divider()
            ForEach(rules.marks, id: \.self) { mark in
                Button {
                    let targets = rules.targets(mark)
                    selection.exit()
                    app.listening.mark(mark, audiobooks: targets)
                } label: {
                    Label(mark.label, systemImage: mark.systemImage)
                }
            }
            if let one = rules.toMatch {
                Button {
                    selection.exit()
                    match(one)
                } label: {
                    Label(AudiobookMatching.screenTitle, systemImage: "link")
                }
            }
        } label: {
            Label("More", systemImage: "ellipsis.circle")
        }
    }

    private func markBooks(_ rules: AudiobookSelection, read: Bool) {
        if let note = rules.skippedNote { selection.notice = note }
        selection.markRead(read, series: Set(rules.books))
    }
}

extension ListeningModel {
    /// Marks several audiobooks at once, with one toast whose Undo puts all of them back.
    func mark(_ mark: AudiobookMark, audiobooks: [AudiobookSummary]) {
        var made: [MarkNotice] = []
        for item in audiobooks {
            self.mark(mark, audiobookId: item.id, server: item.progress) { [weak self] notice in
                made.append(notice)
                if made.count == audiobooks.count { self?.markNotice = MarkNotice.together(made) }
            }
        }
    }

    /// Undo on a mark's toast, for every audiobook it marked. False when it was too late for any of them.
    func undoMarks(_ notice: MarkNotice) -> Bool {
        ([notice] + notice.others).map { undoMark($0) }.allSatisfy { $0 }
    }
}
