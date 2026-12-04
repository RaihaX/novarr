package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Test
import au.com.atomicinsights.novarr.api.ReadingList
import au.com.atomicinsights.novarr.domain.HomeRowsMigration
import au.com.atomicinsights.novarr.domain.HomeRowsMigration.Step

/** The retired "Show Favourites / Want to read on Home" switches, carried over to the categories' eyes. */
class HomeRowsMigrationTest {
    private val want = ReadingList(10, "Want to read", 1, listOf(3), kind = ReadingList.KIND_WANT_TO_READ, position = 0)
    private val favourites = ReadingList(11, "Favourites", 2, listOf(2, 1), kind = ReadingList.KIND_FAVOURITES, position = 1)
    private val own = ReadingList(12, "Action", 2, listOf(1, 2), position = 2, hiddenOnHome = true)

    private fun step(
        fav: Boolean = false,
        wantOn: Boolean = false,
        offered: Boolean = true,
        loaded: Boolean = true,
        reachable: Boolean = true,
        lists: List<ReadingList> = listOf(want, favourites, own),
    ) = HomeRowsMigration.step(fav, wantOn, offered, loaded, reachable, lists)

    @Test
    fun noSwitchWasOnJustForgetsThem() {
        assertEquals(Step.Done(clear = true), step())
        // Even offline or on a server without categories: there is nothing to carry over.
        assertEquals(Step.Done(clear = true), step(offered = false, reachable = false))
    }

    @Test
    fun aSwitchOnWithItsEyeOffTurnsTheEyeOn() {
        val hidden = listOf(want.copy(hiddenOnHome = true), favourites.copy(hiddenOnHome = true), own)
        assertEquals(Step.Show(listOf(11)), step(fav = true, lists = hidden))
        assertEquals(Step.Show(listOf(10)), step(wantOn = true, lists = hidden))
        assertEquals(Step.Show(listOf(11, 10)), step(fav = true, wantOn = true, lists = hidden))
    }

    @Test
    fun aSwitchOnWithItsEyeAlreadyOnChangesNothing() {
        assertEquals(Step.Done(clear = true), step(fav = true, wantOn = true))
        // Only the built-in the switch was for: another hidden category stays hidden.
        assertEquals(Step.Done(clear = true), step(fav = true, lists = listOf(want.copy(hiddenOnHome = true), favourites, own)))
    }

    @Test
    fun waitsForTheServersListsAndAConnection() {
        assertEquals(Step.Wait, step(fav = true, loaded = false))
        assertEquals(Step.Wait, step(fav = true, reachable = false))
    }

    @Test
    fun aServerWithoutCategoriesKeepsTheSwitchesForLater() {
        assertEquals(Step.Done(clear = false), step(wantOn = true, offered = false))
    }

    @Test
    fun aMissingBuiltInIsSkipped() {
        // An older server without Favourites: nothing to show, the switches go.
        assertEquals(Step.Done(clear = true), step(fav = true, lists = listOf(want, own)))
    }
}
