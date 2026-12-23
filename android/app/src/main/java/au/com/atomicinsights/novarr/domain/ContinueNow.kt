package au.com.atomicinsights.novarr.domain

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.ChapterRef
import au.com.atomicinsights.novarr.api.ContinueItem
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.store.ListeningStore
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind

/**
 * What there is to continue outside the app (the home-screen widget and the
 * launcher shortcuts), decided from what this device already has. Pure.
 *
 * Reading is Home's Continue: the first item of the saved feed, its chapter
 * moved on by [ResumeRule] for what was read on this device. The app only
 * fetches the feed again when Home shows, so everything read since it was
 * saved is applied, sent or not, the way the server will: the series read
 * last comes first, and one now caught up on is left out.
 */
object ContinueNow {
    /** What to open: only ids, checked against what the device knows before anything opens. */
    @Serializable
    sealed interface Target {
        @Serializable
        @SerialName("reading")
        data class Reading(val novelId: Int, val chapterId: Int) : Target

        @Serializable
        @SerialName("listening")
        data class Listening(val audiobookId: Int) : Target
    }

    /** One thing to continue, as the widget words it. [percent] is 0..100, for the progress line. */
    @Serializable
    data class Card(val target: Target, val title: String, val detail: String, val coverUrl: String? = null, val percent: Int = 0) {
        val action: String get() = if (target is Target.Reading) CONTINUE_READING else CONTINUE_LISTENING
    }

    /** The latest of each (one shortcut each), and whichever was used last (the widget). */
    data class Choice(val reading: Card? = null, val listening: Card? = null, val latest: Card? = null)

    /** What the device knows about a series read since the feed was saved. */
    data class Series(val summary: NovelSummary?, val chapters: List<ChapterListItem>?)

    /** A card and when it was last used (epoch ms; null: unknown, which loses). */
    private data class Used(val card: Card, val at: Long?)

    const val CONTINUE_READING = "Continue reading"
    const val CONTINUE_LISTENING = "Continue listening"

    /**
     * An answer is saved a moment after it was asked for: what was recorded
     * this shortly before it still counts as newer. Applying a write the
     * answer already has changes nothing.
     */
    const val SAVE_SLACK_MS = 60_000L

    /** Whether something recorded at [recordedAt] may be missing from an answer saved at [savedAt] (null: none saved). */
    fun isSince(recordedAt: Long, savedAt: Long?): Boolean = savedAt == null || recordedAt >= savedAt - SAVE_SLACK_MS

    /** The series read (or marked read) in [writes], the latest first: the order the server gives Continue. */
    fun touched(writes: List<PendingWrite>): List<Int> =
        writes.filter { it.novelId != null && it.kind.isActivity }.sortedByDescending { it.recordedAt }.mapNotNull { it.novelId }.distinct()

    /** The server also counts "mark to here" and "mark all read": the reader is following that series. */
    private val WriteKind.isActivity: Boolean get() = movesPosition || (this is WriteKind.BulkRead && request.read)

    /**
     * @param feed the saved Home feed's Continue, in the server's order.
     * @param writes what this device recorded since it was saved, and anything not sent yet.
     * @param series what is known of each series in [writes].
     * @param listening the saved Continue listening.
     * @param listeningSavedAt when that was saved.
     * @param places this device's own listening places.
     * @param audiobooks audiobooks known here that [listening] lacks, by id.
     */
    fun choose(
        feed: List<ContinueItem>,
        writes: List<PendingWrite>,
        series: Map<Int, Series>,
        listening: List<AudiobookSummary> = emptyList(),
        listeningSavedAt: Long? = null,
        places: List<ListeningStore.Entry> = emptyList(),
        audiobooks: Map<Int, AudiobookSummary> = emptyMap(),
    ): Choice {
        val reading = reading(feed, writes, series)
        val listened = listening(listening, listeningSavedAt, places, audiobooks)
        val latest = listOfNotNull(reading, listened).maxByOrNull { it.at ?: Long.MIN_VALUE }
        return Choice(reading?.card, listened?.card, latest?.card)
    }

    private fun reading(feed: List<ContinueItem>, writes: List<PendingWrite>, series: Map<Int, Series>): Used? {
        val items = feed.associateBy { it.novel.id }
        for (id in (touched(writes) + feed.map { it.novel.id }).distinct()) {
            val own = writes.filter { it.novelId == id }.sortedBy { it.recordedAt }
            val item = resume(items[id], own, series[id]) ?: continue
            val readAt = own.filter { it.kind.isActivity }.maxOfOrNull { it.recordedAt }
            // lastReadAt counts finished chapters only: one half-read on another device is dated by its place.
            val server = listOfNotNull(item.novel.lastReadAt, item.novel.positionAt).mapNotNull(ListeningSync::parseInstant)
            return Used(card(item), (server + listOfNotNull(readAt)).maxOrNull())
        }
        return null
    }

    /** One series' Continue item with [writes] applied; null when it is caught up on, or too little is known here. */
    private fun resume(item: ContinueItem?, writes: List<PendingWrite>, series: Series?): ContinueItem? {
        val chapters = series?.chapters.orEmpty()
        // As Home does without the chapter list: the server's choice stands.
        if (writes.isEmpty() || chapters.isEmpty()) return item
        val start = item ?: run {
            // Not on the feed yet (just started): the same rule from what is known of the series.
            val summary = series?.summary ?: return null
            val chapter = chapters.firstOrNull { it.id == ResumeRule.resolve(chapters, summary.resumeChapterId, writes) } ?: return null
            ContinueItem(summary.copy(resumeChapterId = chapter.id), ChapterRef(chapter.id, chapter.label, chapter.chapter, chapter.book, chapter.downloaded))
        }
        val adjusted = ResumeRule.adjusted(start, chapters, writes)
        return adjusted.takeUnless { ResumeRule.isFinished(chapters, it.chapter.id, writes) }
    }

    private fun card(item: ContinueItem) = Card(
        target = Target.Reading(item.novel.id, item.chapter.id),
        title = item.novel.name,
        detail = item.chapter.title,
        coverUrl = item.novel.coverUrl,
        percent = item.novel.readPercent.coerceIn(0, 100),
    )

    private fun listening(
        saved: List<AudiobookSummary>,
        savedAt: Long?,
        places: List<ListeningStore.Entry>,
        known: Map<Int, AudiobookSummary>,
    ): Used? {
        val local = places.associateBy { it.record.audiobookId }
        // One the server's newer list lacks is finished on another device or gone.
        val onlyHere = places.filter { place -> saved.none { it.id == place.record.audiobookId } && (place.pending || isSince(place.record.recordedAt, savedAt)) }
            .mapNotNull { known[it.record.audiobookId] }
        return (saved + onlyHere).mapNotNull { book ->
            val record = local[book.id]?.record
            val state = AudiobookMarks.current(record, book.progress)
            if (!state.inProgress) return@mapNotNull null
            val at = listOfNotNull(record?.recordedAt, book.progress?.updatedAt?.let(ListeningSync::parseInstant)).maxOrNull()
            Used(card(book, state.positionMs), at)
        }.maxByOrNull { it.at ?: Long.MIN_VALUE }
    }

    private fun card(book: AudiobookSummary, positionMs: Long) = Card(
        target = Target.Listening(book.id),
        title = book.title,
        detail = listeningDetail(positionMs, book.durationMs),
        coverUrl = book.coverUrl,
        percent = percent(positionMs, book.durationMs),
    )

    /** "43% · 3 h 12 min left"; "Audiobook" when its length isn't known. */
    fun listeningDetail(positionMs: Long, durationMs: Long): String =
        if (durationMs <= 0) "Audiobook" else "${percent(positionMs, durationMs)}% · ${ListeningSync.length(durationMs - positionMs)} left"

    /** Never 100: that would be finished. */
    private fun percent(positionMs: Long, durationMs: Long): Int =
        if (durationMs <= 0) 0 else (positionMs.coerceAtLeast(0) * 100 / durationMs).toInt().coerceIn(0, 99)

    /** What a shortcut or the widget asked for: null unless every id it needs is a real one. */
    fun target(novelId: Int, chapterId: Int, audiobookId: Int): Target? = when {
        audiobookId > 0 -> Target.Listening(audiobookId)
        novelId > 0 && chapterId > 0 -> Target.Reading(novelId, chapterId)
        else -> null
    }
}
