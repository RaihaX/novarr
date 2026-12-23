package au.com.atomicinsights.novarr

import android.app.Activity
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.os.Bundle
import au.com.atomicinsights.novarr.domain.ContinueNow

/**
 * Where the launcher shortcuts and the "Continue" widget lead. Not exported:
 * only Android, on behalf of a shortcut or widget of this app, can start it,
 * so no other app can open a book or start playback (RootActivity, which
 * every app can start, knows nothing of this). It takes ids and nothing
 * else, hands them to app.ContinueSurfaces and opens the app; without usable
 * ids the app just opens. No UI of its own.
 */
class ContinueActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val target = targetOf(intent)
        if (target != null) {
            (application as NovarrApplication).model.continueSurfaces.open(target, play = intent.getBooleanExtra(EXTRA_PLAY, false))
        }
        // The app's own task, in front as it was, or started as the launcher does.
        startActivity(
            Intent.makeMainActivity(ComponentName(this, RootActivity::class.java))
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP),
        )
        finish()
    }

    companion object {
        private const val ACTION_CONTINUE = "au.com.atomicinsights.novarr.action.CONTINUE"
        private const val EXTRA_NOVEL = "novelId"
        private const val EXTRA_CHAPTER = "chapterId"
        private const val EXTRA_AUDIOBOOK = "audiobookId"
        private const val EXTRA_PLAY = "play"

        /** Opens [target] (null: just the app); an audiobook also starts playing if [play]. */
        fun intent(context: Context, target: ContinueNow.Target?, play: Boolean = false): Intent {
            val intent = Intent(context, ContinueActivity::class.java).setAction(ACTION_CONTINUE)
            when (target) {
                is ContinueNow.Target.Reading -> intent.putExtra(EXTRA_NOVEL, target.novelId).putExtra(EXTRA_CHAPTER, target.chapterId)
                is ContinueNow.Target.Listening -> intent.putExtra(EXTRA_AUDIOBOOK, target.audiobookId).putExtra(EXTRA_PLAY, play)
                null -> Unit
            }
            return intent
        }

        fun targetOf(intent: Intent?): ContinueNow.Target? = intent?.let {
            ContinueNow.target(it.getIntExtra(EXTRA_NOVEL, 0), it.getIntExtra(EXTRA_CHAPTER, 0), it.getIntExtra(EXTRA_AUDIOBOOK, 0))
        }
    }
}
