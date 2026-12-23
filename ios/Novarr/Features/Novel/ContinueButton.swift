import Foundation

/// The series screen's main button: what it says and which chapter it opens.
///
/// - Everything read: "Read again", from the first chapter (the first
///   downloaded one; a finished series is not resumed at its last chapter).
/// - Nothing read yet: "Start reading", at the resume chapter.
/// - Otherwise "Continue · <label>", naming the chapter it opens with the
///   label the chapter list shows for it; "Continue reading" while the
///   chapter list has not loaded and the chapter cannot be named.
///
/// Nil when there is nothing to open (no chapter downloaded on the server).
/// Mirrors android domain/ContinueButton.kt.
enum ContinueButton {
    struct Action: Equatable {
        var label: String
        var chapterId: Int
        /// Reading a finished series from the start, so the reader does not
        /// offer the newer place read elsewhere.
        var again = false
    }

    static let readAgain = "Read again"
    static let start = "Start reading"
    static let resume = "Continue reading"

    static func action(finished: Bool, started: Bool, resumeChapterId: Int?, chapters: [ChapterListItem],
                       unit: ChapterUnit = .chapter) -> Action? {
        if finished {
            let first = chapters.first(where: \.downloaded) ?? chapters.first
            return (first?.id ?? resumeChapterId).map { Action(label: readAgain, chapterId: $0, again: true) }
        }
        guard let id = resumeChapterId else { return nil }
        guard started else { return Action(label: start, chapterId: id) }
        guard let chapter = chapters.first(where: { $0.id == id }) else { return Action(label: resume, chapterId: id) }
        var name = chapter.label.trimmingCharacters(in: .whitespacesAndNewlines)
        if name.isEmpty { name = ChapterRef.fallbackLabel(chapter.chapter) }
        // A comic's untitled issue reads "Continue · Issue 4", not "Chapter 4".
        return Action(label: "Continue · \(unit.label(name, number: chapter.chapter))", chapterId: id)
    }
}
