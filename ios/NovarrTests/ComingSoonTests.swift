import Foundation
import Testing
@testable import Novarr

/// "Coming soon": pending requests for titles that aren't out yet, grouped on
/// My requests and the review, and the confirmation after requesting one.
@Suite("Coming soon")
struct ComingSoonTests {
    private let gb = Locale(identifier: "en_GB")

    private func soon(_ id: Int, _ date: String? = nil, status: String = "pending") -> ReaderRequest {
        ReaderRequest(id: id, title: "Soon \(id)", status: status, releaseDate: date, unreleased: true)
    }

    private func out(_ id: Int, status: String = "pending") -> ReaderRequest {
        ReaderRequest(id: id, title: "Out \(id)", status: status)
    }

    // Decoding

    @Test func theOwnersDateFlagIsIgnored() throws {
        let request = try Fixture.decode(ReaderRequest.self, json: """
        {"id":7,"status":"pending","medium":"manga","release_date":"2027-03-12","unreleased":true,"release_date_by_owner":true}
        """)
        #expect(request.unreleased)
        #expect(request.releaseDate == "2027-03-12")
        let created = try Fixture.decode(CreatedRequest.self, json: """
        {"joined":false,"request":{"id":8,"status":"pending","release_date":"2027-03-12","unreleased":true,"release_date_by_owner":false}}
        """)
        #expect(created.request?.id == 8)
        #expect(created.request.map(Requests.isComingSoon) == true)
    }

    // Grouping

    @Test func comingSoonIsTakenOutOfTheList() {
        let list = [out(1), soon(2, "2027-03-12"), out(3, status: "available"), soon(4, "2027-01-05")]
        let split = Requests.splitComingSoon(list)
        #expect(split.hasComingSoon)
        #expect(split.comingSoon.map(\.id) == [4, 2])
        // The rest keeps the list's own order.
        #expect(split.rest.map(\.id) == [1, 3])
    }

    @Test func soonestFirstAMissingOrUnreadableDateLastTheListsOrderBetweenEquals() {
        let list = [soon(1), soon(2, "2027-06-01"), soon(3, "March"), soon(4, "2027-02-01"), soon(5, "2027-06-01"),
                    soon(6, "2027-02-30")]
        #expect(Requests.splitComingSoon(list).comingSoon.map(\.id) == [4, 2, 5, 1, 3, 6])
    }

    @Test func nothingUnreleasedLeavesTheListAsItIs() {
        let list = [out(3), out(1), out(2, status: "declined")]
        let split = Requests.splitComingSoon(list)
        #expect(!split.hasComingSoon)
        #expect(split.comingSoon.isEmpty)
        #expect(split.rest == list)
        #expect(!Requests.splitComingSoon([]).hasComingSoon)
    }

    @Test func onlyPendingRequestsAreComingSoon() {
        // Unreleased but no longer pending (approved, declined, ...): stays in the list.
        let approved = soon(1, "2027-03-12", status: "approved")
        let declined = soon(2, "2027-03-12", status: "declined")
        #expect(!Requests.isComingSoon(approved))
        #expect(Requests.splitComingSoon([approved, declined, soon(3)]).rest.map(\.id) == [1, 2])
        #expect(Requests.splitComingSoon([approved, declined, soon(3)]).comingSoon.map(\.id) == [3])
        // Its "Not out yet" line follows the same rule.
        #expect(Requests.unreleasedLine(approved, locale: gb) == nil)
    }

    @Test func thePendingCountLeavesOutComingSoon() {
        // Coming soon requests are outside the limit: only the pending one that is out counts.
        #expect(Requests.pendingLabel([soon(1, "2027-03-12"), out(2)], limit: 5) == "1 of 5 pending")
        // Nothing but Coming soon: no label, as with nothing pending.
        #expect(Requests.pendingLabel([soon(1, "2027-03-12")], limit: 5) == nil)
    }

    @Test func theHeaders() {
        #expect(Requests.comingSoonHeader == "Coming soon")
        #expect(Requests.comingSoonHeader(count: 2) == "Coming soon (2)")
    }

    // After requesting

    @Test func theNoteWithAndWithoutADate() {
        #expect(Requests.comingSoonNote(soon(1, "2027-03-12"), locale: gb)
                == "It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.")
        #expect(Requests.comingSoonNote(soon(1), locale: gb)
                == "It isn't out yet, so it's under Coming soon and will be looked for once it's out.")
        #expect(Requests.comingSoonNote(soon(1, "2027-03-12"), subject: "the audiobook", locale: gb)
                == "The audiobook isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.")
        // Out already, not pending, or no request: nothing.
        #expect(Requests.comingSoonNote(out(1), locale: gb) == nil)
        #expect(Requests.comingSoonNote(soon(1, "2027-03-12", status: "approved"), locale: gb) == nil)
        #expect(Requests.comingSoonNote(nil, locale: gb) == nil)
    }

    @Test func aSingleRequestSaysItIsComingSoon() {
        let created = CreatedRequest(request: soon(1, "2027-03-12"), joined: false)
        #expect(Requests.createdNotice(created, locale: gb)
                == "Requested. It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.")
        #expect(Requests.createdNotice(CreatedRequest(request: soon(1), joined: false), locale: gb)
                == "Requested. It isn't out yet, so it's under Coming soon and will be looked for once it's out.")
        #expect(Requests.createdNotice(CreatedRequest(request: soon(1, "2027-03-12"), joined: true), locale: gb)
                == Requests.joinedNotice + " It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.")
        // Out already, or no request in the answer: as before.
        #expect(Requests.createdNotice(CreatedRequest(request: out(1), joined: false), locale: gb) == Requests.requestedNotice)
        #expect(Requests.createdNotice(CreatedRequest(request: nil, joined: true), locale: gb) == Requests.joinedNotice)
    }

    @Test func theBookAndItsAudiobook() {
        typealias O = Requests.FormatOutcome
        let book = O(format: .book, result: .created(joined: false), request: soon(1, "2027-03-12"))
        let audio = O(format: .audiobook, result: .created(joined: false), request: soon(2, "2027-03-12"))
        // Both not out yet, the same day: one sentence for both, no wait for the owner.
        #expect(Requests.outcomeMessage([book, audio], locale: gb)
                == "Requested the book and the audiobook. They aren't out yet (out 12 Mar 2027), so they're under Coming soon and will be looked for from that day.")
        let undated = [O(format: .book, result: .created(joined: false), request: soon(1)),
                       O(format: .audiobook, result: .created(joined: false), request: soon(2))]
        #expect(Requests.outcomeMessage(undated, locale: gb)
                == "Requested the book and the audiobook. They aren't out yet, so they're under Coming soon and will be looked for once they're out.")
        // Different days: a sentence each.
        let later = O(format: .audiobook, result: .created(joined: false), request: soon(2, "2027-04-01"))
        #expect(Requests.outcomeMessage([book, later], locale: gb)
                == "Requested the book and the audiobook. The book isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day. The audiobook isn't out yet (out 1 Apr 2027), so it's under Coming soon and will be looked for from that day.")
        // Only one of them: the wait for the owner stays, then which one isn't out.
        let bookOut = O(format: .book, result: .created(joined: false), request: out(1))
        #expect(Requests.outcomeMessage([bookOut, audio], locale: gb)
                == "Requested the book and the audiobook. You'll hear when the owner decides. The audiobook isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.")
        // The audiobook alone, and the book refused.
        #expect(Requests.outcomeMessage([audio], locale: gb)
                == "Requested the audiobook. It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day.")
        let refused = O(format: .book, result: .refused(message: "You have 5 pending requests."))
        #expect(Requests.outcomeMessage([refused, audio], locale: gb)
                == "Requested the audiobook. It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day. Couldn't request the book: You have 5 pending requests.")
    }

    @Test func withCategories() {
        #expect(Requests.categoriesNotice(CreatedRequest(request: soon(1, "2027-03-12"), joined: false), locale: gb)
                == "Requested. It isn't out yet (out 12 Mar 2027), so it's under Coming soon and will be looked for from that day. Once it's in the library it goes into your categories.")
        #expect(Requests.categoriesNotice(CreatedRequest(request: out(1), joined: false), locale: gb)
                == "Requested. Once it's in the library it goes into your categories.")
        #expect(Requests.categoriesNotice(CreatedRequest(request: out(1), joined: true), locale: gb)
                == "Me too: you'll be told when it's ready, and it goes into your categories.")
    }
}
