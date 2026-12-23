package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.domain.WriteOrder
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind

class WriteOrderTest {
    private fun write(kind: WriteKind, novel: Int? = 1, id: String = "x") = PendingWrite(id, kind, recordedAt = 0, novelId = novel)
    private fun position(chapter: Int) = WriteKind.Progress(chapter, 40, false)
    private fun ids(vararg chapters: Int) = WriteKind.BulkRead(BulkReadRequest(read = true, scope = BulkReadRequest.IDS, ids = chapters.toList()))
    private fun same(a: WriteKind, b: WriteKind, novelA: Int? = 1, novelB: Int? = 1): Boolean {
        val one = WriteOrder.sameTarget(write(a, novelA), write(b, novelB))
        assertEquals("the same both ways", one, WriteOrder.sameTarget(write(b, novelB), write(a, novelA)))
        return one
    }

    @Test
    fun positionsAndMarksAreAboutTheirChapter() {
        assertTrue(same(position(5), position(5)))
        assertTrue(same(position(5), WriteKind.SetRead(5, false)))
        assertFalse(same(position(5), position(6)))
        assertFalse(same(WriteKind.SetRead(5, true), WriteKind.SetRead(6, true)))
    }

    @Test
    fun bulkMarkingCoversItsChaptersOrTheSeries() {
        assertTrue(same(ids(4, 5), position(5)))
        assertFalse(same(ids(4, 5), position(6)))
        assertTrue(same(ids(4, 5), ids(5, 6)))
        for (bulk in listOf(BulkReadRequest.all(1, true), BulkReadRequest.upTo(9, 1, true), BulkReadRequest.from(9, 1, false))) {
            assertTrue(same(WriteKind.BulkRead(bulk), position(5)))
            assertTrue(same(WriteKind.BulkRead(bulk), ids(5)))
            assertFalse(same(WriteKind.BulkRead(bulk), position(5), novelB = 2))
            // A series not known may be this one.
            assertTrue(same(WriteKind.BulkRead(bulk), position(5), novelB = null))
        }
    }

    @Test
    fun aHighlightOnlyAdds() {
        val highlight = WriteKind.CreateHighlight(5, "text")
        assertFalse(same(highlight, position(5)))
        assertFalse(same(highlight, highlight))
        assertFalse(same(highlight, WriteKind.BulkRead(BulkReadRequest.all(1, true))))
    }

    @Test
    fun anAudiobookBookmarkOnlyAdds() {
        val bookmark = WriteKind.CreateBookmark(-1, 5, 1_000, null, 0)
        assertFalse(same(bookmark, position(5)))
        assertFalse(same(bookmark, bookmark))
        // Whatever series a bulk mark covers: a bookmark never knows one.
        assertFalse(same(WriteKind.BulkRead(BulkReadRequest.all(1, true)), bookmark, novelB = null))
    }

    @Test
    fun whatWaitsAlsoHoldsBackWhatFollowsIt() {
        val items = listOf(
            write(position(5), id = "a"),
            write(WriteKind.BulkRead(BulkReadRequest.all(1, true)), id = "b"),
            // Another chapter than the held one, but the bulk mark before it covers it.
            write(WriteKind.SetRead(6, false), id = "c"),
            write(position(80), novel = 2, id = "d"),
        )
        assertEquals("a", WriteOrder.next(items, emptySet())?.id)
        assertEquals("d", WriteOrder.next(items, setOf("a"))?.id)
        assertNull(WriteOrder.next(items, setOf("a", "d")))
        assertNull(WriteOrder.next(emptyList(), emptySet()))
    }
}
