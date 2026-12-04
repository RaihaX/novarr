package au.com.atomicinsights.novarr.app

import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.Rect
import android.graphics.Typeface
import android.hardware.display.DisplayManager
import android.os.Build
import android.os.Environment
import android.text.Layout
import android.text.StaticLayout
import android.text.TextPaint
import android.text.TextUtils
import android.util.Log
import android.view.Display
import androidx.core.content.res.ResourcesCompat
import coil3.SingletonImageLoader
import coil3.request.ImageRequest
import coil3.request.SuccessResult
import coil3.request.allowHardware
import coil3.size.Size as CoilSize
import coil3.toBitmap
import java.io.ByteArrayOutputStream
import java.io.File
import kotlin.coroutines.cancellation.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import au.com.atomicinsights.novarr.BuildConfig
import au.com.atomicinsights.novarr.R
import au.com.atomicinsights.novarr.domain.SleepCover
import au.com.atomicinsights.novarr.store.AppPrefs

/**
 * Settings' "Book cover when asleep": draws the cover of the book being read
 * at the panel's size, writes it to Pictures/Novarr and hands it to the Onyx
 * Boox's system app (domain.SleepCover has the rules). Every call runs in the
 * app's scope on the IO dispatcher, one at a time, and never throws: on any
 * failure it logs and gives up, and the previous sleep image stays.
 */
class SleepCoverPublisher(
    private val context: Context,
    private val prefs: AppPrefs,
    private val scope: CoroutineScope,
) {
    private val mutex = Mutex()

    /** Whether the feature can work on this device (Settings shows its switch only then). */
    val supported: Boolean
        get() = SleepCover.supported(Build.MANUFACTURER, Build.BRAND, Build.VERSION.SDK_INT, BuildConfig.DEBUG)

    /** Our folder in the public Pictures folder, where the system app can read the image. */
    private val folder: File
        get() = File(Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_PICTURES), "Novarr")

    /** Hands the cover of [novelId] to the Boox, unless it is off, unsupported, or already the sleep image. */
    fun publish(novelId: Int, title: String, author: String?, coverUrl: String?) {
        scope.launch(Dispatchers.IO) {
            mutex.withLock {
                try {
                    publishNow(novelId, title, author, coverUrl)
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Throwable) {
                    Log.w(TAG, "Sleep cover not handed over", e)
                }
            }
        }
    }

    /** Settings' switch. Off: our images go and the fingerprint is forgotten, so on again publishes afresh. */
    fun setEnabled(on: Boolean) {
        scope.launch(Dispatchers.IO) {
            mutex.withLock {
                try {
                    prefs.setSleepCover(on)
                    if (!on) {
                        // The Boox keeps showing its own copy until another screensaver is chosen (Settings says so).
                        folder.listFiles()?.forEach { file ->
                            if (SleepCover.isOurs(file.name) || file.name.startsWith(TEMP_PREFIX)) file.delete()
                        }
                        prefs.setSleepCoverLast(null, null)
                    }
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Throwable) {
                    Log.w(TAG, "Sleep cover setting not applied", e)
                }
            }
        }
    }

    private suspend fun publishNow(novelId: Int, title: String, author: String?, coverUrl: String?) {
        val panel = panelSize() ?: return
        val fingerprint = SleepCover.fingerprint(novelId, coverUrl, panel)
        val (lastFingerprint, lastFile) = prefs.sleepCoverLast()
        if (!SleepCover.shouldPublish(prefs.sleepCover.first(), supported, fingerprint, lastFingerprint)) return

        val cover = coverUrl?.takeIf { it.isNotBlank() }?.let { loadCover(it) }
        val rect = cover?.let { SleepCover.fit(SleepCover.Size(it.width, it.height), panel) }
        // The cover couldn't be had (offline and not cached): the title stands in under its own
        // fingerprint, so the real cover is tried again the next time the book is opened, while
        // the stand-in is not handed over twice.
        val shown = if (cover != null && rect != null) fingerprint else SleepCover.standIn(fingerprint)
        if (shown == lastFingerprint) return

        val image = Bitmap.createBitmap(panel.width, panel.height, Bitmap.Config.ARGB_8888)
        try {
            val canvas = Canvas(image)
            canvas.drawColor(Color.WHITE)
            if (cover != null && rect != null) {
                canvas.drawBitmap(
                    cover,
                    null,
                    Rect(rect.left, rect.top, rect.left + rect.width, rect.top + rect.height),
                    Paint(Paint.FILTER_BITMAP_FLAG or Paint.ANTI_ALIAS_FLAG),
                )
            } else {
                drawTypographic(canvas, panel, title, author)
            }

            // PNG unless it would be too big for the Boox; then a JPEG.
            var jpeg = false
            var bytes = encode(image, Bitmap.CompressFormat.PNG, 100)
            if (bytes.size > SleepCover.MAX_PNG_BYTES) {
                jpeg = true
                bytes = encode(image, Bitmap.CompressFormat.JPEG, 92)
            }

            val dir = folder
            if (!dir.isDirectory && !dir.mkdirs()) throw IllegalStateException("Can't create $dir")
            val name = SleepCover.fileName(System.currentTimeMillis(), jpeg)
            // A temporary name first, so the system never reads half a file. It keeps an image
            // extension (Pictures only takes images) and never matches SleepCover.isOurs.
            val temp = File(dir, TEMP_PREFIX + name)
            val target = File(dir, name)
            try {
                temp.writeBytes(bytes)
                if (!temp.renameTo(target)) throw IllegalStateException("Can't rename $temp")
            } finally {
                temp.delete()
            }

            context.sendBroadcast(Intent(SleepCover.ACTION).apply {
                putExtra("type", SleepCover.TYPE_SCREENSAVER)
                putExtra("file", target.absolutePath)
                putExtra("show_result_hint", false)
            })
            prefs.setSleepCoverLast(shown, name)
            cleanUp(dir, name, lastFile)
            Log.i(TAG, "Sleep cover handed over: $name (${panel.width}x${panel.height})")
        } finally {
            image.recycle()
        }
    }

    /**
     * Our older images, in our folder and in Pictures (the Boox's copies, under
     * the same names). A delete that fails (a copy the system app owns) is ignored.
     */
    private fun cleanUp(dir: File, current: String, previous: String?) {
        for (place in listOfNotNull(dir, dir.parentFile)) {
            val names = place.list()?.toList() ?: continue
            SleepCover.stale(names, current, previous).forEach { runCatching { File(place, it).delete() } }
        }
    }

    /** The display's real size in pixels, in portrait. */
    private fun panelSize(): SleepCover.Size? {
        val display = context.getSystemService(DisplayManager::class.java)?.getDisplay(Display.DEFAULT_DISPLAY)
        val mode = display?.mode
        val size = if (mode != null) {
            SleepCover.portrait(mode.physicalWidth, mode.physicalHeight)
        } else {
            val metrics = context.resources.displayMetrics
            SleepCover.portrait(metrics.widthPixels, metrics.heightPixels)
        }
        return size.takeIf { it.width > 0 && it.height > 0 }
    }

    /** The cover at its original size, through the app's image loader (its client and disk cache), as a software bitmap. */
    private suspend fun loadCover(url: String): Bitmap? {
        val request = ImageRequest.Builder(context)
            .data(url)
            .size(CoilSize.ORIGINAL)
            .allowHardware(false)
            .build()
        val result = SingletonImageLoader.get(context).execute(request) as? SuccessResult ?: return null
        return result.image.toBitmap()
    }

    /** No cover: the title large in Literata, wrapped and centred, the author smaller under it, black on white. */
    private fun drawTypographic(canvas: Canvas, panel: SleepCover.Size, title: String, author: String?) {
        val serif = runCatching { ResourcesCompat.getFont(context, R.font.literata_semibold) }.getOrNull() ?: Typeface.SERIF
        val width = (panel.width * 0.8f).toInt()
        val titlePaint = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
            color = Color.BLACK
            typeface = serif
            textSize = panel.width / 11f
        }
        val authorPaint = TextPaint(Paint.ANTI_ALIAS_FLAG).apply {
            color = Color.BLACK
            typeface = serif
            textSize = panel.width / 24f
        }
        val titleLayout = layout(title.ifBlank { "Novarr" }, titlePaint, width, maxLines = 8)
        val authorLayout = author?.takeIf { it.isNotBlank() }?.let { layout(it, authorPaint, width, maxLines = 3) }
        val gap = if (authorLayout != null) (panel.width / 16f) else 0f
        val total = titleLayout.height + gap + (authorLayout?.height ?: 0)
        var y = (panel.height - total) / 2f
        val x = (panel.width - width) / 2f
        canvas.save()
        canvas.translate(x, y)
        titleLayout.draw(canvas)
        canvas.restore()
        if (authorLayout != null) {
            y += titleLayout.height + gap
            canvas.save()
            canvas.translate(x, y)
            authorLayout.draw(canvas)
            canvas.restore()
        }
    }

    private fun layout(text: String, paint: TextPaint, width: Int, maxLines: Int): StaticLayout =
        StaticLayout.Builder.obtain(text, 0, text.length, paint, width)
            .setAlignment(Layout.Alignment.ALIGN_CENTER)
            .setMaxLines(maxLines)
            .setEllipsize(TextUtils.TruncateAt.END)
            .build()

    private fun encode(image: Bitmap, format: Bitmap.CompressFormat, quality: Int): ByteArray =
        ByteArrayOutputStream().use { out ->
            image.compress(format, quality, out)
            out.toByteArray()
        }

    private companion object {
        const val TAG = "NovarrSleepCover"
        const val TEMP_PREFIX = "writing-"
    }
}
