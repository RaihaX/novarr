package au.com.atomicinsights.novarr.domain

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale

/**
 * The one way the app writes a full date: day month year, "3 Dec 2026"
 * (Requests, Highlights, a series' highlights, release days). Relative times
 * ("2 h ago") and short chart labels are not full dates and keep their own.
 */
object Dates {
    private const val PATTERN = "d MMM yyyy"

    /** "3 Dec 2026"; English month names unless [locale] says otherwise (the app's wording is English). */
    fun day(date: LocalDate, locale: Locale = Locale.ENGLISH): String =
        date.format(DateTimeFormatter.ofPattern(PATTERN, locale))

    /** A server timestamp (ISO 8601 with an offset) as its day in [zone]; null for none or an unreadable value. */
    fun day(raw: String?, zone: ZoneId = ZoneId.systemDefault()): String? =
        raw?.let { runCatching { OffsetDateTime.parse(it) }.getOrNull() }
            ?.atZoneSameInstant(zone)?.toLocalDate()?.let { day(it) }
}
