package au.com.atomicinsights.novarr.app

import android.content.ComponentName
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.util.Log
import kotlin.coroutines.cancellation.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import au.com.atomicinsights.novarr.domain.Eink
import au.com.atomicinsights.novarr.domain.LauncherIcon

/**
 * The launcher entry's icon: the light one on an Onyx Boox, whose own icons are
 * light, and the standard one everywhere else. Nothing to choose: Settings had
 * a "Light app icon" switch until 1.29, but the Boox's apps screen draws the
 * application's icon (light for everyone since 1.27), so the switch changed
 * nothing there. Enables the launcher alias with the wanted icon and disables
 * the other (domain.LauncherIcon has the rule), which also puts back the
 * standard entry on a phone where the old switch was on. Called only when
 * the app goes to the background, never while it is on screen: launchers and
 * some Android versions close an app whose launcher entry changes under it.
 * Never throws: on any failure it logs and gives up, and the icon stays as it was.
 */
class AppIcon(
    private val context: Context,
    private val scope: CoroutineScope,
) {
    private val mutex = Mutex()

    /** Reads the device, and switches the alias if it differs. */
    fun applyInBackground() {
        scope.launch {
            try {
                mutex.withLock {
                    val light = Eink.isOnyx(Build.MANUFACTURER, Build.BRAND)
                    withContext(Dispatchers.IO) { apply(light) }
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                Log.w(TAG, "Couldn't switch the app icon", e)
            }
        }
    }

    private fun apply(light: Boolean) {
        val pm = context.packageManager
        val switch = LauncherIcon.plan(
            light = light,
            standardEnabled = enabled(pm, LauncherIcon.STANDARD, manifestDefault = true),
            lightEnabled = enabled(pm, LauncherIcon.LIGHT, manifestDefault = false),
        ) ?: return
        // The wanted entry first: the app is never left without a launcher entry.
        pm.setComponentEnabledSetting(component(switch.enable), PackageManager.COMPONENT_ENABLED_STATE_ENABLED, PackageManager.DONT_KILL_APP)
        pm.setComponentEnabledSetting(component(switch.disable), PackageManager.COMPONENT_ENABLED_STATE_DISABLED, PackageManager.DONT_KILL_APP)
        Log.i(TAG, "App icon: ${if (light) "light" else "standard"}")
    }

    /** Whether the alias is enabled now; DEFAULT means as the manifest says ([manifestDefault]). */
    private fun enabled(pm: PackageManager, alias: String, manifestDefault: Boolean): Boolean =
        when (pm.getComponentEnabledSetting(component(alias))) {
            PackageManager.COMPONENT_ENABLED_STATE_ENABLED -> true
            PackageManager.COMPONENT_ENABLED_STATE_DEFAULT -> manifestDefault
            else -> false
        }

    /** The alias's component: the aliases are named relative to the namespace (au.com.atomicinsights.novarr), not the applicationId. */
    private fun component(alias: String) = ComponentName(context.packageName, NAMESPACE + alias)

    private companion object {
        const val TAG = "NovarrAppIcon"
        const val NAMESPACE = "au.com.atomicinsights.novarr"
    }
}
