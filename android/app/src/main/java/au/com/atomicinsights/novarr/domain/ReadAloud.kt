package au.com.atomicinsights.novarr.domain

import java.text.BreakIterator
import java.util.Locale
import kotlin.math.abs

/** Read-aloud's device-wide choices: the voice's speed, and its name (null: the system default). */
data class ReadAloudPrefs(val speed: Float = 1f, val voice: String? = null)

/** One of the system's voices. [name] is the engine's own id, remembered as the choice; [region] is shown. */
data class SpeechVoice(val name: String, val region: String, val needsInternet: Boolean)

/**
 * Read-aloud's rules, the website's (resources/js/reader/tts.js): what is
 * spoken, where it starts and carries on, and what comes after each
 * paragraph. Pure: the speech engine and the reader are playback.ReadAloudModel's.
 */
object ReadAloud {
    /**
     * The chapters' language. The server doesn't say what language a chapter
     * is in, and the website speaks in its page's language, which is English.
     */
    const val LANGUAGE = "en"

    /** The website's "Voice speed" choices. */
    val SPEEDS = listOf(0.8f, 1f, 1.25f, 1.5f)

    fun validSpeed(speed: Float?): Float = SPEEDS.firstOrNull { speed != null && abs(it - speed) < 0.01f } ?: 1f

    /** "0.8×", "1×", "1.25×". */
    fun speedLabel(speed: Float): String = (if (speed % 1f == 0f) speed.toInt().toString() else speed.toString()) + "×"

    /** A chapter as it is spoken: its paragraphs with something in them, in order. A position counts only those. */
    class Script(private val paragraphs: List<String>) {
        private val spoken = paragraphs.indices.filter { paragraphs[it].isNotBlank() }

        val count: Int get() = spoken.size

        /** The chapter's paragraph at [position]. */
        fun paragraphAt(position: Int): Int = spoken[position]
        fun textAt(position: Int): String = paragraphs[spoken[position]]

        /** Where to start with [paragraph] the first on screen: it, or the next one with text (else the last). Null: nothing to read. */
        fun positionFrom(paragraph: Int): Int? = when {
            spoken.isEmpty() -> null
            else -> spoken.indexOfFirst { it >= paragraph }.takeIf { it >= 0 } ?: (spoken.size - 1)
        }
    }

    /** Characters [from] until [end] of a paragraph, handed to the engine in one go. */
    data class Piece(val from: Int, val text: String) {
        val end: Int get() = from + text.length
    }

    /**
     * What to speak of [paragraph] from character [from] on: the rest of it,
     * or, when that is over the engine's [limit], as many whole sentences as
     * fit (else whole words, else characters). Null when nothing is left.
     */
    fun piece(paragraph: String, from: Int, limit: Int): Piece? {
        var start = from.coerceIn(0, paragraph.length)
        while (start < paragraph.length && paragraph[start].isWhitespace()) start++
        if (start == paragraph.length) return null
        val furthest = start + limit.coerceAtLeast(2)
        if (furthest >= paragraph.length) return Piece(start, paragraph.substring(start))
        val sentence = sentences(paragraph).let { if (it.isBoundary(furthest)) furthest else it.preceding(furthest) }
        val end = when {
            sentence > start -> sentence
            else -> paragraph.lastIndexOf(' ', furthest - 1).takeIf { it > start }
                // Never between the two halves of one character (an emoji).
                ?: if (paragraph[furthest - 1].isHighSurrogate()) furthest - 1 else furthest
        }
        return Piece(start, paragraph.substring(start, end))
    }

    /**
     * Where to go on in [paragraph] after a pause at character [heard]: the
     * start of that sentence. (Android's engines can only stop; the
     * website's carries on mid-word.)
     */
    fun resumeAt(paragraph: String, heard: Int): Int {
        if (heard <= 0 || heard >= paragraph.length) return 0
        val sentences = sentences(paragraph)
        return if (sentences.isBoundary(heard)) heard else sentences.preceding(heard).coerceAtLeast(0)
    }

    private fun sentences(text: String): BreakIterator = BreakIterator.getSentenceInstance(Locale.ENGLISH).apply { setText(text) }

    sealed interface Next {
        data class Paragraph(val position: Int) : Next

        /** Carry on into the next chapter, from its first paragraph. */
        data object Chapter : Next

        /** The end: no next chapter, or the server hasn't downloaded it yet. */
        data object Stop : Next
    }

    /** What follows the paragraph at [position] of [count]. */
    fun after(position: Int, count: Int, nextChapterReady: Boolean): Next = when {
        position + 1 < count -> Next.Paragraph(position + 1)
        nextChapterReady -> Next.Chapter
        else -> Next.Stop
    }

    /** The place to report for a screen showing paragraphs [first] to [last]: the one being [spoken] while it is on screen. */
    fun placeOnScreen(first: Int, last: Int, spoken: Int?): Int = spoken?.takeIf { it in first..last } ?: first

    /** The voices' names in the list, in [voices]' order: "Australia", or "Australia 1", "Australia 2" when there are several. */
    fun voiceLabels(voices: List<SpeechVoice>): List<String> {
        val sizes = voices.groupingBy { it.region }.eachCount()
        val seen = HashMap<String, Int>()
        return voices.map { voice ->
            val number = seen.merge(voice.region, 1, Int::plus)
            if (sizes[voice.region] == 1) voice.region else "${voice.region} $number"
        }
    }

    // What the reader is told

    fun status(position: Int, count: Int, loading: Boolean): String =
        if (loading) "Loading the next chapter…" else "Paragraph ${position + 1} of $count"

    const val NO_ENGINE = "Text-to-speech is not supported on this device. Check Android's text-to-speech settings."
    const val NEEDS_INTERNET = "This voice needs the internet. Choose another voice, or try again when you're online."
    const val FAILED = "Read-aloud stopped: the voice couldn't read this paragraph."
    const val SOUND_BUSY = "Another app is using the sound. Try again when it has finished."

    fun noVoice(language: String): String =
        "No ${Locale.forLanguageTag(language).getDisplayLanguage(Locale.ENGLISH)} voice is installed. Add one in Android's text-to-speech settings."
}
