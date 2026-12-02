import Foundation

/// The reader's chapter list (the Chapters button and the sheet it opens),
/// kept apart from the screens so it can be tested (android domain/ChapterList.kt).
enum ChapterList {
    /// Whether the reader offers the Chapters button. A chapter's neighbours
    /// say so before any list is loaded (`hasNeighbours`: a chapter opened in
    /// this reader had a previous or a next one). Without them the book is a
    /// single chapter (an ePub read as one file, a one-shot) unless a loaded
    /// list (`listSize`, nil when none is loaded yet) says otherwise, so the
    /// button never opens a sheet with nothing else in it.
    static func offered(hasNeighbours: Bool, listSize: Int?) -> Bool {
        hasNeighbours || (listSize ?? 0) > 1
    }

    /// The row to centre the sheet on when it opens: the index of the chapter
    /// being read, or nil when it isn't in the list (nothing to scroll to; the
    /// list starts at the top). The scroll view itself keeps the ends in
    /// place (near the start the list starts at the top, near the end it
    /// shows the last full screen), as Android's `firstVisibleForCentre` does by hand.
    static func centreIndex(current: Int, in chapters: [ChapterListItem]) -> Int? {
        chapters.firstIndex { $0.id == current }
    }

    /// `chapters` with the chapters finished in this reader (`readHere`) shown
    /// as read: the server's list can be older than a read mark still in the
    /// write queue, and the sheet must not call a chapter just finished unread.
    static func withReadHere(_ chapters: [ChapterListItem], readHere: Set<Int>) -> [ChapterListItem] {
        guard !readHere.isEmpty else { return chapters }
        return chapters.map { chapter in
            guard readHere.contains(chapter.id), !chapter.read else { return chapter }
            var shown = chapter
            shown.read = true
            shown.readProgress = 100
            return shown
        }
    }

    /// The chapters a search matches, in reading order (the book page's
    /// chapter search and the reader's sheet). An empty query matches every
    /// chapter; a bare number matches the chapter number exactly as well as
    /// the label text, so typing "12" finds Chapter 12.
    static func matching(_ chapters: [ChapterListItem], query: String) -> [ChapterListItem] {
        let query = query.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !query.isEmpty else { return chapters }
        let number = Double(query)
        return chapters.filter { chapter in
            if let number, chapter.chapter == number { return true }
            return chapter.label.range(of: query, options: [.caseInsensitive, .diacriticInsensitive]) != nil
        }
    }
}
