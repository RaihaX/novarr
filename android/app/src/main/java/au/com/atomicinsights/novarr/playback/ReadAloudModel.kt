package au.com.atomicinsights.novarr.playback

import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.domain.ReadAloud
import au.com.atomicinsights.novarr.domain.ReadAloudPrefs
import au.com.atomicinsights.novarr.domain.SpeechVoice

/** The text reader a chapter is read aloud from: it keeps the place and opens chapters, on screen or not. */
interface ReadAloudReader {
    /** [paragraph] (of the chapter) is being read: the reading position. */
    fun spoken(paragraph: Int)

    /** The chapter was read to its end. */
    fun finished()

    /** There is a next chapter and it can be read. */
    val nextReady: Boolean

    /** The chapter before was read aloud too, in this go. */
    val previousRead: Boolean

    /** Opens that chapter at its start; [ReadAloudModel.chapterReady] when it is loaded, [ReadAloudModel.leave] when it can't be. */
    fun openNext()
    fun openPrevious()
}

/**
 * Read-aloud for the whole process: speaks a chapter's paragraphs one after
 * the other, the way the website's reader does (domain.ReadAloud has the
 * rules), and carries on into the next chapter. It belongs to the reader
 * that started it, and stops when that closes or goes to another chapter;
 * with the screen off or the app in the background it reads on
 * ([ReadAloudService] has the notification and lock-screen controls).
 *
 * Everything runs on the main thread ([scope]).
 */
class ReadAloudModel(
    private val scope: CoroutineScope,
    private val engine: SpeechEngine,
    private val audio: SpeechAudio,
    private val loadPrefs: suspend () -> ReadAloudPrefs,
    private val savePrefs: suspend (ReadAloudPrefs) -> Unit,
    /** Whether an audiobook is playing: one that starts stops read-aloud. */
    audiobookPlaying: Flow<Boolean>,
    private val pauseAudiobook: () -> Unit,
    /** Read-aloud started: brings up the notification. */
    private val onStarted: () -> Unit,
) {
    data class Chapter(val id: Int, val title: String, val series: String, val paragraphs: List<String>)

    data class State(
        val chapterId: Int,
        val title: String,
        val series: String,
        /** Counted over the paragraphs with text ([ReadAloud.Script]). */
        val position: Int,
        val count: Int,
        /** The chapter's paragraph being read. */
        val paragraph: Int,
        /** Speaking, or about to; false: paused. */
        val playing: Boolean = true,
        /** The next chapter is being opened. */
        val loading: Boolean = false,
        val speed: Float = 1f,
        val voice: String? = null,
        val voices: List<SpeechVoice> = emptyList(),
    ) {
        val status: String get() = ReadAloud.status(position, count, loading)
    }

    /** The character being spoken, for keeping a long paragraph's line in view. */
    data class Place(val chapterId: Int, val paragraph: Int, val offset: Int)

    private val _state = MutableStateFlow<State?>(null)

    /** Null: read-aloud is off. */
    val state: StateFlow<State?> = _state.asStateFlow()

    private val _place = MutableStateFlow<Place?>(null)
    val place: StateFlow<Place?> = _place.asStateFlow()

    /** Why read-aloud didn't start or stopped, for the reader to show once ([messageShown]). */
    private val _message = MutableStateFlow<String?>(null)
    val message: StateFlow<String?> = _message.asStateFlow()

    private var reader: ReadAloudReader? = null
    private var script = ReadAloud.Script(emptyList())

    /** The engine has its voice. */
    private var ready = false

    /** Bumped by every preparation and stop, so an older preparation's answer is ignored. */
    private var preparation = 0

    /** Where in the paragraph the next piece starts. */
    private var from = 0
    private var piece: ReadAloud.Piece? = null

    /** Only the utterance last handed to the engine may move things on: stopping one can still report it. */
    private var current: String? = null
    private var utterances = 0

    /** Paused by a call or the like, to carry on when that is over. */
    private var resumeWhenFree = false

    init {
        engine.listener = object : SpeechEngine.Listener {
            override fun onReached(id: String, start: Int) {
                val piece = piece
                if (id == current && piece != null) _place.update { it?.copy(offset = piece.from + start) }
            }

            override fun onDone(id: String) {
                if (id != current) return
                from = piece?.end ?: 0
                speak()
            }

            override fun onFailed(id: String, network: Boolean) {
                if (id == current) fail(if (network) ReadAloud.NEEDS_INTERNET else ReadAloud.FAILED)
            }
        }
        audio.onTaken = { forNow ->
            // A second loss while paused by the first (a call, then another app for good) can only end the wait.
            resumeWhenFree = forNow && (resumeWhenFree || _state.value?.playing == true)
            halt()
            if (!forNow) audio.giveBack()
        }
        audio.onFree = { if (resumeWhenFree) resume() }
        scope.launch { audiobookPlaying.distinctUntilChanged().collect { playing -> if (playing) stop() } }
    }

    // From the reader

    /** Reads [chapter] aloud from [paragraph], the first on screen. */
    fun start(reader: ReadAloudReader, chapter: Chapter, paragraph: Int) {
        val script = ReadAloud.Script(chapter.paragraphs)
        val position = script.positionFrom(paragraph) ?: return
        stop()
        pauseAudiobook()
        this.reader = reader
        this.script = script
        _message.value = null
        _state.value = State(chapter.id, chapter.title, chapter.series, position, script.count, script.paragraphAt(position))
        onStarted()
        go(position)
        val mine = ++preparation
        scope.launch {
            val prefs = loadPrefs()
            if (mine != preparation) return@launch
            _state.update { it?.copy(speed = prefs.speed, voice = prefs.voice) }
            prepare(prefs.voice)
        }
    }

    /** The chapter [ReadAloudReader.openNext] or [ReadAloudReader.openPrevious] asked for is open. */
    fun chapterReady(reader: ReadAloudReader, chapter: Chapter) {
        val now = _state.value ?: return
        if (this.reader !== reader || !now.loading) return
        script = ReadAloud.Script(chapter.paragraphs)
        val first = script.positionFrom(0) ?: return stop()
        _state.value = now.copy(chapterId = chapter.id, title = chapter.title, series = chapter.series, count = script.count, loading = false)
        go(first)
    }

    /** [reader] closed, or went somewhere read-aloud didn't take it. */
    fun leave(reader: ReadAloudReader) {
        if (this.reader === reader) stop()
    }

    fun messageShown() {
        _message.value = null
    }

    // Controls

    fun togglePlay() = if (_state.value?.playing == true) pause() else resume()

    fun pause() {
        resumeWhenFree = false
        halt()
        audio.giveBack()
    }

    fun resume() {
        val now = _state.value ?: return
        resumeWhenFree = false
        if (now.playing) return
        pauseAudiobook()
        _state.value = now.copy(playing = true)
        speak()
    }

    fun previousParagraph() {
        val now = _state.value?.takeUnless { it.loading } ?: return
        go((now.position - 1).coerceAtLeast(0))
    }

    fun nextParagraph() {
        if (_state.value?.loading == false) moveOn()
    }

    /** The lock screen's and a headset's "next": the next chapter, as on the website. */
    fun nextChapter() {
        if (_state.value?.loading == false && reader?.nextReady == true) {
            playing()
            openChapter { openNext() }
        }
    }

    /** "Previous": the chapter before if it was read aloud too, else this one from its start. */
    fun previousChapter() {
        if (_state.value?.loading != false) return
        playing()
        if (reader?.previousRead == true) openChapter { openPrevious() } else go(0)
    }

    /** Reading on in the new speed starts the paragraph again, as on the website. */
    fun setSpeed(speed: Float) {
        val now = _state.value ?: return
        val valid = ReadAloud.validSpeed(speed)
        _state.value = now.copy(speed = valid)
        save()
        if (now.playing && !now.loading) go(now.position)
    }

    /** [voice]: a [SpeechVoice.name], or null for the system default. */
    fun setVoice(voice: String?) {
        val now = _state.value ?: return
        _state.value = now.copy(voice = voice)
        save()
        hush()
        from = 0
        ready = false
        ++preparation
        scope.launch { prepare(voice) }
    }

    fun stop() {
        ++preparation
        reader = null
        resumeWhenFree = false
        if (_state.value == null) return
        hush()
        ready = false
        engine.release()
        audio.giveBack()
        _state.value = null
        _place.value = null
    }

    // Speaking

    private suspend fun prepare(voice: String?) {
        val mine = preparation
        val answer = engine.prepare(ReadAloud.LANGUAGE, voice)
        if (mine != preparation) {
            // Stopped while the engine was still connecting: nothing else lets it go.
            if (_state.value == null) engine.release()
            return
        }
        when (answer) {
            SpeechEngine.Readiness.NO_ENGINE -> fail(ReadAloud.NO_ENGINE)
            SpeechEngine.Readiness.NO_VOICE -> fail(ReadAloud.noVoice(ReadAloud.LANGUAGE))
            SpeechEngine.Readiness.READY -> {
                ready = true
                _state.update { it?.copy(voices = engine.voices(ReadAloud.LANGUAGE)) }
                speak()
            }
        }
    }

    /** Goes to the paragraph at [position], and speaks it unless paused. */
    private fun go(position: Int) {
        val now = _state.value ?: return
        hush()
        from = 0
        val paragraph = script.paragraphAt(position)
        _place.value = Place(now.chapterId, paragraph, 0)
        _state.value = now.copy(position = position, paragraph = paragraph)
        reader?.spoken(paragraph)
        speak()
    }

    /** The rest of the paragraph, or what comes after it. */
    private fun speak() {
        val now = _state.value ?: return
        if (!ready || !now.playing || now.loading) return
        val next = ReadAloud.piece(script.textAt(now.position), from, engine.maxLength) ?: return moveOn()
        if (!audio.take()) {
            _message.value = ReadAloud.SOUND_BUSY
            return pause()
        }
        piece = next
        val id = (++utterances).toString()
        current = id
        if (!engine.speak(id, next.text, now.speed)) fail(ReadAloud.FAILED)
    }

    private fun moveOn() {
        val now = _state.value ?: return
        val reader = reader ?: return
        when (val next = ReadAloud.after(now.position, now.count, reader.nextReady)) {
            is ReadAloud.Next.Paragraph -> go(next.position)
            ReadAloud.Next.Chapter -> {
                reader.finished()
                openChapter { openNext() }
            }
            ReadAloud.Next.Stop -> {
                reader.finished()
                stop()
            }
        }
    }

    private fun openChapter(open: ReadAloudReader.() -> Unit) {
        hush()
        _state.update { it?.copy(loading = true) }
        reader?.open()
    }

    /** Paused, to go on from the sentence that was being spoken. */
    private fun halt() {
        val now = _state.value?.takeIf { it.playing } ?: return
        hush()
        if (!now.loading) from = ReadAloud.resumeAt(script.textAt(now.position), maxOf(from, _place.value?.offset ?: 0))
        _state.value = now.copy(playing = false)
    }

    private fun playing() {
        resumeWhenFree = false
        if (_state.value?.playing == false) pauseAudiobook()
        _state.update { it?.copy(playing = true) }
    }

    private fun hush() {
        if (current == null) return
        current = null
        piece = null
        engine.stop()
    }

    private fun fail(message: String) {
        _message.value = message
        stop()
    }

    private fun save() {
        val now = _state.value ?: return
        scope.launch { savePrefs(ReadAloudPrefs(now.speed, now.voice)) }
    }
}
