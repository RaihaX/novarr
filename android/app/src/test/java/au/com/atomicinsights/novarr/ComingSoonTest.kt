package au.com.atomicinsights.novarr

import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.domain.ComingSoon
import au.com.atomicinsights.novarr.domain.RequestFormats
import au.com.atomicinsights.novarr.domain.RequestFormats.Format
import au.com.atomicinsights.novarr.domain.RequestFormats.Sent
import au.com.atomicinsights.novarr.domain.Requests

/** "Coming soon" on My requests and Review: the split, its order, and the line after requesting. */
class ComingSoonTest {
    private val uk = Locale.UK

    private fun req(id: Int, status: String = "pending", unreleased: Boolean = false, releaseDate: String? = null) =
        ReaderRequest(id = id, title = "T$id", status = status, unreleased = unreleased, releaseDate = releaseDate)

    private fun soon(id: Int, releaseDate: String? = null) = req(id, unreleased = true, releaseDate = releaseDate)

    // The split

    @Test
    fun takesComingSoonOutAndKeepsTheRestInOrder() {
        val list = listOf(req(1), soon(2, "2027-03-12"), req(3, status = "approved"), soon(4, "2027-01-05"), req(5, status = "declined"))
        val split = ComingSoon.split(list)
        assertTrue(split.hasComingSoon)
        assertEquals(listOf(4, 2), split.comingSoon.map { it.id })
        assertEquals(listOf(1, 3, 5), split.rest.map { it.id })
    }

    @Test
    fun soonestFirstMissingOrUnreadableDatesLastListOrderBetweenEquals() {
        val list = listOf(
            soon(1, null),
            soon(2, "2027-06-01"),
            soon(3, "soon"),
            soon(4, "2027-02-01"),
            soon(5, "2027-06-01"),
            soon(6, "2027-02-01T00:00:00Z"),
        )
        assertEquals(listOf(4, 6, 2, 5, 1, 3), ComingSoon.split(list).comingSoon.map { it.id })
    }

    @Test
    fun nothingUnreleasedLeavesTheListAsItIs() {
        val list = listOf(req(3), req(1, status = "available"), req(2))
        val split = ComingSoon.split(list)
        assertFalse(split.hasComingSoon)
        assertTrue(split.comingSoon.isEmpty())
        assertEquals(list, split.rest)
        assertFalse(ComingSoon.split(emptyList()).hasComingSoon)
    }

    @Test
    fun onlyPendingUnreleasedIsComingSoon() {
        // The same condition as the "Not out yet" line: a decided request stays where it was.
        val list = listOf(
            req(1, status = "approved", unreleased = true, releaseDate = "2027-01-01"),
            req(2, status = "declined", unreleased = true),
            req(3, status = "available", unreleased = true),
            soon(4, "2027-01-01"),
        )
        val split = ComingSoon.split(list)
        assertEquals(listOf(4), split.comingSoon.map { it.id })
        assertEquals(listOf(1, 2, 3), split.rest.map { it.id })
        list.forEach { assertEquals(Requests.unreleasedLine(it) != null, Requests.isUnreleased(it)) }
    }

    @Test
    fun pendingLimitLeavesOutComingSoon() {
        // Coming soon requests are outside the limit: only the pending one that is out counts.
        assertEquals("1 of 5 pending", Requests.pendingLabel(listOf(soon(1, "2027-01-01"), req(2), req(3, status = "approved")), 5))
        // Nothing but Coming soon: no label, as with nothing pending.
        assertNull(Requests.pendingLabel(listOf(soon(1, "2027-01-01")), 5))
    }

    @Test
    fun headers() {
        assertEquals("Coming soon", ComingSoon.header())
        assertEquals("Coming soon (2)", ComingSoon.header(2))
    }

    @Test
    fun decodesWithTheOwnerFlagIgnored() {
        val decoded = NovarrJson.decodeFromString(
            ReaderRequest.serializer(),
            """{"id": 9, "status": "pending", "release_date": "2027-03-12", "unreleased": true, "release_date_by_owner": true}""",
        )
        assertTrue(Requests.isUnreleased(decoded))
        assertEquals(listOf(9), ComingSoon.split(listOf(decoded)).comingSoon.map { it.id })
    }

    // The line after requesting

    @Test
    fun requestedNotice() {
        assertEquals(
            "Requested. It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.",
            ComingSoon.requestedNotice(soon(1, "2027-03-12"), uk),
        )
        assertEquals(
            "Requested. It isn't out yet, so it's under Coming soon and will be looked for once it's out.",
            ComingSoon.requestedNotice(soon(1, null), uk),
        )
        assertEquals(
            "Requested. It isn't out yet, so it's under Coming soon and will be looked for once it's out.",
            ComingSoon.requestedNotice(soon(1, "not a date"), uk),
        )
        // Out already, not pending, or nothing sent back: as before.
        assertEquals("Requested. You'll hear when the owner decides.", ComingSoon.requestedNotice(req(1), uk))
        assertEquals("Requested. You'll hear when the owner decides.", ComingSoon.requestedNotice(req(1, status = "approved", unreleased = true), uk))
        assertEquals("Requested. You'll hear when the owner decides.", ComingSoon.requestedNotice(null, uk))
    }

    @Test
    fun outcomeForOneFormatNotOutYet() {
        assertEquals(
            "Requested the audiobook. It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.",
            RequestFormats.outcomeMessage(listOf(Sent(Format.AUDIOBOOK, request = soon(1, "2027-03-12"))), uk),
        )
        assertEquals(
            "Requested the book. It isn't out yet, so it's under Coming soon and will be looked for once it's out.",
            RequestFormats.outcomeMessage(listOf(Sent(Format.EBOOK, request = soon(1))), uk),
        )
        // Out: as before.
        assertEquals(
            "Requested the book. You'll hear when the owner decides.",
            RequestFormats.outcomeMessage(listOf(Sent(Format.EBOOK, request = req(1))), uk),
        )
    }

    @Test
    fun outcomeForBookAndAudiobook() {
        val book = Sent(Format.EBOOK, request = soon(1, "2027-03-12"))
        val audio = Sent(Format.AUDIOBOOK, request = soon(2, "2027-03-12"))
        // Both not out, the same day.
        assertEquals(
            "Requested the book and the audiobook. They aren't out yet (out 12 Mar 2027), so they're under Coming soon and will be looked for from that day.",
            RequestFormats.outcomeMessage(listOf(book, audio), uk),
        )
        assertEquals(
            "Requested the book and the audiobook. They aren't out yet, so they're under Coming soon and will be looked for once they're out.",
            RequestFormats.outcomeMessage(listOf(book.copy(request = soon(1)), audio.copy(request = soon(2))), uk),
        )
        // Different days: one sentence each.
        assertEquals(
            "Requested the book and the audiobook. The book isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day. " +
                "The audiobook isn't out yet (out 2 Apr 2027), so it's under Coming soon and will be looked for from that day.",
            RequestFormats.outcomeMessage(listOf(book, audio.copy(request = soon(2, "2027-04-02"))), uk),
        )
        // The book is out, the audiobook isn't.
        assertEquals(
            "Requested the book and the audiobook. You'll hear when the owner decides. The audiobook isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.",
            RequestFormats.outcomeMessage(listOf(book.copy(request = req(1)), audio), uk),
        )
        // The audiobook refused: the book alone, still named by "It".
        assertEquals(
            "Requested the book. It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day. The audiobook wasn't requested: Off.",
            RequestFormats.outcomeMessage(listOf(book, Sent(Format.AUDIOBOOK, failure = "Off.")), uk),
        )
        // The audiobook joined: the new book is named, the joined one keeps quiet.
        assertEquals(
            "Requested the book and joined the request for the audiobook. The book isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.",
            RequestFormats.outcomeMessage(listOf(book, audio.copy(joined = true)), uk),
        )
        // Joined only: as before, whatever the request says.
        assertEquals(
            "Joined the request for the audiobook. ${Requests.JOINED_NOTICE}",
            RequestFormats.outcomeMessage(listOf(audio.copy(joined = true)), uk),
        )
    }
}
