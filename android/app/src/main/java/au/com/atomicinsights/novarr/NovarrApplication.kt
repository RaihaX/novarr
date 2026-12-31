package au.com.atomicinsights.novarr

import android.app.Application
import androidx.lifecycle.DefaultLifecycleObserver
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.ProcessLifecycleOwner
import coil3.ImageLoader
import coil3.PlatformContext
import coil3.SingletonImageLoader
import coil3.disk.DiskCache
import coil3.network.okhttp.OkHttpNetworkFetcherFactory
import kotlinx.coroutines.launch
import okio.Path.Companion.toOkioPath
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.ImageCacheRule

/** Manual wiring: one AppModel for the process, and Coil set up to use its image client. */
class NovarrApplication : Application(), SingletonImageLoader.Factory {
    lateinit var model: AppModel
        private set

    override fun onCreate() {
        super.onCreate()
        model = AppModel(this)
        ProcessLifecycleOwner.get().lifecycle.addObserver(object : DefaultLifecycleObserver {
            override fun onStart(owner: LifecycleOwner) {
                model.checks.setForeground(true)
                model.scope.launch { model.flushWrites() }
                model.scope.launch { model.listening.flush() }
                // A newer APK on the server is noticed without waiting for a relaunch.
                model.refreshMetaIfDue()
                // Chapter downloads the app didn't live to finish carry on.
                model.scope.launch { model.downloads.resume() }
                // Marked unreachable: asked again at once (a request just started above will do).
                model.serverProbe.now()
                // Request news since last time: the dot on Requests (no notification while on screen).
                model.pollRequestFeed()
                // In the app: the new-chapters notification and what it listed are seen.
                model.clearNewChapters()
                // Back from "Install unknown apps": carry on with a waiting update.
                if (BuildConfig.SELF_UPDATE) model.updater.onForeground()
            }

            override fun onStop(owner: LifecycleOwner) {
                model.checks.setForeground(false)
                model.serverProbe.stop()
                // Leaving the app: where the audiobook is goes to the server now (playback may carry on).
                model.listening.saveNow()
                // The home screen is next: the widget and shortcuts say where the reader is now.
                model.scope.launch { model.continueSurfaces.refresh(redraw = true) }
                // Off screen: the launcher icon may change now (never while the app is showing).
                model.appIcon.applyInBackground()
            }
        })
    }

    override fun newImageLoader(context: PlatformContext): ImageLoader =
        ImageLoader.Builder(context)
            // Covers and manga pages are public or pre-signed: no credentials ever go with them.
            .components { add(OkHttpNetworkFetcherFactory(callFactory = { model.imageHttp }, cacheStrategy = { ImageCacheRule })) }
            .diskCache {
                DiskCache.Builder()
                    .directory(model.coverCacheDir().toOkioPath())
                    .maxSizeBytes(256L shl 20)
                    .build()
            }
            .build()
}
