package au.com.atomicinsights.novarr.domain

import java.time.OffsetDateTime
import kotlin.math.abs
import kotlin.math.roundToInt
import au.com.atomicinsights.novarr.api.ReadingPosition

/**
 * The "read more recently on another device" prompt: the shared contract's
 * client rule as pure functions (same as the iOS app's LatestPosition).
 */
object LatestPosition {
    /** Same-chapter positions closer than this (percent points) aren't worth a prompt. */
    const val MINIMUM_PROGRESS_GAP = 5

    /** Back in the foreground after at least this long, the reader asks again. */
    const val RECHECK_AFTER_MS = 60_000L

    /**
     * Whether a reader that went to the background at [stoppedAt] (epoch ms,
     * null when it never did) should check the latest position again on its
     * return at [now]: another device may have read on meanwhile.
     */
    fun recheckOnReturn(stoppedAt: Long?, now: Long): Boolean =
        stoppedAt != null && now - stoppedAt >= RECHECK_AFTER_MS

    /**
     * The contract's client rule. [localProgress] is this device's position in
     * the opened chapter (0–100, null meaning the top). [declinedAt] is the
     * epoch-ms `at` of a position the user already said "Stay here" to.
     */
    fun shouldOffer(
        position: ReadingPosition?,
        deviceId: String,
        chapterId: Int,
        localProgress: Int?,
        localNewer: Boolean,
        declinedAt: Long?,
        canOpen: Boolean,
    ): Boolean {
        // 1. Someone else (a known device) holds the latest position.
        val other = position?.deviceId ?: return false
        if (other == deviceId) return false
        // 2. Nothing read here since then is still waiting to be sent.
        if (localNewer) return false
        // 3. It's somewhere else. Same chapter without a percentage means "here".
        if (position.chapterId == chapterId) {
            val theirs = position.progress ?: return false
            if (abs(theirs - (localProgress ?: 0)) < MINIMUM_PROGRESS_GAP) return false
        }
        // 4. Not the exact position the user already turned down (or an older one).
        if (declinedAt != null) {
            val at = parseInstant(position.at) ?: return false
            if (at <= declinedAt) return false
        }
        // 5. We can actually open it.
        return canOpen
    }

    /**
     * The prompt's rule on a server that sends `furthest` (the furthest place
     * another device has reached, `ahead` of where this device said it was).
     * Never backwards and regardless of who wrote last, so no "newer here"
     * check: the place this device sent with the request already counts
     * local reading. Offered when [furthest] is ahead, from a known device
     * other than this one, in another chapter or at least
     * [MINIMUM_PROGRESS_GAP] points further on in this one, not the place
     * the user already said "Stay here" to (or an older one), and openable.
     */
    fun shouldOfferFurthest(
        furthest: ReadingPosition?,
        deviceId: String,
        chapterId: Int,
        localProgress: Int?,
        declinedAt: Long?,
        canOpen: Boolean,
    ): Boolean {
        furthest ?: return false
        if (!furthest.ahead) return false
        val other = furthest.deviceId ?: return false
        if (other == deviceId) return false
        if (furthest.chapterId == chapterId) {
            val theirs = furthest.progress ?: return false
            if (theirs - (localProgress ?: 0) < MINIMUM_PROGRESS_GAP) return false
        }
        if (declinedAt != null) {
            val at = parseInstant(furthest.at) ?: return false
            if (at <= declinedAt) return false
        }
        return canOpen
    }

    /**
     * Rule 2: any local read-state write for the series recorded fewer than
     * `ageSeconds` ago is newer than the server's position. Only differences
     * against this device's own clock are used.
     */
    fun localIsNewer(localWriteTimes: List<Long>, ageSeconds: Int?, now: Long): Boolean {
        ageSeconds ?: return false
        return localWriteTimes.any { now - it < ageSeconds * 1000L }
    }

    /** "Chapter 124: The Gate · 40% was read on Kindle 2 hours ago. Go there?" */
    fun message(position: ReadingPosition, unit: MediumUnit = MediumUnit.CHAPTER): String {
        val percent = position.progress?.takeIf { it in 1..99 }?.let { " · $it%" }.orEmpty()
        return "${chapterLabel(position, unit)}$percent was read on ${deviceName(position)} ${timeAgo(position)}. Go there?"
    }

    private fun chapterLabel(position: ReadingPosition, unit: MediumUnit): String =
        position.chapterLabel?.takeIf { it.isNotBlank() }
            ?: position.chapterNumber?.takeIf { it.isNotBlank() }?.let { "${unit.capitalised} $it" }
            ?: "Another ${unit.singular}"

    private fun deviceName(position: ReadingPosition): String =
        position.deviceName?.takeIf { it.isNotBlank() } ?: "another device"

    private fun timeAgo(position: ReadingPosition): String =
        position.ageSeconds?.let(::relativeTime) ?: "recently"

    // Reading on behind the prompt

    /**
     * Reading on with the prompt still showing is an implicit "Stay here":
     * once the position on screen is [MINIMUM_PROGRESS_GAP] points or more
     * from where it was when the prompt appeared ([shownAtOffer]), the prompt
     * goes and the held position is sent. No decline is stored: the user
     * didn't turn that position down, they just kept reading.
     */
    fun readOnPastOffer(shownAtOffer: Int?, current: Int): Boolean =
        shownAtOffer != null && abs(current - shownAtOffer) >= MINIMUM_PROGRESS_GAP

    /**
     * Leaving the reader (or the app) with the prompt still showing: the held
     * position [pending] is real reading done here, so it is sent unless the
     * reader never moved from where the prompt found it ([shownAtOffer]).
     * Only an untouched prompt leaves the other device's position alone.
     */
    fun sendHeldOnLeave(shownAtOffer: Int?, pending: Int?): Boolean =
        pending != null && pending != shownAtOffer

    // "Jump to latest" (the reader's button)

    /** What the reader's "Jump to latest" button does with the server's answer. */
    enum class ManualJump {
        /** Go there: another chapter, or this one more than [SAME_PLACE_GAP] point away. */
        GO,

        /** Nobody has a position for the series yet. */
        NONE,

        /** The newest position is this device's, or reading done here has yet to reach the server. */
        OWN,

        /** Same chapter, at most [SAME_PLACE_GAP] point away (or no percentage). */
        SAME,

        /** The chapter is neither downloaded on the server nor stored here. */
        UNAVAILABLE,

        /** No answer: offline, an error or too slow. */
        UNREACHABLE,
    }

    /** Positions this close in the same chapter are "already there" for the button. */
    const val SAME_PLACE_GAP = 1

    /** The button's answer: what to do, and the position it is about (what to go to, or name). */
    data class ManualAnswer(val outcome: ManualJump, val target: ReadingPosition?)

    /**
     * The button's rule. Unlike [shouldOffer] the user asked, so an earlier
     * "Stay here" and the prompt's [MINIMUM_PROGRESS_GAP] don't apply; the
     * other checks are the same. Never [ManualJump.UNREACHABLE]: that is the
     * request failing, known before there is a position to decide on.
     *
     * The server keeps one position per reader, so a single page turn here
     * makes [position] this device's own, though another device may have read
     * further. [other] (the server's last position from another device
     * before this one took over; null on older servers) is the target then,
     * but only when it really is further on: later in this chapter by more
     * than [SAME_PLACE_GAP] point, or in another chapter the server marks
     * `ahead`. [canOpen] and [otherCanOpen]: whether each one's chapter can
     * be opened (downloaded on the server or stored here).
     */
    fun manualDecision(
        position: ReadingPosition?,
        other: ReadingPosition?,
        deviceId: String,
        chapterId: Int,
        localProgress: Int?,
        localNewer: Boolean,
        canOpen: Boolean,
        otherCanOpen: Boolean,
    ): ManualAnswer {
        position ?: return ManualAnswer(ManualJump.NONE, null)
        val own = position.deviceId == deviceId
        if (!own && !localNewer) {
            if (position.chapterId == chapterId) {
                // Same chapter without a percentage means "here", as for the prompt.
                val theirs = position.progress ?: return ManualAnswer(ManualJump.SAME, position)
                if (abs(theirs - (localProgress ?: 0)) <= SAME_PLACE_GAP) return ManualAnswer(ManualJump.SAME, position)
            }
            return ManualAnswer(if (canOpen) ManualJump.GO else ManualJump.UNAVAILABLE, position)
        }
        // Another device's latest, with newer reading here still unsent: this device is ahead.
        if (!own || other == null) return ManualAnswer(ManualJump.OWN, position)
        if (other.chapterId == chapterId) {
            val theirs = other.progress ?: return ManualAnswer(ManualJump.OWN, position)
            return if (theirs - (localProgress ?: 0) > SAME_PLACE_GAP) ManualAnswer(ManualJump.GO, other)
            else ManualAnswer(ManualJump.OWN, position)
        }
        if (!other.ahead) return ManualAnswer(ManualJump.OWN, position)
        return ManualAnswer(if (otherCanOpen) ManualJump.GO else ManualJump.UNAVAILABLE, other)
    }

    /**
     * The button's rule on a server that sends `furthest`: go to the furthest
     * place another device has reached, never backwards, whoever wrote last.
     * [position] (the series' latest) only tells "nobody has read this yet"
     * apart from "you're furthest". No "newer here" check: the place this
     * device sent with the request already counts local reading. In this
     * chapter it must be more than [SAME_PLACE_GAP] point further on than
     * [localProgress]; in another chapter it goes when [canOpen] (downloaded
     * on the server or stored here), else [ManualJump.UNAVAILABLE].
     */
    fun manualFurthestDecision(
        position: ReadingPosition?,
        furthest: ReadingPosition?,
        chapterId: Int,
        localProgress: Int?,
        canOpen: Boolean,
    ): ManualAnswer {
        if (position == null && furthest == null) return ManualAnswer(ManualJump.NONE, null)
        val own = ManualAnswer(ManualJump.OWN, position ?: furthest)
        if (furthest == null || !furthest.ahead) return own
        if (furthest.chapterId == chapterId) {
            val theirs = furthest.progress ?: return own
            return if (theirs - (localProgress ?: 0) > SAME_PLACE_GAP) ManualAnswer(ManualJump.GO, furthest) else own
        }
        return ManualAnswer(if (canOpen) ManualJump.GO else ManualJump.UNAVAILABLE, furthest)
    }

    /** What the reader says after "Jump to latest" ([position]: the server's answer, when there was one). */
    fun manualMessage(outcome: ManualJump, position: ReadingPosition?, unit: MediumUnit = MediumUnit.CHAPTER): String {
        if (outcome == ManualJump.UNREACHABLE) return "Couldn't reach the server to check."
        if (position == null || outcome == ManualJump.NONE) return "No saved place for this book yet."
        return when (outcome) {
            ManualJump.GO -> {
                val percent = position.progress?.let { " · $it%" }.orEmpty()
                "Moved to ${chapterLabel(position, unit)}$percent, from ${deviceName(position)}, ${timeAgo(position)}."
            }
            ManualJump.OWN -> "You're already at the furthest place you've read."
            ManualJump.SAME -> "Already there. Last read on ${deviceName(position)}, ${timeAgo(position)}."
            ManualJump.UNAVAILABLE -> "The latest place is in ${chapterLabel(position, unit)}, which isn't downloaded yet."
            ManualJump.NONE, ManualJump.UNREACHABLE -> error("handled above")
        }
    }

    /** "just now", "5 minutes ago", "yesterday", "3 weeks ago"... */
    fun relativeTime(ageSeconds: Int): String {
        val s = ageSeconds.coerceAtLeast(0)
        val minute = 60; val hour = 3_600; val day = 86_400; val week = 604_800; val month = 2_592_000; val year = 31_536_000
        return when {
            s < minute -> "just now"
            s < hour -> ago(s / minute, "minute")
            s < day -> ago(s / hour, "hour")
            s < 2 * day -> "yesterday"
            s < week -> ago(s / day, "day")
            s < month -> ago(s / week, "week")
            s < year -> ago(maxOf(1, s / month), "month")
            else -> ago(s / year, "year")
        }
    }

    private fun ago(count: Int, unit: String) = "$count $unit${if (count == 1) "" else "s"} ago"

    /** Item to show for a 0–100 position (paragraph or page); null means the top. */
    fun itemIndex(progress: Int, itemCount: Int): Int? {
        if (progress <= 0 || itemCount <= 1) return null
        val fraction = progress.coerceAtMost(100) / 100.0
        return (fraction * (itemCount - 1)).roundToInt()
    }

    fun parseInstant(raw: String?): Long? =
        raw?.let { runCatching { OffsetDateTime.parse(it).toInstant().toEpochMilli() }.getOrNull() }
}
