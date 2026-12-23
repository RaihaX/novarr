package au.com.atomicinsights.novarr.ui.components

import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.snapshots.Snapshot

/**
 * For a list whose first row is the [OfflinePill] while [shown]. A list holds
 * on to its first visible row, so a pill arriving above it would land just
 * out of sight: a list resting at its top stays at the top instead. One
 * scrolled down is left where it is.
 */
@Composable
fun KeepPillInView(shown: Boolean, list: LazyListState) =
    KeepPillInView(shown, atTop = { !list.canScrollBackward }, toTop = { list.requestScrollToItem(0) })

@Composable
fun KeepPillInView(shown: Boolean, grid: LazyGridState) =
    KeepPillInView(shown, atTop = { !grid.canScrollBackward }, toTop = { grid.requestScrollToItem(0) })

@Composable
private fun KeepPillInView(shown: Boolean, atTop: () -> Boolean, toTop: () -> Unit) {
    val before = remember { mutableStateOf(shown) }
    // After composition and before the list is measured with its new row, so nothing jumps on screen.
    SideEffect {
        Snapshot.withoutReadObservation {
            if (shown && !before.value && atTop()) toTop()
            before.value = shown
        }
    }
}
