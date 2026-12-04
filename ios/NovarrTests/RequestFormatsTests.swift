import Foundation
import Testing
@testable import Novarr

/// Asking for a book's audiobook from Requests: decoding the new fields (and
/// their absence), the Book / Audiobook choice, the outcome line, the card's
/// secondary action, My requests. Port of android RequestsTest.kt's audiobook part.
@Suite("Requests: audiobook requests")
struct RequestFormatsTests {
    // MARK: Decoding

    @Test func searchResultsCarryTheAudiobookAndTheFlag() throws {
        let json = #"{"search":{"id":"s1","status":"done","query":"dune","medium":"book","results":[{"key":"b1","title":"Dune","medium":"book","in_library":true,"novel_id":4,"audiobook":{"in_library":false,"audiobook_id":null,"requested":{"status":"pending","by_me":true}}},{"key":"b2","title":"Dune Messiah","medium":"book","audiobook":{"in_library":true,"audiobook_id":"12"}},{"key":"b3","title":"Children of Dune","medium":"book","audiobook":"nonsense"}]},"audiobook_requests":true}"#
        let search = try Fixture.decode(SearchEnvelope.self, json: json).search
        #expect(search.audiobookRequests)
        #expect(search.results.count == 3)
        #expect(search.results[0].audiobook == ResultAudiobook(inLibrary: false, audiobookId: nil,
                                                              requested: ResultRequested(status: "pending", byMe: true)))
        #expect(search.results[1].audiobook?.inLibrary == true)
        #expect(search.results[1].audiobook?.audiobookId == 12)
        // A broken audiobook object never drops the result.
        #expect(search.results[2].audiobook == nil)
        #expect(search.results[2].key == "b3")
    }

    @Test func theFlagIsReadInsideTheSearchTooAndDefaultsToFalse() throws {
        let inside = try Fixture.decode(SearchEnvelope.self, json: #"{"search":{"id":"s1","status":"done","audiobook_requests":true}}"#).search
        #expect(inside.audiobookRequests)
        let off = try Fixture.decode(SearchEnvelope.self, json: #"{"search":{"id":"s1","status":"done","audiobook_requests":true},"audiobook_requests":false}"#).search
        #expect(!off.audiobookRequests)
        let old = try Fixture.decode(SearchEnvelope.self, json: #"{"search":{"id":"s1","status":"done","results":[{"key":"m1","medium":"manga"}]}}"#).search
        #expect(!old.audiobookRequests)
        #expect(old.results[0].audiobook == nil)
    }

    @Test func browseAndListsCarryTheFlag() throws {
        let page = try Fixture.decode(BrowsePage.self, json: #"{"medium":"book","lists":[],"results":[{"key":"k","medium":"book","audiobook":{"in_library":false}}],"audiobook_requests":true}"#)
        #expect(page.audiobookRequests)
        #expect(page.results[0].audiobook == ResultAudiobook())
        #expect(!(try Fixture.decode(BrowsePage.self, json: #"{"medium":"book","results":[]}"#).audiobookRequests))
        let list = try Fixture.decode(RequestsPage.self, json: #"{"requests":[{"id":3,"medium":"audiobook","status":"available","novel_id":4,"audiobook_id":9}],"audiobook_requests":"1"}"#)
        #expect(list.audiobookRequests)
        #expect(list.requests[0].isAudiobook)
        #expect(list.requests[0].audiobookId == 9)
        let old = try Fixture.decode(RequestsPage.self, json: #"{"requests":[{"id":3,"medium":"book","status":"pending"}]}"#)
        #expect(!old.audiobookRequests)
        #expect(old.requests[0].audiobookId == nil)
        #expect(!old.requests[0].isAudiobook)
    }

    // MARK: The client

    @Test func formatGoesOnTheBodyOnlyForTheAudiobook() async throws {
        let audiobook = try await StubURLProtocol.client(token: "t") { _, body in
            let json = try JSONSerialization.jsonObject(with: body ?? Data()) as? [String: Any]
            #expect(json?["format"] as? String == "audiobook")
            #expect(json?["note"] as? String == "please")
            return (200, Data(#"{"request":{"id":5,"medium":"audiobook"},"joined":true}"#.utf8))
        }.createRequest(searchId: "s1", key: "b1", note: "please", format: "audiobook")
        #expect(audiobook.joined)
        #expect(audiobook.request?.isAudiobook == true)
        _ = try await StubURLProtocol.client(token: "t") { _, body in
            let json = try JSONSerialization.jsonObject(with: body ?? Data()) as? [String: Any]
            #expect(json?["format"] == nil)
            return (201, Data(#"{"request":{"id":6},"joined":false}"#.utf8))
        }.createRequest(searchId: "s1", key: "b1", note: nil)
        _ = try await StubURLProtocol.client(token: "t") { _, body in
            let json = try JSONSerialization.jsonObject(with: body ?? Data()) as? [String: Any]
            #expect(json?["format"] as? String == "audiobook")
            #expect(json?["medium"] as? String == "book")
            return (201, Data(#"{"request":{"id":7}}"#.utf8))
        }.createRequestFromBrowse(medium: "book", list: "l", page: 1, key: "b1", note: nil, format: "audiobook")
        let free = try await StubURLProtocol.client(token: "t") { _, body in
            let json = try JSONSerialization.jsonObject(with: body ?? Data()) as? [String: Any]
            #expect(json?["medium"] as? String == "audiobook")
            return (201, Data(#"{"request":{"id":8,"medium":"audiobook"}}"#.utf8))
        }.createFreeTextRequest(title: "Dune", medium: "audiobook", link: nil, note: nil)
        #expect(free.request?.id == 8)
        #expect(!free.joined)
    }

    // MARK: The choice

    private func book(_ key: String = "b1", inLibrary: Bool = false, novelId: Int? = nil,
                      requested: ResultRequested? = nil, audiobook: ResultAudiobook? = nil) -> SearchResult {
        SearchResult(key: key, title: "Dune", medium: "book", inLibrary: inLibrary, novelId: novelId,
                     requested: requested, audiobook: audiobook)
    }

    @Test func offeredOnlyForBooksWithTheFlag() {
        #expect(Requests.offersAudiobook(book(), audiobookRequests: true))
        #expect(!Requests.offersAudiobook(book(), audiobookRequests: false))
        #expect(!Requests.offersAudiobook(SearchResult(key: "m", medium: "manga"), audiobookRequests: true))
        #expect(!Requests.offersAudiobook(SearchResult(key: "n", medium: "novel"), audiobookRequests: true))
        #expect(Requests.offersAudiobook(freeText: .book, audiobookRequests: true))
        #expect(!Requests.offersAudiobook(freeText: .manga, audiobookRequests: true))
        #expect(!Requests.offersAudiobook(freeText: .book, audiobookRequests: false))
    }

    @Test func choicesSayWhyTheyAreDisabled() {
        let free = Requests.formatChoices(book())
        #expect(free == [.init(format: .book, enabled: true), .init(format: .audiobook, enabled: true)])
        // An absent audiobook object is free.
        #expect(Requests.formatChoices(book(audiobook: nil))[1].enabled)
        let owned = Requests.formatChoices(book(inLibrary: true, audiobook: ResultAudiobook(inLibrary: true, audiobookId: 3)))
        #expect(owned[0] == .init(format: .book, enabled: false, reason: "In the library"))
        #expect(owned[1] == .init(format: .audiobook, enabled: false, reason: "In the library"))
        let mine = Requests.formatChoices(book(requested: .init(status: "pending", byMe: true),
                                               audiobook: .init(requested: .init(status: "approved", byMe: true))))
        #expect(mine.map(\.reason) == ["You asked for this", "You asked for this"])
        let declined = Requests.formatChoices(book(audiobook: .init(requested: .init(status: "declined", byMe: false))))
        #expect(declined[1] == .init(format: .audiobook, enabled: false, reason: "Requested"))
        // Someone else's open request: asking joins it, unless the server can't join.
        let others = book(audiobook: .init(requested: .init(status: "pending", byMe: false)))
        #expect(Requests.formatChoices(others)[1] == .init(format: .audiobook, enabled: true, joins: true))
        #expect(Requests.formatChoices(others, canJoin: false)[1] == .init(format: .audiobook, enabled: false, reason: "Requested"))
    }

    @Test func bookOnlyByDefaultAndOneAlwaysStays() {
        let free = Requests.formatChoices(book())
        #expect(Requests.defaultFormats(free) == [.book])
        let bookTaken = Requests.formatChoices(book(inLibrary: true))
        #expect(Requests.defaultFormats(bookTaken) == [.audiobook])
        let none = Requests.formatChoices(book(inLibrary: true, audiobook: .init(inLibrary: true)))
        #expect(Requests.defaultFormats(none).isEmpty)

        var selection: Set<Requests.Format> = [.book]
        selection = Requests.toggle(selection, .book, choices: free)
        #expect(selection == [.book])
        selection = Requests.toggle(selection, .audiobook, choices: free)
        #expect(selection == [.book, .audiobook])
        selection = Requests.toggle(selection, .book, choices: free)
        #expect(selection == [.audiobook])
        selection = Requests.toggle(selection, .audiobook, choices: free)
        #expect(selection == [.audiobook])
        let audiobookOwned = Requests.formatChoices(book(audiobook: .init(inLibrary: true)))
        #expect(Requests.toggle([.book], .audiobook, choices: audiobookOwned) == [.book])
    }

    @Test func confirmLabelsAndOrder() {
        #expect(Requests.confirmLabel([.book]) == "Request book")
        #expect(Requests.confirmLabel([.audiobook]) == "Request audiobook")
        #expect(Requests.confirmLabel([.audiobook, .book]) == "Request both")
        #expect(Requests.ordered([.audiobook, .book]) == [.book, .audiobook])
        #expect(Requests.Format.book.wire == nil)
        #expect(Requests.Format.audiobook.wire == "audiobook")
        #expect(Requests.Format.book.freeTextMedium == "book")
        #expect(Requests.Format.audiobook.freeTextMedium == "audiobook")
    }

    // MARK: The outcome

    @Test func oneLineForEveryPost() {
        typealias O = Requests.FormatOutcome
        let requestedBook = O(format: .book, result: .created(joined: false))
        let requestedAudio = O(format: .audiobook, result: .created(joined: false))
        let joinedAudio = O(format: .audiobook, result: .created(joined: true))
        let joinedBook = O(format: .book, result: .created(joined: true))
        // The book alone reads as before.
        #expect(Requests.outcomeMessage([requestedBook]) == Requests.requestedNotice)
        #expect(Requests.outcomeMessage([joinedBook]) == Requests.joinedNotice)
        #expect(Requests.outcomeMessage([requestedAudio]) == "Requested the audiobook. You'll hear when the owner decides.")
        #expect(Requests.outcomeMessage([joinedAudio]) == "Joined the request for the audiobook. You'll be told when it's ready.")
        #expect(Requests.outcomeMessage([requestedBook, requestedAudio])
                == "Requested the book and the audiobook. You'll hear when the owner decides.")
        #expect(Requests.outcomeMessage([requestedBook, joinedAudio])
                == "Requested the book and joined the request for the audiobook. You'll hear when the owner decides.")
        #expect(Requests.outcomeMessage([joinedBook, joinedAudio])
                == "Joined the requests for the book and the audiobook. You'll be told when it's ready.")
        let refused = O(format: .audiobook, result: .refused(message: "Audiobooks are off on this server"))
        #expect(Requests.outcomeMessage([requestedBook, refused])
                == "Requested the book. You'll hear when the owner decides. Couldn't request the audiobook: Audiobooks are off on this server.")
        // A single refusal is the server's message as it is.
        #expect(Requests.outcomeMessage([refused]) == "Audiobooks are off on this server")
        let bookRefused = O(format: .book, result: .refused(message: "You have 5 pending requests."))
        #expect(Requests.outcomeMessage([bookRefused, refused])
                == "Couldn't request the book: You have 5 pending requests. Couldn't request the audiobook: Audiobooks are off on this server.")
        #expect(Requests.outcomeMessage([bookRefused, joinedAudio])
                == "Joined the request for the audiobook. You'll be told when it's ready. Couldn't request the book: You have 5 pending requests.")
        #expect(Requests.outcomeMessage([]) == "")
    }

    // MARK: Taken books

    @Test func takenBooksStillOfferTheAudiobook() {
        func action(_ result: SearchResult, on: Bool = true, canJoin: Bool = true) -> Requests.AudiobookAction {
            Requests.audiobookAction(result, audiobookRequests: on, canJoin: canJoin)
        }
        // A free book: the sheet offers the audiobook, not the card.
        #expect(action(book()) == .none)
        // Flag off: nothing, whatever the audiobook.
        #expect(action(book(inLibrary: true, novelId: 4), on: false) == .none)
        #expect(action(book(inLibrary: true, novelId: 4, audiobook: .init(inLibrary: true, audiobookId: 9)), on: false) == .none)
        // No audiobook object: free.
        #expect(action(book(inLibrary: true, novelId: 4)) == .ask)
        #expect(action(book(requested: .init(status: "pending", byMe: true))) == .ask)
        #expect(action(book(requested: .init(status: "pending", byMe: false))) == .ask)
        #expect(action(book(novelId: 4, audiobook: .init(inLibrary: true, audiobookId: 9))) == .listen(audiobookId: 9))
        #expect(action(book(novelId: 4, audiobook: .init(inLibrary: true))) == .none)
        #expect(action(book(novelId: 4, audiobook: .init(requested: .init(status: "pending", byMe: true)))) == .requested(byMe: true))
        #expect(action(book(novelId: 4, audiobook: .init(requested: .init(status: "pending", byMe: false)))) == .ask)
        #expect(action(book(novelId: 4, audiobook: .init(requested: .init(status: "pending", byMe: false))), canJoin: false)
                == .requested(byMe: false))
        #expect(action(SearchResult(key: "m", medium: "manga", inLibrary: true, novelId: 3)) == .none)
        #expect(Requests.audiobookActionLabel(.ask) == "Ask for the audiobook")
        #expect(Requests.audiobookActionLabel(.listen(audiobookId: 1)) == "Listen")
    }

    @Test func refusalsAndSuccessMarkOnlyTheAudiobook() {
        let results = [book("b1", inLibrary: true, novelId: 4), book("b2")]
        let asked = Requests.markAudiobookTaken(results, key: "b1", byMe: true)
        #expect(asked[0].audiobook?.requested == ResultRequested(status: "pending", byMe: true))
        #expect(asked[0].requested == nil)
        #expect(asked[1].audiobook == nil)
        let owned = Requests.markAudiobookInLibrary(results, key: "b1", audiobookId: 9)
        #expect(owned[0].audiobook == ResultAudiobook(inLibrary: true, audiobookId: 9))
        #expect(owned[0].novelId == 4)
    }

    @Test func aRefusedAudiobookIsNotOfferedAgain() {
        let results = [book("b1", inLibrary: true, novelId: 4, audiobook: .init(requested: .init(status: "pending", byMe: false)))]
        // 409 already_requested without by_me: someone else's, not joinable.
        let refused = Requests.markAudiobookTaken(results, key: "b1", byMe: false, joinable: false)
        #expect(refused[0].audiobook?.requested == ResultRequested(status: Requests.notJoinableStatus, byMe: false))
        #expect(Requests.audiobookAction(refused[0], audiobookRequests: true) == .requested(byMe: false))
        #expect(Requests.formatChoices(refused[0])[1] == .init(format: .audiobook, enabled: false, reason: "Requested"))
        // With by_me true.
        let mine = Requests.markAudiobookTaken(results, key: "b1", byMe: true, joinable: false)
        #expect(Requests.audiobookAction(mine[0], audiobookRequests: true) == .requested(byMe: true))
    }

    // MARK: Review

    @Test func audiobookRequestsAreNotApprovedFromTheApp() {
        #expect(!Requests.approvableInApp(ReaderRequest(id: 1, medium: "audiobook", status: "pending")))
        #expect(!Requests.approvableInApp(ReaderRequest(id: 1, medium: "audiobook", status: "pending", audiobookId: 3)))
        // A book is approved by attaching an ePub, which only the website does.
        #expect(!Requests.approvableInApp(ReaderRequest(id: 2, medium: "book", status: "pending")))
        #expect(Requests.approvableInApp(ReaderRequest(id: 3, medium: "manga", status: "pending")))
        #expect(Requests.audiobookArrivesNote == "Added when its audiobook arrives: find it from Manage audiobooks on the web.")
    }

    @Test func bookRequestsOpenOnTheWebsiteInsteadOfAURLBox() throws {
        let upload = ReaderRequest(id: 4, medium: "book", status: "pending", reviewUrl: "https://novarr.example/books/review/4")
        let wanted = ReaderRequest(id: 5, medium: "Book", status: "pending", wanted: true,
                                   reviewUrl: "http://192.168.1.34/books/review/5")
        let novel = ReaderRequest(id: 6, medium: "novel", status: "pending")
        let audiobook = ReaderRequest(id: 7, medium: "audiobook", status: "pending",
                                      reviewUrl: "https://novarr.example/audiobooks/manage?request=7")
        #expect(Requests.reviewWay(upload) == .uploadOnWebsite)
        #expect(Requests.reviewWay(wanted) == .wantedBookOnWebsite)
        #expect(Requests.reviewWay(novel) == .inApp)
        #expect(Requests.reviewWay(audiobook) == .audiobook)
        // A book: no URL box or Approve, the button with the server's page.
        #expect(!Requests.approvableInApp(upload))
        #expect(Requests.websiteReviewURL(upload)?.absoluteString == "https://novarr.example/books/review/4")
        #expect(Requests.websiteReviewURL(wanted)?.absoluteString == "http://192.168.1.34/books/review/5")
        #expect(Requests.reviewNote(upload) == "Uploaded files are checked on the website.")
        #expect(Requests.reviewNote(wanted) == "Requested books are added from an ePub on the website.")
        #expect(Requests.openOnWebsite == "Open on the website")
        // Other kinds are unchanged: a novel keeps its source approve, an audiobook its note alone.
        #expect(Requests.approvableInApp(novel))
        #expect(Requests.reviewNote(novel) == nil)
        #expect(Requests.websiteReviewURL(novel) == nil)
        #expect(Requests.websiteReviewURL(audiobook) == nil)
        #expect(Requests.reviewNote(audiobook) == Requests.audiobookArrivesNote)
        // No page, or not a web address: no button (the note stays).
        #expect(Requests.websiteReviewURL(ReaderRequest(id: 8, medium: "book", status: "pending")) == nil)
        #expect(Requests.websiteReviewURL(ReaderRequest(id: 9, medium: "book", status: "pending",
                                                        reviewUrl: "ftp://novarr.example/x")) == nil)
        #expect(Requests.websiteReviewURL(ReaderRequest(id: 10, medium: "book", status: "pending",
                                                        reviewUrl: "/books/review/10")) == nil)
        // The server's review_url decodes.
        let decoded = try Fixture.decode(ReaderRequest.self,
                                         json: #"{"id": 4, "medium": "book", "review_url": "https://novarr.example/books/review/4"}"#)
        #expect(decoded.reviewUrl == "https://novarr.example/books/review/4")
        #expect(try Fixture.decode(ReaderRequest.self, json: #"{"id": 4, "review_url": null}"#).reviewUrl == nil)
    }

    // MARK: Notifications

    @Test func feedItemsCarryTheAudiobook() throws {
        let feed = try Fixture.decode(NotificationFeed.self, json: #"{"cursor":"c","items":[{"id":1,"kind":"request_available","novel_id":4,"audiobook_id":9},{"id":2,"kind":"request_available","novel_id":5,"audiobook_id":null},{"id":3,"kind":"request_available","novel_id":6},{"id":4,"kind":"request_available","audiobook_id":"11"}]}"#)
        #expect(feed.items.map(\.audiobookId) == [9, nil, nil, 11])
        #expect(feed.items[0].novelId == 4)
    }

    @Test func tappingAnAudiobookNotificationOpensTheAudiobook() {
        func item(_ kind: String, novelId: Int? = nil, audiobookId: Int? = nil) -> FeedItem {
            FeedItem(id: 1, kind: kind, novelId: novelId, audiobookId: audiobookId)
        }
        #expect(RequestFeed.target(item(RequestFeed.kindAvailable, novelId: 4, audiobookId: 9))
                == .init(section: .mine, audiobookId: 9))
        #expect(RequestFeed.target(item(RequestFeed.kindAvailable, audiobookId: 9)) == .init(section: .mine, audiobookId: 9))
        #expect(RequestFeed.target(item(RequestFeed.kindApproved, novelId: 4, audiobookId: 9))
                == .init(section: .mine, audiobookId: 9))
        // Without one: as before.
        #expect(RequestFeed.target(item(RequestFeed.kindAvailable, novelId: 4)) == .init(section: .mine, novelId: 4))
        #expect(RequestFeed.target(item(RequestFeed.kindApproved, novelId: 4)) == .init(section: .mine))
        #expect(RequestFeed.target(item(RequestFeed.kindDeclined, audiobookId: 9)) == .init(section: .mine))
        #expect(RequestFeed.target(item(RequestFeed.kindNew, audiobookId: 9)) == .init(section: .review))
    }

    // MARK: My requests

    @Test func audiobookRequestsAreLabelledAndOpenTheAudiobook() {
        #expect(Requests.mediumLabel("audiobook") == "Audiobook")
        #expect(Requests.mediumLabel(" Audiobook ") == "Audiobook")
        #expect(Requests.mediumLabel("book") == "Book")
        // Not a searchable medium.
        #expect(RequestMedium.fromOrNil("audiobook") == nil)
        #expect(!RequestMedium.allCases.map(\.wire).contains("audiobook"))

        func request(_ status: String, medium: String = "audiobook", novelId: Int? = nil, audiobookId: Int? = nil) -> ReaderRequest {
            ReaderRequest(id: 1, medium: medium, status: status, novelId: novelId, audiobookId: audiobookId)
        }
        #expect(Requests.openTarget(request("available", novelId: 4, audiobookId: 9)) == .audiobook(9))
        #expect(Requests.openTarget(request("available", novelId: 4)) == .novel(4))
        #expect(Requests.openTarget(request("available")) == nil)
        #expect(Requests.openTarget(request("approved", novelId: 4)) == nil)
        #expect(Requests.openTarget(request("approved", audiobookId: 9)) == .audiobook(9))
        #expect(Requests.openTarget(request("pending", novelId: 4, audiobookId: 9)) == nil)
        // Other media as before.
        #expect(Requests.openTarget(request("approved", medium: "book", novelId: 4)) == .novel(4))
        #expect(Requests.openTarget(request("available", medium: "manga", novelId: 5, audiobookId: 9)) == .novel(5))
        #expect(Requests.openLabel(.audiobook(9)) == "Listen")
        #expect(Requests.openLabel(.novel(4)) == "Open")
    }
}

/// What the owner is told instead of "the owner will…" (theme 12).
@Suite("Owner wording")
struct OwnerWordingTests {
    @Test func whoCountsAsTheOwner() {
        #expect(OwnerWording.isOwner(role: .admin))
        #expect(OwnerWording.isOwner(role: nil)) // sign-in off
        #expect(!OwnerWording.isOwner(role: .reader))
        #expect(!OwnerWording.isOwner(role: .other("guest")))
    }

    @Test func aReaderHearsAboutTheOwner() {
        #expect(OwnerWording.text(.requested, isOwner: false) == Requests.requestedNotice)
        #expect(OwnerWording.text(.wanted, isOwner: false) == Requests.wantedLine)
        #expect(OwnerWording.text(.nothingFound, isOwner: false)?.contains("You can still ask the owner") == true)
        #expect(OwnerWording.text(.noteLabel, isOwner: false) == "Note for the owner (optional)")
        #expect(OwnerWording.cancelMessage(title: "Dune", isOwner: false) == "Dune will no longer be waiting for the owner.")
    }

    @Test func theOwnerIsNeverToldAboutTheOwner() {
        for line in OwnerWording.Line.allCases {
            let text = OwnerWording.text(line, isOwner: true) ?? ""
            #expect(!text.localizedCaseInsensitiveContains("owner"), "\(line): \(text)")
            #expect(!text.contains("ask the"), "\(line): \(text)")
        }
        #expect(OwnerWording.text(.nothingFound, isOwner: true) == "No source has it under that title.")
        #expect(OwnerWording.text(.requested, isOwner: true) == "Requested. It waits for you to approve it.")
        #expect(OwnerWording.text(.noteLabel, isOwner: true) == "Note (optional)")
        #expect(!OwnerWording.cancelMessage(title: "Dune", isOwner: true).contains("owner"))
    }

    @Test func requestNoticesFollowTheUser() {
        let made = Requests.FormatOutcome(format: .book, result: .created(joined: false), request: nil)
        #expect(Requests.outcomeMessage([made]) == Requests.requestedNotice)
        #expect(Requests.outcomeMessage([made], isOwner: true) == "Requested. It waits for you to approve it.")
        let audio = Requests.FormatOutcome(format: .audiobook, result: .created(joined: false), request: nil)
        #expect(Requests.outcomeMessage([audio], isOwner: true) == "Requested the audiobook. It waits for you to approve it.")
    }
}
