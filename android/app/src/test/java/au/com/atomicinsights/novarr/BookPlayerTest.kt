package au.com.atomicinsights.novarr

import androidx.media3.common.Player
import java.lang.reflect.Proxy
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.PreparedItems
import au.com.atomicinsights.novarr.playback.BookPlayer
import au.com.atomicinsights.novarr.playback.BookTransport

/** A play from outside the app after a download changed: it must not go around the listening model. */
class BookPlayerTest {
    /** The player underneath: how many items it has and what was asked of it. */
    private class Under(var items: Int) {
        val calls = mutableListOf<String>()
        val player = Proxy.newProxyInstance(Player::class.java.classLoader, arrayOf(Player::class.java)) { _, method, args ->
            when (method.name) {
                "getMediaItemCount" -> items
                "getCurrentMediaItemIndex" -> 2
                else -> null.also { calls += method.name + args.orEmpty().joinToString(",", "(", ")") }
            }
        } as Player
    }

    /** The model's side, deciding with its own rules. */
    private class Model(val under: Under, var current: Int?, var preparedFor: Int?) : BookTransport {
        var plays = 0
        var cancelled = 0
        var chosen = 0
        override var needsCheck = false
        val seeks = mutableListOf<Pair<Int, Long>>()
        override val needsPrepare get() = PreparedItems.needsPrepare(current, preparedFor, under.items)
        override val skipBackMs = 15_000L
        override val skipForwardMs = 30_000L
        override fun play() { plays++; preparedFor = current }
        override fun cancelPlay() { cancelled++ }
        override fun seeking() { chosen++ }
        override fun skipBack() = Unit
        override fun skipForward() = Unit
        override fun seekToPart(partIndex: Int, offsetMs: Long) { seeks += partIndex to offsetMs }
        fun downloadsChanged(id: Int?) { if (PreparedItems.invalidatedBy(id, current!!, playing = false)) preparedFor = null }
    }

    private val under = Under(items = 3)
    private val model = Model(under, current = 7, preparedFor = 7)
    private val outside = BookPlayer(under.player, model)

    @Test
    fun aPreparedBookPlaysDirectly() {
        outside.play()
        outside.seekTo(1, 500L)
        assertEquals(listOf("play()", "seekTo(1,500)"), under.calls)
        assertEquals(0, model.plays)
    }

    @Test
    fun afterItsDownloadChangedPlayGoesThroughTheModel() {
        model.downloadsChanged(7)
        // What the media session does for a headset's play: prepare when idle, then play.
        outside.prepare()
        outside.play()
        assertEquals(emptyList<String>(), under.calls)
        assertEquals(1, model.plays)
        // Prepared again: from here on directly.
        outside.play()
        assertEquals(listOf("play()"), under.calls)
    }

    @Test
    fun soDoesPlayWhenReady() {
        model.downloadsChanged(null)
        outside.setPlayWhenReady(true)
        assertEquals(1, model.plays)
        outside.setPlayWhenReady(false)
        assertEquals(listOf("setPlayWhenReady(false)"), under.calls)
    }

    @Test
    fun aSeekOnOutdatedItemsReachesTheModel() {
        model.downloadsChanged(7)
        outside.seekTo(9_000L)
        outside.seekTo(0, 4_000L)
        assertEquals(listOf(2 to 9_000L, 0 to 4_000L), model.seeks)
        assertEquals(emptyList<String>(), under.calls)
    }

    @Test
    fun anotherBooksDownloadChangesNothing() {
        model.downloadsChanged(8)
        assertFalse(model.needsPrepare)
        outside.play()
        assertEquals(0, model.plays)
    }

    @Test
    fun aPlaceThatMayBeOldGoesThroughTheModel() {
        model.needsCheck = true
        outside.play()
        outside.setPlayWhenReady(true)
        assertEquals(2, model.plays)
        assertEquals(emptyList<String>(), under.calls)
        // The items are still the right ones: seeks and preparing are the player's.
        outside.prepare()
        outside.seekTo(9_000L)
        assertEquals(listOf("prepare()", "seekTo(9000)"), under.calls)
    }

    @Test
    fun aSeekOnThePlayerIsTheListenersChoice() {
        outside.seekTo(9_000L)
        outside.seekTo(1, 500L)
        assertEquals(2, model.chosen)
        assertEquals(listOf("seekTo(9000)", "seekTo(1,500)"), under.calls)
        // Starting an ended book over is not.
        outside.seekToDefaultPosition()
        assertEquals(2, model.chosen)
    }

    @Test
    fun aPauseCallsOffAPlayStillWaiting() {
        outside.pause()
        outside.setPlayWhenReady(false)
        assertEquals(2, model.cancelled)
        assertEquals(listOf("pause()", "setPlayWhenReady(false)"), under.calls)
    }

    @Test
    fun anEmptyPlayerPlaysThroughTheModel() {
        under.items = 0
        outside.play()
        assertEquals(1, model.plays)
    }
}

class PreparedItemsTest {
    /**
     * Paused at 1000, a download changes, then the player starts by itself
     * with the old items (nothing asked the model): its real position is
     * followed, so the pause records the advanced one, not 1000.
     */
    @Test
    fun aPlayAroundTheModelIsFollowedToItsRealPosition() {
        val book = 7
        val onPlayer = PreparedItems.bookOf(PreparedItems.mediaId(book, 0))
        var preparedFor: Int? = book
        var position = 1_000L
        var recorded: Long? = null
        // As ListeningModel.refreshFromPlayer.
        fun refresh(playerPosition: Long, playing: Boolean) {
            preparedFor = PreparedItems.adopt(book, preparedFor, onPlayer, playing)
            if (preparedFor == book) position = playerPosition
        }

        if (PreparedItems.invalidatedBy(book, book, playing = false)) preparedFor = null
        assertNull(preparedFor)
        refresh(1_000, playing = true)
        refresh(61_000, playing = false)
        if (PreparedItems.mayRecordStop(book, preparedFor)) recorded = position
        assertEquals(61_000L, recorded)
    }

    @Test
    fun aStopOfSomethingElseIsNotRecordedAsThisBooks() {
        assertNull(PreparedItems.adopt(current = 7, preparedFor = null, playerBook = 8, playing = true))
        assertNull(PreparedItems.adopt(current = 7, preparedFor = null, playerBook = 7, playing = false))
        assertFalse(PreparedItems.mayRecordStop(7, null))
        assertFalse(PreparedItems.mayRecordStop(7, 8))
        assertFalse(PreparedItems.mayRecordStop(null, null))
        assertTrue(PreparedItems.mayRecordStop(7, 7))
    }

    @Test
    fun playbackIsNeverInterruptedByADownload() {
        assertFalse(PreparedItems.invalidatedBy(null, 7, playing = true))
        assertFalse(PreparedItems.invalidatedBy(7, 7, playing = true))
        assertTrue(PreparedItems.invalidatedBy(null, 7, playing = false))
    }

    @Test
    fun mediaIdsSayWhoseTheyAre() {
        assertEquals("audiobook:12:3", PreparedItems.mediaId(12, 3))
        assertEquals(12, PreparedItems.bookOf("audiobook:12:3"))
        assertNull(PreparedItems.bookOf("book:12"))
        assertNull(PreparedItems.bookOf(null))
    }
}
