package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.ReadingList

/**
 * Carrying over the retired Settings switches "Show Favourites on Home" and
 * "Show Want to read on Home". The eye in Manage categories is now the only
 * control for those rows, so a switch that was on while its built-in
 * category was hidden on Home turns the eye on (nothing the reader chose to
 * see disappears). Done once, online, with the categories loaded; the old
 * switches are forgotten only after it worked.
 */
object HomeRowsMigration {
    sealed interface Step {
        /** Not now (offline, or the categories not loaded yet): the old switches stay. */
        data object Wait : Step

        /**
         * Nothing to carry over for good: no switch was on, or the server has
         * no categories (its Home keeps the first-run layout). [clear]: forget
         * the switches (false on a server without categories, so a later
         * server with them still gets the reader's choice).
         */
        data class Done(val clear: Boolean) : Step

        /** Show these built-in categories on Home, then forget the switches. */
        data class Show(val listIds: List<Int>) : Step
    }

    fun step(
        favouritesOn: Boolean,
        wantToReadOn: Boolean,
        listsOffered: Boolean,
        listsLoaded: Boolean,
        reachable: Boolean,
        lists: List<ReadingList>,
    ): Step {
        if (!favouritesOn && !wantToReadOn) return Step.Done(clear = true)
        if (!listsOffered) return Step.Done(clear = false)
        if (!listsLoaded || !reachable) return Step.Wait
        val hidden = listOfNotNull(
            ReadingLists.favourites(lists)?.takeIf { favouritesOn && it.hiddenOnHome },
            ReadingLists.wantToRead(lists)?.takeIf { wantToReadOn && it.hiddenOnHome },
        )
        return if (hidden.isEmpty()) Step.Done(clear = true) else Step.Show(hidden.map { it.id })
    }
}
