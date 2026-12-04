package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.BigButton
import au.com.atomicinsights.novarr.store.ListeningPrefs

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
    fun theMenuItemSaysWhatTheModeDoes() {
        assertEquals("Big button", BigButton.MENU_LABEL)
        assertEquals("The whole screen plays and pauses", BigButton.MENU_SUPPORT)
    }

    @Test
    fun aHintStandsInForTheLeaveLabel() {
        assertEquals("Hold to leave big button", BigButton.leaveLabel(null))
        assertEquals("Keep holding to leave", BigButton.leaveLabel(BigButton.Hint.KEEP_HOLDING))
        assertEquals("Press Back again to leave", BigButton.leaveLabel(BigButton.Hint.BACK_AGAIN))
    }

    @Test
    fun aFirstBackNeverLeaves() {
        assertFalse(BigButton.backLeaves(previousBackAt = null, now = 10_000))
    }

    @Test
    fun aSecondBackWithinTwoSecondsLeaves() {
        assertTrue(BigButton.backLeaves(previousBackAt = 10_000, now = 10_000))
        assertTrue(BigButton.backLeaves(previousBackAt = 10_000, now = 10_300))
        assertTrue(BigButton.backLeaves(previousBackAt = 10_000, now = 11_999))
    }

    @Test
    fun afterTwoSecondsBackCountsAsAFirstAgain() {
        assertEquals(2_000L, BigButton.HINT_MS)
        assertFalse(BigButton.backLeaves(previousBackAt = 10_000, now = 12_000))
        assertFalse(BigButton.backLeaves(previousBackAt = 10_000, now = 60_000))
        // A clock that went backwards (another clock's time) is not a quick second press.
        assertFalse(BigButton.backLeaves(previousBackAt = 10_000, now = 9_000))
    }

    @Test
    fun bigButtonIsOffByDefault() {
        assertFalse(ListeningPrefs().bigButton)
    }
}
