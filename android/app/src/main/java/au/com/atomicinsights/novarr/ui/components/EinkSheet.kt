package au.com.atomicinsights.novarr.ui.components

import androidx.compose.animation.core.FiniteAnimationSpec
import androidx.compose.animation.core.snap
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.material3.BottomSheetDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.MotionScheme
import androidx.compose.material3.SheetState
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.dp
import au.com.atomicinsights.novarr.ui.theme.LocalEink

/**
 * Every modal bottom sheet in the app. Outside e-ink mode it is Material's
 * own [ModalBottomSheet], unchanged. On e-ink (where a slide is a smear of
 * ghosting and a grey scrim is a grey page) it appears and goes at once, the
 * page behind it stays as it is (a transparent scrim), and a solid 1 dp edge
 * takes the place of the shadow.
 *
 * [sheetState] can be passed in when the caller hides the sheet itself
 * (the chapter list closes it after a choice); the motion it uses is set by
 * the sheet from the theme, so where it was created doesn't matter.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun NovarrBottomSheet(
    onDismissRequest: () -> Unit,
    skipPartiallyExpanded: Boolean = false,
    sheetState: SheetState = rememberModalBottomSheetState(skipPartiallyExpanded = skipPartiallyExpanded),
    content: @Composable ColumnScope.() -> Unit,
) {
    val eink = LocalEink.current
    InstantMotionOnEink {
        ModalBottomSheet(
            onDismissRequest = onDismissRequest,
            sheetState = sheetState,
            scrimColor = if (eink) Color.Transparent else BottomSheetDefaults.ScrimColor,
            tonalElevation = if (eink) 0.dp else BottomSheetDefaults.Elevation,
            modifier = if (eink) Modifier.border(1.dp, MaterialTheme.colorScheme.onSurface, BottomSheetDefaults.ExpandedShape) else Modifier,
            content = content,
        )
    }
}

/**
 * [content] with every motion the theme hands out (a sheet's slide and
 * scrim fade, a menu's grow and fade) finishing at once on e-ink. Outside
 * e-ink the theme's own motion. Always the same composition shape, so
 * switching e-ink mode doesn't reset what is inside.
 */
@Composable
fun InstantMotionOnEink(content: @Composable () -> Unit) {
    MaterialTheme(
        colorScheme = MaterialTheme.colorScheme,
        motionScheme = if (LocalEink.current) InstantMotion else MaterialTheme.motionScheme,
        shapes = MaterialTheme.shapes,
        typography = MaterialTheme.typography,
        content = content,
    )
}

/** E-ink: every motion finishes at once. */
private object InstantMotion : MotionScheme {
    override fun <T> defaultSpatialSpec(): FiniteAnimationSpec<T> = snap()
    override fun <T> fastSpatialSpec(): FiniteAnimationSpec<T> = snap()
    override fun <T> slowSpatialSpec(): FiniteAnimationSpec<T> = snap()
    override fun <T> defaultEffectsSpec(): FiniteAnimationSpec<T> = snap()
    override fun <T> fastEffectsSpec(): FiniteAnimationSpec<T> = snap()
    override fun <T> slowEffectsSpec(): FiniteAnimationSpec<T> = snap()
}
