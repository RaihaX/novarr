package au.com.atomicinsights.novarr.playback

import android.content.Context
import android.os.Handler
import android.os.Looper
import android.speech.tts.TextToSpeech
import android.speech.tts.UtteranceProgressListener
import android.speech.tts.Voice
import java.util.Locale
import kotlin.coroutines.resume
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withTimeoutOrNull
import au.com.atomicinsights.novarr.domain.SpeechVoice

/** What read-aloud needs of a speech engine. Everything, [listener] included, is on the main thread. */
interface SpeechEngine {
    enum class Readiness { READY, NO_ENGINE, NO_VOICE }

    interface Listener {
        /** Character [start] of utterance [id]'s text is being spoken (not every engine says). */
        fun onReached(id: String, start: Int)
        fun onDone(id: String)
        fun onFailed(id: String, network: Boolean)
    }

    var listener: Listener?

    /** The most characters one [speak] may carry. */
    val maxLength: Int

    /** Connects if needed and takes [voice], or without one (or when it is gone) the system's default for [language]. */
    suspend fun prepare(language: String, voice: String?): Readiness

    /** The installed voices for [language]; empty until [prepare]d. */
    fun voices(language: String): List<SpeechVoice>

    /** Speaks [text] now, in place of anything being spoken. False: the engine refused. */
    fun speak(id: String, text: String, speed: Float): Boolean
    fun stop()

    /** Lets the engine go; the next [prepare] connects again. */
    fun release()
}

/** Android's own text-to-speech, whichever engine the device is set to. */
class AndroidSpeechEngine(private val context: Context) : SpeechEngine {
    private val main = Handler(Looper.getMainLooper())
    private var connected: TextToSpeech? = null

    override var listener: SpeechEngine.Listener? = null
    override val maxLength: Int get() = TextToSpeech.getMaxSpeechInputLength()

    /** One preparation at a time, so two never connect two engines. */
    private val preparing = Mutex()

    override suspend fun prepare(language: String, voice: String?): SpeechEngine.Readiness = preparing.withLock {
        val tts = connected ?: connect() ?: return@withLock SpeechEngine.Readiness.NO_ENGINE
        val installed = installed(tts, language)
        val chosen = installed.firstOrNull { it.name == voice }
            // The system default, unless the device speaks another language than the chapter's.
            ?: runCatching { tts.defaultVoice }.getOrNull()?.takeIf { default -> installed.any { it.name == default.name } }
        if (chosen != null && tts.setVoice(chosen) == TextToSpeech.SUCCESS) return@withLock SpeechEngine.Readiness.READY
        val device = Locale.getDefault()
        val locale = if (device.language == language) device else Locale.forLanguageTag(language)
        if (tts.setLanguage(locale) >= TextToSpeech.LANG_AVAILABLE) SpeechEngine.Readiness.READY else SpeechEngine.Readiness.NO_VOICE
    }

    private suspend fun connect(): TextToSpeech? {
        var tts: TextToSpeech? = null
        val status = withTimeoutOrNull(CONNECT_MS) {
            suspendCancellableCoroutine { waiting ->
                // Posted: without any engine the answer comes from inside the constructor.
                tts = TextToSpeech(context) { status -> main.post { if (waiting.isActive) waiting.resume(status) } }
            }
        }
        val engine = tts
        if (engine == null || status != TextToSpeech.SUCCESS) {
            engine?.shutdown()
            return null
        }
        engine.setAudioAttributes(SpeechAudio.ATTRIBUTES)
        engine.setOnUtteranceProgressListener(progress)
        connected = engine
        return engine
    }

    private val progress = object : UtteranceProgressListener() {
        override fun onStart(id: String) = Unit
        override fun onRangeStart(id: String, start: Int, end: Int, frame: Int) = tell { onReached(id, start) }
        override fun onDone(id: String) = tell { onDone(id) }

        @Deprecated("Deprecated in Java")
        override fun onError(id: String) = tell { onFailed(id, network = false) }
        override fun onError(id: String, errorCode: Int) = tell {
            onFailed(id, network = errorCode == TextToSpeech.ERROR_NETWORK || errorCode == TextToSpeech.ERROR_NETWORK_TIMEOUT)
        }

        private fun tell(what: SpeechEngine.Listener.() -> Unit) {
            main.post { listener?.what() }
        }
    }

    private fun installed(tts: TextToSpeech, language: String): List<Voice> =
        // Some engines throw here, or answer null.
        runCatching { tts.voices.orEmpty().filterNotNull() }.getOrDefault(emptyList())
            .filter { speaks(it.locale, language) && TextToSpeech.Engine.KEY_FEATURE_NOT_INSTALLED !in it.features.orEmpty() }

    /** Some engines name languages by their three-letter codes. */
    private fun speaks(locale: Locale, language: String): Boolean =
        locale.language == language ||
            runCatching { locale.isO3Language == Locale.forLanguageTag(language).isO3Language }.getOrDefault(false)

    override fun voices(language: String): List<SpeechVoice> {
        val tts = connected ?: return emptyList()
        return installed(tts, language)
            .map { SpeechVoice(it.name, it.locale.displayCountry.ifBlank { it.locale.displayLanguage }, it.isNetworkConnectionRequired) }
            .sortedWith(compareBy({ it.region }, { it.needsInternet }, { it.name }))
    }

    override fun speak(id: String, text: String, speed: Float): Boolean {
        val tts = connected ?: return false
        tts.setSpeechRate(speed)
        return tts.speak(text, TextToSpeech.QUEUE_FLUSH, null, id) == TextToSpeech.SUCCESS
    }

    override fun stop() {
        connected?.stop()
    }

    override fun release() {
        connected?.shutdown()
        connected = null
    }

    private companion object {
        const val CONNECT_MS = 10_000L
    }
}
