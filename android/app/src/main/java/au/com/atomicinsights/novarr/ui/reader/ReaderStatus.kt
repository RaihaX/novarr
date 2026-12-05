package au.com.atomicinsights.novarr.ui.reader

import android.content.Context
import android.content.Intent
import android.os.Build
import android.text.format.DateFormat
import android.util.Log
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.State
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithCache
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.graphics.ColorFilter
import androidx.compose.ui.graphics.ColorMatrix
import androidx.compose.ui.graphics.Paint
import androidx.compose.ui.graphics.drawscope.drawIntoCanvas
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import kotlinx.coroutines.delay
import java.util.Locale
import au.com.atomicinsights.novarr.domain.BookProgress
import au.com.atomicinsights.novarr.domain.Eink
import au.com.atomicinsights.novarr.domain.ReadingStatus
import au.com.atomicinsights.novarr.domain.SharpText
import au.com.atomicinsights.novarr.ui.theme.BrandFonts

/**
 * The status line's text (the clock, the scroll percentage, the paged
 * reader's "12 / 48" and the whole book's percentage): 14sp, large enough
 * to read at arm's length on a 7" e-ink screen (it was the 11sp label
 * size, which the owner found too small on a Boox). Quiet on a phone; the page's full text colour on e-ink, where
 * grey text is dithered and looks faint.
 */
@Composable
internal fun statusStyle(colors: ReaderColors): TextStyle =
    MaterialTheme.typography.labelLarge.copy(
        fontFamily = BrandFonts.GeistMono,
        fontSize = STATUS_TEXT_SIZE,
        color = if (colors.eink) colors.text else colors.secondary.copy(alpha = 0.6f),
    )

private val STATUS_TEXT_SIZE = 14.sp

/**
 * The time of day ("14:07" or "2:07 PM", following the device's 12/24-hour
 * setting), without seconds. It wakes once a minute, only while the reader
 * is on screen (started). Not read out by TalkBack: it would be noise.
 */
@Composable
internal fun ReaderClock(colors: ReaderColors, modifier: Modifier = Modifier) {
    val context = LocalContext.current
    val lifecycle = LocalLifecycleOwner.current.lifecycle
    var time by remember { mutableStateOf(clockText(context, System.currentTimeMillis())) }
    LaunchedEffect(lifecycle) {
        lifecycle.repeatOnLifecycle(Lifecycle.State.STARTED) {
            while (true) {
                val now = System.currentTimeMillis()
                time = clockText(context, now)
                delay(ReadingStatus.millisUntilNextMinute(now))
            }
        }
    }
    Text(time, style = statusStyle(colors), maxLines = 1, modifier = modifier.clearAndSetSemantics { })
}

/** [millis] as the device shows the time: its 12/24-hour choice, in the reader's locale, no seconds. */
private fun clockText(context: Context, millis: Long): String {
    val skeleton = if (DateFormat.is24HourFormat(context)) "Hm" else "hm"
    return DateFormat.format(DateFormat.getBestDateTimePattern(Locale.getDefault(), skeleton), millis).toString()
}

/**
 * "Sharper text": draws this node into its own layer whose alpha is
 * steepened as it is composited (SharpText). Only for nodes that draw text
 * and nothing opaque behind it. Disabled, it adds nothing (no layer). The
 * layer reaches a little past the node, so overhanging letters are not clipped.
 */
internal fun Modifier.sharpText(enabled: Boolean): Modifier = if (!enabled) this else drawWithCache {
    val paint = Paint().apply { colorFilter = ColorFilter.colorMatrix(ColorMatrix(SharpText.matrix())) }
    val bleed = 16.dp.toPx()
    val bounds = Rect(-bleed, -bleed, size.width + bleed, size.height + bleed)
    onDrawWithContent {
        drawIntoCanvas { canvas ->
            canvas.saveLayer(bounds, paint)
            drawContent()
            canvas.restore()
        }
    }
}

/** The Onyx broadcast that makes a Boox do a full-screen refresh (the action Onyx's own SDK sends). */
private const val ONYX_REFRESH = "onyx.android.intent.action.REFRESH_SCREEN"

/** Asks an Onyx Boox for a full-screen refresh; does nothing elsewhere, and never throws. */
internal fun requestFullRefresh(context: Context) {
    if (!Eink.isOnyx(Build.MANUFACTURER, Build.BRAND)) return
    try {
        context.sendBroadcast(Intent(ONYX_REFRESH))
    } catch (e: Exception) {
        Log.w("NovarrReader", "full refresh broadcast failed", e)
    }
}

/**
 * The status line's three places on one row, lined up with the text
 * column: the clock at the start, [centre] (the chapter's page count or
 * percentage) in the middle, and [bookPercent] (how far through the whole
 * book, BookProgress) at the end, right-aligned to the text's margin. The
 * middle is measured first and the two sides share what is left equally, so
 * the middle stays centred and a narrow screen (or a large font scale)
 * clips a side rather than running the three into each other. The values
 * are read here, through lambdas, so a page turn or a scroll redraws only
 * this row. None of it is read out by TalkBack (as the clock).
 */
@Composable
internal fun StatusRow(colors: ReaderColors, centre: () -> String?, bookPercent: () -> Int?, modifier: Modifier = Modifier) {
    val style = statusStyle(colors)
    Row(modifier.clearAndSetSemantics { }, verticalAlignment = Alignment.CenterVertically) {
        Box(Modifier.weight(1f)) { ReaderClock(colors) }
        centre()?.let { Text(it, style = style, maxLines = 1, softWrap = false, modifier = Modifier.padding(horizontal = 8.dp)) }
        Box(Modifier.weight(1f), contentAlignment = Alignment.CenterEnd) {
            bookPercent()?.let { Text("$it%", style = style, maxLines = 1, softWrap = false) }
        }
    }
}

/**
 * Where chapter [chapterId] sits in the book per the reader's chapter list
 * (BookProgress.span): worked out again only when the list changes, and
 * read through the State (`by`) only where it is used, so a new list
 * redraws the status line, not the page.
 */
@Composable
internal fun rememberBookSpan(model: BaseReaderViewModel, chapterId: Int): State<BookProgress.Span?> =
    remember(model, chapterId) { derivedStateOf { model.chapterList?.let { BookProgress.span(it, chapterId) } } }

/**
 * The scrolled reader's status line: the time at the start edge, the
 * chapter's [percent] (when there is one) in the middle and the whole
 * book's [bookPercent] at the end (StatusRow), on the reader's background,
 * above the navigation bar ([bottomInset]). It sits below the list, not over
 * it, so the text never runs under it.
 */
@Composable
internal fun ScrollStatusStrip(
    colors: ReaderColors,
    bottomInset: Dp,
    maxWidth: Dp,
    margin: Dp,
    percent: () -> Int?,
    bookPercent: () -> Int?,
    modifier: Modifier = Modifier,
) {
    Box(
        modifier
            .fillMaxWidth()
            .background(colors.background)
            .padding(bottom = bottomInset)
            .padding(top = 4.dp, bottom = 10.dp),
        contentAlignment = Alignment.Center,
    ) {
        // Lined up with the text column's edges.
        StatusRow(
            colors,
            centre = { percent()?.let { "$it%" } },
            bookPercent = bookPercent,
            modifier = Modifier.widthIn(max = maxWidth).fillMaxWidth().padding(horizontal = margin),
        )
    }
}
