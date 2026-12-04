package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.AudiobookChapter
import au.com.atomicinsights.novarr.api.AudiobookPart
import au.com.atomicinsights.novarr.domain.AudiobookTimeline
import au.com.atomicinsights.novarr.domain.ChapterArrows
import au.com.atomicinsights.novarr.domain.ChapterArrows.Target
import au.com.atomicinsights.novarr.domain.ChapterScroll
import au.com.atomicinsights.novarr.domain.PlayerSliders
import au.com.atomicinsights.novarr.domain.TitleClamp

/** Long chapter lists, mirrored chapter arrows, clamped titles and the player's slider captions. */
class ChapterScrollTest {
    @Test
    fun jumpLandsWithAFewRowsAbove() {
        assertEquals(279, ChapterScroll.openIndex(281, 600))
        // Near the top there is less to show above.
        assertEquals(0, ChapterScroll.openIndex(1, 600))
        assertEquals(0, ChapterScroll.openIndex(0, 600))
        assertNull(ChapterScroll.openIndex(null, 600))
        assertNull(ChapterScroll.openIndex(600, 600))
        assertNull(ChapterScroll.openIndex(-1, 600))
    }

    @Test
    fun jumpIsOfferedOnlyWhenTheRowIsOffScreen() {
        assertTrue(ChapterScroll.offersJump(281, 0, 9))
        assertTrue(ChapterScroll.offersJump(3, 100, 110))
        assertFalse(ChapterScroll.offersJump(281, 275, 290))
        assertFalse(ChapterScroll.offersJump(281, 281, 281))
        // No chapter row on screen (the page's header fills it): the row is off screen.
        assertTrue(ChapterScroll.offersJump(5, null, null))
        // The page's header (with Continue) is on screen: Continue opens it, nothing covers the button.
        assertFalse(ChapterScroll.offersJump(281, null, null, continueShown = true))
        assertFalse(ChapterScroll.offersJump(281, 0, 3, continueShown = true))
        // Nowhere to jump to.
        assertFalse(ChapterScroll.offersJump(null, 0, 9))
        assertFalse(ChapterScroll.offersJump(-1, null, null))
    }

    @Test
    fun theThumbPointsAtARow() {
        assertEquals(0, ChapterScroll.indexAt(0f, 600))
        assertEquals(599, ChapterScroll.indexAt(1f, 600))
        assertEquals(300, ChapterScroll.indexAt(0.5f, 600))
        assertEquals(0, ChapterScroll.indexAt(-3f, 600))
        assertEquals(599, ChapterScroll.indexAt(7f, 600))
        assertEquals(0, ChapterScroll.indexAt(Float.NaN, 600))
        assertEquals(0, ChapterScroll.indexAt(0.5f, 0))
    }

    @Test
    fun theRowPointedAtStaysOnScreenAndTheEndIsReached() {
        // Ten rows fit: at the top the row is the first shown, at the bottom the last.
        assertEquals(0, ChapterScroll.topFor(0f, 600, 10))
        assertEquals(590, ChapterScroll.topFor(1f, 600, 10))
        val top = ChapterScroll.topFor(0.5f, 600, 10)
        assertTrue(ChapterScroll.indexAt(0.5f, 600) in top until top + 10)
        // A list shorter than the screen never scrolls.
        assertEquals(0, ChapterScroll.topFor(0.8f, 5, 10))
    }

    @Test
    fun theThumbFollowsTheList() {
        assertEquals(0f, ChapterScroll.thumbFraction(0, 600, 10), 0f)
        assertEquals(1f, ChapterScroll.thumbFraction(590, 600, 10), 0f)
        assertEquals(0.5f, ChapterScroll.thumbFraction(295, 600, 10), 0.001f)
        assertEquals(0f, ChapterScroll.thumbFraction(0, 5, 10), 0f)
        // Dragging and then letting go leaves the thumb where the finger was.
        val f = 0.37f
        assertEquals(f, ChapterScroll.thumbFraction(ChapterScroll.topFor(f, 600, 10), 600, 10), 0.01f)
    }

    @Test
    fun rightToLeftPutsNextOnTheLeft() {
        assertEquals(Target.PREVIOUS, ChapterArrows.left(rightToLeft = false))
        assertEquals(Target.NEXT, ChapterArrows.right(rightToLeft = false))
        assertEquals(Target.NEXT, ChapterArrows.left(rightToLeft = true))
        assertEquals(Target.PREVIOUS, ChapterArrows.right(rightToLeft = true))
    }

    @Test
    fun aLongTitleClampsAndATapShowsItAll() {
        assertEquals(3, TitleClamp.maxLines(expanded = false, clamp = TitleClamp.SERIES_LINES))
        assertEquals(2, TitleClamp.maxLines(expanded = false, clamp = TitleClamp.PLAYER_LINES))
        assertEquals(Int.MAX_VALUE, TitleClamp.maxLines(expanded = true, clamp = 3))
        // A title that fits does nothing on a tap; an expanded one can always be clamped again.
        assertFalse(TitleClamp.tappable(expanded = false, overflows = false))
        assertTrue(TitleClamp.tappable(expanded = false, overflows = true))
        assertTrue(TitleClamp.tappable(expanded = true, overflows = false))
        assertEquals("Show the whole title", TitleClamp.tapLabel(expanded = false))
        assertEquals("Show less of the title", TitleClamp.tapLabel(expanded = true))
    }

    @Test
    fun theFirstSliderIsAPartWhenTheBooksSectionsAreItsParts() {
        val parts = listOf(AudiobookPart(0, durationMs = 40_000), AudiobookPart(1, durationMs = 40_000, startMs = 40_000))
        val noChapters = AudiobookTimeline.from(parts, emptyList())
        assertTrue(noChapters.chaptersAreParts)
        assertEquals("Part", PlayerSliders.sectionCaption(noChapters.chaptersAreParts))
        assertEquals("Position in part", PlayerSliders.sectionName(noChapters.chaptersAreParts))
        val withChapters = AudiobookTimeline.from(parts, listOf(AudiobookChapter(0, "Prologue", 0, 30_000), AudiobookChapter(1, "One", 30_000, 80_000)))
        assertFalse(withChapters.chaptersAreParts)
        assertEquals("Chapter", PlayerSliders.sectionCaption(withChapters.chaptersAreParts))
        assertEquals("Position in chapter", PlayerSliders.sectionName(withChapters.chaptersAreParts))
        // Chapters all past the book's end are dropped: the sections are its parts again.
        assertTrue(AudiobookTimeline.from(parts, listOf(AudiobookChapter(0, "Late", 90_000, 95_000))).chaptersAreParts)
        assertEquals("Book", PlayerSliders.BOOK_CAPTION)
        assertEquals("Position in book", PlayerSliders.BOOK_NAME)
    }
}
