package au.com.atomicinsights.novarr.widget

import android.content.Context
import androidx.compose.material3.ColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.produceState
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.glance.ColorFilter
import androidx.glance.GlanceId
import androidx.glance.GlanceModifier
import androidx.glance.Image
import androidx.glance.ImageProvider
import androidx.glance.LocalContext
import androidx.glance.LocalSize
import androidx.glance.action.clickable
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.GlanceAppWidgetReceiver
import androidx.glance.appwidget.LinearProgressIndicator
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.appWidgetBackground
import androidx.glance.appwidget.provideContent
import androidx.glance.background
import androidx.glance.color.ColorProvider
import androidx.glance.layout.Alignment
import androidx.glance.layout.Box
import androidx.glance.layout.Column
import androidx.glance.layout.ContentScale
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxHeight
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.layout.size
import androidx.glance.layout.width
import androidx.glance.semantics.contentDescription
import androidx.glance.semantics.semantics
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextStyle
import androidx.glance.unit.ColorProvider
import au.com.atomicinsights.novarr.ContinueActivity
import au.com.atomicinsights.novarr.NovarrApplication
import au.com.atomicinsights.novarr.R
import au.com.atomicinsights.novarr.app.ContinueSurfaces
import au.com.atomicinsights.novarr.ui.theme.brandScheme

/**
 * The home-screen widget "Continue": what the reader used last, reading or
 * listening, and one tap back to it. It draws what app.ContinueSurfaces
 * worked out and never asks the server for anything.
 */
class ContinueWidget : GlanceAppWidget() {
    override val sizeMode = SizeMode.Responsive(setOf(SMALL, MEDIUM))

    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val surfaces = (context.applicationContext as NovarrApplication).model.continueSurfaces
        val drawn = surfaces.revision.value
        val first = surfaces.face()
        provideContent {
            // Glance keeps this running for a while after each update: changes meanwhile are drawn too.
            val face by produceState(first) { surfaces.revision.collect { if (it != drawn) value = surfaces.face() } }
            Content(face)
        }
    }

    companion object {
        /** About 2×1 cells: the cover, the title and the place. */
        val SMALL = DpSize(110.dp, 40.dp)

        /** About 3×2 cells and up: also what tapping does, and how far along it is. */
        val MEDIUM = DpSize(180.dp, 110.dp)
    }
}

class ContinueWidgetReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget = ContinueWidget()
}

/** The app's colours, following the system's dark mode as the launcher does. */
private class WidgetColors(private val eink: Boolean) {
    private fun of(pick: (ColorScheme) -> Color): ColorProvider =
        ColorProvider(day = pick(brandScheme(dark = false, eink)), night = pick(brandScheme(dark = true, eink)))

    val ground = of { it.surfaceContainerLow }
    val title = of { it.onSurface }
    val detail = of { it.onSurfaceVariant }
    val accent = of { it.primary }
    val track = of { it.outlineVariant }
    val placeholder = of { it.surfaceContainerHigh }
}

@Composable
private fun Content(face: ContinueSurfaces.Face) {
    val context = LocalContext.current
    val card = face.card
    val colors = WidgetColors(face.eink)
    val medium = LocalSize.current.height >= ContinueWidget.MEDIUM.height
    val name = context.getString(R.string.app_name)
    val nothing = context.getString(R.string.widget_nothing)
    val spoken = if (card == null) "$name. $nothing" else "${card.action}: ${card.title}, ${card.detail}"
    Row(
        GlanceModifier
            .fillMaxSize()
            .appWidgetBackground()
            // A shape rather than a corner radius: rounded before Android 12 too.
            .background(ImageProvider(R.drawable.widget_background), colorFilter = ColorFilter.tint(colors.ground))
            .clickable(actionStartActivity(ContinueActivity.intent(context, card?.target)))
            .semantics { contentDescription = spoken }
            .padding(if (medium) 12.dp else 6.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Cover(face, colors, medium)
        Spacer(GlanceModifier.width(if (medium) 12.dp else 8.dp))
        Column(GlanceModifier.defaultWeight(), verticalAlignment = Alignment.CenterVertically) {
            if (card == null) {
                Title(name, colors, medium)
                Detail(nothing, colors, medium)
            } else {
                if (medium) Text(card.action, maxLines = 1, style = TextStyle(colors.accent, 12.sp, FontWeight.Medium))
                Title(card.title, colors, medium)
                Detail(card.detail, colors, medium)
                if (medium) {
                    Spacer(GlanceModifier.height(8.dp))
                    LinearProgressIndicator(card.percent / 100f, GlanceModifier.fillMaxWidth().height(4.dp), colors.accent, colors.track)
                }
            }
        }
    }
}

@Composable
private fun Title(text: String, colors: WidgetColors, medium: Boolean) =
    Text(text, maxLines = if (medium) 2 else 1, style = TextStyle(colors.title, if (medium) 16.sp else 14.sp, FontWeight.Medium))

@Composable
private fun Detail(text: String, colors: WidgetColors, medium: Boolean) =
    Text(text, maxLines = 1, style = TextStyle(colors.detail, if (medium) 13.sp else 12.sp))

/** The cover, whole; the app's mark while there is none on this device. */
@Composable
private fun Cover(face: ContinueSurfaces.Face, colors: WidgetColors, medium: Boolean) {
    val width = if (medium) 64.dp else 32.dp
    val cover = face.cover
    if (cover != null) {
        Image(ImageProvider(cover), contentDescription = null, GlanceModifier.width(width).fillMaxHeight(), ContentScale.Fit)
        return
    }
    val side = if (medium) 56.dp else 28.dp
    Box(
        GlanceModifier.size(side).background(ImageProvider(R.drawable.widget_mark_background), colorFilter = ColorFilter.tint(colors.placeholder)),
        contentAlignment = Alignment.Center,
    ) {
        Image(ImageProvider(R.drawable.ic_notification), contentDescription = null, GlanceModifier.size(side / 2), colorFilter = ColorFilter.tint(colors.accent))
    }
}
