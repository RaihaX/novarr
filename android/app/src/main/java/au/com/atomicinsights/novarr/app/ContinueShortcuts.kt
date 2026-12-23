package au.com.atomicinsights.novarr.app

import android.content.Context
import android.content.Intent
import android.util.Log
import androidx.core.content.pm.ShortcutInfoCompat
import androidx.core.content.pm.ShortcutManagerCompat
import androidx.core.graphics.drawable.IconCompat
import au.com.atomicinsights.novarr.ContinueActivity
import au.com.atomicinsights.novarr.R
import au.com.atomicinsights.novarr.domain.ContinueNow

/**
 * The launcher icon's shortcuts (long-press): "Continue reading" and "Resume
 * audiobook", each only while it has something to open. The labels name no
 * title, so a shortcut pinned to the home screen tells nothing after signing out.
 */
object ContinueShortcuts {
    private const val READING = "continue-reading"
    private const val LISTENING = "resume-audiobook"

    fun publish(context: Context, choice: ContinueNow.Choice) {
        val wanted = listOfNotNull(
            choice.reading?.let { shortcut(context, READING, "Continue reading", R.drawable.ic_shortcut_read, 0, it) },
            choice.listening?.let { shortcut(context, LISTENING, "Resume audiobook", R.drawable.ic_shortcut_listen, 1, it) },
        )
        val current = ShortcutManagerCompat.getDynamicShortcuts(context)
        // Android limits how often an app in the background may change them.
        if (current.associate { it.id to targetOf(it.intent) } == wanted.associate { it.id to targetOf(it.intent) }) return
        if (wanted.isEmpty()) return ShortcutManagerCompat.removeAllDynamicShortcuts(context)
        // Refused by that limit: the next refresh in the foreground does it. One with nothing to open goes in any case.
        if (!ShortcutManagerCompat.setDynamicShortcuts(context, wanted)) {
            Log.i("NovarrContinue", "Android put off the shortcut update")
            val gone = current.map { it.id } - wanted.map { it.id }.toSet()
            if (gone.isNotEmpty()) ShortcutManagerCompat.removeDynamicShortcuts(context, gone)
        }
    }

    private fun shortcut(context: Context, id: String, label: String, icon: Int, rank: Int, card: ContinueNow.Card): ShortcutInfoCompat =
        ShortcutInfoCompat.Builder(context, id)
            .setShortLabel(label)
            .setLongLabel(label)
            .setIcon(IconCompat.createWithResource(context, icon))
            .setRank(rank)
            .setIntent(ContinueActivity.intent(context, card.target, play = true))
            .build()

    private fun targetOf(intent: Intent): ContinueNow.Target? = ContinueActivity.targetOf(intent)
}
