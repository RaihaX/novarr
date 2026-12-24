package au.com.atomicinsights.novarr

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceUntilIdle
import kotlinx.coroutines.test.resetMain
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.test.setMain
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AuthorCatalogueAnswer
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.WantedAnswer
import au.com.atomicinsights.novarr.api.WantedSeriesAnswer
import au.com.atomicinsights.novarr.app.Loaded
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.AuthorPage
import au.com.atomicinsights.novarr.ui.series.AuthorSource
import au.com.atomicinsights.novarr.ui.series.AuthorViewModel

/** The author's screen over a made-up server: its loads, its saved copy, Add and Add all. */
@OptIn(ExperimentalCoroutinesApi::class)
class AuthorViewModelTest {
    /** Answers as [AppModel.load] and the client do; what is asked of it is kept in [adds] and [allAdds]. */
    private class Source : AuthorSource {
        override val serverAnswered = MutableStateFlow(0)
        override val connected = true
        var saved: AuthorCatalogueAnswer? = null

        /** The server's page as of now, or its refusal. */
        var page: () -> AuthorCatalogueAnswer = { answer() }
        var loads = 0
        var removed = 0

        /** The next load's answer, built when it was asked for, arrives only once this completes. */
        var slowLoad: CompletableDeferred<Unit>? = null
        var add: suspend () -> WantedAnswer = { WantedAnswer(label = "On the wanted list", message = "Undertow is on the wanted list.") }
        var addAll: suspend () -> WantedSeriesAnswer = { WantedSeriesAnswer(added = 2, message = "2 books added.") }
        val adds = mutableListOf<Triple<String, String, String?>>()
        val allAdds = mutableListOf<Pair<String, Int>>()
        val failures = mutableListOf<ApiError>()

        override suspend fun cached(author: String) = saved

        override suspend fun load(author: String): Loaded<AuthorCatalogueAnswer> {
            loads++
            val built = runCatching { page() }
            slowLoad?.also { slowLoad = null }?.await()
            return built.fold(
                onSuccess = {
                    SavedCopyRetry.noteAnswer()
                    noteSuccess()
                    saved = it
                    Loaded(it, false, null)
                },
                onFailure = {
                    noteFailure(it as ApiError)
                    Loaded(saved, saved != null, it)
                },
            )
        }

        override suspend fun removeCached(author: String) {
            removed++
            saved = null
        }

        override suspend fun addWanted(title: String, author: String, coverUrl: String?): WantedAnswer {
            adds += Triple(title, author, coverUrl)
            return add()
        }

        override suspend fun addWantedSeries(author: String, hardcoverId: Int): WantedSeriesAnswer {
            allAdds += author to hardcoverId
            return addAll()
        }

        override fun noteSuccess() { serverAnswered.value++ }
        override fun noteFailure(error: ApiError) { failures += error }
    }

    private val main = StandardTestDispatcher()
    private val source = Source()
    private val model by lazy { AuthorViewModel(source, "Ada Wren", background = main) }
    private val card get() = model.page!!.more.single()
    private val undertow get() = card.entries.first()

    @Before
    fun setUp() = Dispatchers.setMain(main)

    @After
    fun tearDown() = Dispatchers.resetMain()

    private fun TestScope.open() {
        model.load()
        advanceUntilIdle()
    }

    // Loads

    @Test
    fun theFirstLoadShowsThePage() = runTest {
        open()
        assertEquals("Ada Wren", model.page?.name)
        assertEquals(2, card.toAdd)
        assertFalse(model.fromCache)
        assertFalse(model.offline)
        assertNull(model.failure)
        // Within the minute it is not asked for again.
        model.loadIfStale()
        advanceUntilIdle()
        assertEquals(1, source.loads)
    }

    @Test
    fun offlineShowsTheSavedCopy() = runTest {
        source.saved = answer()
        source.page = { throw ApiError.Unreachable("no route") }
        open()
        assertNotNull(model.page)
        assertTrue(model.fromCache)
        assertTrue(model.offline)
        assertNull(model.failure)
    }

    @Test
    fun offlineWithoutASavedCopySaysWhy() = runTest {
        source.page = { throw ApiError.TimedOut }
        open()
        assertNull(model.page)
        assertFalse(model.fromCache)
        assertTrue(model.offline)
        assertEquals("The server took too long to answer.", model.failure)
    }

    @Test
    fun anAuthorWhoIsGoneTakesThePageAndTheSavedCopyAway() = runTest {
        source.saved = answer()
        source.page = { throw ApiError.Http(404, "Nothing by that author.", code = "unknown_author") }
        open()
        assertNull(model.page)
        assertEquals("Nothing by that author.", model.unknown)
        assertNull(model.failure)
        assertNull(source.saved)
        assertEquals(1, source.removed)
    }

    @Test
    fun anOlderServerLeavesTheSavedCopyOnScreen() = runTest {
        source.saved = answer()
        source.page = { throw ApiError.Http(404, "Not found.") }
        open()
        assertNotNull(model.page)
        assertTrue(model.fromCache)
        assertNull(model.failure)
        assertNull(model.unknown)
        assertNotNull(source.saved)
        assertEquals(0, source.removed)
    }

    @Test
    fun anOlderServerWithNothingSavedSaysSo() = runTest {
        source.page = { throw ApiError.Http(404, "Not found.") }
        open()
        assertNull(model.page)
        assertNull(model.unknown)
        assertEquals("This Novarr server doesn't offer authors' pages yet. Update the server to see them here.", model.failure)
    }

    // Add

    @Test
    fun addMarksTheBookAndLeavesOneLessToAdd() = runTest {
        open()
        model.add(undertow)
        advanceUntilIdle()
        assertEquals(listOf(Triple("Undertow", "Ada Wren", null)), source.adds)
        assertEquals("On the wanted list", undertow.asked)
        assertEquals(1, card.toAdd)
        assertEquals("Undertow is on the wanted list.", model.notice)
        assertTrue(model.adding.isEmpty())
        assertEquals(1, source.loads)
    }

    @Test
    fun aDoubleTapOnAddSendsOne() = runTest {
        open()
        val entry = undertow
        model.add(entry)
        model.add(entry)
        advanceUntilIdle()
        assertEquals(1, source.adds.size)
    }

    @Test
    fun anAddWithoutAnAnswerIsAPlainFailure() = runTest {
        open()
        source.add = { throw ApiError.TimedOut }
        model.add(undertow)
        advanceUntilIdle()
        assertEquals("The server took too long to answer.", model.notice)
        assertNull(undertow.asked)
        assertEquals(listOf<ApiError>(ApiError.TimedOut), source.failures)
        assertEquals(1, source.loads)
    }

    @Test
    fun anAnswerFromBeforeAnAddDoesNotBringItsButtonBack() = runTest {
        open()
        val late = CompletableDeferred<Unit>()
        source.slowLoad = late
        model.load()
        advanceUntilIdle()
        model.add(undertow)
        advanceUntilIdle()
        assertEquals("On the wanted list", undertow.asked)

        // The server has it by now; what is on its way was built before.
        source.page = { answer(undertow = "true", toAdd = 1) }
        val again = CompletableDeferred<Unit>()
        late.complete(Unit)
        source.slowLoad = again
        advanceUntilIdle()
        assertEquals(3, source.loads)
        assertEquals("On the wanted list", undertow.asked)
        assertEquals(1, card.toAdd)

        again.complete(Unit)
        advanceUntilIdle()
        assertEquals(3, source.loads)
        assertEquals("On the wanted list", undertow.asked)
        assertFalse(model.fromCache)
    }

    // Add all

    private fun TestScope.addAll() {
        model.confirming = card
        assertTrue(source.allAdds.isEmpty())
        model.addAll(model.confirming!!)
        assertNull(model.confirming)
        advanceUntilIdle()
    }

    @Test
    fun addAllIsSentOnceConfirmedAndLoadsAgain() = runTest {
        open()
        source.page = { answer(undertow = "true", toAdd = 0) }
        addAll()
        assertEquals(listOf("Ada Wren" to 92), source.allAdds)
        assertEquals("2 books added.", model.notice)
        assertEquals(2, source.loads)
        assertEquals(0, card.toAdd)
        assertTrue(model.adding.isEmpty())
    }

    @Test
    fun addAllLoadsAgainWhileAnOlderLoadIsStillRunning() = runTest {
        open()
        val late = CompletableDeferred<Unit>()
        source.slowLoad = late
        model.load()
        advanceUntilIdle()
        source.page = { answer(undertow = "true", toAdd = 0) }
        addAll()
        assertEquals(3, source.loads)
        assertEquals(0, card.toAdd)
        late.complete(Unit)
        advanceUntilIdle()
        // The older answer is asked for again, not shown.
        assertEquals(4, source.loads)
        assertEquals(0, card.toAdd)
    }

    @Test
    fun addAllWithoutAnAnswerSaysSomeMayBeAddedAndLoadsAgain() = runTest {
        open()
        // A gateway's status is no answer either: the server may have run the request.
        for (error in listOf(ApiError.TimedOut, ApiError.Unreachable("reset"), ApiError.Http(504, null), ApiError.Http(524, null), ApiError.Http(502, null))) {
            source.allAdds.clear()
            val before = source.loads
            source.addAll = { throw error }
            source.page = { answer(undertow = "true", toAdd = 1) }
            addAll()
            assertEquals("No answer from the server. Some of the books may have been added.", model.notice)
            assertEquals(before + 1, source.loads)
            assertEquals("On the wanted list", undertow.asked)
        }
        // The server is not marked unreachable: the reload was answered.
        assertTrue(source.failures.isEmpty())
        assertFalse(model.offline)
        assertTrue(model.adding.isEmpty())
    }

    @Test
    fun addAllForAnUncertainAuthorSaysSoAndLoadsAgain() = runTest {
        open()
        source.addAll = { throw ApiError.Http(409, "Confirm the author first.", code = "author_uncertain") }
        source.page = { answer(uncertain = true) }
        addAll()
        assertEquals("Confirm the author first.", model.notice)
        assertEquals(2, source.loads)
        assertTrue(model.page!!.uncertain)
    }

    @Test
    fun anyOtherRefusalOfAddAllIsOnlySaid() = runTest {
        open()
        source.addAll = { throw ApiError.Http(422, "Too many books.", code = "too_many") }
        addAll()
        assertEquals("Too many books.", model.notice)
        assertEquals(AuthorPage.State.FOUND, model.page!!.state)
        assertEquals(1, source.loads)
    }

    private companion object {
        /** Ada Wren's page: a series with two books missing. [undertow]: its `wanted`. */
        fun answer(undertow: String = "null", toAdd: Int = 2, uncertain: Boolean = false): AuthorCatalogueAnswer =
            NovarrJson.decodeFromString(
                AuthorCatalogueAnswer.serializer(),
                """{"author": {"name": "Ada Wren"}, "can_add": true, "catalogue": {"state": "found", "uncertain": $uncertain},
                    "more": [{"hardcover_id": 92, "name": "Sea", "held": 0, "missing": 2, "to_add": $toAdd, "entries": [
                        {"position": 1, "title": "Undertow", "authors": ["Ada Wren"], "wanted": $undertow},
                        {"position": 2, "title": "Ebb", "authors": ["Ada Wren"], "wanted": null}]}]}""",
            )
    }
}
