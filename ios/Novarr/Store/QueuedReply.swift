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

    /// The reply for a send that throws a `QueuedReply` when Novarr didn't accept it.
    static func of(isolation: isolated (any Actor)? = #isolation, _ send: () async throws -> Void) async throws -> QueuedReply {
        do {
            try await send()
            return QueuedReply(status: 200, contentType: "application/json")
        } catch let refusal as QueuedReply {
            return refusal
        }
    }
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
        /// Keep it, and stop the flush: the server (or the way to it) is in
        /// trouble, so the other writes would fare no better.
        case retryLater
        /// Refused by something other than Novarr: keep it, remembering when
        /// that first happened and how often. It may be about this one write
        /// (a proxy's rule), so the flush carries on with the others.
        case hold(foreignSince: Date, foreignCount: Int)
        /// It will never be accepted: remove it.
        case drop
    }

    /// How long, at least, a write refused by something other than Novarr is
    /// kept, so one that is always blocked doesn't stay for ever.
    static let foreignRefusalLimit: TimeInterval = 24 * 60 * 60
    /// And on how many separate flushes it must have been refused: on a
    /// device that was offline for days, time alone proves nothing.
    static let foreignRefusalMinimum = 3

    /// `foreignSince` and `foreignCount`: what the write remembers of earlier
    /// refusals by something other than Novarr. A queue saved before the
    /// count existed holds only the time, which stands for one refusal.
    static func decide(status: Int, contentType: String?, foreignSince: Date?, foreignCount: Int? = nil,
                       now: Date) -> Decision {
        switch status {
        case 204:
            return .delivered // no body, so no type to go by
        case 200..<300:
            return isJSON(contentType) ? .delivered : .retryLater
        case 401, 408, 429, 500...:
            return .retryLater
        default:
            if isJSON(contentType) { return .drop }
            // A first refusal "in the future" means the clock was set back
            // since: the time runs from now instead of waiting for it to come round.
            let since = min(foreignSince ?? now, now)
            let count = foreignSince == nil ? 1 : max(foreignCount ?? 1, 1) + 1
            let isFinal = count >= foreignRefusalMinimum && now.timeIntervalSince(since) >= foreignRefusalLimit
            return isFinal ? .drop : .hold(foreignSince: since, foreignCount: count)
        }
    }

    /// `application/json` or a `+json` type (`application/problem+json`), whatever its parameters.
    static func isJSON(_ contentType: String?) -> Bool {
        guard let type = contentType?.split(separator: ";", omittingEmptySubsequences: false).first?
            .trimmingCharacters(in: .whitespaces).lowercased() else { return false }
        return type == "application/json" || type.hasSuffix("+json")
    }
}
