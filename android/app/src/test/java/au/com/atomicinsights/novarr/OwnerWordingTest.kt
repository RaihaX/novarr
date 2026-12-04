package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.AudiobookUploads.Status
import au.com.atomicinsights.novarr.domain.ComingSoon
import au.com.atomicinsights.novarr.domain.OwnerWording
import au.com.atomicinsights.novarr.domain.OwnerWording.Line
import au.com.atomicinsights.novarr.domain.RequestFormats
import au.com.atomicinsights.novarr.domain.Requests

/** The hints about "the owner": a reader reads them as before, the owner reads what happens for them. */
class OwnerWordingTest {
    @Test
    fun aReaderIsToldAboutTheOwner() {
        assertEquals("Note for the owner (optional)", OwnerWording.text(Line.NOTE_LABEL, isOwner = false))
        assertEquals("The owner will look for it by hand.", OwnerWording.text(Line.BY_HAND, isOwner = false))
        assertEquals("Dune will no longer be waiting for the owner.", OwnerWording.text(Line.CANCEL_REQUEST, isOwner = false, arg = "Dune"))
        assertEquals("Dune: waiting for the owner's approval.", OwnerWording.text(Line.UPLOAD_SENT, isOwner = false, arg = "Dune"))
        // Every reader line still speaks of the owner (or the server's owner).
        Line.entries.forEach { assertTrue(it.name, it.reader.contains("owner")) }
    }

    @Test
    fun theOwnerIsNeverSpokenToAsSomeoneElse() {
        Line.entries.forEach { line ->
            val text = OwnerWording.text(line, isOwner = true, arg = "Dune")
            assertFalse("${line.name}: $text", text.contains("owner", ignoreCase = true))
            assertFalse("${line.name}: $text", text.contains("ask", ignoreCase = true))
        }
        assertEquals("Note (optional)", OwnerWording.text(Line.NOTE_LABEL, isOwner = true))
        assertEquals("Dune will no longer be waiting for your approval.", OwnerWording.text(Line.CANCEL_REQUEST, isOwner = true, arg = "Dune"))
        assertEquals("You decide under To review.", OwnerWording.text(Line.DECIDES, isOwner = true))
    }

    @Test
    fun theSearchEmptyStateOffersTheOwnerNoOneToAsk() {
        assertEquals("No source has it under that title. You can still ask the owner to find it.", Requests.emptySearch("Ember", emptyList()).body)
        val owner = Requests.emptySearch("Ember", emptyList(), isOwner = true)
        assertEquals("Nothing found for “Ember”", owner.title)
        assertEquals("No source has it under that title. You can still request it and add it by hand later.", owner.body)
        // A missed source reads the same for both.
        assertEquals(Requests.emptySearch("Ember", listOf("Royal Road")), Requests.emptySearch("Ember", listOf("Royal Road"), isOwner = true))
    }

    @Test
    fun theLineAfterRequestingFollowsWhoAsked() {
        assertEquals(ComingSoon.REQUESTED_NOTICE, ComingSoon.requestedNotice(null))
        assertEquals("Requested. You'll hear when the owner decides.", ComingSoon.requestedNotice(null))
        assertEquals("Requested. You decide under To review.", ComingSoon.requestedNotice(null, isOwner = true))
        val sent = listOf(RequestFormats.Sent(RequestFormats.Format.EBOOK), RequestFormats.Sent(RequestFormats.Format.AUDIOBOOK))
        assertEquals("Requested the book and the audiobook. You'll hear when the owner decides.", RequestFormats.outcomeMessage(sent))
        assertEquals("Requested the book and the audiobook. You decide under To review.", RequestFormats.outcomeMessage(sent, isOwner = true))
    }

    @Test
    fun anAudiobookUploadWaitingIsTheOwnersToApprove() {
        assertEquals("Waiting for the owner", OwnerWording.uploadStatus(Status.PENDING, isOwner = false))
        assertEquals("Waiting for your approval", OwnerWording.uploadStatus(Status.PENDING, isOwner = true))
        // Other statuses are the same for both.
        assertEquals("In the library", OwnerWording.uploadStatus(Status.APPROVED, isOwner = true))
        assertEquals("Uploading", OwnerWording.uploadStatus(Status.UPLOADING, isOwner = false))
    }

    @Test
    fun sharedBooksHeadline() {
        // A reader: the server's message when it sent one, else the app's.
        assertEquals("2 books sent to the owner.", OwnerWording.booksSent("2 books sent to the owner.", 2, isOwner = false))
        assertEquals("Sent to the owner.", OwnerWording.booksSent(null, 1, isOwner = false))
        assertEquals("No books were sent.", OwnerWording.booksSent(null, 0, isOwner = false))
        // The owner: never "sent to the owner"; a refusal with nothing sent keeps the server's words.
        assertEquals("Sent. They wait for your approval under To review.", OwnerWording.booksSent("2 books sent to the owner.", 2, isOwner = true))
        assertEquals("That file is too large.", OwnerWording.booksSent("That file is too large.", 0, isOwner = true))
        assertEquals("No books were sent.", OwnerWording.booksSent(null, 0, isOwner = true))
    }
}
