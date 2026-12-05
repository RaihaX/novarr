package au.com.atomicinsights.novarr.domain

/**
 * The player's two sliders: their visible captions and their names for
 * TalkBack, which say the same thing. The first moves within the current
 * section, a chapter, or a part when the book's sections are its parts
 * ([AudiobookTimeline.chaptersAreParts]); the second within the whole book.
 */
object PlayerSliders {
    const val BOOK_CAPTION = "Book"
    const val BOOK_NAME = "Position in book"

    fun sectionCaption(partsAsChapters: Boolean): String = if (partsAsChapters) "Part" else "Chapter"

    fun sectionName(partsAsChapters: Boolean): String = "Position in ${sectionCaption(partsAsChapters).lowercase()}"
}
