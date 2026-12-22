import Foundation

/// What came back for a queued write: enough to tell Novarr's own answer
/// from one a captive portal, proxy or tunnel gave in its place. An `Error`
/// so a send whose success carries a decoded answer can throw it otherwise
/// (`APIClient.saveAudiobookProgress`).
struct QueuedReply: Error, Equatable {
    var status: Int
    /// The `Content-Type` header as sent; nil when there was none.
    var contentType: String?
    /// The server's own sentence, for the log.
    var message: String? = nil
}

/// What to do with a queued write after an answer, as a pure function so it
/// can be tested without a server.
///
/// Used by the write queue and the listening positions (`ListeningStore`).
/// Every endpoint they write to answers JSON, for success and for
/// errors. A page in any other format didn't come from Novarr, so it proves
/// neither that the write arrived nor that it can never succeed.
enum QueuedReplyRule {
    enum Decision: Sendable, Equatable {
        /// Novarr has it: remove it from the queue.
        case delivered
        /// Keep it, and stop the flush so the order is preserved.
        /// `foreignSince` is what to remember on the write: when it was first
        /// refused by something other than Novarr (nil if it never was).
        case retryLater(foreignSince: Date?)
        /// It will never be accepted: remove it.
        case drop
    }

    /// How long a write refused by something other than Novarr is kept, so
    /// one that is always blocked can't hold up the rest of the queue for ever.
    static let foreignRefusalLimit: TimeInterval = 24 * 60 * 60

    static func decide(status: Int, contentType: String?, foreignSince: Date?, now: Date) -> Decision {
        switch status {
        case 204:
            return .delivered // no body, so no type to go by
        case 200..<300:
            return isJSON(contentType) ? .delivered : .retryLater(foreignSince: foreignSince)
        case 401, 408, 429, 500...:
            return .retryLater(foreignSince: foreignSince)
        default:
            if isJSON(contentType) { return .drop }
            // A first refusal "in the future" means the clock was set back
            // since: count from now instead of waiting for it to come round.
            let since = min(foreignSince ?? now, now)
            return now.timeIntervalSince(since) >= foreignRefusalLimit ? .drop : .retryLater(foreignSince: since)
        }
    }

    /// `application/json` or a `+json` type (`application/problem+json`), whatever its parameters.
    static func isJSON(_ contentType: String?) -> Bool {
        guard let type = contentType?.split(separator: ";", omittingEmptySubsequences: false).first?
            .trimmingCharacters(in: .whitespaces).lowercased() else { return false }
        return type == "application/json" || type.hasSuffix("+json")
    }
}
