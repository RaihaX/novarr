package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.AudiobookBookmark
import au.com.atomicinsights.novarr.store.WriteKind

/**
 * Audiobook bookmarks made on this device before the server has them, pure:
 * the list to show, and which server bookmark is one of ours.
 *
 * An unsent bookmark waits in the write queue under a negative id of its own
 * (the server's are positive). The server has no way to recognise a repeated
 * create, so one that was tried before without a clear answer is first looked
 * for among the server's bookmarks ([deliver]).
 */
object AudiobookBookmarks {
    /** The server's limits (AudiobookBookmark::MAX_NOTE, MAX_PER_AUDIOBOOK). */
    const val MAX_NOTE = 500
    const val MAX_PER_AUDIOBOOK = 500

    /** How far this device's clock may be ahead of the server's before a bookmark is no longer recognised as ours. */
    const val CLOCK_TOLERANCE_MS = 10 * 60 * 1000L

    fun isLocal(id: Int): Boolean = id < 0

    /**
     * A new bookmark as queued. Position and note are what the server will
     * store (never past the book's end; the note trimmed and within its
     * limit, null when empty), so [isSame] can compare them.
     */
    fun write(localId: Int, audiobookId: Int, positionMs: Long, durationMs: Long, note: String?, madeAt: Long): WriteKind.CreateBookmark {
        val end = if (durationMs > 0) durationMs else Long.MAX_VALUE
        return WriteKind.CreateBookmark(
            localId = localId,
            audiobookId = audiobookId,
            positionMs = positionMs.coerceIn(0, end),
            note = Highlights.clip(note.orEmpty(), MAX_NOTE).ifEmpty { null },
            madeAt = madeAt,
        )
    }

    /** An unsent bookmark as the list shows it. */
    fun local(write: WriteKind.CreateBookmark): AudiobookBookmark =
        AudiobookBookmark(write.localId, write.positionMs, write.note, ListeningSync.isoOf(write.madeAt))

    /**
     * Whether [server] is [write], delivered by a send whose answer was lost:
     * the same position and note, and not created before [write] was made (the
     * server's time is when it arrived, so any time later fits).
     */
    fun isSame(server: AudiobookBookmark, write: WriteKind.CreateBookmark): Boolean {
        if (server.positionMs != write.positionMs || server.noteOrNull?.trim() != write.note) return false
        val createdAt = server.createdAt?.let(ListeningSync::parseInstant) ?: return true
        return createdAt >= write.madeAt - CLOCK_TOLERANCE_MS
    }

    /**
     * Which of [unsent] the server turns out to have already, by local id.
     * Only ones that were tried can be there, and each server bookmark stands
     * for one of them at most.
     */
    fun landed(server: List<AudiobookBookmark>, unsent: List<WriteKind.CreateBookmark>): Map<Int, AudiobookBookmark> {
        val free = server.toMutableList()
        val found = mutableMapOf<Int, AudiobookBookmark>()
        for (write in unsent) {
            if (!write.tried) continue
            val match = free.firstOrNull { isSame(it, write) } ?: continue
            free -= match
            found[write.localId] = match
        }
        return found
    }

    /**
     * The list to show: [server]'s bookmarks and the [unsent] ones it doesn't
     * have, by position. At the same position the server's come first (oldest
     * first), then the unsent ones as made: a sent one gets the server's
     * highest id, so it keeps its place when that replaces the local one.
     * [answered]: local ids the server has answered for, still in the queue
     * for a moment.
     */
    fun shown(
        server: List<AudiobookBookmark>,
        unsent: List<WriteKind.CreateBookmark>,
        answered: Set<Int> = emptySet(),
    ): List<AudiobookBookmark> {
        val waiting = unsent.filter { it.localId !in answered }
        val landed = landed(server, waiting)
        return (server.sortedBy { it.id } + waiting.filter { it.localId !in landed }.map(::local))
            .distinctBy { it.id }
            .sortedBy { it.positionMs }
    }

    /**
     * The server's list as just fetched, corrected for what happened while it
     * was on its way: [sentSince] were accepted after it was asked for, and
     * [deleted] are gone.
     */
    fun refreshed(fresh: List<AudiobookBookmark>, sentSince: List<AudiobookBookmark>, deleted: Set<Int>): List<AudiobookBookmark> =
        (fresh + sentSince).distinctBy { it.id }.filter { it.id !in deleted }

    /**
     * Sends [write] and answers the server's bookmark (null: accepted, but
     * the answer couldn't be read). One tried before is looked for first in
     * what the server has ([onServer]), and only created when it isn't there.
     */
    suspend fun deliver(
        write: WriteKind.CreateBookmark,
        onServer: suspend () -> List<AudiobookBookmark>,
        create: suspend () -> AudiobookBookmark?,
    ): AudiobookBookmark? = (if (write.tried) onServer().firstOrNull { isSame(it, write) } else null) ?: create()
}
