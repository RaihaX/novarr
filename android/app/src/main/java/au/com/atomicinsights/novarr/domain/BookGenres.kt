package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.BrowseGenres
import au.com.atomicinsights.novarr.api.BrowseList
import au.com.atomicinsights.novarr.api.BrowseShelf

/**
 * The Books Discover shelf by Fiction / Non-fiction and genre (the server's
 * `genre` / `genres` on GET /requests/browse). A genre is `fiction` (a whole
 * shelf) or `fiction:fantasy` (one genre of it); null is all books. Pure, so
 * it is unit tested.
 */
object BookGenres {
    const val ALL_BOOKS = "All books"

    /** The controls show only when the server sent at least one shelf. */
    fun offered(genres: BrowseGenres?): Boolean = genres?.shelves?.isNotEmpty() == true

    /** `fiction` for `fiction` and `fiction:fantasy`; null for all books. */
    fun shelfOf(genre: String?): String? = genre?.substringBefore(':')?.trim()?.takeIf { it.isNotEmpty() }

    /** The shelf [genre] belongs to, when the server offers it. */
    fun shelf(genres: BrowseGenres?, genre: String?): BrowseShelf? {
        val id = shelfOf(genre) ?: return null
        return genres?.shelves?.firstOrNull { it.id == id }
    }

    /** A shelf's "All …" label: the server's, else one made from its name. */
    fun allName(shelf: BrowseShelf): String =
        shelf.allName?.takeIf { it.isNotBlank() } ?: "All ${shelf.name.ifBlank { shelf.id }.lowercase()}"

    /** What [genre] is called: "All books", "All fiction", "Fantasy" (its id when the server doesn't name it). */
    fun name(genres: BrowseGenres?, genre: String?): String {
        if (genre.isNullOrBlank()) return ALL_BOOKS
        val shelf = shelf(genres, genre) ?: return genre
        if (genre == shelf.id) return allName(shelf)
        return shelf.genres.firstOrNull { it.id == genre }?.name?.takeIf { it.isNotBlank() } ?: genre
    }

    /**
     * The charts a page for [genre] offers, as far as known: a genre's are the
     * answer's `genres.lists`; all books' are those of the last all-books page
     * ([allBooks]; empty while unknown).
     */
    fun charts(genre: String?, genres: BrowseGenres?, allBooks: List<BrowseList>): List<BrowseList> =
        if (genre.isNullOrBlank()) allBooks else genres?.lists.orEmpty()

    /**
     * The chart to ask for after changing shelf or genre: [current] when [charts]
     * has it, else the first; null (the server's first) when [charts] is unknown.
     */
    fun chart(current: String?, charts: List<BrowseList>): String? =
        charts.firstOrNull { it.id == current }?.id ?: charts.firstOrNull()?.id

    /** The shelf's heading: "Fantasy · Most read" (the genre alone while the chart is unknown). */
    fun heading(genres: BrowseGenres?, genre: String?, lists: List<BrowseList>, list: String?): String {
        val chart = lists.firstOrNull { it.id == list }?.let { it.name.ifBlank { it.id } }
        val what = name(genres, genre)
        return if (chart == null) what else "$what · $chart"
    }
}
