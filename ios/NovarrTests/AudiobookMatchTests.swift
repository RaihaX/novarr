import Foundation
import Testing
@testable import Novarr

/// Owner: matching an unmatched audiobook to a book (book-matches, ask-ebook,
/// match), the two new audiobook fields, and the sheet model's states.
@Suite("Audiobook match")
struct AudiobookMatchTests {
    typealias Seen = AudiobookApiTests.Seen

    static let matchesJSON = """
        {"q": "The Way of Shadows", "author": "Brent Weeks", "exact": true,
         "books": [
           {"id": 5026, "title": "The Way of Shadows", "author": "Brent Weeks", "series": "Night Angel", "series_index": 1,
            "cover_url": "https://h/c.jpg", "has_audiobook": false},
           {"id": 5027, "title": "Perfect Shadow", "author": null, "series": "Night Angel", "series_index": 0.5,
            "cover_url": null, "has_audiobook": true},
           {"id": 5028, "title": "Loose", "author": null, "series": null, "series_index": null, "cover_url": null},
           {"broken": true}
         ],
         "asked_ebook": null}
        """

    static let closestJSON = """
        {"q": "Way Shadows", "author": "", "exact": false,
         "books": [{"id": 5026, "title": "The Way of Shadows", "author": "Brent Weeks"}], "asked_ebook": null}
        """

    static let emptyJSON = #"{"q": "Nothing", "author": "Nobody", "exact": false, "books": [], "asked_ebook": null}"#

    static let askedJSON = """
        {"q": "The Way of Shadows", "author": "Brent Weeks", "exact": false, "books": [],
         "asked_ebook": {"request_id": 81, "title": "The Way of Shadows", "author": null}}
        """

    static let audiobook = AudiobookSummary(id: 12, title: "The Way of Shadows (Unabridged)", author: "Brent Weeks",
                                            durationMs: 22_380_000, status: "unmatched")

    static func json(_ text: String) -> Data { Data(text.utf8) }

    @MainActor
    static func model(_ handler: @escaping StubURLProtocol.Handler) -> AudiobookMatchModel {
        let model = AudiobookMatchModel(audiobook: audiobook)
        model.client = StubURLProtocol.client(token: "tok", handler)
        return model
    }

    // MARK: Decoding

    @Test func bookMatchesDecodeNullsAndDecimalNumbers() throws {
        let matches = try Fixture.decode(BookMatches.self, json: Self.matchesJSON)
        #expect(matches.q == "The Way of Shadows")
        #expect(matches.author == "Brent Weeks")
        #expect(matches.exact)
        #expect(matches.askedEbook == nil)
        // The malformed entry is skipped.
        #expect(matches.books.map(\.id) == [5026, 5027, 5028])
        let first = matches.books[0]
        #expect(first.seriesLabel == "Night Angel #1")
        #expect(first.coverUrl?.absoluteString == "https://h/c.jpg")
        #expect(!first.hasAudiobook)
        let half = matches.books[1]
        #expect(half.author == nil)
        #expect(half.seriesIndex == 0.5)
        #expect(half.seriesLabel == "Night Angel #0.5")
        #expect(half.coverUrl == nil)
        #expect(half.hasAudiobook)
        let loose = matches.books[2]
        #expect(loose.seriesLabel == nil)
        #expect(!loose.hasAudiobook)
        #expect(AudiobookMatching.rowAccessibilityLabel(first) == "The Way of Shadows, by Brent Weeks, Night Angel #1")
        #expect(AudiobookMatching.rowAccessibilityLabel(half) == "Perfect Shadow, Night Angel #0.5, Has an audiobook")
    }

    @Test func askedEbookAndALooseAnswerDecode() throws {
        let asked = try Fixture.decode(BookMatches.self, json: Self.askedJSON)
        #expect(asked.askedEbook == AskedEbook(requestId: 81, title: "The Way of Shadows", author: nil))
        #expect(AudiobookMatching.askedLine(try #require(asked.askedEbook))
                == "Ebook asked for: “The Way of Shadows”. It is matched when it arrives.")
        // Nothing but braces: no books, exact, empty fields.
        let bare = try Fixture.decode(BookMatches.self, json: "{}")
        #expect(bare.books.isEmpty)
        #expect(bare.q.isEmpty && bare.author.isEmpty)
        #expect(bare.askedEbook == nil)
        // A null author is the empty field.
        #expect(try Fixture.decode(BookMatches.self, json: #"{"q": "x", "author": null}"#).author == "")
    }

    @Test func audiobookStatusAndEbookAskedAreOptional() throws {
        // An older server sends neither.
        let old = try Fixture.decode(AudiobookSummary.self, json: #"{"id": 5, "novel_id": null, "title": "A"}"#)
        #expect(old.status == nil)
        #expect(!old.ebookAsked)
        #expect(AudiobookMatching.needsMatch(old))
        let detail = try Fixture.decode(AudiobookDetail.self, json: #"{"id": 12, "novel_id": 40}"#)
        #expect(detail.summary.status == nil && !detail.summary.ebookAsked)
        #expect(!AudiobookMatching.needsMatch(detail.summary))

        let unmatched = try Fixture.decode(AudiobookSummary.self,
                                           json: #"{"id": 5, "novel_id": null, "status": "unmatched", "ebook_asked": true}"#)
        #expect(unmatched.status == "unmatched")
        #expect(unmatched.ebookAsked)
        #expect(AudiobookMatching.needsMatch(unmatched))
        // Cached and read back with both.
        let again = try JSONCoding.decoder().decode(AudiobookSummary.self, from: JSONCoding.encoder().encode(unmatched))
        #expect(again == unmatched)

        // Left on its own (ready, no book): not "Not matched", but it can still be matched.
        let standalone = try Fixture.decode(AudiobookSummary.self, json: #"{"id": 5, "status": "ready"}"#)
        #expect(!AudiobookMatching.needsMatch(standalone))
        #expect(AudiobookMatching.canMatch(standalone))
        // Matched: neither.
        let matched = try Fixture.decode(AudiobookSummary.self, json: #"{"id": 5, "novel_id": 9, "status": "ready", "ebook_asked": "0"}"#)
        #expect(!AudiobookMatching.needsMatch(matched))
        #expect(!AudiobookMatching.canMatch(matched))
        #expect(!matched.ebookAsked)
    }

    // MARK: Requests

    @Test func theFirstOpenSendsNoQueryThenBothFieldsAlways() async throws {
        let seen = Seen()
        let client = StubURLProtocol.client(token: "tok") { request, body in
            seen.add(request, body)
            return (200, Self.json(Self.matchesJSON))
        }
        _ = try await client.audiobookBookMatches(id: 12, title: nil, author: nil)
        let first = try #require(seen.all.first?.0)
        #expect(first.httpMethod == "GET")
        #expect(first.url?.path == "/api/v1/audiobooks/12/book-matches")
        #expect(first.url?.query == nil)
        #expect(first.value(forHTTPHeaderField: "Authorization") == "Bearer tok")

        _ = try await client.audiobookBookMatches(id: 12, title: "Dune", author: "")
        let items = URLComponents(url: try #require(seen.all[1].0.url), resolvingAgainstBaseURL: false)?.queryItems
        #expect(items == [URLQueryItem(name: "q", value: "Dune"), URLQueryItem(name: "author", value: "")])
        #expect(seen.all[1].0.url?.query == "q=Dune&author=")

        // A "+" is sent as %2B, not read as a space.
        _ = try await client.audiobookBookMatches(id: 12, title: "C++ Primer", author: "Lippman")
        #expect(seen.all[2].0.url?.query == "q=C%2B%2B%20Primer&author=Lippman")
    }

    @Test func askEbookPostsBothFields() async throws {
        let seen = Seen()
        let client = StubURLProtocol.client(token: "tok") { request, body in
            seen.add(request, body)
            return (201, Self.json(#"{"request": {"id": 81, "title": "The Way of Shadows", "author": "Brent Weeks", "status": "pending"}, "joined": false, "message": "Asked for. Novarr looks for it."}"#))
        }
        let answer = try await client.askAudiobookEbook(id: 12, title: "The Way of Shadows", author: "")
        #expect(answer.request?.id == 81)
        #expect(answer.request?.status == "pending")
        #expect(!answer.joined)
        #expect(answer.message == "Asked for. Novarr looks for it.")
        let request = try #require(seen.all.first?.0)
        #expect(request.httpMethod == "POST")
        #expect(request.url?.path == "/api/v1/audiobooks/12/ask-ebook")
        #expect(request.value(forHTTPHeaderField: "Content-Type") == "application/json")
        #expect(seen.body(0)["title"] as? String == "The Way of Shadows")
        #expect(seen.body(0)["author"] as? String == "")
    }

    @Test func askEbookRefusalCarriesItsCodeAndBook() async throws {
        let client = StubURLProtocol.client(token: "tok") { _, _ in
            (422, Self.json(#"{"message": "The library has it already.", "code": "in_library", "novel_id": 5026}"#))
        }
        do {
            _ = try await client.askAudiobookEbook(id: 12, title: "T", author: "A")
            Issue.record("expected a refusal")
        } catch {
            let api = APIError.from(error)
            #expect(api.status == 422)
            #expect(api.code == "in_library")
            #expect(AudiobookMatching.message(api) == "The library has it already.")
            #expect(AudiobookMatchModel.novelId(in: api) == 5026)
        }
        let withoutBook = APIError.rejected(HTTPFailure(status: 422, message: "No.", code: "in_library",
                                                        body: Self.json(#"{"message": "No.", "code": "in_library"}"#)))
        #expect(AudiobookMatchModel.novelId(in: withoutBook) == nil)
    }

    // MARK: The model

    @MainActor @Test func firstOpenFillsTheFieldsFromTheServer() async throws {
        let seen = Seen()
        let model = Self.model { request, body in
            seen.add(request, body)
            return (200, Self.json(Self.matchesJSON))
        }
        #expect(model.phase == .loading)
        await model.start()
        #expect(model.phase == .loaded)
        #expect(model.title == "The Way of Shadows")
        #expect(model.author == "Brent Weeks")
        let matches = try #require(model.matches)
        #expect(!AudiobookMatching.isClosest(matches))
        #expect(!AudiobookMatching.askProminent(matches))
        #expect(seen.all.first?.0.url?.query == nil)
        // A second start does not search again.
        await model.start()
        #expect(seen.all.count == 1)

        // Search sends the fields as they are, an emptied author kept.
        model.title = "  Shadows "
        model.author = ""
        await model.search()
        #expect(seen.all[1].0.url?.query == "q=Shadows&author=")
    }

    @MainActor @Test func closestAndEmptyResults() async throws {
        let closest = Self.model { _, _ in (200, Self.json(Self.closestJSON)) }
        await closest.start()
        let found = try #require(closest.matches)
        #expect(AudiobookMatching.isClosest(found))
        #expect(AudiobookMatching.askProminent(found))
        #expect(closest.author == "")

        let empty = Self.model { _, _ in (200, Self.json(Self.emptyJSON)) }
        await empty.start()
        let none = try #require(empty.matches)
        #expect(none.books.isEmpty)
        // No books is not "closest": the empty state shows instead of the header.
        #expect(!AudiobookMatching.isClosest(none))
        #expect(AudiobookMatching.askProminent(none))
        #expect(AudiobookMatching.noMatches == "No book in the library matches.")
    }

    @MainActor @Test func askingForTheEbookShowsTheAskedLine() async throws {
        let seen = Seen()
        let model = Self.model { request, body in
            seen.add(request, body)
            if request.httpMethod == "POST" {
                return (201, Self.json(#"{"request": {"id": 81, "title": "The Way of Shadows", "author": null, "status": "pending"}, "joined": false, "message": "Asked for the ebook."}"#))
            }
            return (200, Self.json(Self.emptyJSON))
        }
        await model.start()
        model.title = "The Way of Shadows"
        model.author = "Brent Weeks"
        await model.askEbook()
        #expect(model.askMessage == "Asked for the ebook.")
        #expect(!model.askFailed)
        #expect(model.matches?.askedEbook == AskedEbook(requestId: 81, title: "The Way of Shadows", author: nil))
        #expect(seen.body(1)["author"] as? String == "Brent Weeks")
        #expect(!model.busy)

        // Already asked: the server says so on open.
        let asked = Self.model { _, _ in (200, Self.json(Self.askedJSON)) }
        await asked.start()
        #expect(asked.matches?.askedEbook?.requestId == 81)
    }

    @MainActor @Test func askingForABookTheLibraryHasSearchesAgainWithItFirst() async throws {
        let seen = Seen()
        let model = Self.model { request, body in
            seen.add(request, body)
            if request.httpMethod == "POST" {
                return (422, Self.json(#"{"message": "The library has “The Way of Shadows” already: choose it.", "code": "in_library", "novel_id": 5028}"#))
            }
            return (200, Self.json(Self.matchesJSON))
        }
        await model.start()
        await model.askEbook()
        #expect(model.askFailed)
        #expect(model.askMessage == "The library has “The Way of Shadows” already: choose it.")
        #expect(seen.all.count == 3)
        #expect(seen.all[2].0.url?.query == "q=The%20Way%20of%20Shadows&author=Brent%20Weeks")
        #expect(model.matches?.books.first?.id == 5028)
        #expect(model.matches?.askedEbook == nil)

        // Any other refusal: only the message.
        let refused = Self.model { request, _ in
            request.httpMethod == "POST" ? (422, Self.json(#"{"message": "The title is required."}"#))
                : (200, Self.json(Self.emptyJSON))
        }
        await refused.start()
        await refused.askEbook()
        #expect(refused.askMessage == "The title is required.")
        #expect(refused.askFailed)
    }

    @MainActor @Test func itsThisOneMatchesAndKeepItOnItsOwnSendsNull() async throws {
        let seen = Seen()
        let model = Self.model { request, body in
            seen.add(request, body)
            if request.url?.path.hasSuffix("/match") == true { return (200, Self.json(#"{"audiobook": {"id": 12, "novel_id": 5026}}"#)) }
            return (200, Self.json(Self.matchesJSON))
        }
        await model.start()
        let book = try #require(model.matches?.books.first)
        #expect(await model.match(book))
        #expect(model.outcome == .matched(bookId: 5026, bookTitle: "The Way of Shadows"))
        #expect(model.outcomeMessage == "Matched to “The Way of Shadows”")
        #expect(seen.all[1].0.url?.path == "/api/v1/audiobooks/12/match")
        #expect(seen.body(1)["novel_id"] as? Int == 5026)

        let own = Self.model { request, body in
            seen.add(request, body)
            return request.httpMethod == "POST" ? (200, Self.json("{}")) : (200, Self.json(Self.emptyJSON))
        }
        await own.start()
        #expect(await own.keepOnItsOwn())
        #expect(own.outcome == .keptOnItsOwn)
        #expect(own.outcomeMessage == "“The Way of Shadows (Unabridged)” is kept on its own.")
        let body = seen.body(seen.all.count - 1)
        #expect(body.keys.contains("novel_id"))
        #expect(body["novel_id"] is NSNull)
    }

    @MainActor @Test func aRefusedMatchShowsTheServersMessage() async throws {
        let model = Self.model { request, _ in
            request.httpMethod == "POST" ? (422, Self.json(#"{"message": "That is not a book in the library."}"#))
                : (200, Self.json(Self.matchesJSON))
        }
        await model.start()
        let book = try #require(model.matches?.books.first)
        #expect(!(await model.match(book)))
        #expect(model.outcome == nil)
        #expect(model.actionError == "That is not a book in the library.")
        #expect(model.busyId == nil)
    }

    @MainActor @Test func failuresOlderServersAndOffline() async throws {
        // An older server: 404 on the new endpoint.
        let old = Self.model { _, _ in (404, Self.json(#"{"message": "Not found."}"#)) }
        await old.start()
        #expect(old.phase == .unsupported)
        #expect(AudiobookMatching.unsupported == "This Novarr server can't match audiobooks from the app yet. Update the server.")

        // A server error: the failure with Retry, which searches again.
        let calls = Seen()
        let broken = Self.model { request, body in
            calls.add(request, body)
            return calls.all.count == 1 ? (500, Self.json("{}")) : (200, Self.json(Self.matchesJSON))
        }
        await broken.start()
        guard case .failed(let title, _) = broken.phase else {
            Issue.record("expected a failure, got \(broken.phase)")
            return
        }
        #expect(title == "Server error")
        await broken.retry()
        #expect(broken.phase == .loaded)
        #expect(calls.all[1].0.url?.query == nil)

        // No connection.
        let offline = Self.model { _, _ in throw URLError(.notConnectedToInternet) }
        await offline.start()
        #expect(offline.phase == .failed(title: "Can't reach your server",
                                         message: APIError.unreachable("").errorDescription ?? ""))

        // A failed search over results keeps them, with a line.
        let later = Self.model { request, _ in
            request.url?.query == nil ? (200, Self.json(Self.matchesJSON)) : (404, Self.json("{}"))
        }
        await later.start()
        await later.search()
        #expect(later.phase == .loaded)
        #expect(later.matches?.books.count == 3)
        #expect(later.actionError == AudiobookMatching.unsupported)

        // No client at all.
        let unconnected = AudiobookMatchModel(audiobook: Self.audiobook)
        await unconnected.start()
        #expect(unconnected.phase == .failed(title: "Can't reach your server",
                                             message: APIError.unreachable("").errorDescription ?? ""))
    }

    // MARK: A removed audiobook (404 audiobook_missing) vs an older server (404, no code)

    static let missingJSON = #"{"message": "That audiobook does not exist.", "code": "audiobook_missing"}"#

    @Test func missingIsNotAnOlderServer() {
        let missing = APIError.rejected(HTTPFailure(status: 404, message: "That audiobook does not exist.",
                                                    code: "audiobook_missing"))
        #expect(AudiobookMatching.isMissing(missing))
        #expect(!AudiobookMatching.isUnsupported(missing))
        #expect(AudiobookMatching.message(missing) == "This audiobook is no longer in the library.")
        #expect(AudiobookMatching.missing == "This audiobook is no longer in the library.")

        // Laravel's route-not-found: no code.
        let old = APIError.rejected(HTTPFailure(status: 404, message: "Not found."))
        #expect(!AudiobookMatching.isMissing(old))
        #expect(AudiobookMatching.isUnsupported(old))
        #expect(AudiobookMatching.message(old) == AudiobookMatching.unsupported)
        #expect(AudiobookMatching.isUnsupported(.http(status: 404, message: nil)))
        #expect(!AudiobookMatching.isMissing(.http(status: 404, message: nil)))

        // Another code on a 404 is still an older server's answer, not a missing audiobook.
        #expect(!AudiobookMatching.isMissing(.rejected(HTTPFailure(status: 404, code: "something_else"))))

        // The code on another status is not a missing audiobook.
        #expect(!AudiobookMatching.isMissing(.rejected(HTTPFailure(status: 422, code: "audiobook_missing"))))

        // A 422 keeps the server's sentence.
        let refused = APIError.rejected(HTTPFailure(status: 422, message: "That is not a book in the library."))
        #expect(!AudiobookMatching.isMissing(refused))
        #expect(!AudiobookMatching.isUnsupported(refused))
        #expect(AudiobookMatching.message(refused) == "That is not a book in the library.")
    }

    @Test func eachMatchEndpointCarriesTheMissingCode() async throws {
        let client = StubURLProtocol.client(token: "tok") { _, _ in (404, Self.json(Self.missingJSON)) }
        let calls: [() async throws -> Void] = [
            { _ = try await client.audiobookBookMatches(id: 12, title: nil, author: nil) },
            { _ = try await client.askAudiobookEbook(id: 12, title: "T", author: "A") },
            { try await client.matchAudiobook(id: 12, novelId: 5026) },
        ]
        for call in calls {
            do {
                try await call()
                Issue.record("expected a 404")
            } catch {
                let api = APIError.from(error)
                #expect(api.status == 404)
                #expect(api.code == "audiobook_missing")
                #expect(AudiobookMatching.isMissing(api))
            }
        }
    }

    @MainActor @Test func aRemovedAudiobookSaysSoEverywhere() async throws {
        // The first open: the usual failure, with the missing sentence (not "Update the server").
        let gone = Self.model { _, _ in (404, Self.json(Self.missingJSON)) }
        await gone.start()
        guard case .failed(let title, let message) = gone.phase else {
            Issue.record("expected a failure, got \(gone.phase)")
            return
        }
        #expect(title == AudiobookMatching.missingTitle)
        #expect(message == AudiobookMatching.missing)

        // A search over results.
        let later = Self.model { request, _ in
            request.url?.query == nil ? (200, Self.json(Self.matchesJSON)) : (404, Self.json(Self.missingJSON))
        }
        await later.start()
        await later.search()
        #expect(later.phase == .loaded)
        #expect(later.actionError == AudiobookMatching.missing)

        // Ask for the ebook and It's this one.
        let posts = Self.model { request, _ in
            request.httpMethod == "POST" ? (404, Self.json(Self.missingJSON)) : (200, Self.json(Self.matchesJSON))
        }
        await posts.start()
        await posts.askEbook()
        #expect(posts.askFailed)
        #expect(posts.askMessage == AudiobookMatching.missing)
        let book = try #require(posts.matches?.books.first)
        #expect(!(await posts.match(book)))
        #expect(posts.actionError == AudiobookMatching.missing)
        #expect(posts.phase == .loaded)
    }

    @Test func wording() {
        #expect(AudiobookMatching.audiobookLine(Self.audiobook) == "Brent Weeks · 6 h 13 min")
        #expect(AudiobookMatching.audiobookLine(AudiobookSummary(id: 1)) == "No author in its tags")
        #expect(AudiobookMatching.matchedMessage("Dune") == "Matched to “Dune”")
    }
}
