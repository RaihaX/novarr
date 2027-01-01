package au.com.atomicinsights.novarr.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.ArrowDropDown
import androidx.compose.material.icons.outlined.Clear
import androidx.compose.material.icons.outlined.FilterList
import androidx.compose.material3.Button
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.InputChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import au.com.atomicinsights.novarr.domain.LibraryFilter

// The one "Filters" control of a grid (Library, Listen): a chip beside the
// search field, the choices in effect as removable chips, and the sheet.

/** "Filters", or "Filters · 2" with [count] choices in effect; announced as [label]. */
@Composable
fun FiltersChip(count: Int, label: String, onClick: () -> Unit) {
    FilterChip(
        selected = count > 0,
        onClick = onClick,
        label = { Text(LibraryFilter.filtersLabel(count), maxLines = 1) },
        leadingIcon = { Icon(Icons.Outlined.FilterList, contentDescription = null, modifier = Modifier.size(18.dp)) },
        modifier = Modifier.semantics { contentDescription = if (count == 0) label else "$label, $count on" },
    )
}

/** One row of the choices in effect, each removed with a tap. Show it only with something chosen. */
@Composable
fun ActiveFilterChips(active: List<LibraryFilter.Active>, contentPadding: PaddingValues = PaddingValues(), onRemove: (LibraryFilter.Active) -> Unit) {
    LazyRow(contentPadding = contentPadding, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        items(active, key = { it.key }) { choice ->
            InputChip(
                selected = true,
                onClick = { onRemove(choice) },
                label = { Text(choice.label, maxLines = 1) },
                trailingIcon = { Icon(Icons.Outlined.Clear, contentDescription = null, modifier = Modifier.size(18.dp)) },
                modifier = Modifier.semantics { contentDescription = "${choice.label}. Remove filter" },
            )
        }
    }
}

/** The sheet around a grid's [groups] of filters: its title, "Clear all" ([canClear]: something is chosen) and Done. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun FiltersSheetFrame(canClear: Boolean, onClear: () -> Unit, onDismiss: () -> Unit, groups: @Composable () -> Unit) {
    NovarrBottomSheet(onDismissRequest = onDismiss, skipPartiallyExpanded = true) {
        Column(
            Modifier
                .readableWidth(640.dp)
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 20.dp)
                .padding(bottom = 16.dp)
                .navigationBarsPadding(),
            verticalArrangement = Arrangement.spacedBy(8.dp),
        ) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text("Filters", style = MaterialTheme.typography.titleLarge, modifier = Modifier.weight(1f).semantics { heading() })
                TextButton(onClick = onClear, enabled = canClear) { Text("Clear all") }
            }
            groups()
            Button(onClick = onDismiss, modifier = Modifier.fillMaxWidth().padding(top = 8.dp)) { Text("Done") }
        }
    }
}

/** A titled group of chips in a Filters sheet. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun SheetGroup(title: String, chips: @Composable () -> Unit) {
    Column {
        Text(
            title,
            style = MaterialTheme.typography.titleSmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.padding(top = 8.dp, bottom = 4.dp).semantics { heading() },
        )
        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) { chips() }
    }
}

/** A single-choice group: a chip for each of [options], with how many it would show. */
@Composable
fun <T> SheetChoices(title: String, options: List<T>, chosen: T, name: (T) -> String, count: (T) -> Int, onChoose: (T) -> Unit) {
    SheetGroup(title) {
        options.forEach { option ->
            FilterChip(selected = option == chosen, onClick = { onChoose(option) }, label = { Text("${name(option)} ${count(option)}") })
        }
    }
}

/** The Genre group: any number of them, as a series must have all that are chosen. [count]: with that genre chosen too. */
@Composable
fun SheetGenres(genres: List<String>, chosen: List<String>, count: (String) -> Int, onToggle: (String) -> Unit) {
    SheetGroup("Genre") {
        genres.forEach { genre ->
            FilterChip(selected = genre in chosen, onClick = { onToggle(genre) }, label = { Text("$genre ${count(genre)}") })
        }
    }
}

/**
 * A single choice among names there can be hundreds of (narrators,
 * publishers): one chip with the choice ("All" for null), opening the list,
 * instead of a chip for each.
 */
@Composable
fun SheetPicker(title: String, names: List<String>, chosen: String?, onChoose: (String?) -> Unit) {
    SheetGroup(title) {
        var open by remember { mutableStateOf(false) }
        Box {
            FilterChip(
                selected = chosen != null,
                onClick = { open = true },
                label = { Text(chosen ?: "All", maxLines = 1, overflow = TextOverflow.Ellipsis) },
                trailingIcon = { Icon(Icons.Outlined.ArrowDropDown, contentDescription = null, modifier = Modifier.size(18.dp)) },
                modifier = Modifier.semantics { contentDescription = "$title, ${chosen ?: "All"}" },
            )
            DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
                DropdownMenuItem(text = { Text("All") }, onClick = { open = false; onChoose(null) })
                names.forEach { name ->
                    DropdownMenuItem(text = { Text(name) }, onClick = { open = false; onChoose(name) })
                }
            }
        }
    }
}
