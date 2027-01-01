package au.com.atomicinsights.novarr.domain

import java.text.Collator
import java.text.Normalizer
import java.util.Locale
import kotlinx.serialization.Serializable
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.api.ReadingList

/** Pure filter/sort/search logic for the library grid (same rules as iOS). */
object LibraryFilter {
    /** [noun]: the shelf's series in running text ("No books yet"). */
    enum class Shelf(val title: String, val noun: String) {
        NOVELS("Web Novels", "web novels"), MANGA("Manga", "manga"), COMICS("Comics", "comics"), BOOKS("Books", "books");

        /** Novels takes every series that is neither manga, a comic nor a book (including a blank or unknown medium). */
        fun matches(novel: NovelSummary): Boolean = when (this) {
            NOVELS -> !novel.isManga && !novel.isComic && !novel.isBook
            MANGA -> novel.isManga
            COMICS -> novel.isComic
            BOOKS -> novel.isBook
        }
    }

    enum class Filter(val title: String) {
        ALL("All"), READING("Reading"), NEW_CHAPTERS("New chapters"), NOT_STARTED("Not started"), FINISHED("Finished");

        fun matches(novel: NovelSummary): Boolean = when (this) {
            ALL -> true
            READING -> novel.chaptersRead > 0 && !novel.finished
            NEW_CHAPTERS -> novel.chaptersNew > 0
            NOT_STARTED -> novel.chaptersRead == 0
            FINISHED -> novel.finished
        }
    }

    enum class Sort(val title: String) { LAST_READ("Last read"), NAME("Name"), RECENTLY_UPDATED("Recently updated") }

    /** Books (and their audiobooks) only. Unknown (null) is neither. */
    enum class Fiction(val title: String) {
        ALL("All"), FICTION("Fiction"), NON_FICTION("Non-fiction");

        fun matches(fiction: Boolean?): Boolean = when (this) {
            ALL -> true
            FICTION -> fiction == true
            NON_FICTION -> fiction == false
        }
    }

    /** Whether the series itself is complete, not how far the reader is ([Filter.FINISHED]). */
    enum class SeriesStatus(val title: String) {
        ALL("All"), COMPLETED("Completed"), ONGOING("Ongoing");

        fun matches(novel: NovelSummary): Boolean = when (this) {
            ALL -> true
            COMPLETED -> novel.completed
            ONGOING -> !novel.completed
        }
    }

    enum class HasAudiobook(val title: String) {
        ALL("All"), YES("Has an audiobook");

        fun matches(novel: NovelSummary): Boolean = this == ALL || novel.hasAudiobook
    }

    enum class InSeries(val title: String) {
        ALL("All"), IN_SERIES("In a series"), STANDALONE("Standalone");

        fun matches(novel: NovelSummary): Boolean = when (this) {
            ALL -> true
            IN_SERIES -> !novel.series.isNullOrBlank()
            STANDALONE -> novel.series.isNullOrBlank()
        }
    }

    /**
     * The filters that depend on the shelf, chosen and remembered for each
     * shelf on its own: a genre chosen on Books says nothing about Comics.
     * A series must have all the [genres]. What is remembered may not be
     * offered now: pass it through [effective] before using it.
     */
    @Serializable
    data class Choices(
        val genres: List<String> = emptyList(),
        val fiction: Fiction = Fiction.ALL,
        val seriesStatus: SeriesStatus = SeriesStatus.ALL,
        val audiobook: HasAudiobook = HasAudiobook.ALL,
        val series: InSeries = InSeries.ALL,
        /** Null: all publishers. */
        val publisher: String? = null,
    ) {
        fun matches(novel: NovelSummary): Boolean =
            hasGenres(novel.genres, genres) && fiction.matches(novel.fiction) && seriesStatus.matches(novel) &&
                audiobook.matches(novel) && series.matches(novel) &&
                (publisher == null || novel.publisher?.trim().equals(publisher, ignoreCase = true))

        /** [genre] chosen, or no longer chosen. */
        fun toggled(genre: String): Choices = copy(genres = toggled(genres, genre))

        /** Without the one [choice] (its chip was tapped); one that isn't kept here changes nothing. */
        fun without(choice: Active): Choices = when (choice) {
            is Active.Genre -> copy(genres = genres - choice.name)
            is Active.OfFiction -> copy(fiction = Fiction.ALL)
            is Active.OfSeriesStatus -> copy(seriesStatus = SeriesStatus.ALL)
            is Active.WithAudiobook -> copy(audiobook = HasAudiobook.ALL)
            is Active.OfSeries -> copy(series = InSeries.ALL)
            is Active.Publisher -> copy(publisher = null)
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

    /** What the Filters sheet offers on a shelf: [genres] and [publishers] are the options (empty: not offered). */
    data class Offered(
        val genres: List<String> = emptyList(),
        val fiction: Boolean = false,
        val seriesStatus: Boolean = false,
        val audiobook: Boolean = false,
        val series: Boolean = false,
        val publishers: List<String> = emptyList(),
    )

    /**
     * The filters [shelf] has and [onShelf] (its series) can answer: an older
     * server sends no genres, fiction or publishers, and books none of which
     * has an audiobook or is in a series have nothing to tell apart. Every
     * server says whether a series is complete.
     */
    fun offered(onShelf: List<NovelSummary>, shelf: Shelf): Offered {
        val books = shelf == Shelf.BOOKS
        return Offered(
            genres = genreOptions(onShelf.map { it.genres }),
            fiction = books && onShelf.any { it.fiction != null },
            seriesStatus = !books && onShelf.isNotEmpty(),
            audiobook = books && onShelf.any { it.hasAudiobook },
            series = books && onShelf.any { !it.series.isNullOrBlank() },
            publishers = if (shelf == Shelf.COMICS) names(onShelf.mapNotNull { it.publisher }) else emptyList(),
        )
    }

    /** The choices in effect: a remembered one is ignored while its filter, its genre or its publisher is not offered. */
    fun effective(choices: Choices, offered: Offered): Choices = Choices(
        genres = choices.genres.filter { it in offered.genres },
        fiction = if (offered.fiction) choices.fiction else Fiction.ALL,
        seriesStatus = if (offered.seriesStatus) choices.seriesStatus else SeriesStatus.ALL,
        audiobook = if (offered.audiobook) choices.audiobook else HasAudiobook.ALL,
        series = if (offered.series) choices.series else InSeries.ALL,
        publisher = choices.publisher?.let { chosen -> offered.publishers.firstOrNull { it.equals(chosen, ignoreCase = true) } },
    )

    /** Every one of [chosen] is among [genres]: choosing more narrows. */
    fun hasGenres(genres: List<String>, chosen: List<String>): Boolean = genres.containsAll(chosen)

    fun toggled(genres: List<String>, genre: String): List<String> = if (genre in genres) genres - genre else genres + genre

    /** The genres to list, given each item's: the most common first, then by name. */
    fun genreOptions(genres: List<List<String>>): List<String> =
        genres.flatMap { it.distinct() }.groupingBy { it }.eachCount().entries
            .sortedWith(compareByDescending<Map.Entry<String, Int>> { it.value }.thenBy { it.key })
            .map { it.key }

    /** The distinct names to list, by name: blanks dropped, case ignored (the first spelling wins). */
    fun names(values: List<String>): List<String> {
        val collator = Collator.getInstance().apply { strength = Collator.SECONDARY }
        return values.map { it.trim() }.filter { it.isNotEmpty() }.distinctBy { it.lowercase(Locale.ROOT) }.sortedWith(collator)
    }

    fun shelf(novels: List<NovelSummary>, shelf: Shelf): List<NovelSummary> = novels.filter(shelf::matches)

    /**
     * The shelves the picker offers: Books only when the library has at least
     * one book, so a library without books looks exactly as before; Comics
     * when the server knows comics ([comics]: meta `comics`) or the library
     * has one (never hiding series the reader has).
     */
    fun shelves(novels: List<NovelSummary>, comics: Boolean = false): List<Shelf> = Shelf.entries.filter { shelf ->
        when (shelf) {
            Shelf.BOOKS -> novels.any { it.isBook }
            Shelf.COMICS -> comics || novels.any { it.isComic }
            else -> true
        }
    }

    /** The shelf in effect: a remembered shelf that isn't offered (Books with no books) falls back to Novels. */
    fun effectiveShelf(shelf: Shelf, novels: List<NovelSummary>, comics: Boolean = false): Shelf =
        if (shelf in shelves(novels, comics)) shelf else Shelf.NOVELS

    /**
     * The grid: [novels] in [list] (when one is chosen: Library's list
     * filter), matching the status [filter], the [origin] filter, the shelf's
     * [choices] and [search], sorted.
     */
    fun apply(
        novels: List<NovelSummary>,
        filter: Filter,
        sort: Sort,
        search: String,
        list: ReadingList? = null,
        origin: Origin.Filter = Origin.Filter.ALL,
        choices: Choices = Choices(),
    ): List<NovelSummary> {
        val query = search.trim()
        val filtered = ReadingLists.filter(novels, list).filter { novel ->
            filter.matches(novel) && origin.matches(novel) && choices.matches(novel) &&
                (query.isEmpty() || matches(novel.name, query) || novel.authorOrNull?.let { matches(it, query) } == true)
        }
        return sorted(filtered, sort)
    }

    /**
     * An option's count in the Filters sheet: the series in [list] matching
     * the status [filter], the [origin] filter and the [choices] (search is
     * not counted). Each option passes itself and what is chosen in the others.
     */
    fun count(
        novels: List<NovelSummary>,
        list: ReadingList?,
        filter: Filter,
        origin: Origin.Filter = Origin.Filter.ALL,
        choices: Choices = Choices(),
    ): Int = ReadingLists.filter(novels, list).count { filter.matches(it) && origin.matches(it) && choices.matches(it) }

    /** A choice in a Filters sheet (Library's or Listen's) that narrows the grid: one removable chip under the search field. */
    sealed interface Active {
        val label: String

        /** Unique among the chips: a publisher or a narrator can be called what a genre is. */
        val key: String get() = "${this::class.simpleName}:$label"

        data class Status(val filter: Filter) : Active {
            override val label: String get() = filter.title
        }

        data class FromOrigin(val origin: Origin.Filter) : Active {
            override val label: String get() = if (origin == Origin.Filter.UNKNOWN) "Unknown origin" else origin.title
        }

        data class Genre(val name: String) : Active {
            override val label: String get() = name
        }

        data class OfFiction(val fiction: Fiction) : Active {
            override val label: String get() = fiction.title
        }

        data class OfSeriesStatus(val status: SeriesStatus) : Active {
            override val label: String get() = status.title
        }

        data class WithAudiobook(val audiobook: HasAudiobook) : Active {
            override val label: String get() = audiobook.title
        }

        data class OfSeries(val series: InSeries) : Active {
            override val label: String get() = series.title
        }

        data class Publisher(val name: String) : Active {
            override val label: String get() = name
        }

        // Listen's own ([AudiobookFilter]); it shares Genre and OfFiction.

        data class Narrator(val name: String) : Active {
            override val label: String get() = name
        }

        data class OfLength(val length: AudiobookFilter.Length) : Active {
            override val label: String get() = length.title
        }

        data class OfProgress(val progress: AudiobookFilter.Progress) : Active {
            override val label: String get() = progress.title
        }
    }

    /**
     * The choices in effect that hide series: a status other than All, an
     * origin other than All and each of the [choices] ([origin] and [choices]
     * already those in effect, so a hidden filter is never counted). The
     * sort hides nothing and is not one.
     */
    fun active(filter: Filter, origin: Origin.Filter, choices: Choices = Choices()): List<Active> = buildList {
        if (filter != Filter.ALL) add(Active.Status(filter))
        if (origin != Origin.Filter.ALL) add(Active.FromOrigin(origin))
        choices.genres.forEach { add(Active.Genre(it)) }
        if (choices.fiction != Fiction.ALL) add(Active.OfFiction(choices.fiction))
        if (choices.seriesStatus != SeriesStatus.ALL) add(Active.OfSeriesStatus(choices.seriesStatus))
        if (choices.audiobook != HasAudiobook.ALL) add(Active.WithAudiobook(choices.audiobook))
        if (choices.series != InSeries.ALL) add(Active.OfSeries(choices.series))
        choices.publisher?.let { add(Active.Publisher(it)) }
    }

    /** "Filters", or "Filters · 2" with [count] choices in effect. */
    fun filtersLabel(count: Int): String = if (count > 0) "Filters · $count" else "Filters"

    fun sorted(novels: List<NovelSummary>, sort: Sort): List<NovelSummary> = when (sort) {
        Sort.NAME -> novels.sortedWith(nameOrder)
        Sort.LAST_READ -> novels.sortedWith(descendingDate { it.lastReadAt })
        Sort.RECENTLY_UPDATED -> novels.sortedWith(descendingDate { it.updatedAt })
    }

    // Looked up per comparison, so a locale change while the app runs is honoured.
    private val nameOrder = Comparator<NovelSummary> { a, b ->
        val collator = Collator.getInstance().apply { strength = Collator.SECONDARY }
        val order = collator.compare(a.name, b.name)
        if (order != 0) order else a.id.compareTo(b.id)
    }

    /** Newest first; series without a date go last, then by name. */
    private fun descendingDate(date: (NovelSummary) -> String?) = Comparator<NovelSummary> { a, b ->
        val da = LatestPosition.parseInstant(date(a))
        val db = LatestPosition.parseInstant(date(b))
        when {
            da != null && db != null && da != db -> db.compareTo(da)
            da != null && db == null -> -1
            da == null && db != null -> 1
            else -> nameOrder.compare(a, b)
        }
    }

    /** Case- and accent-insensitive "contains". */
    fun matches(text: String, query: String): Boolean = fold(text).contains(fold(query))

    /** [text] as [matches] compares it: accents dropped, lower case. For a caller that folds a query once for many rows. */
    fun fold(text: String): String =
        Normalizer.normalize(text, Normalizer.Form.NFD).replace(combiningMarks, "").lowercase(Locale.ROOT)

    // Compiled once: a search folds every row's text on each keystroke.
    private val combiningMarks = Regex("\\p{Mn}+")
}
