package au.com.atomicinsights.novarr.domain

/**
 * The fold across the app's window on a foldable, pure: how it lies, whether
 * the device is half-open, and where it is. Null wherever a posture is asked
 * for means no fold in the window: an ordinary phone, a cover screen, or
 * one side of a split screen.
 *
 * The bounds are pixels in the window; on most devices the fold has no width
 * of its own ([left] == [right], or [top] == [bottom]).
 */
data class FoldPosture(
    /** The fold runs from top to bottom (held like a book); else from side to side. */
    val vertical: Boolean,
    /** Neither flat nor closed. */
    val halfOpen: Boolean,
    val left: Int,
    val top: Int,
    val right: Int,
    val bottom: Int,
    /** The system treats the two sides as separate areas (half-open, or two panels with a hinge between). */
    val separating: Boolean = halfOpen,
    /** The fold hides what is drawn under it. */
    val occluding: Boolean = false,
) {
    /** Content must keep off the fold: bent there, or cut in two by a hinge. Flat, the fold is only a crease. */
    val parts: Boolean get() = halfOpen || separating || occluding

    /** Standing like a small laptop, or in two panels one above the other. */
    val tabletop: Boolean get() = !vertical && parts

    /** What is before and after the fold along a window [size] pixels long that way, and what the fold takes between them. */
    data class Split(val before: Int, val gap: Int, val after: Int)

    /** [Split] at this fold: with its width when it [parts] the window, else at its middle with nothing taken. */
    private fun split(size: Int): Split {
        val start = (if (vertical) left else top).coerceIn(0, size)
        val end = (if (vertical) right else bottom).coerceIn(start, size)
        if (parts) return Split(start, end - start, size - end)
        val middle = (start + end) / 2
        return Split(middle, 0, size - middle)
    }

    companion object {
        /** A fold nearer to an edge than this share of the window doesn't divide it into two usable halves. */
        private const val MIN_SHARE = 0.4f

        /** Whether [fold] runs from top to bottom through about the middle of a window [width] wide. */
        fun dividesWidth(fold: FoldPosture?, width: Int): Boolean =
            fold != null && fold.vertical && fold.split(width).let { minOf(it.before, it.after) >= width * MIN_SHARE }

        /** Two columns across [width]: meeting at a fold that [dividesWidth], else in the middle. */
        fun columns(fold: FoldPosture?, width: Int): Split =
            if (fold != null && dividesWidth(fold, width)) fold.split(width) else Split(width / 2, 0, width - width / 2)

        /** Two rows down [height], above and below a [tabletop] fold; null when there is none, or it is too near an edge. */
        fun rows(fold: FoldPosture?, height: Int): Split? =
            fold?.takeIf { it.tabletop }?.split(height)?.takeIf { minOf(it.before, it.after) >= height * MIN_SHARE }
    }
}
