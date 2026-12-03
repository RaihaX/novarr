package studio.visns.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Test
import studio.visns.novarr.domain.BigButton
import studio.visns.novarr.store.ListeningPrefs

/** The player's Big button mode: its words and its preference. */
class BigButtonTest {
    @Test
    fun stateSaysWhatThePlayerDoesAndLoadingWins() {
        assertEquals("Playing", BigButton.state(playing = true, buffering = false))
        assertEquals("Paused", BigButton.state(playing = false, buffering = false))
        assertEquals("Loading…", BigButton.state(playing = true, buffering = true))
        assertEquals("Loading…", BigButton.state(playing = false, buffering = true))
    }

    @Test
    fun hintAndActionSayWhatATapDoes() {
        assertEquals("Tap anywhere to pause", BigButton.hint(playing = true))
        assertEquals("Tap anywhere to play", BigButton.hint(playing = false))
        assertEquals("Pause", BigButton.action(playing = true))
        assertEquals("Play", BigButton.action(playing = false))
    }

    @Test
    fun clockShowsElapsedAndWhatIsLeft() {
        assertEquals("12:34 · -8:21", BigButton.clock(754_000, 1_255_000))
        assertEquals("0:00 · -45:00", BigButton.clock(0, 2_700_000))
        assertEquals("1:02:03 · -0:57", BigButton.clock(3_723_000, 3_780_000))
    }

    @Test
    fun clockNeverShowsANegativeRemainder() {
        assertEquals("10:00 · -0:00", BigButton.clock(600_000, 300_000))
        assertEquals("0:00 · -0:00", BigButton.clock(-5_000, 0))
    }

    @Test
    fun bigButtonIsOffByDefault() {
        assertFalse(ListeningPrefs().bigButton)
    }
}
