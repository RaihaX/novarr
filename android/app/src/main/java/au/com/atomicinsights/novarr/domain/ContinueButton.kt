package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.ChapterListItem

/**
 * The series page's main button: what it says and which chapter it opens.
 *
 * - Everything read: "Read again", from the first chapter (the first
 *   downloaded one; a finished series is not resumed at its last chapter).
 * - Nothing read yet: "Start reading", at the resume chapter.
 * - Otherwise "Continue · <label>", naming the chapter it opens with the
 *   label the chapter list shows for it (a book's section title, a web
 *   novel's "Chapter 12: …"); "Continue reading" while the chapter list has
 *   not loaded and the chapter cannot be named.
 *
 * Null when there is nothing to open (no chapter downloaded on the server).
 */
object ContinueButton {
    /** [again]: reading a finished series from the start, so the reader does not offer the newer place read elsewhere. */
    data class Action(val label: String, val chapterId: Int, val again: Boolean = false)

    const val READ_AGAIN = "Read again"
    const val START = "Start reading"
    const val CONTINUE = "Continue reading"

    fun of(
        finished: Boolean,
        started: Boolean,
        resumeChapterId: Int?,
        chapters: List<ChapterListItem>,
        unit: MediumUnit = MediumUnit.CHAPTER,
    ): Action? {
        if (finished) {
            val first = chapters.firstOrNull { it.downloaded } ?: chapters.firstOrNull()
            (first?.id ?: resumeChapterId)?.let { return Action(READ_AGAIN, it, again = true) }
            return null
        }
        val resume = resumeChapterId ?: return null
        if (!started) return Action(START, resume)
        // A comic's untitled issue reads "Continue · Issue 4", not "Chapter 4".
        val label = chapters.firstOrNull { it.id == resume }?.let { unit.label(it.label, it.chapter) }?.trim().orEmpty()
        return Action(if (label.isEmpty()) CONTINUE else "Continue · $label", resume)
    }

    /** Whether "Download unread chapters" has anything to fetch. */
    fun hasUnread(chapters: List<ChapterListItem>): Boolean = chapters.any { !it.read }
}
