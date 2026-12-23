package au.com.atomicinsights.novarr.ui.theme

import android.app.Activity
import android.content.res.Resources
import android.os.Build
import androidx.annotation.StyleRes
import au.com.atomicinsights.novarr.R
import au.com.atomicinsights.novarr.domain.AppAppearance

/**
 * The window before Compose draws, in Settings' "Appearance" rather than the
 * system's: the activity's own background ([theme], set before its window
 * exists) and, from Android 12, the system's splash screen for the next
 * launch ([keepForSplash]). Before Android 12 the system draws the launch
 * window from the manifest's theme, which can only follow the system.
 */
object StartLook {
    /** [eink]: black on white whatever the choice, as the app itself. */
    @StyleRes
    fun theme(appearance: AppAppearance, eink: Boolean): Int = when {
        eink || appearance == AppAppearance.LIGHT -> R.style.Theme_Novarr_Light
        appearance == AppAppearance.DARK -> R.style.Theme_Novarr_Dark
        else -> R.style.Theme_Novarr
    }

    /** Remembered by the system, across restarts of the phone too. */
    fun keepForSplash(activity: Activity, appearance: AppAppearance, eink: Boolean) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.S) return
        val theme = theme(appearance, eink)
        // The manifest's own theme again: no override.
        activity.splashScreen.setSplashScreenTheme(if (theme == R.style.Theme_Novarr) Resources.ID_NULL else theme)
    }
}
