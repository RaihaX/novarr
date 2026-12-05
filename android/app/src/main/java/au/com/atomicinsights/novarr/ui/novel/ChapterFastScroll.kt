package au.com.atomicinsights.novarr.ui.novel

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.EnterTransition
import androidx.compose.animation.ExitTransition
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectVerticalDragGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.filterNotNull
import au.com.atomicinsights.novarr.domain.ChapterScroll

/** The rows of a chapter list as the page lays them out: where they start in the page's list and how many there are. */
internal data class ChapterRowsSpan(val firstItem: Int, val count: Int) {
    /** The chapter rows at least partly on screen (row indexes), or null when none is. */
    fun visibleRows(list: LazyListState): IntRange? {
        val rows = list.layoutInfo.visibleItemsInfo.map { it.index - firstItem }.filter { it in 0 until count }
        return if (rows.isEmpty()) null else rows.min()..rows.max()
    }

    /** How many chapter rows fit on screen, from the rows shown (a guess of 10 before any is). */
    fun rowsPerScreen(list: LazyListState): Int {
        val info = list.layoutInfo
        val sizes = info.visibleItemsInfo.filter { it.index - firstItem in 0 until count }.map { it.size }
        if (sizes.isEmpty()) return 10
        val viewport = info.viewportEndOffset - info.viewportStartOffset
        return (viewport / sizes.average()).toInt().coerceAtLeast(1)
    }
}

/**
 * A draggable thumb on the list's right edge for a long chapter list. It
 * shows while the list scrolls (always on e-ink, where nothing fades), and
 * while dragged it moves the list and shows the label of the row it is at.
 * TalkBack users have "Jump to where I am" and the chapter search instead,
 * so the thumb is left out of the accessibility tree.
 */
@Composable
internal fun ChapterFastScroller(
    list: LazyListState,
    span: ChapterRowsSpan,
    labelAt: (Int) -> String,
    eink: Boolean,
    modifier: Modifier = Modifier,
) {
    if (span.count < ChapterScroll.FAST_SCROLL_MIN) return
    var dragFraction by remember { mutableStateOf<Float?>(null) }
    var shown by remember { mutableStateOf(eink) }
    val scrolling = list.isScrollInProgress
    LaunchedEffect(scrolling, dragFraction == null, eink) {
        if (eink || scrolling || dragFraction != null) shown = true
        else {
            delay(1_500)
            shown = false
        }
    }
    val fraction by remember(span) {
        derivedStateOf {
            val first = (list.firstVisibleItemIndex - span.firstItem).coerceAtLeast(0)
            ChapterScroll.thumbFraction(first, span.count, span.rowsPerScreen(list))
        }
    }
    // The list follows the finger; a newer position overtakes a jump still being made.
    LaunchedEffect(span) {
        snapshotFlow { dragFraction }.filterNotNull().collectLatest { f ->
            list.scrollToItem(span.firstItem + ChapterScroll.topFor(f, span.count, span.rowsPerScreen(list)))
        }
    }
    val thumbHeight = 48.dp
    BoxWithConstraints(modifier.fillMaxHeight().clearAndSetSemantics { }) {
        val density = LocalDensity.current
        val travel = with(density) { (maxHeight - thumbHeight).toPx() }.coerceAtLeast(1f)
        val at = dragFraction ?: fraction
        AnimatedVisibility(
            shown,
            enter = if (eink) EnterTransition.None else fadeIn(),
            exit = if (eink) ExitTransition.None else fadeOut(),
            modifier = Modifier.align(Alignment.TopEnd).offset { IntOffset(0, (at * travel).toInt()) },
        ) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                dragFraction?.let { f ->
                    Surface(
                        shape = RoundedCornerShape(8.dp),
                        color = MaterialTheme.colorScheme.inverseSurface,
                        contentColor = MaterialTheme.colorScheme.inverseOnSurface,
                        modifier = Modifier.padding(end = 8.dp).widthIn(max = 240.dp),
                    ) {
                        Text(
                            labelAt(ChapterScroll.indexAt(f, span.count)),
                            style = MaterialTheme.typography.labelLarge,
                            maxLines = 2,
                            overflow = TextOverflow.Ellipsis,
                            modifier = Modifier.padding(horizontal = 12.dp, vertical = 8.dp),
                        )
                    }
                }
                // A 32 dp wide grip around a slim bar: easy to catch, quiet to look at.
                Box(
                    Modifier
                        .size(width = 32.dp, height = thumbHeight)
                        .pointerInput(span, travel) {
                            detectVerticalDragGestures(
                                onDragStart = { dragFraction = fraction },
                                onDragEnd = { dragFraction = null },
                                onDragCancel = { dragFraction = null },
                            ) { change, dy ->
                                change.consume()
                                dragFraction = ((dragFraction ?: fraction) + dy / travel).coerceIn(0f, 1f)
                            }
                        },
                    contentAlignment = Alignment.Center,
                ) {
                    Box(
                        Modifier
                            .size(width = 6.dp, height = 40.dp)
                            .background(
                                if (dragFraction != null) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant.copy(alpha = 0.7f),
                                CircleShape,
                            ),
                    )
                }
            }
        }
    }
}
