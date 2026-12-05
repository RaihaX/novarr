package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import au.com.atomicinsights.novarr.api.AudiobookDetail
import au.com.atomicinsights.novarr.api.AudiobookEnvelope
import au.com.atomicinsights.novarr.api.AudiobookRef
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.AudiobooksEnvelope
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.domain.AudiobookLanguage

/** The language badge on an audiobook not in the library's language: what the server sends, what shows. */
class AudiobookLanguageTest {
    @Test
    fun summaryAndDetailCarryTheForeignLanguage() {
        val list = NovarrJson.decodeFromString(
            AudiobooksEnvelope.serializer(),
            """{"audiobooks": [
                {"id": 1, "title": "Starsight (ungekürzt)", "language": "de", "foreign_language": "German"},
                {"id": 2, "title": "Starsight", "language": "en", "foreign_language": null},
                {"id": 3, "title": "Skyward"}
            ]}""",
        ).audiobooks
        assertEquals(listOf("German", null, null), list.map { it.foreignLanguage })

        val detail = NovarrJson.decodeFromString(
            AudiobookEnvelope.serializer(),
            """{"audiobook": {"id": 1, "title": "Starsight (ungekürzt)", "foreign_language": "German", "parts": []}}""",
        ).audiobook
        assertEquals("German", detail.summary.foreignLanguage)
        // Cached and read back with it.
        val again = NovarrJson.decodeFromString(AudiobookDetail.serializer(), NovarrJson.encodeToString(AudiobookDetail.serializer(), detail))
        assertEquals("German", again.summary.foreignLanguage)
    }

    @Test
    fun theIsoCodeAloneShowsNoBadge() {
        // An older server sends only `language`: never a badge from it.
        val item = NovarrJson.decodeFromString(AudiobookSummary.serializer(), """{"id": 1, "language": "de"}""")
        assertNull(AudiobookLanguage.badge(item.foreignLanguage))
    }

    @Test
    fun aRefMayCarryItToo() {
        val ref = NovarrJson.decodeFromString(AudiobookRef.serializer(), """{"id": 1, "foreign_language": "German"}""")
        assertEquals("German", ref.foreignLanguage)
        assertNull(NovarrJson.decodeFromString(AudiobookRef.serializer(), """{"id": 1}""").foreignLanguage)
    }

    @Test
    fun badgeIsTheNameTrimmedAndNothingWhenBlank() {
        assertEquals("German", AudiobookLanguage.badge(" German "))
        assertNull(AudiobookLanguage.badge(null))
        assertNull(AudiobookLanguage.badge(""))
        assertNull(AudiobookLanguage.badge("   "))
        assertEquals("In German", AudiobookLanguage.description("German"))
    }
}
