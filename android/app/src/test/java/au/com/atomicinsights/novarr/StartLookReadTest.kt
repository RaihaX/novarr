package au.com.atomicinsights.novarr

import androidx.datastore.preferences.core.PreferenceDataStoreFactory
import java.io.File
import java.nio.file.Files
import java.util.concurrent.CompletableFuture
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.TimeoutException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.asCoroutineDispatcher
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import org.junit.Assert.assertEquals
import org.junit.Assert.fail
import org.junit.Test
import au.com.atomicinsights.novarr.domain.AppAppearance
import au.com.atomicinsights.novarr.store.AppPrefs

/**
 * The look the app starts in is read on the main thread, which waits for it
 * (AppPrefs.lookNow, from RootActivity.onCreate). By then the app's own
 * coroutines on that thread have begun reading the same store: if any part of
 * that first read needed the main thread to go on, the app would stay on its
 * splash screen for good.
 */
class StartLookReadTest {
    @Test
    fun theStartLookIsReadWhileTheMainThreadWaitsForIt() {
        repeat(ROUNDS) { round ->
            val dir = Files.createTempDirectory("novarr-start-look").toFile()
            val storeScope = CoroutineScope(Dispatchers.IO + SupervisorJob())
            // One thread stands for the main thread: everything "on main" takes turns on it.
            val mainThread = Executors.newSingleThreadExecutor()
            val main = mainThread.asCoroutineDispatcher()
            val mainScope = CoroutineScope(main + SupervisorJob())
            try {
                val prefs = AppPrefs(PreferenceDataStoreFactory.create(scope = storeScope) { File(dir, "novarr.preferences_pb") })
                val look = CompletableFuture<AppPrefs.Look>()
                mainThread.execute {
                    // As AppModel does at start: readers of the store that begin on the main thread...
                    repeat(3) { mainScope.launch(start = CoroutineStart.UNDISPATCHED) { prefs.appearance.first() } }
                    // ...and then the activity, on that thread, waiting for the look.
                    look.complete(prefs.lookNow())
                }
                try {
                    assertEquals(AppAppearance.SYSTEM, look.get(WAIT_SECONDS, TimeUnit.SECONDS).appearance)
                } catch (e: TimeoutException) {
                    fail("Round ${round + 1}: the main thread waited $WAIT_SECONDS s for the start look and never got it")
                }
            } finally {
                mainScope.cancel()
                storeScope.cancel()
                mainThread.shutdownNow()
                dir.deleteRecursively()
            }
        }
    }

    private companion object {
        const val ROUNDS = 25
        const val WAIT_SECONDS = 10L
    }
}
