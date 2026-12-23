package au.com.atomicinsights.novarr.ui.reader

import androidx.compose.foundation.gestures.animateScrollBy
import androidx.compose.foundation.gestures.scrollBy
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Pause
import androidx.compose.material.icons.filled.PlayArrow
import androidx.compose.material.icons.filled.SkipNext
import androidx.compose.material.icons.filled.SkipPrevious
import androidx.compose.material.icons.filled.Stop
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.RadioButton
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import au.com.atomicinsights.novarr.domain.ReadAloud
import au.com.atomicinsights.novarr.playback.ReadAloudModel
import au.com.atomicinsights.novarr.ui.components.NovarrBottomSheet

/** Read-aloud's controls, at the foot of the text reader for as long as it is on (also while the other bars are hidden). */
@Composable
internal fun ReadAloudBar(state: ReadAloudModel.State, model: ReadAloudModel, colors: ReaderColors, onSettings: () -> Unit, modifier: Modifier = Modifier) {
    Surface(color = colors.background, contentColor = colors.text, shadowElevation = if (colors.eink) 0.dp else 3.dp, modifier = Modifier.fillMaxWidth()) {
        Column(modifier) {
            HorizontalDivider(thickness = 1.dp, color = if (colors.eink) colors.text else colors.text.copy(alpha = 0.12f))
            Row(Modifier.heightIn(min = 56.dp).padding(start = 16.dp, end = 4.dp), verticalAlignment = Alignment.CenterVertically) {
                Text(state.status, style = MaterialTheme.typography.labelMedium, color = colors.secondary, maxLines = 2, overflow = TextOverflow.Ellipsis, modifier = Modifier.weight(1f))
                Control(Icons.Filled.SkipPrevious, "Previous paragraph", colors, model::previousParagraph)
                Control(
                    if (state.playing) Icons.Filled.Pause else Icons.Filled.PlayArrow,
                    if (state.playing) "Pause read-aloud" else "Resume read-aloud",
                    colors,
                    model::togglePlay,
                )
                Control(Icons.Filled.SkipNext, "Next paragraph", colors, model::nextParagraph)
                TextButton(onClick = onSettings) {
                    val speed = ReadAloud.speedLabel(state.speed)
                    Text(speed, color = colors.text, maxLines = 1, modifier = Modifier.semantics { contentDescription = "Voice speed and voice, $speed" })
                }
                Control(Icons.Filled.Stop, "Stop read-aloud", colors, model::stop)
            }
        }
    }
}

@Composable
private fun Control(icon: ImageVector, name: String, colors: ReaderColors, onClick: () -> Unit) {
    IconButton(onClick = onClick) { Icon(icon, contentDescription = name, tint = colors.text) }
}

/** "Voice speed" (the website's choices) and the voice. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun ReadAloudSheet(state: ReadAloudModel.State, model: ReadAloudModel, onDismiss: () -> Unit) {
    NovarrBottomSheet(onDismissRequest = onDismiss) {
        Column(
            Modifier.verticalScroll(rememberScrollState()).padding(horizontal = 20.dp).padding(bottom = 24.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            Text("Read aloud", style = MaterialTheme.typography.titleLarge)
            Text("Voice speed", style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
            SingleChoiceSegmentedButtonRow(Modifier.fillMaxWidth().semantics { contentDescription = "Voice speed" }) {
                ReadAloud.SPEEDS.forEachIndexed { index, speed ->
                    SegmentedButton(
                        selected = speed == state.speed,
                        onClick = { model.setSpeed(speed) },
                        shape = SegmentedButtonDefaults.itemShape(index, ReadAloud.SPEEDS.size),
                        modifier = Modifier.heightIn(min = 48.dp),
                        label = { Text(ReadAloud.speedLabel(speed), maxLines = 1) },
                    )
                }
            }
            Text("Voice", style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
            Column {
                // A remembered voice that is gone reads as the default, so that is what shows.
                val chosen = state.voices.firstOrNull { it.name == state.voice }?.name
                VoiceRow("System default", null, chosen == null) { model.setVoice(null) }
                val labels = ReadAloud.voiceLabels(state.voices)
                state.voices.forEachIndexed { index, voice ->
                    VoiceRow(labels[index], if (voice.needsInternet) "Needs the internet" else null, voice.name == chosen) { model.setVoice(voice.name) }
                }
            }
        }
    }
}

@Composable
private fun VoiceRow(title: String, hint: String?, selected: Boolean, onClick: () -> Unit) {
    Row(
        Modifier.fillMaxWidth().heightIn(min = 48.dp).selectable(selected = selected, role = Role.RadioButton, onClick = onClick),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        RadioButton(selected = selected, onClick = null)
        Column(Modifier.padding(start = 12.dp)) {
            Text(title, style = MaterialTheme.typography.bodyLarge)
            hint?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
        }
    }
}

/** The mark behind the paragraph being read: the website's faint accent, a solid light grey on e-ink. */
@Composable
internal fun ReaderColors.spokenMark(): Color = if (eink) Color(0xFFE6E6E6) else MaterialTheme.colorScheme.primary.copy(alpha = 0.18f)

/** The bottom of the list's readable area, measured from its top (both inside the content padding). */
private val LazyListState.readableBottom: Int get() = layoutInfo.viewportEndOffset - layoutInfo.afterContentPadding

/**
 * Scrolls the paragraph at list item [index] to the middle (its top to the
 * top when it is taller than the screen). E-ink: only when it isn't wholly
 * on screen, and in one step.
 */
internal suspend fun LazyListState.showSpoken(index: Int, eink: Boolean) {
    fun item() = layoutInfo.visibleItemsInfo.firstOrNull { it.index == index }
    if (item() == null) scrollToItem(index)
    val item = item() ?: return
    val bottom = readableBottom
    if (eink && item.offset >= 0 && item.offset + item.size <= bottom) return
    val delta = if (eink || item.size >= bottom) item.offset.toFloat() else item.offset + (item.size - bottom) / 2f
    if (eink) scrollBy(delta) else animateScrollBy(delta)
}

/** In a paragraph taller than the screen: brings the line being spoken (character [offset] of [layout]) to the top once it is off screen. */
internal suspend fun LazyListState.showSpokenLine(index: Int, layout: TextLayoutResult, offset: Int, eink: Boolean) {
    val item = layoutInfo.visibleItemsInfo.firstOrNull { it.index == index } ?: return
    if (item.size < readableBottom) return
    val line = layout.getLineForOffset(offset.coerceIn(0, layout.layoutInput.text.length))
    val top = item.offset + layout.getLineTop(line)
    if (top >= 0 && item.offset + layout.getLineBottom(line) <= readableBottom) return
    if (eink) scrollBy(top) else animateScrollBy(top)
}
