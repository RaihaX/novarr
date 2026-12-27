package au.com.atomicinsights.novarr.ui.series

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.ProgressLine
import au.com.atomicinsights.novarr.ui.theme.LocalEink

/**
 * A book series in a grid (Library's Books, Listen): its first book's cover
 * with two sheets behind it (a stack), the series name and [caption] ("4
 * books"). [progress]: the line on the cover, or none. [onLongClick]: starts
 * a multi-select with every member (the grid then shows them one by one).
 * A comic collection (Library's Comics) looks the same; [openLabel] and
 * [selectLabel] are what a tap and a long-press are announced as.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun BookSeriesTile(
    name: String,
    coverUrl: String?,
    caption: String,
    progress: Float?,
    onLongClick: (() -> Unit)? = null,
    openLabel: String = "Open series",
    selectLabel: String = "Select its books",
    onClick: () -> Unit,
) {
    val haptics = LocalHapticFeedback.current
    Column(
        Modifier
            .then(
                if (onLongClick != null) {
                    Modifier.combinedClickable(
                        onClickLabel = openLabel,
                        role = Role.Button,
                        onClick = onClick,
                        onLongClick = {
                            haptics.performHapticFeedback(HapticFeedbackType.LongPress)
                            onLongClick()
                        },
                        onLongClickLabel = selectLabel,
                    )
                } else {
                    Modifier.clickable(onClickLabel = openLabel, role = Role.Button, onClick = onClick)
                },
            )
            .semantics(mergeDescendants = true) {},
        verticalArrangement = Arrangement.spacedBy(6.dp),
    ) {
        StackedCover(coverUrl, name) {
            if (progress != null) {
                Box(Modifier.align(Alignment.BottomCenter).padding(6.dp)) {
                    ProgressLine(progress, color = Color.White, track = Color.Black.copy(alpha = 0.35f))
                }
            }
        }
        Text(name, style = MaterialTheme.typography.labelLarge, maxLines = 2, overflow = TextOverflow.Ellipsis)
        Text(caption, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
}

/**
 * A cover with two sheets peeking out above and to the right of it: "more
 * than one book". The sheets sit inside the tile's width, so a series tile
 * lines up with the single covers beside it. E-ink: white sheets with a solid
 * outline instead of tinted ones.
 */
@Composable
private fun StackedCover(url: String?, title: String, overlay: @Composable androidx.compose.foundation.layout.BoxScope.() -> Unit) {
    val eink = LocalEink.current
    val scheme = MaterialTheme.colorScheme
    val shape = RoundedCornerShape(6.dp)
    val step = 4.dp
    Box(Modifier.padding(top = step * 2, end = step * 2)) {
        listOf(2, 1).forEach { depth ->
            Surface(
                shape = shape,
                color = if (eink) scheme.surface else if (depth == 2) scheme.surfaceContainerHighest else scheme.surfaceContainerHigh,
                border = if (eink) BorderStroke(1.dp, scheme.outline) else BorderStroke(0.5.dp, scheme.onSurface.copy(alpha = 0.12f)),
                modifier = Modifier.matchParentSize().offset(x = step * depth, y = -step * depth),
            ) {}
        }
        Cover(url, title, overlay = overlay)
    }
}
