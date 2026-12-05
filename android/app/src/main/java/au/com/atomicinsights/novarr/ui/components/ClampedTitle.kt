package au.com.atomicinsights.novarr.ui.components

import androidx.compose.foundation.clickable
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.material3.Text
import au.com.atomicinsights.novarr.domain.TitleClamp

/**
 * A header's title, clamped to [lines] with an ellipsis; a tap shows the
 * whole title in place and another clamps it again. A title that fits is
 * not tappable. TalkBack always reads the whole title (the text's
 * semantics hold all of it, whatever is drawn).
 */
@Composable
fun ClampedTitle(
    title: String,
    lines: Int,
    style: TextStyle,
    modifier: Modifier = Modifier,
    textAlign: TextAlign? = null,
    heading: Boolean = true,
) {
    var expanded by rememberSaveable(title) { mutableStateOf(false) }
    var overflows by remember(title) { mutableStateOf(false) }
    val tappable = TitleClamp.tappable(expanded, overflows)
    Text(
        title,
        style = style,
        textAlign = textAlign,
        maxLines = TitleClamp.maxLines(expanded, lines),
        overflow = TextOverflow.Ellipsis,
        // Only while clamped: an expanded title always reports no overflow.
        onTextLayout = { if (!expanded) overflows = it.hasVisualOverflow },
        modifier = modifier
            .then(
                if (tappable) Modifier.clickable(onClickLabel = TitleClamp.tapLabel(expanded), role = Role.Button) { expanded = !expanded }
                else Modifier,
            )
            .then(if (heading) Modifier.semantics { heading() } else Modifier),
    )
}
