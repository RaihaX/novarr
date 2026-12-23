package au.com.atomicinsights.novarr.ui.search

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import au.com.atomicinsights.novarr.api.ChapterHit
import au.com.atomicinsights.novarr.domain.ChapterSearch
import au.com.atomicinsights.novarr.domain.MediumUnit
import au.com.atomicinsights.novarr.ui.ReaderRoute

/** Where a result opens: at the first match, as a look-up like a highlight; without one, the chapter as from its list. */
internal fun readerRoute(hit: ChapterHit): ReaderRoute {
    val passage = ChapterSearch.passage(hit)
    return ReaderRoute(
        hit.novel.id,
        hit.chapter.id,
        manga = hit.novel.isPaged,
        offerLatest = passage == null,
        lookupExcerpt = passage?.text.orEmpty(),
        lookupMatch = passage?.match.orEmpty(),
    )
}

/** The excerpt with its matches in bold. */
internal fun excerptText(hit: ChapterHit): AnnotatedString = buildAnnotatedString {
    append(hit.excerpt)
    ChapterSearch.boldRanges(hit).forEach { addStyle(SpanStyle(fontWeight = FontWeight.Bold), it.first, it.last + 1) }
}

/**
 * The rows of a search inside chapters ([ChapterSearch.view]), or the line
 * that stands in for them. [showsSeries]: each row names its series (off
 * inside one). [rowModifier]: the screen's own width and margins.
 */
internal fun LazyListScope.chapterSearchResults(
    model: ChapterSearchModel,
    typed: String,
    offline: Boolean,
    showsSeries: Boolean,
    rowModifier: Modifier,
    onOpen: (ChapterHit) -> Unit,
) {
    when (val view = ChapterSearch.view(model.state, typed, offline)) {
        is ChapterSearch.View.Note -> item(key = "chapter-search-note") {
            SearchNote(view.text, rowModifier, onRetry = if (view.retry) model::retry else null)
        }
        is ChapterSearch.View.Results -> {
            val page = model.state.page
            itemsIndexed(view.results, key = { _, hit -> "c-${hit.chapter.id}" }) { index, hit ->
                if (index >= view.results.size - ChapterSearch.NEAR_END) LaunchedEffect(page) { model.loadMore() }
                ChapterHitRow(hit, showsSeries, rowModifier) { onOpen(hit) }
            }
            if (view.loadingMore) {
                item(key = "chapter-search-more") { SearchNote(ChapterSearch.SEARCHING, rowModifier) }
            } else if (view.error != null) {
                item(key = "chapter-search-error") { SearchNote(view.error, rowModifier, onRetry = model::retry) }
            }
        }
    }
}

@Composable
private fun SearchNote(text: String, modifier: Modifier, onRetry: (() -> Unit)? = null) {
    Column(modifier.padding(vertical = 16.dp)) {
        Text(
            text,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
        )
        onRetry?.let { TextButton(onClick = it) { Text("Try again") } }
    }
}

/** Series, chapter and the text around the match; read and unread look as in a chapter list. */
@Composable
private fun ChapterHitRow(hit: ChapterHit, showsSeries: Boolean, modifier: Modifier, onClick: () -> Unit) {
    val chapter = hit.chapter
    val excerpt = remember(hit) { excerptText(hit) }
    Row(
        modifier
            .clickable(role = Role.Button, onClick = onClick)
            .heightIn(min = 56.dp)
            .padding(vertical = 8.dp)
            .semantics(mergeDescendants = true) { stateDescription = if (chapter.read) "Read" else "Unread" },
        horizontalArrangement = Arrangement.spacedBy(10.dp),
    ) {
        Box(
            Modifier
                .padding(top = 8.dp)
                .size(8.dp)
                .background(if (chapter.read) Color.Transparent else MaterialTheme.colorScheme.primary, CircleShape),
        )
        Column(Modifier.weight(1f).fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(2.dp)) {
            if (showsSeries) {
                Text(
                    hit.novel.name,
                    style = MaterialTheme.typography.labelMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                )
            }
            Text(
                MediumUnit.of(hit.novel.medium).label(chapter.label, chapter.chapter),
                style = MaterialTheme.typography.bodyLarge,
                color = if (chapter.read) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis,
            )
            if (excerpt.isNotEmpty()) {
                Text(
                    excerpt,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    maxLines = 6,
                    overflow = TextOverflow.Ellipsis,
                )
            }
        }
    }
}
