package au.com.atomicinsights.novarr.domain

import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Deferred
import kotlinx.coroutines.async
import kotlinx.coroutines.withTimeoutOrNull

/**
 * Asking the server where an audiobook was left before it starts to play
 * here: another device may have gone further, and the first position
 * recorded here would replace that (the latest write wins).
 *
 * A start waits for the answer for a short time only ([SavedCopyGrace]),
 * counted from when the question was asked. If the server is slower, the book
 * plays from the place known here while the question stays open, and its
 * positions are held back ([hold]) until the answer is in: then the book is
 * moved to the server's place if that is newer, or else recording carries on
 * ([keep]). A listener who goes somewhere themselves meanwhile has chosen:
 * the answer no longer moves the book ([stay]). One question per audiobook
 * at a time.
 *
 * Not thread-safe: everything here, and [scope], is on one thread (the main
 * thread in the app). [now] is a monotonic clock in ms.
 */
class PlaceChecks<T : Any>(private val scope: CoroutineScope, private val now: () -> Long) {
    /** The server's answer, and whether its place is newer than the one known here (so it was taken over). */
    class Answer<out T>(val value: T, val serverNewer: Boolean)

    /** One question to the server. */
    inner class Check internal constructor(private val startedAt: Long) {
        internal lateinit var job: Deferred<Answer<T>?>
        internal var holding = false

        /** The listener chose a place since it was asked: the answer moves nothing. */
        internal var stayed = false

        /** Records the newest position held back. */
        internal var kept: (() -> Unit)? = null

        /**
         * What the server said, once it has; null when it failed, or when it
         * takes longer than [limitMs] from the start of the check (null: no
         * limit). The check itself goes on then.
         */
        suspend fun answer(limitMs: Long?): T? {
            if (limitMs == null) job.join() else withTimeoutOrNull((startedAt + limitMs - now()).coerceAtLeast(0)) { job.join() }
            return answerSoFar()
        }

        /** What the server has said by now, if anything. */
        suspend fun answerSoFar(): T? = if (job.isCompleted && !job.isCancelled) job.await()?.value else null
    }

    private val running = mutableMapOf<Int, Check>()
    private val answeredAt = mutableMapOf<Int, Long>()

    /** Whether [audiobookId] must be checked before it starts to play ([playing]: it already is, and is left alone). */
    fun needed(audiobookId: Int, playing: Boolean): Boolean = needed(playing, answeredAt[audiobookId], now())

    /**
     * Asks about [audiobookId] with [ask] (null: the server didn't answer),
     * or gives the question already open. [ask] also moves the book, if it is
     * to be moved, so that is done before recording carries on.
     */
    fun check(audiobookId: Int, ask: suspend () -> Answer<T>?): Check {
        running[audiobookId]?.let { return it }
        val check = Check(now())
        running[audiobookId] = check
        // Lazily: on the main thread it would otherwise run before it is noted as running.
        check.job = scope.async(start = CoroutineStart.LAZY) {
            var answer: Answer<T>? = null
            try {
                answer = ask()
                answer
            } finally {
                // Whatever went wrong, recording carries on.
                settle(audiobookId, check, answer)
            }
        }
        check.job.start()
        return check
    }

    private fun settle(audiobookId: Int, check: Check, answer: Answer<T>?) {
        if (running[audiobookId] !== check) return
        running -= audiobookId
        if (answer != null) answeredAt[audiobookId] = now()
        // The server's newer place stands: what was held back is older news.
        if (answer?.serverNewer != true) check.kept?.invoke()
    }

    /** [audiobookId] starts to play: with the question still open, its positions are held back until it is answered. */
    fun hold(audiobookId: Int) {
        val check = running[audiobookId] ?: return
        if (!check.stayed && needed(audiobookId, playing = false)) check.holding = true
    }

    /**
     * The listener went to another place in [audiobookId] (a seek, a skip, a
     * mark): it stands, whatever the open question brings, and recording
     * carries on from it at once.
     */
    fun stay(audiobookId: Int) {
        val check = running[audiobookId] ?: return
        check.stayed = true
        check.holding = false
        check.kept = null
    }

    /** Whether the server's newer place may be taken over: not in a book that is [playing], unless held back for it. */
    fun mayMove(audiobookId: Int, playing: Boolean): Boolean =
        running[audiobookId]?.stayed != true && (!playing || holding(audiobookId))

    /** Whether positions of [audiobookId] are held back now. */
    fun holding(audiobookId: Int): Boolean = running[audiobookId]?.holding == true

    /** Instead of recording a position of [audiobookId] while [holding]: [record] is called if the place here stands. Only the newest counts. */
    fun keep(audiobookId: Int, record: () -> Unit) {
        running[audiobookId]?.kept = record
    }

    /** Forgets everything, open questions included (another server or account). */
    fun reset() {
        val open = running.values.toList()
        running.clear()
        answeredAt.clear()
        open.forEach { it.job.cancel() }
    }

    companion object {
        /** An answer this recent still counts. */
        const val RECENT_MS = 60_000L

        /** The rule: a book already playing is never checked; any other unless the server answered within [RECENT_MS]. */
        fun needed(playing: Boolean, answeredAt: Long?, now: Long): Boolean =
            !playing && (answeredAt == null || now - answeredAt > RECENT_MS)
    }
}
