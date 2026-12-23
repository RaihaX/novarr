package au.com.atomicinsights.novarr

import android.content.ClipData
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.core.content.IntentCompat
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import au.com.atomicinsights.novarr.app.Notifications
import android.provider.OpenableColumns
import au.com.atomicinsights.novarr.domain.AudiobookUploads
import au.com.atomicinsights.novarr.domain.BookUploads
import au.com.atomicinsights.novarr.domain.Eink
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.ui.audiobooks.AudiobookUploadScreen
import au.com.atomicinsights.novarr.ui.audiobooks.AudiobookUploadViewModel
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.share.ShareEpubScreen
import au.com.atomicinsights.novarr.ui.share.ShareEpubViewModel
import au.com.atomicinsights.novarr.ui.theme.LocalEink
import au.com.atomicinsights.novarr.ui.theme.NovarrTheme
import au.com.atomicinsights.novarr.ui.theme.StartLook

/**
 * "Share to Novarr" / "Open with Novarr" for ePubs (ACTION_SEND,
 * ACTION_SEND_MULTIPLE, ACTION_VIEW): sends them to the owner's approval
 * queue. Shared audio files open the audiobook upload instead. Its own activity, so sharing never disturbs whatever the main
 * app has open; it uses the same AppModel (server, account, client).
 */
class ShareEpubActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        val app = (application as NovarrApplication).model
        // Before anything creates the window: its background is the first thing seen.
        val look = app.prefs.lookNow()
        setTheme(StartLook.theme(look.appearance, Eink.resolve(look.einkMode, Build.MANUFACTURER, Build.BRAND)))
        enableEdgeToEdge()
        super.onCreate(savedInstanceState)
        val uris = sharedUris(intent)
        val type = intent?.type
        val audio = isAudioShare(uris, type)
        setContent {
            val einkMode by app.prefs.einkMode.collectAsStateWithLifecycle(look.einkMode)
            val eink = Eink.resolve(einkMode, Build.MANUFACTURER, Build.BRAND)
            val appearance by app.prefs.appearance.collectAsStateWithLifecycle(look.appearance)
            CompositionLocalProvider(LocalEink provides eink) {
                NovarrTheme(dark = appearance.isDark(isSystemInDarkTheme()), eink = eink) {
                    CompositionLocalProvider(LocalApp provides app) {
                        if (audio) {
                            // Audio files: the audiobook upload (chunked, in the background).
                            val model = viewModel { AudiobookUploadViewModel(app, applicationContext.contentResolver, uris, null, null, type) }
                            AudiobookUploadScreen(
                                model,
                                onClose = ::finish,
                                closeIcon = true,
                                onOpenApp = { openMain(Intent(this, RootActivity::class.java)) },
                            )
                            return@CompositionLocalProvider
                        }
                        // The application's resolver: the read grant is for this app, not just this activity instance.
                        val model = viewModel { ShareEpubViewModel(app, applicationContext.contentResolver, uris, type) }
                        ShareEpubScreen(
                            model,
                            onOpenApp = { openMain(Intent(this, RootActivity::class.java)) },
                            onOpenRequests = {
                                openMain(
                                    Intent(this, RootActivity::class.java)
                                        .setAction(Notifications.ACTION_OPEN_REQUESTS)
                                        .putExtra(Notifications.EXTRA_SECTION, Requests.Section.MINE.name),
                                )
                                finish()
                            },
                            onDone = ::finish,
                        )
                    }
                }
            }
        }
    }

    companion object {
        /** What the in-app file picker may choose: the share sheet's ePub types (octet-stream: many apps store ePubs so). */
        val PICKER_TYPES = arrayOf("application/epub+zip", "application/octet-stream")

        /**
         * Library › "Upload a book": the files chosen in the system picker,
         * handed to this activity as a share, so they take the same screens
         * and server calls as an ePub shared from another app.
         */
        fun uploadIntent(context: Context, uris: List<Uri>): Intent {
            val intent = Intent(context, ShareEpubActivity::class.java)
                .setAction(if (uris.size == 1) Intent.ACTION_SEND else Intent.ACTION_SEND_MULTIPLE)
                .setType("application/epub+zip")
                .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
            if (uris.size == 1) intent.putExtra(Intent.EXTRA_STREAM, uris[0]) else intent.putParcelableArrayListExtra(Intent.EXTRA_STREAM, ArrayList(uris))
            // ClipData carries the read grant on to the activity.
            intent.clipData = ClipData.newRawUri(null, uris[0]).apply { uris.drop(1).forEach { addItem(ClipData.Item(it)) } }
            return intent
        }
    }

    private fun openMain(intent: Intent) {
        startActivity(intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP))
    }

    /**
     * Audio files go to the audiobook upload: some audio and no ePub among
     * them (an ePub share keeps its own flow, which says what isn't an ePub).
     */
    private fun isAudioShare(uris: List<Uri>, intentType: String?): Boolean {
        if (uris.isEmpty()) return AudiobookUploads.isAudioType(intentType)
        var anyAudio = false
        for (uri in uris) {
            val name = displayName(uri)
            val mime = runCatching { contentResolver.getType(uri) }.getOrNull() ?: intentType?.takeUnless { it.contains('*') }
            if (BookUploads.isEpub(name, mime)) return false
            if (AudiobookUploads.isAudio(name, mime) || (name == null && AudiobookUploads.isAudioType(intentType))) anyAudio = true
        }
        return anyAudio
    }

    private fun displayName(uri: Uri): String? = try {
        if (uri.scheme == "file") uri.lastPathSegment else contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { cursor ->
            if (cursor.moveToFirst() && !cursor.isNull(0)) cursor.getString(0) else null
        }
    } catch (e: Exception) {
        null
    } ?: uri.lastPathSegment?.takeIf { it.contains('.') }

    /** The files in a share or "open with", once each, in the order given. */
    private fun sharedUris(intent: Intent?): List<Uri> {
        intent ?: return emptyList()
        val found = buildList {
            when (intent.action) {
                Intent.ACTION_SEND -> IntentCompat.getParcelableExtra(intent, Intent.EXTRA_STREAM, Uri::class.java)?.let(::add)
                Intent.ACTION_SEND_MULTIPLE ->
                    IntentCompat.getParcelableArrayListExtra(intent, Intent.EXTRA_STREAM, Uri::class.java)?.let(::addAll)
                Intent.ACTION_VIEW -> intent.data?.let(::add)
            }
            // Some apps only fill ClipData (which is also what carries the read grant).
            intent.clipData?.let { clip -> for (i in 0 until clip.itemCount) clip.getItemAt(i).uri?.let(::add) }
        }
        return found.filter { it.scheme == "content" || it.scheme == "file" }.distinct()
    }
}
