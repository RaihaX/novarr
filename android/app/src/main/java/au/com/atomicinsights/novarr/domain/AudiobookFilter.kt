package au.com.atomicinsights.novarr.domain

import kotlinx.serialization.Serializable
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.domain.LibraryFilter.Active
import au.com.atomicinsights.novarr.domain.LibraryFilter.Fiction

/**
 * Pure logic of the Listen screen's filters, the audiobook twin of
 * [LibraryFilter] (same rules as iOS). The list itself is searched by the
 * server, a page at a time; these narrow what is loaded.
 */
object AudiobookFilter {
    private const val HOUR_MS = 3_600_000L

    /** From [fromMs] up to, not including, [toMs]. An unknown length (0) is in none. */
    enum class Length(val title: String, private val fromMs: Long, private val toMs: Long) {
        ALL("All", 0, Long.MAX_VALUE),
        UNDER_5("Under 5 hours", 1, 5 * HOUR_MS),
        FROM_5_TO_10("5 to 10 hours", 5 * HOUR_MS, 10 * HOUR_MS),
        FROM_10_TO_20("10 to 20 hours", 10 * HOUR_MS, 20 * HOUR_MS),
        OVER_20("Over 20 hours", 20 * HOUR_MS, Long.MAX_VALUE);

        fun matches(durationMs: Long): Boolean = this == ALL || (durationMs in fromMs until toMs)
    }

    /** As the tiles show it: each audiobook is exactly one of the three. */
    enum class Progress(val title: String) {
        ALL("All"), NOT_STARTED("Not started"), IN_PROGRESS("In progress"), FINISHED("Finished");

        fun matches(item: AudiobookSummary): Boolean = when (this) {
            ALL -> true
            NOT_STARTED -> !item.started
            IN_PROGRESS -> item.started && item.progress?.finished != true
            FINISHED -> item.progress?.finished == true
        }
    }

    /** What is chosen, remembered like the Library's. It may not be offered now: pass it through [effective] before using it. */
    @Serializable
    data class Choices(
        val genres: List<String> = emptyList(),
        val fiction: Fiction = Fiction.ALL,
        /** Null: all narrators. */
        val narrator: String? = null,
        val length: Length = Length.ALL,
        val progress: Progress = Progress.ALL,
    ) {
        fun matches(item: AudiobookSummary): Boolean =
            LibraryFilter.hasGenres(item.genres, genres) && fiction.matches(item.fiction) &&
                (narrator == null || narrators(item.narrator).any { it.equals(narrator, ignoreCase = true) }) &&
                length.matches(item.durationMs) && progress.matches(item)

        /** [genre] chosen, or no longer chosen. */
        fun toggled(genre: String): Choices = copy(genres = LibraryFilter.toggled(genres, genre))

        /** Without the one [choice] (its chip was tapped); one that isn't kept here changes nothing. */
        fun without(choice: Active): Choices = when (choice) {
            is Active.Genre -> copy(genres = genres - choice.name)
            is Active.OfFiction -> copy(fiction = Fiction.ALL)
            is Active.Narrator -> copy(narrator = null)
            is Active.OfLength -> copy(length = Length.ALL)
            is Active.OfProgress -> copy(progress = Progress.ALL)
            else -> this
        }

        /** As remembered between launches. */
        fun encoded(): String = NovarrJson.encodeToString(serializer(), this)

        companion object {
            /** What [encoded] wrote; nothing chosen when it is missing or unreadable. */
            fun decoded(value: String?): Choices =
                value?.let { runCatching { NovarrJson.decodeFromString(serializer(), it) }.getOrNull() } ?: Choices()
        }
    }

    /** What the Filters sheet offers: [genres] and [narrators] are the options (empty: not offered). */
    data class Offered(
        val genres: List<String> = emptyList(),
        val fiction: Boolean = false,
        val narrators: List<String> = emptyList(),
        val length: Boolean = false,
        val progress: Boolean = false,
    ) {
        /** Something is offered; else the screen has no Filters control at all. */
        val any: Boolean get() = genres.isNotEmpty() || fiction || narrators.isNotEmpty() || length || progress
    }

    /** The names in a stored narrator: split on commas and semicolons only ("A & B" is one name). */
    fun narrators(value: String?): List<String> = value.orEmpty().split(',', ';').map { it.trim() }.filter { it.isNotEmpty() }

    /** The filters [items] (every audiobook known, not a search's answer) can answer. */
    fun offered(items: List<AudiobookSummary>): Offered = Offered(
        genres = LibraryFilter.genreOptions(items.map { it.genres }),
        fiction = items.any { it.fiction != null },
        narrators = LibraryFilter.names(items.flatMap { narrators(it.narrator) }),
        length = items.any { it.durationMs > 0 },
        progress = items.any { it.started },
    )

    /**
     * The choices in effect: a remembered one is ignored while its filter is
     * not offered. So is a genre or a narrator nothing has, unless only part
     * of the list is loaded ([partial]): a later page may have it.
     */
    fun effective(choices: Choices, offered: Offered, partial: Boolean = false): Choices = Choices(
        genres = choices.genres.filter { it in offered.genres || (partial && offered.genres.isNotEmpty()) },
        fiction = if (offered.fiction) choices.fiction else Fiction.ALL,
        narrator = choices.narrator?.let { chosen ->
            offered.narrators.firstOrNull { it.equals(chosen, ignoreCase = true) }
                ?: chosen.takeIf { partial && offered.narrators.isNotEmpty() }
        },
        length = if (offered.length) choices.length else Length.ALL,
        progress = if (offered.progress) choices.progress else Progress.ALL,
    )

    fun apply(items: List<AudiobookSummary>, choices: Choices): List<AudiobookSummary> = items.filter(choices::matches)

    /** An option's count in the Filters sheet: itself with what is chosen in the others. */
    fun count(items: List<AudiobookSummary>, choices: Choices): Int = items.count(choices::matches)

    /** The [choices] in effect as removable chips, as [LibraryFilter.active]. */
    fun active(choices: Choices): List<Active> = buildList {
        choices.genres.forEach { add(Active.Genre(it)) }
        if (choices.fiction != Fiction.ALL) add(Active.OfFiction(choices.fiction))
        choices.narrator?.let { add(Active.Narrator(it)) }
        if (choices.length != Length.ALL) add(Active.OfLength(choices.length))
        if (choices.progress != Progress.ALL) add(Active.OfProgress(choices.progress))
    }
}
