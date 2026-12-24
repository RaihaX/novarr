package au.com.atomicinsights.novarr.api

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.builtins.serializer

// An author's page: `GET /authors/catalogue?author=…`, and the owner's Add
// and Add all on it. Every field is optional and tolerant, as in
// BookSeriesModels.kt.

/**
 * `GET /authors/catalogue?author=…`: 200; 404 `unknown_author` when the
 * library has no work by that author, 404 without that code from a server
 * before the route.
 */
@Serializable
data class AuthorCatalogueAnswer(
    @Serializable(with = CatalogueAuthorOrNull::class) val author: CatalogueAuthor? = null,
    /** The other people the field asked for names, each with a page of their own. */
    @Serializable(with = StringList::class) val also: List<String> = emptyList(),
    @Serializable(with = AuthorCatalogueStateOrNull::class) val catalogue: AuthorCatalogueState? = null,
    /** The caller is the owner and requests are on: Add, Search and Add all. */
    @SerialName("can_add") @Serializable(with = LooseFlag::class) val canAdd: Boolean = false,
    /** What Add all costs, to show after its question; none from an older server. */
    @SerialName("add_all_note") @Serializable(with = LooseString::class) val addAllNote: String? = null,
    /** The library's series of theirs. */
    @Serializable(with = AuthorLibrarySeriesList::class) val library: List<AuthorLibrarySeries> = emptyList(),
    /** What Hardcover lists that the library lacks, or has only part of. */
    @Serializable(with = CatalogueSeriesList::class) val more: List<CatalogueSeries> = emptyList(),
    /** As [more]: the ones hardly anyone on Hardcover has. */
    @Serializable(with = CatalogueSeriesList::class) val minor: List<CatalogueSeries> = emptyList(),
)

@Serializable
data class CatalogueAuthor(
    @Serializable(with = LooseString::class) val name: String? = null,
    @Serializable(with = LooseString::class) val key: String? = null,
)

/** Hardcover's list of the author's series. */
@Serializable
data class AuthorCatalogueState(
    /** `found`, `none`, `looking` (queued: ask again later), `hidden` (by the owner) or `off`. */
    @Serializable(with = LooseString::class) val state: String? = null,
    @Serializable(with = LooseString::class) val name: String? = null,
    @Serializable(with = LooseString::class) val url: String? = null,
    @SerialName("checked_at") @Serializable(with = LooseString::class) val checkedAt: String? = null,
    @SerialName("linked_by_owner") @Serializable(with = LooseFlag::class) val linkedByOwner: Boolean = false,
    /** Picked by the name alone, so it may be another writer: no Add all until the owner confirms it on the website. */
    @Serializable(with = LooseFlag::class) val uncertain: Boolean = false,
)

/** One of the library's series: the figures of [AuthorSeries], with what its card shows. */
@Serializable
data class AuthorLibrarySeries(
    @Serializable(with = LooseString::class) val key: String? = null,
    @Serializable(with = LooseString::class) val name: String? = null,
    @Serializable(with = IntOrNull::class) val held: Int? = null,
    @Serializable(with = IntOrNull::class) val listed: Int? = null,
    @Serializable(with = LooseFlag::class) val known: Boolean = false,
    @Serializable(with = IntOrNull::class) val works: Int? = null,
    @Serializable(with = IntOrNull::class) val theirs: Int? = null,
    @Serializable(with = LooseString::class) val description: String? = null,
    @Serializable(with = BooleanOrNull::class) val completed: Boolean? = null,
    @SerialName("cover_url") @Serializable(with = LooseString::class) val coverUrl: String? = null,
    /** Hardcover's name for it, when it differs. */
    @SerialName("hardcover_name") @Serializable(with = LooseString::class) val hardcoverName: String? = null,
)

/** A series Hardcover lists. */
@Serializable
data class CatalogueSeries(
    @SerialName("hardcover_id") @Serializable(with = IntOrNull::class) val hardcoverId: Int? = null,
    @Serializable(with = LooseString::class) val name: String? = null,
    @Serializable(with = LooseString::class) val url: String? = null,
    @Serializable(with = LooseString::class) val description: String? = null,
    @SerialName("books_count") @Serializable(with = IntOrNull::class) val booksCount: Int? = null,
    @Serializable(with = BooleanOrNull::class) val completed: Boolean? = null,
    /** `[from, to]`; empty when unknown. */
    @Serializable(with = IntList::class) val years: List<Int> = emptyList(),
    @SerialName("cover_url") @Serializable(with = LooseString::class) val coverUrl: String? = null,
    /** How many of [entries] the library has, how many it lacks, and what Add all would add of those: neither asked for nor in a set. */
    @Serializable(with = IntOrNull::class) val held: Int? = null,
    @Serializable(with = IntOrNull::class) val missing: Int? = null,
    /** How many of the missing ones a set in the library holds. */
    @SerialName("in_sets") @Serializable(with = IntOrNull::class) val inSets: Int? = null,
    @SerialName("to_add") @Serializable(with = IntOrNull::class) val toAdd: Int? = null,
    @Serializable(with = CatalogueEntryList::class) val entries: List<CatalogueEntry> = emptyList(),
)

/** A book of a [CatalogueSeries]. */
@Serializable
data class CatalogueEntry(
    @Serializable(with = DoubleOrNull::class) val position: Double? = null,
    @Serializable(with = LooseString::class) val title: String? = null,
    @Serializable(with = StringList::class) val authors: List<String> = emptyList(),
    @Serializable(with = IntOrNull::class) val year: Int? = null,
    @SerialName("cover_url") @Serializable(with = LooseString::class) val coverUrl: String? = null,
    @SerialName("in_library") @Serializable(with = LooseFlag::class) val inLibrary: Boolean = false,
    @SerialName("novel_id") @Serializable(with = IntOrNull::class) val novelId: Int? = null,
    /** The library's set that holds this book, which it lacks by itself. */
    @SerialName("in_set") @Serializable(with = CatalogueSetOrNull::class) val inSet: CatalogueSet? = null,
    /** For the owner: on the wanted list (true), an upload waiting for review (false), no open request (null). */
    @Serializable(with = BooleanOrNull::class) val wanted: Boolean? = null,
)

/** A set in the library ("Books 1 to 3") that holds a [CatalogueEntry]. */
@Serializable
data class CatalogueSet(
    @SerialName("novel_id") @Serializable(with = IntOrNull::class) val novelId: Int? = null,
    @Serializable(with = LooseString::class) val title: String? = null,
)

/** `POST /wanted`: the book is on the wanted list ("added"), or had an open request ("already"). */
@Serializable
data class WantedAnswer(
    @Serializable(with = LooseString::class) val state: String? = null,
    @Serializable(with = LooseString::class) val message: String? = null,
    /** What to show in place of Add ("On the wanted list"). */
    @Serializable(with = LooseString::class) val label: String? = null,
    @SerialName("request_id") @Serializable(with = IntOrNull::class) val requestId: Int? = null,
)

/** `POST /wanted/series`: what became of the series' missing books. */
@Serializable
data class WantedSeriesAnswer(
    @Serializable(with = LooseCount::class) val added: Int = 0,
    @Serializable(with = LooseCount::class) val already: Int = 0,
    @Serializable(with = RefusedWantedList::class) val refused: List<RefusedWanted> = emptyList(),
    @Serializable(with = LooseString::class) val message: String? = null,
    @SerialName("last_search_at") @Serializable(with = LooseString::class) val lastSearchAt: String? = null,
)

@Serializable
data class RefusedWanted(
    @Serializable(with = LooseString::class) val title: String? = null,
    @Serializable(with = LooseString::class) val message: String? = null,
    @Serializable(with = LooseString::class) val code: String? = null,
)

object CatalogueAuthorOrNull : OrNullSerializer<CatalogueAuthor>(CatalogueAuthor.serializer())
object AuthorCatalogueStateOrNull : OrNullSerializer<AuthorCatalogueState>(AuthorCatalogueState.serializer())
object AuthorLibrarySeriesList : LossyListSerializer<AuthorLibrarySeries>(AuthorLibrarySeries.serializer())
object CatalogueSeriesList : LossyListSerializer<CatalogueSeries>(CatalogueSeries.serializer())
object CatalogueSetOrNull : OrNullSerializer<CatalogueSet>(CatalogueSet.serializer())
object CatalogueEntryList : LossyListSerializer<CatalogueEntry>(CatalogueEntry.serializer())
object RefusedWantedList : LossyListSerializer<RefusedWanted>(RefusedWanted.serializer())
object IntList : LossyListSerializer<Int>(Int.serializer())
