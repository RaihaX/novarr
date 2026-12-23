package au.com.atomicinsights.novarr.ui.components

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import au.com.atomicinsights.novarr.app.SavedCopyRetry

/**
 * Loads the screen again, once, when the server answers any request while
 * the screen shows its saved copy because its own fetch failed. Only while
 * the screen is showing; one on the back stack catches up when it is back.
 * Goes after the screen's own load effects, so a load they start counts.
 */
@Composable
fun ReloadWhenServerAnswers(retry: SavedCopyRetry, showingSaved: Boolean, reload: () -> Unit) {
    val answered by LocalApp.current.serverAnswered.collectAsStateWithLifecycle()
    LaunchedEffect(retry, answered, showingSaved, retry.fetchFailed, retry.running) {
        if (retry.isDue(showingSaved)) reload()
    }
}
