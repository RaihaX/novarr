import Foundation

/// Texts that name the owner, for the two kinds of user (unit tested). A
/// reader is told what the owner will do; the owner (the admin, or anyone
/// on a server with sign-in off) is told what happens for them, or nothing.
/// Requests and uploads from the owner wait for approval like anyone's (the
/// server makes them pending), so the owner's wording says they approve them.
enum OwnerWording {
    enum Line: CaseIterable, Sendable {
        /// Settings → Requests, under the row.
        case requestsIntro
        /// Settings → Notifications, the requests note.
        case requestsNotificationsNote
        /// After a request was made.
        case requested
        /// The sentence after "Requested the ebook…" (several formats).
        case decisionComing
        /// My requests, empty.
        case noRequestsYet
        /// A search where a source couldn't be reached.
        case searchUnreachable
        /// A search that found nothing.
        case nothingFound
        /// A request with no source behind it (typed by hand).
        case byHand
        /// A wanted book's line in a request.
        case wanted
        /// The optional note on a request or an upload.
        case noteLabel
        /// Requesting a series from a category's Browse sheet.
        case browseRequest
        /// The book upload screen's explanation.
        case bookUploadIntro
        /// After books were sent, when the server sent no message.
        case booksSent
        /// A sent book's line.
        case bookWaiting
        /// The audiobook upload screen's explanation.
        case audiobookUploadIntro
        /// An uploaded audiobook waiting for approval.
        case audiobookWaiting
    }

    /// The owner: signed in as the admin, or no account at all (a server with sign-in off).
    static func isOwner(role: UserRole?) -> Bool { role == nil || role == .admin }

    /// The line for this user; nil when the owner needs no such line.
    static func text(_ line: Line, isOwner: Bool) -> String? {
        switch line {
        case .requestsIntro:
            isOwner
                ? "Ask for a book, web novel or manga, or send ePubs you have; each waits for you to approve it before it joins the library. You can also share an ePub from Files or Books to Novarr."
                : "Ask for a book, web novel or manga, or send ePubs you have; the owner adds them to the library. You can also share an ePub from Files or Books to Novarr."
        case .requestsNotificationsNote:
            isOwner
                ? "New requests to review. Checked from time to time while the app is closed (iOS decides when, about once an hour at most)."
                : "New requests to review, and the owner's decisions on yours. Checked from time to time while the app is closed (iOS decides when, about once an hour at most)."
        case .requested:
            isOwner ? "Requested. It waits for you to approve it." : "Requested. You'll hear when the owner decides."
        case .decisionComing:
            isOwner ? "It waits for you to approve it." : "You'll hear when the owner decides."
        case .noRequestsYet:
            isOwner
                ? "Search for a book, web novel or manga and request it."
                : "Search for a book, web novel or manga and request it. You'll hear when the owner decides."
        case .searchUnreachable:
            isOwner ? "Try again in a moment." : "Try again in a moment, or ask the owner to find it."
        case .nothingFound:
            isOwner
                ? "No source has it under that title."
                : "No source has it under that title. You can still ask the owner to find it."
        case .byHand:
            isOwner ? "No source to fetch it from: you'll need to find it yourself." : "The owner will look for it by hand."
        case .wanted:
            isOwner ? "Waiting for you to find it" : "Waiting for the owner to find it"
        case .noteLabel:
            isOwner ? "Note (optional)" : "Note for the owner (optional)"
        case .browseRequest:
            isOwner
                ? "Not in the library yet: this requests it, and it goes into these categories once it's here."
                : "Not in the library yet: this asks the owner for it, and it goes into these categories once it's here."
        case .bookUploadIntro:
            isOwner
                ? "Pick ePub files (.epub). Each waits for you to match and approve it before it joins the library."
                : "Pick ePub files (.epub) to send to the owner, who adds them to the library."
        case .booksSent:
            isOwner ? "Sent. Each waits for your approval." : "Sent to the owner."
        case .bookWaiting:
            isOwner ? "Waiting for your approval" : "Waiting for the owner's approval"
        case .audiobookUploadIntro:
            isOwner
                ? "One .m4b or .mp4, or every part of one book (.mp3, .m4a, .aac, .ogg, .opus, .flac). It uploads while Novarr is open (and carries on where it stopped next time); you approve it on the website before it joins the library."
                : "One .m4b or .mp4, or every part of one book (.mp3, .m4a, .aac, .ogg, .opus, .flac). It uploads while Novarr is open (and carries on where it stopped next time); the owner approves it before it joins the library."
        case .audiobookWaiting:
            isOwner ? "Waiting for your approval" : "Waiting for the owner"
        }
    }

    /// The confirmation's message before cancelling a request.
    static func cancelMessage(title: String, isOwner: Bool) -> String {
        isOwner ? "The request for \(title) will be removed." : "\(title) will no longer be waiting for the owner."
    }
}

extension AppModel {
    /// The signed-in user is the owner (or sign-in is off): see `OwnerWording`.
    var isOwner: Bool { OwnerWording.isOwner(role: account?.user.role) }
}
