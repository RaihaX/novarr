package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.Medium

/**
 * What one part of a series is called: a comic has issues, everything else
 * chapters (a book's parts go by their section titles, as the list shows
 * them; where a noun is still needed it says "chapter"). The series page,
 * the readers and their menus take their words from here, never a literal.
 */
enum class MediumUnit(val singular: String, val plural: String) {
    CHAPTER("chapter", "chapters"),
    ISSUE("issue", "issues");

    /** "Chapter", "Issue": a heading or the start of a label. */
    val capitalised: String get() = singular.replaceFirstChar { it.uppercase() }

    /** "Chapters", "Issues". */
    val capitalisedPlural: String get() = plural.replaceFirstChar { it.uppercase() }

    /** "1 issue", "3 chapters". */
    fun count(n: Int): String = "$n ${if (n == 1) singular else plural}"

    /**
     * The label of a part without a title of its own: "Issue 7", "Chapter
     * 12.5", or the bare noun without a number.
     */
    fun fallbackLabel(number: Double?): String = when {
        number == null || number.isNaN() || number.isInfinite() -> capitalised
        number == Math.floor(number) -> "$capitalised ${number.toLong()}"
        else -> "$capitalised ${"%.2f".format(java.util.Locale.ROOT, number).trimEnd('0').trimEnd('.')}"
    }

    /** The server's label when it sent one, else [fallbackLabel]. */
    fun label(label: String?, number: Double?): String = label?.takeIf { it.isNotBlank() } ?: fallbackLabel(number)

    companion object {
        /** The unit of a series' [medium]; blank or unknown reads as chapters. */
        fun of(medium: String?): MediumUnit = if (medium.equals(Medium.COMIC, ignoreCase = true)) ISSUE else CHAPTER
    }
}

/**
 * A comic series' start year beside its name, unless the name already ends
 * with it ("Angel (1999)" is not shown as "Angel (1999) · 1999"). Null when
 * there is no year to show.
 */
object SeriesYear {
    fun shown(name: String, year: Int?): String? {
        if (year == null || year <= 0) return null
        val trimmed = name.trim().trimEnd(')', ']').trimEnd()
        return if (trimmed.endsWith(year.toString())) null else year.toString()
    }
}
