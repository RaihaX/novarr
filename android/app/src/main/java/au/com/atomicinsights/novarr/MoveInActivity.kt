package au.com.atomicinsights.novarr

import android.app.Activity
import android.content.ComponentName
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Bundle
import android.util.Log
import androidx.activity.ComponentActivity
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.domain.AppMove

/**
 * Receives the hand-over from the old app (domain.AppMove): its last release
 * starts this with startActivityForResult and the reader's server, sign-in
 * and settings. No UI of its own: it answers, opens the app as the launcher
 * does and finishes.
 */
class MoveInActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Recreated (rotation): the first instance already answered.
        if (savedInstanceState != null) return finish()
        val model = (application as NovarrApplication).model
        val caller = callingPackage
        val verified = caller == AppMove.OLD_PACKAGE &&
            packageManager.checkSignatures(packageName, caller) == PackageManager.SIGNATURE_MATCH
        if (!verified) {
            setResult(Activity.RESULT_CANCELED)
            finish()
            return
        }
        // The app model's scope, not this activity's: the import must not stop halfway if this goes.
        model.scope.launch {
            val outcome = try {
                val plan = AppMove.plan(
                    callerVerified = true,
                    hasServer = !model.prefs.serverUrl().isNullOrEmpty(),
                    server = intent.getStringExtra(AppMove.EXTRA_SERVER),
                    credential = intent.getStringExtra(AppMove.EXTRA_CREDENTIAL),
                    prefs = intent.getStringExtra(AppMove.EXTRA_PREFS),
                )
                when (plan) {
                    AppMove.Plan.Reject, AppMove.Plan.NothingToTake -> null
                    AppMove.Plan.Already -> AppMove.OUTCOME_ALREADY
                    is AppMove.Plan.Move ->
                        if (model.moveIn(plan.server, plan.credential, plan.prefs)) AppMove.OUTCOME_MOVED else AppMove.OUTCOME_ALREADY
                }
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                Log.w(TAG, "Moving in from the old app failed", e)
                null
            }
            if (outcome != null) {
                setResult(Activity.RESULT_OK, Intent().putExtra(AppMove.EXTRA_OUTCOME, outcome))
            } else {
                setResult(Activity.RESULT_CANCELED)
            }
            openApp()
            finish()
        }
    }

    /** RootActivity in this app's own task, as the launcher opens it. */
    private fun openApp() {
        val open = Intent.makeMainActivity(ComponentName(this, RootActivity::class.java))
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        startActivity(open)
    }

    private companion object {
        const val TAG = "MoveIn"
    }
}
