package au.com.atomicinsights.novarr.playback

import androidx.annotation.OptIn
import androidx.media3.common.ForwardingPlayer
import androidx.media3.common.Player
import androidx.media3.common.util.UnstableApi

/** What [BookPlayer] needs of the listening model. */
interface BookTransport {
    /** Playing must start with preparing the player: what is on it is not (or no longer) right for the book. */
    val needsPrepare: Boolean
    val skipBackMs: Long
    val skipForwardMs: Long
    fun play()
    fun skipBack()
    fun skipForward()

    /** Seeks to [offsetMs] in part [partIndex] of the loaded book. */
    fun seekToPart(partIndex: Int, offsetMs: Long)
}

/**
 * The player the media session (notification, lock screen, Bluetooth and
 * headset buttons) sees. Skips move through the WHOLE book, across parts
 * ([ListeningModel] does the mapping), by the reader's skip intervals; and
 * "next" / "previous" (a headset's double / triple press, the car's buttons)
 * skip forward and back rather than jump between files, which in an
 * audiobook are arbitrary.
 *
 * When the book has to be prepared again (its download finished or was
 * removed while paused) the items here are out of date: a play goes through
 * the model, which replaces them, and so does a seek, which the model would
 * otherwise not know about.
 */
@OptIn(UnstableApi::class)
class BookPlayer(player: Player, private val listening: BookTransport) : ForwardingPlayer(player) {
    override fun seekBack() = listening.skipBack()
    override fun seekForward() = listening.skipForward()
    override fun seekToNext() = listening.skipForward()
    override fun seekToPrevious() = listening.skipBack()
    override fun seekToNextMediaItem() = listening.skipForward()
    override fun seekToPreviousMediaItem() = listening.skipBack()
    override fun getSeekBackIncrement(): Long = listening.skipBackMs
    override fun getSeekForwardIncrement(): Long = listening.skipForwardMs

    /** Items are on the player, but no longer the right ones. */
    private val outdated: Boolean get() = wrappedPlayer.mediaItemCount > 0 && listening.needsPrepare

    override fun play() {
        // A play from outside the app (notification, headset) on a book not on the player (or not as it is now) goes through the model.
        if (wrappedPlayer.mediaItemCount == 0 || listening.needsPrepare) listening.play() else super.play()
    }

    /** The other way a controller plays. */
    override fun setPlayWhenReady(playWhenReady: Boolean) {
        if (playWhenReady) play() else super.setPlayWhenReady(false)
    }

    /** Outdated items may point at deleted files; the model prepares the new ones when it plays. */
    override fun prepare() {
        if (!outdated) super.prepare()
    }

    override fun seekTo(positionMs: Long) {
        if (outdated) listening.seekToPart(wrappedPlayer.currentMediaItemIndex, positionMs) else super.seekTo(positionMs)
    }

    override fun seekTo(mediaItemIndex: Int, positionMs: Long) {
        if (outdated) listening.seekToPart(mediaItemIndex, positionMs) else super.seekTo(mediaItemIndex, positionMs)
    }

    override fun seekToDefaultPosition() {
        if (!outdated) super.seekToDefaultPosition()
    }

    override fun getAvailableCommands(): Player.Commands {
        val base = super.getAvailableCommands()
        if (wrappedPlayer.mediaItemCount == 0) return base
        return base.buildUpon().addAll(*SKIPS).build()
    }

    override fun isCommandAvailable(command: Int): Boolean =
        (command in SKIPS && wrappedPlayer.mediaItemCount > 0) || super.isCommandAvailable(command)

    private companion object {
        val SKIPS = intArrayOf(
            Player.COMMAND_SEEK_BACK,
            Player.COMMAND_SEEK_FORWARD,
            Player.COMMAND_SEEK_TO_NEXT,
            Player.COMMAND_SEEK_TO_PREVIOUS,
            Player.COMMAND_SEEK_TO_NEXT_MEDIA_ITEM,
            Player.COMMAND_SEEK_TO_PREVIOUS_MEDIA_ITEM,
        )
    }
}
