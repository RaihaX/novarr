package au.com.atomicinsights.novarr.ui.components

import android.app.Activity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.window.layout.FoldingFeature
import androidx.window.layout.WindowInfoTracker
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import au.com.atomicinsights.novarr.domain.FoldPosture

/** The fold across this window; null where there is none (and for the first moment, until the system has said). */
val LocalFold = compositionLocalOf<FoldPosture?> { null }

/** Hands [content] the fold of [activity]'s window as [LocalFold], as the device is folded, bent and turned. */
@Composable
fun ProvideFold(activity: Activity, content: @Composable () -> Unit) {
    val postures = remember(activity) {
        WindowInfoTracker.getOrCreate(activity).windowLayoutInfo(activity)
            .map { info -> info.displayFeatures.filterIsInstance<FoldingFeature>().firstOrNull()?.posture() }
            .distinctUntilChanged()
    }
    val fold by postures.collectAsStateWithLifecycle(null)
    CompositionLocalProvider(LocalFold provides fold, content = content)
}

private fun FoldingFeature.posture() = FoldPosture(
    vertical = orientation == FoldingFeature.Orientation.VERTICAL,
    halfOpen = state == FoldingFeature.State.HALF_OPENED,
    left = bounds.left,
    top = bounds.top,
    right = bounds.right,
    bottom = bounds.bottom,
    separating = isSeparating,
    occluding = occlusionType == FoldingFeature.OcclusionType.FULL,
)
