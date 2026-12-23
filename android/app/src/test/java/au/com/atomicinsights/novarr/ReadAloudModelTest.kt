package au.com.atomicinsights.novarr

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.ReadAloud
import au.com.atomicinsights.novarr.domain.ReadAloudPrefs
import au.com.atomicinsights.novarr.domain.SpeechVoice
import au.com.atomicinsights.novarr.playback.ReadAloudModel
import au.com.atomicinsights.novarr.playback.ReadAloudReader
import au.com.atomicinsights.novarr.playback.SpeechAudio
import au.com.atomicinsights.novarr.playback.SpeechEngine

/** Read-aloud from start to end with a silent engine: the paragraphs, the chapters, and other sound. */
@OptIn(ExperimentalCoroutinesApi::class)
class ReadAloudModelTest {
    private class Engine : SpeechEngine {
        override var listener: SpeechEngine.Listener? = null
        override var maxLength = 4000
        var readiness = SpeechEngine.Readiness.READY
        var connecting: CompletableDeferred<Unit>? = null
        var accepts = true
        val said = mutableListOf<String>()
        var id = ""
        var speed = 0f
        var voice: String? = "unset"
        var released = 0
        var stops = 0

        override suspend fun prepare(language: String, voice: String?): SpeechEngine.Readiness {
            connecting?.await()
            this.voice = voice
            return readiness
        }

        override fun voices(language: String) = listOf(SpeechVoice("v1", "Australia", false))
        override fun speak(id: String, text: String, speed: Float): Boolean {
            this.id = id
            this.speed = speed
            said += text
            return accepts
        }

        override fun stop() { stops++ }
        override fun release() { released++ }
        fun done() = listener!!.onDone(id)
    }

    private class Audio : SpeechAudio {
        override var onTaken: ((Boolean) -> Unit)? = null
        override var onFree: (() -> Unit)? = null
        var free = true
        var held = false
        override fun take() = free.also { held = it }
        override fun giveBack() { held = false }
    }

    private class Reader(override var nextReady: Boolean = false, override var previousRead: Boolean = false) : ReadAloudReader {
        val places = mutableListOf<Int>()
        var finished = 0
        val opened = mutableListOf<String>()
        override fun spoken(paragraph: Int) { places += paragraph }
        override fun finished() { finished++ }
        override fun openNext() { opened += "next" }
        override fun openPrevious() { opened += "previous" }
    }

    private val engine = Engine()
    private val audio = Audio()
    private val reader = Reader()
    private val audiobook = MutableStateFlow(false)
    private var prefs = ReadAloudPrefs()
    private var started = 0

    private fun TestScope.model() = ReadAloudModel(
        backgroundScope, engine, audio,
        loadPrefs = { prefs },
        savePrefs = { prefs = it },
        audiobookPlaying = audiobook,
        pauseAudiobook = { audiobook.value = false },
        onStarted = { started++ },
    ).also { runCurrent() }

    private fun chapter(id: Int, vararg paragraphs: String) = ReadAloudModel.Chapter(id, "Chapter $id", "A series", paragraphs.toList())

    private fun TestScope.started(paragraph: Int = 0): ReadAloudModel = model().also {
        it.start(reader, chapter(1, "One.", "", "Two. More of two.", "Three."), paragraph)
        runCurrent()
    }

    @Test
    fun readsParagraphByParagraphAndKeepsThePlace() = runTest {
        prefs = ReadAloudPrefs(1.25f, "v1")
        val model = started(paragraph = 1)
        assertEquals(listOf("Two. More of two."), engine.said)
        assertEquals(1.25f, engine.speed)
        assertEquals("v1", engine.voice)
        assertEquals("Paragraph 2 of 3", model.state.value?.status)
        engine.done()
        assertEquals(listOf(2, 3), reader.places)
        assertEquals(3, model.state.value?.paragraph)
        assertEquals(1, started)
        // The last one: the chapter is finished, and there is nothing after it.
        engine.done()
        assertEquals(1, reader.finished)
        assertNull(model.state.value)
        assertFalse(audio.held)
        assertEquals(1, engine.released)
    }

    @Test
    fun carriesOnIntoTheNextChapterFromItsStart() = runTest {
        reader.nextReady = true
        val model = started(paragraph = 3)
        engine.done()
        assertEquals(1, reader.finished)
        assertEquals(listOf("next"), reader.opened)
        assertEquals("Loading the next chapter…", model.state.value?.status)
        // Nothing is spoken, or moves, until it is there.
        model.nextParagraph()
        model.previousParagraph()
        assertEquals(listOf("Three."), engine.said)
        model.chapterReady(reader, chapter(2, "", "Four."))
        assertEquals("Four.", engine.said.last())
        assertEquals(listOf(3, 1), reader.places)
        assertEquals(2, model.state.value?.chapterId)
        assertEquals(ReadAloudModel.Place(2, 1, 0), model.place.value)
    }

    @Test
    fun aPauseWhileTheNextChapterLoadsHolds() = runTest {
        reader.nextReady = true
        val model = started(paragraph = 3)
        engine.done()
        model.pause()
        model.chapterReady(reader, chapter(2, "Four."))
        assertEquals(listOf("Three."), engine.said)
        model.resume()
        assertEquals("Four.", engine.said.last())
    }

    @Test
    fun aNextChapterWithNothingToReadEndsIt() = runTest {
        reader.nextReady = true
        val model = started(paragraph = 3)
        engine.done()
        model.chapterReady(reader, chapter(2))
        assertNull(model.state.value)
    }

    @Test
    fun aPauseGoesOnFromItsSentence() = runTest {
        val model = started(paragraph = 2)
        engine.listener!!.onReached(engine.id, 9)
        assertEquals(9, model.place.value?.offset)
        val stopped = engine.id
        model.togglePlay()
        assertFalse(audio.held)
        // What the engine still says about the one it was stopped in moves nothing.
        engine.listener!!.onDone(stopped)
        engine.listener!!.onFailed(stopped, network = false)
        assertEquals(false, model.state.value?.playing)
        model.togglePlay()
        assertEquals("More of two.", engine.said.last())
        engine.done()
        assertEquals("Three.", engine.said.last())
    }

    @Test
    fun previousAndNextParagraph() = runTest {
        val model = started(paragraph = 2)
        model.previousParagraph()
        model.previousParagraph()
        assertEquals(listOf("Two. More of two.", "One.", "One."), engine.said)
        model.pause()
        model.nextParagraph()
        // Paused: it moves without speaking.
        assertEquals(3, engine.said.size)
        assertEquals(listOf(2, 0, 0, 2), reader.places)
        model.resume()
        assertEquals("Two. More of two.", engine.said.last())
    }

    @Test
    fun aNewSpeedStartsTheParagraphAgainAndIsKept() = runTest {
        val model = started(paragraph = 2)
        engine.listener!!.onReached(engine.id, 9)
        model.setSpeed(1.5f)
        runCurrent()
        assertEquals(listOf("Two. More of two.", "Two. More of two."), engine.said)
        assertEquals(1.5f, engine.speed)
        model.setVoice("v1")
        runCurrent()
        assertEquals("v1", engine.voice)
        assertEquals(3, engine.said.size)
        assertEquals(ReadAloudPrefs(1.5f, "v1"), prefs)
    }

    @Test
    fun aLongParagraphIsSpokenInPieces() = runTest {
        engine.maxLength = 8
        started(paragraph = 2)
        engine.done()
        engine.done()
        assertEquals(listOf("Two. ", "More of", "two."), engine.said)
        assertEquals(listOf(2), reader.places)
    }

    @Test
    fun aCallPausesItAndItsEndGoesOn() = runTest {
        val model = started()
        audio.onTaken!!(true)
        assertEquals(false, model.state.value?.playing)
        audio.onFree!!()
        assertEquals(true, model.state.value?.playing)
        // Paused by hand during the call: it stays paused.
        audio.onTaken!!(true)
        model.pause()
        audio.onFree!!()
        assertEquals(false, model.state.value?.playing)
    }

    @Test
    fun unpluggedHeadphonesPauseItForGood() = runTest {
        val model = started()
        audio.onTaken!!(false)
        audio.onFree!!()
        assertEquals(false, model.state.value?.playing)
        assertFalse(audio.held)
    }

    @Test
    fun startedDuringACallItWaitsPaused() = runTest {
        audio.free = false
        val model = started()
        assertEquals(emptyList<String>(), engine.said)
        assertEquals(false, model.state.value?.playing)
        assertEquals(ReadAloud.SOUND_BUSY, model.message.value)
    }

    @Test
    fun onlyOneOfItAndAnAudiobookPlays() = runTest {
        audiobook.value = true
        val model = started()
        assertFalse(audiobook.value)
        assertEquals(true, model.state.value?.playing)
        audiobook.value = true
        runCurrent()
        assertNull(model.state.value)
    }

    @Test
    fun withoutAnEngineOrAVoiceItSaysSo() = runTest {
        engine.readiness = SpeechEngine.Readiness.NO_ENGINE
        val model = started()
        assertNull(model.state.value)
        assertEquals(ReadAloud.NO_ENGINE, model.message.value)
        engine.readiness = SpeechEngine.Readiness.NO_VOICE
        model.start(reader, chapter(1, "One."), 0)
        assertNull(model.message.value)
        runCurrent()
        assertEquals(ReadAloud.noVoice("en"), model.message.value)
    }

    @Test
    fun aVoiceThatFailsStopsIt() = runTest {
        val model = started()
        engine.listener!!.onFailed(engine.id, network = true)
        assertNull(model.state.value)
        assertEquals(ReadAloud.NEEDS_INTERNET, model.message.value)
        engine.accepts = false
        model.start(reader, chapter(1, "One."), 0)
        runCurrent()
        assertEquals(ReadAloud.FAILED, model.message.value)
    }

    @Test
    fun stoppedWhileTheEngineConnectsItStaysStopped() = runTest {
        val connecting = CompletableDeferred<Unit>().also { engine.connecting = it }
        val model = started()
        model.stop()
        val before = engine.released
        connecting.complete(Unit)
        runCurrent()
        assertEquals(emptyList<String>(), engine.said)
        assertNull(model.state.value)
        assertEquals(before + 1, engine.released)
    }

    @Test
    fun onlyItsOwnReaderEndsIt() = runTest {
        val model = started()
        model.leave(Reader())
        assertTrue(model.state.value != null)
        model.leave(reader)
        assertNull(model.state.value)
    }

    @Test
    fun theLockScreenMovesByChapter() = runTest {
        val model = started(paragraph = 3)
        model.nextChapter()
        assertEquals(emptyList<String>(), reader.opened)
        model.pause()
        // No chapter before this one was read: this one from its start, speaking.
        model.previousChapter()
        assertEquals("One.", engine.said.last())
        reader.nextReady = true
        model.nextChapter()
        model.chapterReady(reader, chapter(2, "Four."))
        reader.previousRead = true
        model.previousChapter()
        assertEquals(listOf("next", "previous"), reader.opened)
    }

    @Test
    fun nothingToReadDoesNotStart() = runTest {
        val model = model()
        model.start(reader, chapter(1, " "), 0)
        assertNull(model.state.value)
        assertEquals(0, started)
    }
}
