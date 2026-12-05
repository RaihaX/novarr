package au.com.atomicinsights.novarr.app

import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.util.Log
import au.com.atomicinsights.novarr.domain.AppMove

/** The old app (studio.visns.novarr), visible through the manifest's `<queries>`: still installed, and removing it. */
object OldApp {
    fun isInstalled(context: Context): Boolean = try {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            context.packageManager.getPackageInfo(AppMove.OLD_PACKAGE, PackageManager.PackageInfoFlags.of(0))
        } else {
            @Suppress("DEPRECATION")
            context.packageManager.getPackageInfo(AppMove.OLD_PACKAGE, 0)
        }
        true
    } catch (_: PackageManager.NameNotFoundException) {
        false
    }

    /** Asks the system to uninstall the old app; the system then asks the reader to confirm. */
    fun remove(context: Context) {
        val intent = Intent(Intent.ACTION_DELETE, Uri.parse("package:${AppMove.OLD_PACKAGE}"))
        if (context !is android.app.Activity) intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        try {
            context.startActivity(intent)
        } catch (e: ActivityNotFoundException) {
            Log.w("OldApp", "No uninstaller for the old app", e)
        }
    }
}
