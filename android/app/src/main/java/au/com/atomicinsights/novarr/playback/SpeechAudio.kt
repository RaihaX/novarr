package au.com.atomicinsights.novarr.playback

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioFormat
import android.media.AudioManager
import android.media.AudioTrack
import android.os.Handler
import android.os.Looper
import android.os.PowerManager
import androidx.core.content.ContextCompat

/**
 * Read-aloud's manners towards other sound, the ones ExoPlayer gives the
 * audiobook player: a speech engine only makes sound, so audio focus,
 * unplugged headphones and staying awake with the screen off are up to the app.
 */
interface SpeechAudio {
    /** Something else took the sound, or the headphones were unplugged. [forNow]: it gives it back ([onFree]), as a call does. */
    var onTaken: ((forNow: Boolean) -> Unit)?
    var onFree: (() -> Unit)?

    /** Before each piece of speech: takes the sound (if it isn't ours yet) and keeps the device awake. False: refused (a call). */
    fun take(): Boolean

    /** Paused or stopped: gives the sound back. */
    fun giveBack()

    companion object {
        val ATTRIBUTES: AudioAttributes by lazy {
            AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA).setContentType(AudioAttributes.CONTENT_TYPE_SPEECH).build()
        }
    }
}

class AndroidSpeechAudio(private val context: Context) : SpeechAudio {
    override var onTaken: ((forNow: Boolean) -> Unit)? = null
    override var onFree: (() -> Unit)? = null

    private val manager = context.getSystemService(AudioManager::class.java)
    private var ours = false
    private var listening = false

    private val request by lazy {
        AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN)
            .setAudioAttributes(SpeechAudio.ATTRIBUTES)
            // Speech under other sound can't be followed: paused, not made quieter.
            .setWillPauseWhenDucked(true)
            .setOnAudioFocusChangeListener({ change ->
                when (change) {
                    AudioManager.AUDIOFOCUS_GAIN -> {
                        ours = true
                        onFree?.invoke()
                    }
                    AudioManager.AUDIOFOCUS_LOSS -> taken(forNow = false)
                    AudioManager.AUDIOFOCUS_LOSS_TRANSIENT, AudioManager.AUDIOFOCUS_LOSS_TRANSIENT_CAN_DUCK -> taken(forNow = true)
                }
            }, Handler(Looper.getMainLooper()))
            .build()
    }

    /** The engine is silent between paragraphs and while a chapter loads, when nothing else keeps the CPU on. */
    private val awake by lazy {
        context.getSystemService(PowerManager::class.java)
            .newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "novarr:read-aloud")
            .apply { setReferenceCounted(false) }
    }

    /**
     * Silence, played for as long as the engine speaks. The speech itself
     * comes from the engine's own process, and Android sends a headset's
     * buttons to the app it last heard playing: without a sound of our own,
     * "pause" went to the audiobook player, which started the last audiobook.
     */
    private var silence: AudioTrack? = null

    private fun playSilence() {
        if (silence != null) return
        // Read-aloud works without it: a device that refuses the track only loses the headset's buttons.
        silence = runCatching {
            AudioTrack.Builder()
                .setAudioAttributes(SpeechAudio.ATTRIBUTES)
                .setAudioFormat(
                    AudioFormat.Builder().setSampleRate(SILENCE_RATE).setEncoding(AudioFormat.ENCODING_PCM_16BIT)
                        .setChannelMask(AudioFormat.CHANNEL_OUT_MONO).build(),
                )
                .setTransferMode(AudioTrack.MODE_STATIC)
                .setBufferSizeInBytes(SILENCE_RATE * Short.SIZE_BYTES)
                .build()
                .apply {
                    write(ShortArray(SILENCE_RATE), 0, SILENCE_RATE)
                    setLoopPoints(0, SILENCE_RATE, -1)
                    play()
                }
        }.getOrNull()
    }

    private fun stopSilence() {
        silence?.release()
        silence = null
    }

    private val unplugged = object : BroadcastReceiver() {
        override fun onReceive(context: Context, intent: Intent) {
            if (intent.action == AudioManager.ACTION_AUDIO_BECOMING_NOISY) onTaken?.invoke(false)
        }
    }

    private fun taken(forNow: Boolean) {
        ours = false
        stopSilence()
        if (awake.isHeld) awake.release()
        onTaken?.invoke(forNow)
    }

    override fun take(): Boolean {
        if (!ours) ours = manager.requestAudioFocus(request) == AudioManager.AUDIOFOCUS_REQUEST_GRANTED
        if (!ours) return false
        if (!listening) {
            ContextCompat.registerReceiver(context, unplugged, IntentFilter(AudioManager.ACTION_AUDIO_BECOMING_NOISY), ContextCompat.RECEIVER_NOT_EXPORTED)
            listening = true
        }
        awake.acquire(AWAKE_MS)
        playSilence()
        return true
    }

    override fun giveBack() {
        manager.abandonAudioFocusRequest(request)
        ours = false
        stopSilence()
        if (listening) {
            context.unregisterReceiver(unplugged)
            listening = false
        }
        if (awake.isHeld) awake.release()
    }

    private companion object {
        /** Renewed with each piece; longer than any takes to speak. */
        const val AWAKE_MS = 10 * 60_000L

        /** Samples a second of [silence], and its length: one second, repeated. */
        const val SILENCE_RATE = 8_000
    }
}
