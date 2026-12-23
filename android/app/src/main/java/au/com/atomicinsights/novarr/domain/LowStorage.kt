package au.com.atomicinsights.novarr.domain

import java.io.IOException

/**
 * Saving something on this device failed, most often because it is full.
 * Kept apart from every other IOException, which means the network: this one
 * says nothing about the server, and trying again at once can't help.
 */
class LocalWriteException(cause: Throwable) : IOException(cause) {
    /** The device ran out of space (else it couldn't be written for some other reason). */
    val outOfSpace: Boolean get() = LowStorage.isFull(this)
}

/** Runs a write to this device's storage; its failure is a [LocalWriteException]. */
inline fun <T> localWrite(block: () -> T): T = try {
    block()
} catch (e: LocalWriteException) {
    throw e
} catch (e: IOException) {
    throw LocalWriteException(e)
}

/** Running out of storage: noticing it, before or after, and what is said. */
object LowStorage {
    /** Left free after a large download or copy, for everything else on the device. */
    const val MARGIN_BYTES = 200L * 1024 * 1024

    /** Whether [usable] free bytes are too few to add [needed] more. */
    fun lacksRoom(usable: Long, needed: Long): Boolean = usable in 0 until needed + MARGIN_BYTES

    /** ENOSPC anywhere in [error]'s causes: Android names the code, the JVM only its text. */
    fun isFull(error: Throwable): Boolean = generateSequence(error) { it.cause }.take(MAX_CAUSES).any { cause ->
        val message = cause.message.orEmpty()
        "ENOSPC" in message || "No space left on device" in message
    }

    fun audiobookMessage(full: Boolean): String =
        if (full) "There isn't enough storage for this audiobook. Free some space and try again."
        else "Couldn't save the audiobook on this device. Check its storage and try again."

    /** A series' download that stopped with [saved] chapters really on the device. */
    fun chaptersMessage(saved: Int, full: Boolean): String {
        val chapters = if (saved == 1) "1 chapter" else "$saved chapters"
        return if (full) "Saved $chapters, then ran out of storage. Free some space and try again."
        else "Saved $chapters, then couldn't save any more on this device. Check its storage and try again."
    }

    private const val MAX_CAUSES = 10
}
