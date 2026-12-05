package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.domain.ContinueButton

/** The series page's main button: "Read again", "Start reading" or "Continue · <chapter>". */
class ContinueButtonTest {
    private fun chapter(id: Int, number: Double? = id.toDouble(), label: String = "", read: Boolean = false, downloaded: Boolean = true) =
        ChapterListItem(id = id, chapter = number, label = label, read = read, downloaded = downloaded)

    @Test
    fun finishedReadsAgainFromTheFirstChapter() {
        val chapters = listOf(chapter(1, read = true), chapter(2, read = true), chapter(3, read = true))
        assertEquals(ContinueButton.Action("Read again", 1, again = true), ContinueButton.of(true, true, 3, chapters))
    }

    @Test
    fun readAgainSkipsChaptersNotOnTheServer() {
        val chapters = listOf(chapter(1, read = true, downloaded = false), chapter(2, read = true))
        assertEquals(2, ContinueButton.of(true, true, 2, chapters)?.chapterId)
    }

    @Test
    fun readAgainBeforeTheListLoadsUsesTheResumeChapter() {
        assertEquals(ContinueButton.Action("Read again", 9, again = true), ContinueButton.of(true, true, 9, emptyList()))
        assertNull(ContinueButton.of(true, true, null, emptyList()))
    }

    @Test
    fun nothingReadStarts() {
        assertEquals(ContinueButton.Action("Start reading", 1), ContinueButton.of(false, false, 1, listOf(chapter(1), chapter(2))))
    }

    @Test
    fun continueNamesTheChapterAsTheListShowsIt() {
        val chapters = listOf(chapter(1, label = "Chapter 1: Ashes", read = true), chapter(2, label = "Chapter 2: A Small Mercy"))
        assertEquals(ContinueButton.Action("Continue · Chapter 2: A Small Mercy", 2), ContinueButton.of(false, true, 2, chapters))
    }

    @Test
    fun continueWithoutALabelUsesTheChapterNumber() {
        // Manga chapters often have no title: the list shows "Chapter 12".
        val chapters = listOf(chapter(11, number = 11.0, read = true), chapter(12, number = 12.0))
        assertEquals("Continue · Chapter 12", ContinueButton.of(false, true, 12, chapters)?.label)
    }

    @Test
    fun continueInABookUsesTheSectionTitle() {
        val chapters = listOf(chapter(1, number = null, label = "Prologue", read = true), chapter(2, number = null, label = "  The Harbour  "))
        assertEquals("Continue · The Harbour", ContinueButton.of(false, true, 2, chapters)?.label)
    }

    @Test
    fun continueBeforeTheListLoadsSaysContinueReading() {
        assertEquals(ContinueButton.Action("Continue reading", 7), ContinueButton.of(false, true, 7, emptyList()))
    }

    @Test
    fun nothingToOpen() {
        assertNull(ContinueButton.of(false, true, null, listOf(chapter(1))))
        assertNull(ContinueButton.of(false, false, null, emptyList()))
    }

    @Test
    fun unreadChaptersOfferDownloadUnread() {
        assertTrue(ContinueButton.hasUnread(listOf(chapter(1, read = true), chapter(2))))
        assertFalse(ContinueButton.hasUnread(listOf(chapter(1, read = true), chapter(2, read = true))))
        assertFalse(ContinueButton.hasUnread(emptyList()))
    }
}
