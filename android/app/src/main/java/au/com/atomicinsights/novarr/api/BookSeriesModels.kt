package au.com.atomicinsights.novarr.api

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.builtins.serializer

// A book series (Skyward, Mistborn …): `GET /series?name=…`. Not to be
// confused with the app's "series", which elsewhere means any work in the
// library. Every field is optional and tolerant, like the other models: a
// field of the wrong type reads as null (or its default), never failing the
// whole answer.

/** `GET /series?name=…`: 200 `{series: {…}}`; 404 when the library has no work of that series (or the server is older). */
@Serializable
data class BookSeriesEnvelope(val series: BookSeriesDetail)

/** A book series as the server knows it: every book of it in order, in the library or not. */
@Serializable
data class BookSeriesDetail(
    @Serializable(with = LooseString::class) val name: String? = null,
    @Serializable(with = LooseString::class) val author: String? = null,
    @Serializable(with = LooseString::class) val description: String? = null,
    /** How many books the series has (the source's count); null when unknown. */
    @SerialName("books_count") @Serializable(with = IntOrNull::class) val booksCount: Int? = null,
    /** Finished (true) or still being written (false); null when unknown. */
    @Serializable(with = BooleanOrNull::class) val completed: Boolean? = null,
    /** How many of its books are in the library. */
    @SerialName("in_library") @Serializable(with = IntOrNull::class) val inLibrary: Int? = null,
    /** Where the series' list came from ("hardcover"); informational. */
    @Serializable(with = LooseString::class) val source: String? = null,
    @Serializable(with = LooseString::class) val url: String? = null,
    @Serializable(with = BookSeriesEntryList::class) val entries: List<BookSeriesEntry> = emptyList(),
    /** The series's pages on its catalogues ("Details"); empty when there are none or on an older server. */
    @SerialName("catalogue_links") @Serializable(with = CatalogueLinkList::class) val catalogueLinks: List<CatalogueLink> = emptyList(),
) {
    val authorOrNull: String? get() = author?.takeIf { it.isNotBlank() }
    val descriptionOrNull: String? get() = description?.takeIf { it.isNotBlank() }
}

/**
 * One book of a series. In the library: [novel] (null when only its
 * audiobook is) and its [audiobooks]. Missing: [requestQuery] is what to
 * search Requests for.
 */
@Serializable
data class BookSeriesEntry(
    @Serializable(with = DoubleOrNull::class) val position: Double? = null,
    @Serializable(with = LooseString::class) val title: String? = null,
    @Serializable(with = LooseString::class) val author: String? = null,
    @Serializable(with = IntOrNull::class) val year: Int? = null,
    @SerialName("cover_url") @Serializable(with = LooseString::class) val coverUrl: String? = null,
    @SerialName("in_library") @Serializable(with = LooseFlag::class) val inLibrary: Boolean = false,
    @Serializable(with = NovelSummaryOrNull::class) val novel: NovelSummary? = null,
    @Serializable(with = AudiobookSummaryList::class) val audiobooks: List<AudiobookSummary> = emptyList(),
    @SerialName("request_query") @Serializable(with = LooseString::class) val requestQuery: String? = null,
)

object BookSeriesEntryList : LossyListSerializer<BookSeriesEntry>(BookSeriesEntry.serializer())
object NovelSummaryOrNull : OrNullSerializer<NovelSummary>(NovelSummary.serializer())
object IntOrNull : OrNullSerializer<Int>(Int.serializer())
object BooleanOrNull : OrNullSerializer<Boolean>(Boolean.serializer())

// Every book series under its authors: `GET /series/authors`.

/**
 * `GET /series/authors[?author=…]`: 200; 404 from a server before the route.
 * The authors come in the order to show them, each with their series in
 * order; a co-written series is under each of its authors.
 */
@Serializable
data class SeriesByAuthorAnswer(
    @Serializable(with = SeriesAuthorList::class) val authors: List<SeriesAuthor> = emptyList(),
    /** The whole library's, whichever author was asked for; null when the answer has none. */
    @Serializable(with = SeriesByAuthorTotalsOrNull::class) val totals: SeriesByAuthorTotals? = null,
    /** The author asked for; null when none was. */
    @Serializable(with = LooseString::class) val author: String? = null,
    /** [authors] holds only the headings of the [author] asked for; false when that name has none (then it is everybody). */
    @Serializable(with = LooseFlag::class) val filtered: Boolean = false,
)

@Serializable
data class SeriesByAuthorTotals(
    @Serializable(with = IntOrNull::class) val authors: Int? = null,
    @Serializable(with = IntOrNull::class) val series: Int? = null,
)

/** One author's heading; [key] is empty for "Unknown author" (always last). */
@Serializable
data class SeriesAuthor(
    @Serializable(with = LooseString::class) val key: String? = null,
    @Serializable(with = LooseString::class) val name: String? = null,
    @Serializable(with = LooseString::class) val initial: String? = null,
    @Serializable(with = AuthorSeriesList::class) val series: List<AuthorSeries> = emptyList(),
)

/** One series under an author. */
@Serializable
data class AuthorSeries(
    @Serializable(with = LooseString::class) val key: String? = null,
    @Serializable(with = LooseString::class) val name: String? = null,
    /** How many of its books the library has, of how many [listed]. */
    @Serializable(with = IntOrNull::class) val held: Int? = null,
    @Serializable(with = IntOrNull::class) val listed: Int? = null,
    /** Whether [listed] means something: without a list of the series, only [held] does. */
    @Serializable(with = LooseFlag::class) val known: Boolean = false,
    /** The library's works of the series, and how many of them are by this author. */
    @Serializable(with = IntOrNull::class) val works: Int? = null,
    @Serializable(with = IntOrNull::class) val theirs: Int? = null,
)

object SeriesAuthorList : LossyListSerializer<SeriesAuthor>(SeriesAuthor.serializer())
object AuthorSeriesList : LossyListSerializer<AuthorSeries>(AuthorSeries.serializer())
object SeriesByAuthorTotalsOrNull : OrNullSerializer<SeriesByAuthorTotals>(SeriesByAuthorTotals.serializer())
