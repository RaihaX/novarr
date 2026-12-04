package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.AudiobookRef

/**
 * How a book with several audiobooks names them (the novel screen's buttons).
 * Pure, so the wording is tested without Compose.
 */
object AudiobookParts {
    /** "Audiobook · 3 parts": the heading above the buttons. */
    fun heading(count: Int): String = "Audiobook · $count parts"

    /**
     * The part's name: its own title, or "Part N" (N counted from 1 by its
     * [position] in the book's list, from 0) when it has none.
     */
    fun name(part: AudiobookRef, position: Int): String =
        part.title?.trim()?.takeIf { it.isNotEmpty() } ?: "Part ${position + 1}"

    /** "Sunreach · 6 h"; the name alone when the length is not known (0). */
    fun buttonLabel(part: AudiobookRef, position: Int): String {
        val name = name(part, position)
        return if (part.durationMs > 0) "$name · ${ListeningSync.length(part.durationMs)}" else name
    }

    /** What TalkBack reads for the button: "Listen to Sunreach, 6 hours". */
    fun spokenLabel(part: AudiobookRef, position: Int): String {
        val name = name(part, position)
        return if (part.durationMs > 0) "Listen to $name, ${spokenLength(part.durationMs)}" else "Listen to $name"
    }

    /** A length in words, rounded to the minute like [ListeningSync.length]: "6 hours 30 minutes", "1 minute". */
    fun spokenLength(ms: Long): String {
        val minutes = (ms.coerceAtLeast(0) + 30_000) / 60_000
        val h = minutes / 60
        val m = minutes % 60
        fun unit(n: Long, word: String) = if (n == 1L) "1 $word" else "$n ${word}s"
        return when {
            h == 0L -> unit(m, "minute")
            m == 0L -> unit(h, "hour")
            else -> "${unit(h, "hour")} ${unit(m, "minute")}"
        }
    }
}
