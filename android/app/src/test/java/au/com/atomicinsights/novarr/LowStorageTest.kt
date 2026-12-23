package au.com.atomicinsights.novarr

import java.io.File
import java.io.IOException
import java.nio.file.Files
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import au.com.atomicinsights.novarr.api.ChapterContent
import au.com.atomicinsights.novarr.api.MangaChapterInfo
import au.com.atomicinsights.novarr.api.MangaPages
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.domain.LocalWriteException
import au.com.atomicinsights.novarr.domain.LowStorage
import au.com.atomicinsights.novarr.domain.localWrite
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.store.atomicWrite

/** A download that can't be stored says so; caching and positions stay best effort. */
class LowStorageTest {
    private val chapter = ChapterContent(10, novelId = 1, paragraphs = listOf("text"))

    /** A store in which nothing can be written: a file stands where its folders should be. */
    private fun brokenStore(): OfflineStore {
        val root = Files.createTempDirectory("store").toFile()
        File(root, "novels").writeText("in the way")
        File(root, "audiobooks").writeText("in the way")
        return OfflineStore(root)
    }

    private suspend fun assertNotWritten(block: suspend () -> Unit) {
        try {
            block()
        } catch (e: LocalWriteException) {
            return
        }
        fail("Expected a LocalWriteException")
    }

    @Test
    fun aDownloadThatCannotBeStoredFails() = runTest {
        val store = brokenStore()
        assertNotWritten { store.saveDownloadedChapter(chapter) }
        assertNotWritten { store.saveMangaIndex(MangaPages(MangaChapterInfo(29, 1), emptyList()), 1) }
        assertNotWritten { store.saveAudiobookDownload(OfflineStore.AudiobookDownload(5, "Book", emptyMap())) }
        assertEquals(emptySet<Int>(), store.cachedChapterIds(1))
    }

    @Test
    fun cachingWhatIsReadNeverFailsTheReader() = runTest {
        val store = brokenStore()
        store.saveChapter(chapter)
        store.updateChapterState(10, 1, progress = 50, read = null)
        store.save(listOf(NovelSummary(1, "One")), OfflineStore.Key.novels)
        assertNull(store.chapter(10, 1))
    }

    @Test
    fun aDownloadedChapterIsStored() = runTest {
        val store = OfflineStore(Files.createTempDirectory("store").toFile())
        store.saveDownloadedChapter(chapter)
        assertEquals(setOf(10), store.cachedChapterIds(1))
    }

    @Test
    fun onlyWritesHereBecomeLocalFailures() {
        val network = IOException("connection reset")
        val wrapped = assertThrows(LocalWriteException::class.java) { localWrite { throw network } }
        assertEquals(network, wrapped.cause)
        assertFalse(wrapped.outOfSpace)
        // Never wrapped twice.
        assertEquals(wrapped, assertThrows(LocalWriteException::class.java) { localWrite { throw wrapped } })
    }

    @Test
    fun aFullDiskIsRecognised() {
        assertTrue(LocalWriteException(IOException("write failed: ENOSPC (No space left on device)")).outOfSpace)
        assertTrue(LocalWriteException(IOException("No space left on device")).outOfSpace)
        assertTrue(LowStorage.isFull(IOException("write failed", IOException("ENOSPC"))))
        assertFalse(LocalWriteException(IOException("open failed: EACCES (Permission denied)")).outOfSpace)
    }

    @Test
    fun roomIsWhatIsNeededPlusAMargin() {
        val margin = LowStorage.MARGIN_BYTES
        assertTrue(LowStorage.lacksRoom(usable = 100 + margin - 1, needed = 100))
        assertFalse(LowStorage.lacksRoom(usable = 100 + margin, needed = 100))
        assertTrue(LowStorage.lacksRoom(usable = 0, needed = 100))
    }

    @Test
    fun aFailedWriteLeavesNoTemporaryFile() {
        val dir = Files.createTempDirectory("store").toFile()
        // The temporary file's own name is taken by a folder: it can't be written.
        val target = File(dir, "a.json")
        File(dir, ".a.json.tmp").mkdirs()
        assertThrows(IOException::class.java) { atomicWrite(target, byteArrayOf(1)) }
        assertEquals(emptyList<String>(), dir.list().orEmpty().toList())
    }

    @Test
    fun theMessagesSayWhatWasSavedAndThatItIsStorage() {
        assertEquals("Saved 12 chapters, then ran out of storage. Free some space and try again.", LowStorage.chaptersMessage(12, full = true))
        assertEquals("Saved 1 chapter, then ran out of storage. Free some space and try again.", LowStorage.chaptersMessage(1, full = true))
        assertEquals(
            "Saved 0 chapters, then couldn't save any more on this device. Check its storage and try again.",
            LowStorage.chaptersMessage(0, full = false),
        )
        assertTrue("storage" in LowStorage.audiobookMessage(full = true))
        assertTrue("storage" in LowStorage.audiobookMessage(full = false))
    }
}
