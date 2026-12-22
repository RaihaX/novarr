package au.com.atomicinsights.novarr.domain

/**
 * What Settings says "Clear cache" removes. Downloaded audiobooks go too, and
 * they are large, so they are named with their number and size when there are
 * any ([size]: already formatted, "2.1 GB").
 */
object ClearCacheWording {
    /** The question before clearing. */
    fun dialog(audiobooks: Int, size: String): String =
        if (audiobooks <= 0) {
            "Offline chapters will need to be downloaded again."
        } else {
            "Offline chapters and ${named(audiobooks, size)} will be removed from this device and need to be downloaded again."
        }

    /** The note under the link. */
    fun note(audiobooks: Int, size: String): String {
        val removed = if (audiobooks <= 0) "saved lists, offline chapters and images" else "saved lists, offline chapters, ${named(audiobooks, size)} and images"
        return "Clearing removes $removed from this device. Nothing on your server changes, and unsynced reading progress is kept."
    }

    private fun named(count: Int, size: String) = "$count downloaded audiobook${if (count == 1) "" else "s"} ($size)"
}
