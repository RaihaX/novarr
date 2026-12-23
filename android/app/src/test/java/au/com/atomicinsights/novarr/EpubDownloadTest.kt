package au.com.atomicinsights.novarr

import java.io.File
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.EpubState
import au.com.atomicinsights.novarr.api.LocalFileException
import au.com.atomicinsights.novarr.domain.EpubDownload
import au.com.atomicinsights.novarr.domain.EpubDownload.Step

class EpubDownloadTest {
    private val url = "http://host:8080/novels/7/epub"

    private fun next(state: EpubState, isBook: Boolean = false, asked: Boolean = false) = EpubDownload.next(state, isBook, asked)

    @Test
    fun aFreshFileIsDownloadedAndTheRestIsBuilt() {
        assertEquals(Step.Download, next(EpubState("ready", downloadUrl = url)))
        assertEquals(Step.Build, next(EpubState("ready", stale = true, downloadUrl = url)))
        assertEquals(Step.Build, next(EpubState("missing", message = "This novel has no downloaded chapters yet.")))
        // An earlier build's failure is no answer to this download: try again.
        assertEquals(Step.Build, next(EpubState("failed", message = "The EPUB build failed.", downloadUrl = url)))
        assertEquals(Step.Wait, next(EpubState("building")))
    }

    @Test
    fun afterOneBuildItsOutcomeIsTheAnswer() {
        assertEquals(Step.Wait, next(EpubState("building", downloadUrl = url), asked = true))
        // Another chapter arrived during the build: no second build.
        assertEquals(Step.Download, next(EpubState("ready", stale = true, downloadUrl = url), asked = true))
        assertEquals(Step.Fail("The EPUB build failed: disk full."), next(EpubState("failed", message = "The EPUB build failed: disk full."), asked = true))
        // The server gave the build up without a result.
        assertEquals(Step.Fail(EpubDownload.BUILD_FAILED), next(EpubState("missing"), asked = true))
        assertEquals(Step.Fail(EpubDownload.BUILD_FAILED), next(EpubState(null), asked = true))
    }

    @Test
    fun aBookIsNeverBuilt() {
        // A book is never built: its ePub is the uploaded file, whatever the server says about it.
        for (status in listOf("ready", "missing", "failed", "building", null)) for (stale in listOf(true, false)) for (asked in listOf(true, false)) {
            assertEquals(Step.Download, next(EpubState(status, stale, downloadUrl = url), isBook = true, asked = asked))
            assertEquals(Step.Fail(EpubDownload.BOOK_MISSING), next(EpubState(status, stale), isBook = true, asked = asked))
        }
    }

    @Test
    fun pollingSlowsDownAndSurvivesABriefOutage() {
        assertEquals(3_000L, EpubDownload.pollDelayMs(0))
        assertEquals(10_000L, EpubDownload.pollDelayMs(60_000))
        assertTrue(EpubDownload.keepWaiting(ApiError.TimedOut))
        assertTrue(EpubDownload.keepWaiting(ApiError.Http(429, null)))
        assertFalse(EpubDownload.keepWaiting(ApiError.Http(500, null)))
        assertFalse(EpubDownload.keepWaiting(ApiError.Http(401, null)))
    }

    @Test
    fun theFileComesFromTheConnectedServerOnly() {
        assertEquals("https://host/novels/7/epub", EpubDownload.fileUrl("https://host", "http://other.test:81/novels/7/epub").toString())
        assertEquals("http://host:8080/novels/7/epub?v=1", EpubDownload.fileUrl("http://host:8080", "/novels/7/epub?v=1").toString())
        assertNull(EpubDownload.fileUrl("http://host", null))
        assertNull(EpubDownload.fileUrl("http://host", " "))
        assertNull(EpubDownload.fileUrl("http://host", "ftp://host/x"))
    }

    @Test
    fun namesAndContent() {
        assertEquals("Dune - Frank Herbert.epub", EpubDownload.filename("Dune - Frank Herbert.epub", "Dune"))
        assertEquals("What If.epub", EpubDownload.filename(null, "What/ If?"))
        assertEquals("book.epub", EpubDownload.filename(" ", null))
        assertTrue(EpubDownload.looksLikeEpub("PK".toByteArray()))
        assertFalse(EpubDownload.looksLikeEpub("<!".toByteArray()))
        assertFalse(EpubDownload.looksLikeEpub(ByteArray(0)))
    }

    @Test
    fun messages() {
        assertEquals("This novel has no downloaded chapters yet.", EpubDownload.message(ApiError.Http(422, "This novel has no downloaded chapters yet.")))
        assertEquals("Not found on the server (404).", EpubDownload.message(ApiError.Http(404, "Use “Generate ePub” first.")))
    }

    @Test
    fun theWire() = runTest {
        val body = """{"epub":{"status":"ready","stale":false,"generated_at":"2026-12-01T00:00:00+00:00","size":12,"filename":"A - B.epub","download_url":"http://host/novels/7/epub","message":null}}"""
        val server = FakeServer { if (it.method == "POST") 202 to """{"epub":{"status":"building","stale":false,"filename":null,"download_url":null}}""" else 200 to body }
        val client = ApiClient("http://host", server.client, token = "tok")
        assertEquals(EpubState("ready", false, "A - B.epub", "http://host/novels/7/epub"), client.epub(7))
        assertEquals(EpubState("building"), client.buildEpub(7))
        assertEquals(listOf("GET /api/v1/novels/7/epub", "POST /api/v1/novels/7/epub"), server.requests.map { "${it.method} ${it.url.encodedPath}" })
    }

    @Test
    fun theFileIsFetchedWithTheSignInAndErrorsAreTheUsualOnes() = runTest {
        val file = File.createTempFile("epub", ".tmp")
        try {
            var answer = 200 to "PK-the-book"
            val server = FakeServer { answer }
            var rejected: String? = null
            val client = ApiClient("http://host", server.client, token = "tok", onUnauthorized = { rejected = it })
            val target = EpubDownload.fileUrl("http://host", url)!!
            var last = 0L to 0L
            client.downloadEpub(target, file) { done, total -> last = done to total }
            assertEquals("PK-the-book", file.readText())
            assertEquals(11L to 11L, last)
            assertEquals("Bearer tok", server.requests.single().header("Authorization"))
            assertEquals("http://host/novels/7/epub", server.requests.single().url.toString())

            answer = 401 to """{"message":"Sign in to continue.","code":"unauthenticated"}"""
            try {
                client.downloadEpub(target, file) { _, _ -> }
                fail("a 401 must throw")
            } catch (e: ApiError.Http) {
                assertEquals(401, e.status)
                assertEquals("tok", rejected)
            }

            // A full or unwritable disk is not reported as an unreachable server.
            answer = 200 to "PK"
            try {
                client.downloadEpub(target, File(file, "not-a-folder")) { _, _ -> }
                fail("an unwritable file must throw")
            } catch (_: LocalFileException) {
            }
        } finally {
            file.delete()
        }
    }
}
