package au.com.atomicinsights.novarr

import java.time.LocalDate
import java.time.ZoneId
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import au.com.atomicinsights.novarr.domain.Dates
import au.com.atomicinsights.novarr.domain.Requests

/** One date style everywhere: "3 Dec 2026". */
class DatesTest {
    private val utc = ZoneId.of("UTC")

    @Test
    fun dayMonthYear() {
        assertEquals("3 Dec 2026", Dates.day(LocalDate.of(2026, 12, 3)))
        assertEquals("30 Nov 2026", Dates.day(LocalDate.of(2026, 11, 30)))
        // English month names whatever the phone's language, like the rest of the app's wording.
        val saved = Locale.getDefault()
        try {
            Locale.setDefault(Locale.US)
            assertEquals("3 Dec 2026", Dates.day(LocalDate.of(2026, 12, 3)))
        } finally {
            Locale.setDefault(saved)
        }
    }

    @Test
    fun serverTimestampsInTheLocalZone() {
        assertEquals("3 Dec 2026", Dates.day("2026-12-03T10:15:00Z", utc))
        // Late on the 2nd in New York is the 3rd in Sydney.
        assertEquals("3 Dec 2026", Dates.day("2026-12-02T20:00:00-05:00", ZoneId.of("Australia/Sydney")))
        assertNull(Dates.day(null, utc))
        assertNull(Dates.day("not a date", utc))
    }

    @Test
    fun requestsUseTheSameStyle() {
        assertEquals(Dates.day("2026-11-30T09:00:00Z", utc), Requests.date("2026-11-30T09:00:00Z", utc))
    }
}
