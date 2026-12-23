package au.com.atomicinsights.novarr.ui.components

import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.widget.Toast
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import au.com.atomicinsights.novarr.api.CatalogueLink
import au.com.atomicinsights.novarr.domain.CatalogueLinks

/**
 * "Details  Comic Vine ↗ · Search MangaUpdates ↗": the title's pages on its
 * catalogues, each opening in the browser. Wraps rather than shortening a
 * label. Composes nothing at all when there is no link to show, so it takes
 * no spacing in the column around it.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun CatalogueLinksLine(links: List<CatalogueLink>, modifier: Modifier = Modifier, centered: Boolean = false) {
    val shown = remember(links) { CatalogueLinks.shown(links) }
    if (shown.isEmpty()) return
    val context = LocalContext.current
    val style = MaterialTheme.typography.bodySmall
    val muted = MaterialTheme.colorScheme.onSurfaceVariant
    // The same padding on every piece: a taller touch target for the links, one baseline for all.
    val line = Modifier.padding(vertical = 4.dp)
    FlowRow(modifier, horizontalArrangement = if (centered) Arrangement.Center else Arrangement.Start) {
        Text("Details", style = style, color = muted, modifier = line.padding(end = 8.dp))
        shown.forEachIndexed { index, link ->
            // The separator stays with the link before it, so no line starts with one.
            Row(verticalAlignment = Alignment.Bottom) {
                Text(
                    "${link.label} ↗",
                    style = style,
                    color = MaterialTheme.colorScheme.primary,
                    modifier = Modifier
                        .weight(1f, fill = false)
                        .clickable { openInBrowser(context, link.url) }
                        .then(line)
                        .semantics { contentDescription = CatalogueLinks.spoken(link) },
                )
                if (index < shown.lastIndex) {
                    Text(" · ", style = style, color = muted, modifier = line.clearAndSetSemantics {})
                }
            }
        }
    }
}

/** Opens [url] outside the app; without a browser the user is told so. */
internal fun openInBrowser(context: Context, url: String) {
    // Android matches schemes by case: "HTTPS://" finds no browser until it is normalised.
    val intent = Intent(Intent.ACTION_VIEW, Uri.parse(url).normalizeScheme()).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
    try {
        context.startActivity(intent)
    } catch (_: ActivityNotFoundException) {
        Toast.makeText(context, "No app can open this link.", Toast.LENGTH_SHORT).show()
    }
}
