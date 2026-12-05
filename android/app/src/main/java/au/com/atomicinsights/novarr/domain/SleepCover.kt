package au.com.atomicinsights.novarr.domain

import kotlin.math.roundToInt

/**
 * Settings' "Book cover when asleep": the rules for handing the cover of the
 * book being read to an Onyx Boox as its sleep image (app.SleepCoverPublisher
 * does the drawing, the file and the broadcast). Pure, for tests.
 */
object SleepCover {
    /** Onyx's system app takes a sleep image from this broadcast (as Onyx's SDK sends it). */
    const val ACTION = "onyx.action.SCREENSAVER"

    /** The broadcast's `type` for a screensaver. */
    const val TYPE_SCREENSAVER = 16

    /** Over this a PNG is written as a JPEG instead (the Boox takes up to 10 MB). */
    const val MAX_PNG_BYTES = 9L * 1024 * 1024

    private val OURS = Regex("""^novarr-sleep-\d{13}\.(png|jpg)$""")

    /**
     * Whether the feature can work here: an Onyx Boox on Android 11+ (an app
     * may write its own images to Pictures with the plain File API), or any
     * debug build (it writes the file and sends a broadcast nobody receives).
     */
    fun supported(manufacturer: String?, brand: String?, sdk: Int, debug: Boolean): Boolean =
        debug || (Eink.isOnyx(manufacturer, brand) && sdk >= 30)

    /** What a hand-over showed: the book, its cover's address and the panel size. */
    fun fingerprint(novelId: Int, coverUrl: String?, panel: Size): String =
        "$novelId|${coverUrl.orEmpty()}|${panel.width}x${panel.height}"

    /**
     * The fingerprint of a hand-over that showed the title instead of the
     * cover (it could not be loaded). Different from [fingerprint]'s, so the
     * cover itself is still handed over once it can be had.
     */
    fun standIn(fingerprint: String): String = "$fingerprint|title"

    /** Whether to make a new sleep image: switched on, supported, and not the same as the last one handed over. */
    fun shouldPublish(enabled: Boolean, supported: Boolean, fingerprint: String, lastFingerprint: String?): Boolean =
        enabled && supported && fingerprint != lastFingerprint

    /** A width and height in pixels. */
    data class Size(val width: Int, val height: Int)

    /** Where the cover goes in the image: its top-left corner and size, in pixels. */
    data class Rect(val left: Int, val top: Int, val width: Int, val height: Int)

    /** The panel in portrait: the smaller side is the width. */
    fun portrait(width: Int, height: Int): Size = Size(minOf(width, height), maxOf(width, height))

    /**
     * The cover scaled to fit the panel entirely, keeping its aspect ratio
     * (never cropped; a small cover is scaled up to fit), centred. Null when
     * either has no size.
     */
    fun fit(image: Size, panel: Size): Rect? {
        if (image.width <= 0 || image.height <= 0 || panel.width <= 0 || panel.height <= 0) return null
        val scale = minOf(panel.width.toDouble() / image.width, panel.height.toDouble() / image.height)
        val w = (image.width * scale).roundToInt().coerceIn(1, panel.width)
        val h = (image.height * scale).roundToInt().coerceIn(1, panel.height)
        return Rect((panel.width - w) / 2, (panel.height - h) / 2, w, h)
    }

    /**
     * A new file name for every image (the Boox ignores a name it has seen):
     * `novarr-sleep-<13-digit epoch millis>.<ext>`.
     */
    fun fileName(epochMs: Long, jpeg: Boolean = false): String =
        "novarr-sleep-${epochMs.coerceAtLeast(0).toString().padStart(13, '0')}.${if (jpeg) "jpg" else "png"}"

    /** One of our sleep images (never anything else in Pictures). */
    fun isOurs(name: String): Boolean = OURS.matches(name)

    /**
     * Our images in a folder that can go after a hand-over: all of ours but
     * the one just handed over and the one before it (the Boox may not have
     * switched yet).
     */
    fun stale(names: List<String>, current: String, previous: String?): List<String> =
        names.filter { isOurs(it) && it != current && it != previous }
}
