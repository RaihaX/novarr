package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.ReadAloud
import au.com.atomicinsights.novarr.domain.SpeechVoice

/** Read-aloud's rules: what is spoken, from where, in what pieces, and what comes next. */
class ReadAloudTest {
    private val script = ReadAloud.Script(listOf("", "One.", "  ", "Two.", "Three.", "\n"))

    @Test
    fun onlyParagraphsWithTextCount() {
        assertEquals(3, script.count)
        assertEquals(listOf(1, 3, 4), (0 until script.count).map(script::paragraphAt))
        assertEquals("Two.", script.textAt(1))
    }

    @Test
    fun startsAtTheFirstParagraphOnScreenOrTheNextWithText() {
        assertEquals(0, script.positionFrom(0))
        assertEquals(1, script.positionFrom(2))
        assertEquals(1, script.positionFrom(3))
        // Only the end of the chapter on screen: its last paragraph.
        assertEquals(2, script.positionFrom(5))
        assertNull(ReadAloud.Script(listOf("", " ")).positionFrom(0))
        assertNull(ReadAloud.Script(emptyList()).positionFrom(0))
    }

    @Test
    fun aParagraphIsSpokenWhole() {
        assertEquals(ReadAloud.Piece(0, "One. Two."), ReadAloud.piece("One. Two.", 0, 4000))
        assertEquals(ReadAloud.Piece(5, "Two."), ReadAloud.piece("One. Two.", 4, 4000))
        assertNull(ReadAloud.piece("One. ", 4, 4000))
        assertNull(ReadAloud.piece("One.", 99, 4000))
    }

    @Test
    fun oneOverTheEnginesLimitIsCutBetweenSentencesThenWordsThenAnywhere() {
        assertEquals("One two. ", ReadAloud.piece("One two. Three four.", 0, 14)?.text)
        assertEquals("One two", ReadAloud.piece("One two three", 0, 9)?.text)
        assertEquals("abcd", ReadAloud.piece("abcdefgh", 0, 4)?.text)
        // Not through the middle of an emoji.
        assertEquals("abc", ReadAloud.piece("abc\uD83D\uDE00def", 0, 4)?.text)
    }

    @Test
    fun thePiecesMakeUpTheWholeParagraph() {
        val text = (1..400).joinToString(" ") { "Sentence number $it, said she." }
        val pieces = generateSequence(ReadAloud.piece(text, 0, 500)) { ReadAloud.piece(text, it.end, 500) }.toList()
        assertTrue(pieces.size > 20)
        assertTrue(pieces.all { it.text.length <= 500 && it.text.trimEnd().endsWith(".") })
        assertEquals(text, pieces.joinToString("") { it.text })
    }

    @Test
    fun goesOnFromTheSentenceItWasPausedIn() {
        val text = "First one. Second one. Third."
        assertEquals(0, ReadAloud.resumeAt(text, 0))
        assertEquals(0, ReadAloud.resumeAt(text, 6))
        assertEquals(11, ReadAloud.resumeAt(text, 11))
        assertEquals(11, ReadAloud.resumeAt(text, 18))
        assertEquals(0, ReadAloud.resumeAt(text, 500))
    }

    @Test
    fun whatComesNext() {
        assertEquals(ReadAloud.Next.Paragraph(1), ReadAloud.after(0, 2, nextChapterReady = true))
        assertEquals(ReadAloud.Next.Chapter, ReadAloud.after(1, 2, nextChapterReady = true))
        assertEquals(ReadAloud.Next.Stop, ReadAloud.after(1, 2, nextChapterReady = false))
    }

    @Test
    fun theParagraphBeingReadIsThePlaceWhileOnScreen() {
        assertEquals(7, ReadAloud.placeOnScreen(5, 9, spoken = 7))
        // Scrolled away from it, or nothing read aloud: the first on screen, as ever.
        assertEquals(12, ReadAloud.placeOnScreen(12, 15, spoken = 7))
        assertEquals(5, ReadAloud.placeOnScreen(5, 9, spoken = null))
    }

    @Test
    fun speedsAreTheWebsites() {
        assertEquals(listOf("0.8×", "1×", "1.25×", "1.5×"), ReadAloud.SPEEDS.map(ReadAloud::speedLabel))
        assertEquals(1.25f, ReadAloud.validSpeed(1.25f))
        assertEquals(1f, ReadAloud.validSpeed(3f))
        assertEquals(1f, ReadAloud.validSpeed(null))
    }

    @Test
    fun voicesOfOneRegionAreNumbered() {
        val voices = listOf(SpeechVoice("a", "Australia", false), SpeechVoice("b", "Australia", true), SpeechVoice("c", "India", false))
        assertEquals(listOf("Australia 1", "Australia 2", "India"), ReadAloud.voiceLabels(voices))
    }

    @Test
    fun wording() {
        assertEquals("Paragraph 3 of 10", ReadAloud.status(2, 10, loading = false))
        assertEquals("Loading the next chapter…", ReadAloud.status(9, 10, loading = true))
        assertTrue(ReadAloud.noVoice("en").startsWith("No English voice is installed."))
    }
}
