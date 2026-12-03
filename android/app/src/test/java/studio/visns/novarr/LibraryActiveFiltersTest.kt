package studio.visns.novarr

import org.junit.Assert.assertEquals
import org.junit.Test
import studio.visns.novarr.domain.LibraryFilter
import studio.visns.novarr.domain.LibraryFilter.Active
import studio.visns.novarr.domain.LibraryFilter.Filter
import studio.visns.novarr.domain.Origin

/** Library's one "Filters" control: what counts as a choice in effect, and its label. */
class LibraryActiveFiltersTest {
    @Test
    fun nothingChosenIsNoFilter() {
        assertEquals(emptyList<Active>(), LibraryFilter.active(Filter.ALL, Origin.Filter.ALL))
        assertEquals("Filters", LibraryFilter.filtersLabel(0))
    }

    @Test
    fun eachChoiceOtherThanAllCounts() {
        assertEquals(listOf(Active.Status(Filter.READING)), LibraryFilter.active(Filter.READING, Origin.Filter.ALL))
        assertEquals(listOf(Active.FromOrigin(Origin.Filter.KOREAN)), LibraryFilter.active(Filter.ALL, Origin.Filter.KOREAN))
        val both = LibraryFilter.active(Filter.FINISHED, Origin.Filter.JAPANESE)
        assertEquals(2, both.size)
        assertEquals("Filters · 2", LibraryFilter.filtersLabel(both.size))
        assertEquals("Filters · 1", LibraryFilter.filtersLabel(1))
    }

    @Test
    fun chipsReadAsTheChoices() {
        assertEquals(listOf("New chapters", "Korean"), LibraryFilter.active(Filter.NEW_CHAPTERS, Origin.Filter.KOREAN).map { it.label })
        // "Unknown" alone would not say what is unknown.
        assertEquals(listOf("Unknown origin"), LibraryFilter.active(Filter.ALL, Origin.Filter.UNKNOWN).map { it.label })
    }
}
