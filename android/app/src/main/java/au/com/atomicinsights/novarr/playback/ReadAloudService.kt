package au.com.atomicinsights.novarr.playback

import android.app.PendingIntent
import android.content.Intent
import android.os.Bundle
import android.os.Looper
import androidx.annotation.OptIn
import androidx.media3.common.MediaItem
import androidx.media3.common.MediaMetadata
import androidx.media3.common.Player
import androidx.media3.common.SimpleBasePlayer
import androidx.media3.common.util.UnstableApi
import androidx.media3.session.CommandButton
import androidx.media3.session.DefaultMediaNotificationProvider
import androidx.media3.session.MediaSession
import androidx.media3.session.MediaSessionService
import androidx.media3.session.SessionCommand
import androidx.media3.session.SessionError
import androidx.media3.session.SessionResult
import com.google.common.util.concurrent.Futures
import com.google.common.util.concurrent.ListenableFuture
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.NovarrApplication
import au.com.atomicinsights.novarr.R
import au.com.atomicinsights.novarr.RootActivity

/**
 * Keeps read-aloud going with the screen off or another app in front: a
 * foreground service of the audiobook player's own type (mediaPlayback),
 * with a media notification and lock-screen, headset and Bluetooth controls.
 * The speaking itself is [ReadAloudModel]'s; this shows it as a player.
 *
 * Apart from [PlaybackService], whose session is the audiobook's (and the
 * car's). In the manifest it must not answer the media services' intents:
 * Media3's MediaButtonReceiver allows one service per app that does.
 */
@OptIn(UnstableApi::class)
class ReadAloudService : MediaSessionService() {
    private var session: MediaSession? = null
    private var watcher: Job? = null

    private val model get() = (application as NovarrApplication).model

    override fun onCreate() {
        super.onCreate()
        // Its own id: the audiobook player's notification has Media3's default one.
        setMediaNotificationProvider(
            DefaultMediaNotificationProvider.Builder(this).setNotificationId(NOTIFICATION_ID).build()
                .apply { setSmallIcon(R.drawable.ic_notification) },
        )
        val readAloud = model.readAloud
        val player = SpeechPlayer(readAloud)
        // Back to the app as it was left, which is in the reader.
        val open = Intent(this, RootActivity::class.java)
            .setAction(Intent.ACTION_MAIN)
            .addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP)
        val created = MediaSession.Builder(this, player)
            .setId("novarr-read-aloud")
            .setSessionActivity(PendingIntent.getActivity(this, 0, open, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT))
            .setCallback(Callback())
            .setMediaButtonPreferences(
                listOf(
                    CommandButton.Builder(CommandButton.ICON_STOP)
                        .setDisplayName("Stop read-aloud")
                        .setSessionCommand(STOP)
                        .setSlots(CommandButton.SLOT_OVERFLOW)
                        .build(),
                ),
            )
            .build()
        session = created
        addSession(created)
        watcher = model.scope.launch {
            readAloud.state.collect { state ->
                player.changed()
                if (state == null) stopSelf()
            }
        }
    }

    override fun onGetSession(controllerInfo: MediaSession.ControllerInfo): MediaSession? = session

    /** Swiped away from Recents: the reader is gone, and read-aloud with it (as leaving the website's page). */
    override fun onTaskRemoved(rootIntent: Intent?) {
        model.readAloud.stop()
        stopSelf()
    }

    override fun onDestroy() {
        watcher?.cancel()
        session?.run {
            player.release()
            release()
        }
        session = null
        super.onDestroy()
    }

    private inner class Callback : MediaSession.Callback {
        override fun onConnectAsync(session: MediaSession, controller: MediaSession.ControllerInfo): ListenableFuture<MediaSession.ConnectionResult> =
            Futures.immediateFuture(
                MediaSession.ConnectionResult.accept(
                    MediaSession.ConnectionResult.DEFAULT_SESSION_COMMANDS.buildUpon().add(STOP).build(),
                    MediaSession.ConnectionResult.DEFAULT_PLAYER_COMMANDS,
                ),
            )

        override fun onCustomCommand(
            session: MediaSession,
            controller: MediaSession.ControllerInfo,
            customCommand: SessionCommand,
            args: Bundle,
        ): ListenableFuture<SessionResult> {
            if (customCommand.customAction != STOP.customAction) return Futures.immediateFuture(SessionResult(SessionError.ERROR_NOT_SUPPORTED))
            model.readAloud.stop()
            return Futures.immediateFuture(SessionResult(SessionResult.RESULT_SUCCESS))
        }
    }

    private companion object {
        const val NOTIFICATION_ID = 1002
        val STOP = SessionCommand("au.com.atomicinsights.novarr.STOP_READ_ALOUD", Bundle.EMPTY)
    }
}

/** Read-aloud as Media3 sees it: one item (the chapter) of unknown length, played and paused. */
@OptIn(UnstableApi::class)
private class SpeechPlayer(private val readAloud: ReadAloudModel) : SimpleBasePlayer(Looper.getMainLooper()) {
    fun changed() = invalidateState()

    override fun getState(): State {
        val now = readAloud.state.value
        val state = State.Builder().setAvailableCommands(COMMANDS)
        if (now == null) return state.setPlaybackState(Player.STATE_IDLE).build()
        // As the website's: the chapter, and the series as both artist and album.
        val metadata = MediaMetadata.Builder().setTitle(now.title).setArtist(now.series).setAlbumTitle(now.series).build()
        val item = MediaItem.Builder().setMediaId("chapter:${now.chapterId}").setMediaMetadata(metadata).build()
        return state
            .setPlaylist(listOf(MediaItemData.Builder(now.chapterId).setMediaItem(item).build()))
            .setPlaybackState(if (now.loading) Player.STATE_BUFFERING else Player.STATE_READY)
            .setPlayWhenReady(now.playing, Player.PLAY_WHEN_READY_CHANGE_REASON_USER_REQUEST)
            .build()
    }

    override fun handleSetPlayWhenReady(playWhenReady: Boolean): ListenableFuture<*> = done { if (playWhenReady) readAloud.resume() else readAloud.pause() }

    override fun handleStop(): ListenableFuture<*> = done { readAloud.stop() }

    override fun handleRelease(): ListenableFuture<*> = done { }

    /** "Next" and "previous" come here although there is only one item. */
    override fun handleSeek(mediaItemIndex: Int, positionMs: Long, seekCommand: Int): ListenableFuture<*> = done {
        when (seekCommand) {
            Player.COMMAND_SEEK_TO_NEXT, Player.COMMAND_SEEK_TO_NEXT_MEDIA_ITEM -> readAloud.nextChapter()
            Player.COMMAND_SEEK_TO_PREVIOUS, Player.COMMAND_SEEK_TO_PREVIOUS_MEDIA_ITEM -> readAloud.previousChapter()
            else -> Unit
        }
    }

    private fun done(action: () -> Unit): ListenableFuture<*> {
        action()
        return Futures.immediateVoidFuture()
    }

    private companion object {
        val COMMANDS: Player.Commands = Player.Commands.Builder()
            .addAll(
                Player.COMMAND_PLAY_PAUSE,
                Player.COMMAND_STOP,
                Player.COMMAND_RELEASE,
                Player.COMMAND_SEEK_TO_NEXT,
                Player.COMMAND_SEEK_TO_PREVIOUS,
                Player.COMMAND_GET_CURRENT_MEDIA_ITEM,
                Player.COMMAND_GET_TIMELINE,
                Player.COMMAND_GET_METADATA,
            )
            .build()
    }
}
