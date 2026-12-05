package au.com.atomicinsights.novarr.domain

/**
 * Lines that speak of "the owner" as someone else. The owner (the admin
 * account, or anyone on a server with sign-in off: AppModel.isAdmin) reads
 * what happens for them instead: their own requests and uploads still wait
 * in To review until they approve them (the server never approves them by
 * itself).
 */
object OwnerWording {
    enum class Line(val reader: String, val owner: String) {
        /** Requests › Search, every source answered and none has it. */
        NOTHING_FOUND(
            "No source has it under that title. You can still ask the owner to find it.",
            "No source has it under that title. You can still request it and add it by hand later.",
        ),

        /** My requests with none yet. */
        NO_REQUESTS_YET(
            "Search for a book, web novel or manga and request it. You'll hear when the owner decides.",
            "Search for a book, web novel or manga and request it. You decide on it under To review.",
        ),

        /** After a new request that is out ([ComingSoon.OWNER_DECIDES]). */
        DECIDES("You'll hear when the owner decides.", "You decide under To review."),

        /** The "Request it anyway" form: nothing was found, so it is looked for by hand. */
        BY_HAND("The owner will look for it by hand.", "You find its page by hand and approve it under To review."),

        /** The note field on the request and upload forms. */
        NOTE_LABEL("Note for the owner (optional)", "Note (optional)"),

        /** Cancelling a request: "%s" is its title. */
        CANCEL_REQUEST("%s will no longer be waiting for the owner.", "%s will no longer be waiting for your approval."),

        /** A wanted book request's line: no ePub yet ([Requests.WANTED_LINE]). */
        WANTED("Waiting for the owner to find it", "Waiting for you to find it"),

        /** An uploaded audiobook waiting for approval ([uploadStatus]). */
        UPLOAD_PENDING("Waiting for the owner", "Waiting for your approval"),

        /** Upload an audiobook: the sentence closing its hint. */
        UPLOAD_APPROVAL("the owner approves it before it joins the library.", "it joins the library once you approve it."),

        /** The notification once an audiobook is sent: "%s" is its title. */
        UPLOAD_SENT("%s: waiting for the owner's approval.", "%s: waiting for your approval."),

        /** Shared ePubs: the headline once the server took them. */
        BOOKS_SENT("Sent to the owner.", "Sent. They wait for your approval under To review."),

        /** Shared ePubs: the line under each one sent. */
        BOOK_WAITING("Waiting for the owner's approval", "Waiting for your approval"),

        /** Settings › Notifications › requests. */
        REQUEST_NOTIFICATIONS(
            "New requests to review, and the owner's decisions on yours. Checked about once an hour while the app is closed.",
            "New requests to review. Checked about once an hour while the app is closed.",
        ),

        /** Add to category for a title not in the library: adding it requests it. */
        CATEGORY_REQUESTS(
            "Not in the library yet: this asks the owner for it, and it goes into these categories once it's here.",
            "Not in the library yet: this requests it, and it goes into these categories once it's here.",
        ),

        /** Listen with no audiobooks yet. */
        NO_AUDIOBOOKS("Audiobooks your server's owner adds show up here, and on the book's page.", "Audiobooks you add show up here, and on the book's page."),
    }

    /** [line] for the owner ([isOwner]) or for a reader, "%s" filled with [arg]. */
    fun text(line: Line, isOwner: Boolean, arg: String? = null): String {
        val text = if (isOwner) line.owner else line.reader
        return if (arg != null) text.replace("%s", arg) else text
    }

    /**
     * Shared ePubs: the headline once the server answered. The server's own
     * message ("2 books sent to the owner.") for a reader; the owner reads
     * [Line.BOOKS_SENT] instead whenever something was sent (each refused
     * file still has its own row under it).
     */
    fun booksSent(serverMessage: String?, sent: Int, isOwner: Boolean): String = when {
        isOwner && sent > 0 -> Line.BOOKS_SENT.owner
        serverMessage != null -> serverMessage
        sent == 0 -> "No books were sent."
        else -> Line.BOOKS_SENT.reader
    }

    /** An audiobook upload's status line: "Waiting for your approval" for the owner's own. */
    fun uploadStatus(status: AudiobookUploads.Status, isOwner: Boolean): String =
        if (status == AudiobookUploads.Status.PENDING) text(Line.UPLOAD_PENDING, isOwner) else status.label
}
