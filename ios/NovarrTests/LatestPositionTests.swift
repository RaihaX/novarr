import Foundation
import Testing
@testable import Novarr

@Suite("Latest position prompt")
struct LatestPositionTests {
    static let me = "i_thisDevice123"
    static let at = Date(timeIntervalSince1970: 1_800_000_000)

    /// A position on another device in chapter 20 at 40%, 2 hours ago.
    static func position(chapter: Int = 20, progress: Int? = 40, device: String? = "k_kindle123",
                         at: Date? = at, age: Int? = 7200) -> ReadingPosition {
        ReadingPosition(chapterId: chapter, chapterLabel: "Chapter 21: The Gate", chapterNumber: "21",
                        progress: progress, downloaded: true, deviceId: device, deviceName: "Kindle",
                        at: at, ageSeconds: age)
    }

    private func offer(_ position: ReadingPosition?, chapter: Int = 10, local: Int? = nil, localNewer: Bool = false,
                       declinedAt: Date? = nil, canOpen: Bool = true) -> Bool {
        LatestPosition.shouldOffer(position: position, deviceID: Self.me, chapterID: chapter,
                                   localProgress: local, localNewer: localNewer,
                                   declinedAt: declinedAt, canOpen: canOpen)
    }

    // MARK: Decision truth table

    @Test func offersWhenEveryRuleHolds() {
        #expect(offer(Self.position()))
    }

    @Test func rule1NeedsAPositionFromAnotherKnownDevice() {
        #expect(!offer(nil))
        #expect(!offer(Self.position(device: nil)))
        #expect(!offer(Self.position(device: Self.me)))
    }

    @Test func rule2LocalNewerWins() {
        #expect(!offer(Self.position(), localNewer: true))
    }

    @Test(arguments: [
        // (their progress, my progress, offer?)
        (40 as Int?, 40 as Int?, false),
        (40, 44, false),
        (40, 36, false),
        (40, 45, true),
        (40, 35, true),
        (40, nil, true),   // I'm at the top
        (3, nil, false),   // both near the top
        (nil, 70, false),  // same chapter, no percentage: nothing to go to
        (100, 50, true),
    ])
    func rule3SameChapterNeedsFivePoints(theirs: Int?, mine: Int?, expected: Bool) {
        #expect(offer(Self.position(chapter: 10, progress: theirs), chapter: 10, local: mine) == expected)
    }

    @Test func rule3OtherChapterAlwaysCounts() {
        #expect(offer(Self.position(chapter: 20, progress: nil), chapter: 10, local: 40))
        #expect(offer(Self.position(chapter: 20, progress: 0), chapter: 10))
    }

    @Test func rule4DeclinedPositionIsNotOfferedAgain() {
        #expect(!offer(Self.position(), declinedAt: Self.at))
        #expect(!offer(Self.position(), declinedAt: Self.at.addingTimeInterval(60)))
        // A newer position than the one declined is offered.
        #expect(offer(Self.position(at: Self.at.addingTimeInterval(1)), declinedAt: Self.at))
        // Without a time we can't tell it apart from the declined one.
        #expect(!offer(Self.position(at: nil), declinedAt: Self.at))
        #expect(offer(Self.position(at: nil)))
    }

    @Test func rule5MustBeOpenable() {
        #expect(!offer(Self.position(), canOpen: false))
    }

    @Test func localIsNewerComparesAgainstAge() {
        let now = Date(timeIntervalSince1970: 1_000_000)
        let tenMinutesAgo = now.addingTimeInterval(-600)
        #expect(LatestPosition.localIsNewer(localWriteTimes: [tenMinutesAgo], ageSeconds: 7200, now: now))
        #expect(!LatestPosition.localIsNewer(localWriteTimes: [tenMinutesAgo], ageSeconds: 60, now: now))
        #expect(!LatestPosition.localIsNewer(localWriteTimes: [], ageSeconds: 7200, now: now))
        #expect(!LatestPosition.localIsNewer(localWriteTimes: [tenMinutesAgo], ageSeconds: nil, now: now))
    }

    @Test func onlyPositionMovingWritesCount() {
        #expect(PendingWrite.Kind.progress(chapterId: 1, progress: 30, read: false).movesPosition)
        #expect(PendingWrite.Kind.progress(chapterId: 1, progress: 100, read: true).movesPosition)
        #expect(PendingWrite.Kind.setRead(chapterId: 1, read: true).movesPosition)
        #expect(!PendingWrite.Kind.setRead(chapterId: 1, read: false).movesPosition)
        #expect(!PendingWrite.Kind.bulkRead(.upTo(9, novelId: 4, read: true)).movesPosition)
    }

    @Test func queueRemembersTheSeries() async {
        let file = temporaryFile()
        let queue = WriteQueue(fileURL: file)
        await queue.enqueue(.progress(chapterId: 1, progress: 30, read: false), novelId: 7)
        await queue.enqueue(.setRead(chapterId: 2, read: true))
        #expect(await WriteQueue(fileURL: file).items.map(\.novelId) == [7, nil])
    }

    // MARK: Text

    @Test(arguments: [
        (0, "just now"), (59, "just now"), (60, "1 minute ago"), (125, "2 minutes ago"),
        (3_600, "1 hour ago"), (7_200, "2 hours ago"), (86_399, "23 hours ago"),
        (86_400, "yesterday"), (172_800, "2 days ago"), (604_800, "1 week ago"),
        (1_814_400, "3 weeks ago"), (2_592_000, "1 month ago"), (31_536_000, "1 year ago"),
        (-5, "just now"),
    ])
    func relativeTime(age: Int, expected: String) {
        #expect(LatestPosition.relativeTime(ageSeconds: age) == expected)
    }

    @Test func messageFollowsTheContract() {
        #expect(LatestPosition.message(for: Self.position())
                == "Chapter 21: The Gate · 40% was read on Kindle 2 hours ago. Go there?")
        let sparse = ReadingPosition(chapterId: 5, chapterNumber: "124", progress: 100, ageSeconds: 30)
        #expect(LatestPosition.message(for: sparse) == "Chapter 124 was read on another device just now. Go there?")
        let zero = ReadingPosition(chapterId: 5, chapterLabel: "Prologue", progress: 0, deviceName: "iPad")
        #expect(LatestPosition.message(for: zero) == "Prologue was read on iPad recently. Go there?")
    }

    @Test func paragraphIndexForProgress() {
        #expect(LatestPosition.paragraphIndex(progress: 0, paragraphCount: 101) == nil)
        #expect(LatestPosition.paragraphIndex(progress: 40, paragraphCount: 101) == 40)
        #expect(LatestPosition.paragraphIndex(progress: 100, paragraphCount: 11) == 10)
        #expect(LatestPosition.paragraphIndex(progress: 50, paragraphCount: 1) == nil)
    }

    // MARK: Declines

    @Test func declinesArePerServerAndSeries() throws {
        let suite = "novarr-tests-\(UUID().uuidString)"
        let defaults = try #require(UserDefaults(suiteName: suite))
        defer { defaults.removePersistentDomain(forName: suite) }
        let server = URL(string: "http://nas.local:8080")
        let declines = LatestPositionDeclines(defaults: defaults, server: server)
        #expect(declines.declinedAt(novelId: 3) == nil)
        declines.decline(Self.at, novelId: 3)
        #expect(declines.declinedAt(novelId: 3) == Self.at)
        #expect(declines.declinedAt(novelId: 4) == nil)
        #expect(LatestPositionDeclines(defaults: defaults, server: URL(string: "http://other")).declinedAt(novelId: 3) == nil)
        #expect(LatestPositionDeclines(defaults: defaults, server: server).declinedAt(novelId: 3) == Self.at)
    }

    // MARK: Decoding

    @Test func decodesNullPosition() throws {
        #expect(try Fixture.decode(PositionEnvelope.self, json: #"{"position":null}"#).position == nil)
    }

    @Test func decodesFullPosition() throws {
        let json = #"""
        {"position":{"chapter_id":123,"chapter_label":"Chapter 124: The Gate","chapter_number":"124",
          "progress":40,"downloaded":true,"device_id":"k_8f3a","device_name":"Kindle",
          "at":"2026-11-18T02:10:00+00:00","age_seconds":7200}}
        """#
        let position = try #require(try Fixture.decode(PositionEnvelope.self, json: json).position)
        #expect(position.chapterId == 123)
        #expect(position.chapterLabel == "Chapter 124: The Gate")
        #expect(position.chapterNumber == "124")
        #expect(position.progress == 40)
        #expect(position.downloaded == true)
        #expect(position.deviceId == "k_8f3a")
        #expect(position.deviceName == "Kindle")
        #expect(position.at == JSONCoding.parseDate("2026-11-18T02:10:00Z"))
        #expect(position.ageSeconds == 7200)
    }

    @Test func decodesOther() throws {
        let json = #"""
        {"position":{"chapter_id":9,"progress":30,"device_id":"i_me","age_seconds":5},
         "other":{"chapter_id":12,"chapter_label":"Chapter 13","chapter_number":"13","progress":60,
          "downloaded":true,"device_id":"k_8f3a","device_name":"Kindle",
          "at":"2026-11-18T02:10:00+00:00","age_seconds":7200,"ahead":true}}
        """#
        let envelope = try Fixture.decode(PositionEnvelope.self, json: json)
        #expect(envelope.position?.chapterId == 9)
        #expect(envelope.position?.ahead == false)
        let other = try #require(envelope.other)
        #expect(other.chapterId == 12)
        #expect(other.progress == 60)
        #expect(other.deviceName == "Kindle")
        #expect(other.ageSeconds == 7200)
        #expect(other.ahead)
    }

    @Test func otherIsOptional() throws {
        // An older server: no `other` at all.
        #expect(try Fixture.decode(PositionEnvelope.self, json: #"{"position":{"chapter_id":1}}"#).other == nil)
        #expect(try Fixture.decode(PositionEnvelope.self, json: #"{"position":null,"other":null}"#).other == nil)
        // `ahead` missing reads as false.
        let noAhead = try Fixture.decode(PositionEnvelope.self, json: #"{"position":null,"other":{"chapter_id":3}}"#)
        #expect(noAhead.other?.ahead == false)
        // A malformed `other` is ignored; the position still decodes.
        let broken = try Fixture.decode(PositionEnvelope.self,
                                        json: #"{"position":{"chapter_id":1},"other":{"progress":3}}"#)
        #expect(broken.position?.chapterId == 1)
        #expect(broken.other == nil)
    }

    @Test func decodesFurthestAndTellsAbsentFromNull() throws {
        let full = try Fixture.decode(PositionEnvelope.self, json: #"""
        {"position":{"chapter_id":1},"other":null,
         "furthest":{"chapter_id":30,"chapter_label":"Chapter 31","progress":12,"device_id":"b_boox1234",
                     "device_name":"Boox","age_seconds":60,"ahead":true}}
        """#)
        #expect(full.hasFurthest)
        let furthest = try #require(full.furthest)
        #expect(furthest.chapterId == 30)
        #expect(furthest.progress == 12)
        #expect(furthest.deviceName == "Boox")
        #expect(furthest.ahead)
        // Present but null: a new server with nothing further from another device.
        let null = try Fixture.decode(PositionEnvelope.self, json: #"{"position":{"chapter_id":1},"furthest":null}"#)
        #expect(null.hasFurthest)
        #expect(null.furthest == nil)
        // Absent: an older server.
        let old = try Fixture.decode(PositionEnvelope.self, json: #"{"position":{"chapter_id":1},"other":null}"#)
        #expect(!old.hasFurthest)
        #expect(old.furthest == nil)
    }

    @Test func decodesSparsePosition() throws {
        let json = #"""
        {"position":{"chapter_id":9,"chapter_label":null,"chapter_number":7,"progress":null,
          "downloaded":false,"device_id":null,"device_name":null,
          "at":"2026-11-18T02:10:00+00:00","age_seconds":5}}
        """#
        let position = try #require(try Fixture.decode(PositionEnvelope.self, json: json).position)
        #expect(position.chapterId == 9)
        #expect(position.chapterLabel == nil)
        #expect(position.chapterNumber == "7")
        #expect(position.progress == nil)
        #expect(position.deviceId == nil)
        #expect(position.deviceName == nil)
        #expect(position.downloaded == false)
    }

    // MARK: Network

    @Test func fetchesPositionWithShortTimeout() async throws {
        let client = StubURLProtocol.client { request, _ in
            #expect(request.url?.path == "/api/v1/novels/4/position")
            #expect(request.httpMethod == "GET")
            #expect(request.timeoutInterval == 3)
            return (200, Data(#"{"position":{"chapter_id":1,"device_id":"w_x","age_seconds":3}}"#.utf8))
        }
        let position = try await client.latestPosition(novelId: 4)
        #expect(position?.chapterId == 1)
        #expect(position?.deviceId == "w_x")
    }

    @Test func fetchesPositionAndOther() async throws {
        let client = StubURLProtocol.client { request, _ in
            #expect(request.url?.path == "/api/v1/novels/4/position")
            #expect(request.timeoutInterval == 7.5)
            return (200, Data(#"{"position":{"chapter_id":1,"device_id":"i_me"},"other":{"chapter_id":2,"ahead":true}}"#.utf8))
        }
        let answer = try await client.latestPositions(novelId: 4, timeout: 7.5)
        #expect(answer.position?.chapterId == 1)
        #expect(answer.other?.chapterId == 2)
        #expect(answer.other?.ahead == true)
    }

    @Test func sendsWhereTheReaderIsAndTheDevice() async throws {
        let device = DeviceIdentity(id: "i_testDevice01", name: "iPhone")
        let client = StubURLProtocol.client(device: device) { request, _ in
            let items = URLComponents(url: request.url!, resolvingAgainstBaseURL: false)?.queryItems ?? []
            #expect(items.first { $0.name == "chapter" }?.value == "12")
            #expect(items.first { $0.name == "progress" }?.value == "40")
            #expect(request.value(forHTTPHeaderField: DeviceIdentity.idHeader) == "i_testDevice01")
            return (200, Data(#"{"position":null,"other":null,"furthest":{"chapter_id":13,"ahead":true}}"#.utf8))
        }
        let answer = try await client.latestPositions(novelId: 4, chapterId: 12, progress: 40)
        #expect(answer.hasFurthest)
        #expect(answer.furthest?.chapterId == 13)
        #expect(answer.furthest?.ahead == true)
    }

    @Test func leavesProgressOutWhenUnknown() async throws {
        let client = StubURLProtocol.client { request, _ in
            let items = URLComponents(url: request.url!, resolvingAgainstBaseURL: false)?.queryItems ?? []
            #expect(items.map(\.name) == ["chapter"])
            return (200, Data(#"{"position":null}"#.utf8))
        }
        _ = try await client.latestPositions(novelId: 4, chapterId: 12, progress: nil)
    }

    @Test func olderServerWithout404MeansNoPositions() async throws {
        let client = StubURLProtocol.client { _, _ in (404, Data(#"{"message":"Not Found"}"#.utf8)) }
        #expect(try await client.latestPositions(novelId: 4) == PositionEnvelope())
    }

    @Test func olderServerWithout404MeansNoPosition() async throws {
        let client = StubURLProtocol.client { _, _ in (404, Data(#"{"message":"Not Found"}"#.utf8)) }
        #expect(try await client.latestPosition(novelId: 4) == nil)
    }

    @Test func serverErrorThrowsSoThePromptIsSkipped() async {
        let client = StubURLProtocol.client { _, _ in (500, Data()) }
        await #expect(throws: APIError.self) { try await client.latestPosition(novelId: 4) }
    }
}

@Suite("Jump to latest")
struct JumpToLatestTests {
    static let me = LatestPositionTests.me

    private func decide(_ position: ReadingPosition?, chapter: Int = 10, local: Int? = nil,
                        localNewer: Bool = false, canOpen: Bool = true) -> LatestPosition.ManualDecision {
        outcome(position, chapter: chapter, local: local, localNewer: localNewer, canOpen: canOpen).decision
    }

    private func outcome(_ position: ReadingPosition?, other: ReadingPosition? = nil, chapter: Int = 10,
                         local: Int? = nil, localNewer: Bool = false, canOpen: Bool = true,
                         canOpenOther: Bool = true) -> LatestPosition.ManualOutcome {
        LatestPosition.manualDecision(position: position, other: other, deviceID: Self.me, chapterID: chapter,
                                      localProgress: local, localNewer: localNewer,
                                      canOpen: canOpen, canOpenOther: canOpenOther)
    }

    // MARK: The latest is this device's: `other`

    /// This device's latest, in chapter 10 at 30% (a page turned at the old place).
    static let mine = LatestPositionTests.position(chapter: 10, progress: 30, device: me, age: 20)

    /// Another device's place before this one took over.
    static func other(chapter: Int = 20, progress: Int? = 60, ahead: Bool = true) -> ReadingPosition {
        ReadingPosition(chapterId: chapter, chapterLabel: "Chapter 21: The Gate", chapterNumber: "21",
                        progress: progress, downloaded: true, deviceId: "k_kindle123", deviceName: "Kindle",
                        at: LatestPositionTests.at, ageSeconds: 3_600, ahead: ahead)
    }

    @Test func ownLatestWithOtherAheadInAnotherChapterGoesThere() {
        let other = Self.other()
        let result = outcome(Self.mine, other: other, local: 30)
        #expect(result == LatestPosition.ManualOutcome(decision: .go, target: other))
        #expect(LatestPosition.manualMessage(result.decision, position: result.target)
                == "Moved to Chapter 21: The Gate · 60%, from Kindle, 1 hour ago.")
        // Unsent reading here doesn't change it: the latest is still this device's.
        #expect(outcome(Self.mine, other: other, local: 30, localNewer: true).decision == .go)
    }

    @Test func ownLatestWithOtherNotAheadIsOwn() {
        #expect(outcome(Self.mine, other: Self.other(ahead: false), local: 30)
                == LatestPosition.ManualOutcome(decision: .own))
    }

    @Test func ownLatestWithOtherFurtherInThisChapterGoes() {
        let other = Self.other(chapter: 10, progress: 40, ahead: true)
        #expect(outcome(Self.mine, other: other, local: 30) == LatestPosition.ManualOutcome(decision: .go, target: other))
        // In this chapter the progress decides, whatever `ahead` says.
        #expect(outcome(Self.mine, other: Self.other(chapter: 10, progress: 40, ahead: false), local: 30).decision == .go)
    }

    @Test(arguments: [
        (31 as Int?, 30 as Int?), // within 1 point
        (30, 30),
        (20, 30),                 // behind
        (nil, 30),                // no percentage
        (1, nil),                 // both at the top
    ])
    func ownLatestWithOtherCloseOrBehindInThisChapterIsOwn(theirs: Int?, mine: Int?) {
        #expect(outcome(Self.mine, other: Self.other(chapter: 10, progress: theirs), local: mine).decision == .own)
    }

    @Test func ownLatestWithOtherAheadThatCannotOpen() {
        let other = Self.other()
        let result = outcome(Self.mine, other: other, local: 30, canOpenOther: false)
        #expect(result == LatestPosition.ManualOutcome(decision: .unavailable, target: other))
        #expect(LatestPosition.manualMessage(result.decision, position: result.target)
                == "The latest place is in Chapter 21: The Gate, which isn't downloaded yet.")
    }

    @Test func ownLatestWithoutOtherIsOwn() {
        // An older server sends no `other`.
        #expect(outcome(Self.mine, local: 30) == LatestPosition.ManualOutcome(decision: .own))
    }

    @Test func anotherDevicesLatestWithUnsentReadingHereStaysOwn() {
        // `other` isn't consulted then (the server only sends it for this device's own latest).
        #expect(outcome(LatestPositionTests.position(), other: Self.other(), localNewer: true).decision == .own)
    }

    @Test func anotherDevicesLatestIsTheTarget() {
        let position = LatestPositionTests.position()
        #expect(outcome(position, other: Self.other(chapter: 30))
                == LatestPosition.ManualOutcome(decision: .go, target: position))
        #expect(outcome(position, canOpen: false).target == position)
        #expect(outcome(nil) == LatestPosition.ManualOutcome(decision: .nothingSaved))
    }

    @Test func noPositionSaved() {
        #expect(decide(nil) == .nothingSaved)
    }

    @Test func ownDeviceOrNewerReadingHere() {
        #expect(decide(LatestPositionTests.position(device: Self.me)) == .own)
        #expect(decide(LatestPositionTests.position(), localNewer: true) == .own)
    }

    @Test func otherChapterGoes() {
        #expect(decide(LatestPositionTests.position(chapter: 20)) == .go)
        #expect(decide(LatestPositionTests.position(chapter: 20, progress: nil)) == .go)
        // An unknown device's position is still somewhere to go.
        #expect(decide(LatestPositionTests.position(chapter: 20, device: nil)) == .go)
    }

    @Test(arguments: [
        // (their progress, my progress, decision)
        (40 as Int?, 40 as Int?, LatestPosition.ManualDecision.same),
        (40, 41, .same),
        (40, 39, .same),
        (40, 43, .go),   // under the prompt's 5 points: the button still goes
        (40, 37, .go),
        (40, 42, .go),
        (nil, 70, LatestPosition.ManualDecision.same), // same chapter, no percentage: already here
        (1, nil, .same),  // both at the top
    ])
    func sameChapter(theirs: Int?, mine: Int?, expected: LatestPosition.ManualDecision) {
        #expect(decide(LatestPositionTests.position(chapter: 10, progress: theirs), chapter: 10, local: mine) == expected)
    }

    @Test func anEarlierStayHereDoesNotStopIt() {
        let position = LatestPositionTests.position()
        // The prompt won't offer a declined position…
        #expect(!LatestPosition.shouldOffer(position: position, deviceID: Self.me, chapterID: 10,
                                            localProgress: nil, localNewer: false,
                                            declinedAt: LatestPositionTests.at, canOpen: true))
        // …but the button takes no decline at all, so it goes.
        #expect(decide(position) == .go)
    }

    @Test func cannotOpenTheChapterHere() {
        #expect(decide(LatestPositionTests.position(chapter: 20), canOpen: false) == .unavailable)
        // The chapter on screen can always be scrolled to.
        #expect(decide(LatestPositionTests.position(chapter: 10, progress: 80), chapter: 10, local: 20,
                       canOpen: false) == .go)
    }

    // MARK: Messages

    @Test func messages() {
        let position = LatestPositionTests.position()
        #expect(LatestPosition.manualMessage(.go, position: position)
                == "Moved to Chapter 21: The Gate · 40%, from Kindle, 2 hours ago.")
        #expect(LatestPosition.manualMessage(.go, position: LatestPositionTests.position(progress: nil))
                == "Moved to Chapter 21: The Gate, from Kindle, 2 hours ago.")
        #expect(LatestPosition.manualMessage(.own, position: position) == "You're already at the furthest place you've read.")
        #expect(LatestPosition.manualMessage(.same, position: position)
                == "Already there. Last read on Kindle, 2 hours ago.")
        #expect(LatestPosition.manualMessage(.nothingSaved, position: nil) == "No saved place for this book yet.")
        #expect(LatestPosition.manualMessage(.unavailable, position: position)
                == "The latest place is in Chapter 21: The Gate, which isn't downloaded yet.")
        #expect(LatestPosition.manualMessage(nil, position: nil) == "Couldn't reach the server to check.")
    }

    @Test func messagesWithASparsePosition() {
        let sparse = ReadingPosition(chapterId: 5, chapterNumber: "124", progress: 0, ageSeconds: 30)
        #expect(LatestPosition.manualMessage(.go, position: sparse)
                == "Moved to Chapter 124 · 0%, from another device, just now.")
        let bare = ReadingPosition(chapterId: 5)
        #expect(LatestPosition.manualMessage(.same, position: bare)
                == "Already there. Last read on another device, recently.")
    }

    /// The manual check dates local reading as the prompt does: a position
    /// held here (behind the banner, or during the check) isn't newer
    /// reading, so with the banner up and a small move the button still goes
    /// (and drops the held position, as "Go to latest" does).
    @Test func heldPositionDoesNotMakeTheJumpSayOwn() {
        let now = Date(timeIntervalSince1970: 1_000)
        var tracker = ProgressTracker()
        #expect(tracker.moved(42, now: now, holding: true) == .held)
        #expect(tracker.pendingSince == nil)
        let times = tracker.pendingSince.map { [$0] } ?? []
        let localNewer = LatestPosition.localIsNewer(localWriteTimes: times, ageSeconds: 7200, now: now)
        #expect(!localNewer)
        #expect(decide(LatestPositionTests.position(chapter: 20), localNewer: localNewer) == .go)
        // Same chapter, the banner's place 40%, held here at 42%: still goes.
        #expect(decide(LatestPositionTests.position(chapter: 10, progress: 50), chapter: 10,
                       local: tracker.current, localNewer: localNewer) == .go)

        // Reading sent normally (not held) and still unsent is newer: own.
        var unheld = ProgressTracker()
        #expect(unheld.moved(42, now: now) == .sendNow)
        let sentTimes = unheld.pendingSince.map { [$0] } ?? []
        #expect(LatestPosition.localIsNewer(localWriteTimes: sentTimes, ageSeconds: 7200, now: now))
    }
}

@Suite("Unsent write retries")
struct WriteRetryTests {
    @Test func backoffDoublesFromFiveSecondsToAMinute() {
        let delays = (0..<8).map(AppModel.writeRetryDelay(attempt:))
        #expect(delays == [5, 10, 20, 40, 60, 60, 60, 60])
        #expect(AppModel.writeRetryDelay(attempt: 1_000) == 60)
        #expect(AppModel.writeRetryDelay(attempt: -1) == 5)
    }
}

@Suite("Latest position hold")
struct PositionHoldTests {
    @Test func checkWithoutOfferSendsTheHeldPosition() {
        var hold = PositionHold()
        #expect(!hold.isHolding)
        let round = hold.startCheck(chapterId: 10)
        #expect(hold.isHolding)
        #expect(hold.check?.chapterId == 10)
        #expect(hold.resolveCheck(round, offered: false) == .send)
        #expect(!hold.isHolding)
    }

    @Test func offerKeepsHoldingUntilAnswered() {
        var stay = PositionHold()
        _ = stay.resolveCheck(stay.startCheck(chapterId: 10), offered: true)
        #expect(stay.isHolding)
        #expect(stay.offerShown)
        #expect(stay.stay() == .send)
        #expect(!stay.isHolding)

        var go = PositionHold()
        _ = go.resolveCheck(go.startCheck(chapterId: 10), offered: true)
        #expect(go.goToLatest() == .discard)
        #expect(!go.isHolding)
    }

    /// A prompt that appeared with the reader at `progress`.
    private func offered(at progress: Int? = 40) -> PositionHold {
        var hold = PositionHold()
        _ = hold.resolveCheck(hold.startCheck(chapterId: 10), offered: true, at: progress)
        return hold
    }

    @Test func readingOnFivePointsIsAnImplicitStay() {
        var hold = offered(at: 40)
        #expect(hold.readerMoved(to: 43) == false)
        #expect(hold.offerShown && hold.isHolding) // a little: still asking
        #expect(hold.readerMoved(to: 45) == true)
        #expect(!hold.offerShown)
        #expect(!hold.isHolding) // released: the position goes out as usual
        #expect(hold.readerMoved(to: 60) == false) // nothing left to close

        // Back up the page counts the same.
        var back = offered(at: 40)
        #expect(back.readerMoved(to: 35) == true)
        #expect(!back.isHolding)
    }

    @Test func implicitStayWhileANewCheckWaitsKeepsHolding() {
        var hold = offered(at: 40)
        let round = hold.startCheck(chapterId: 10)
        #expect(hold.readerMoved(to: 50) == true)
        #expect(!hold.offerShown)
        #expect(hold.isHolding) // the new check still decides
        #expect(hold.resolveCheck(round, offered: false) == .send)
    }

    @Test func movedALittleThenLeftSends() {
        var hold = offered(at: 40)
        #expect(hold.readerMoved(to: 41) == false)
        #expect(hold.leaving() == .send)
        #expect(hold.offerShown) // the prompt is still up when the reader comes back
    }

    @Test func nothingMovedThenLeftDiscards() {
        var untouched = offered(at: 40)
        #expect(untouched.leaving() == .discard)
        #expect(untouched.offerShown)

        // A position reported at the very place the prompt appeared isn't a move.
        var same = offered(at: 40)
        #expect(same.readerMoved(to: 40) == false)
        #expect(same.leaving() == .discard)

        var none = PositionHold()
        #expect(none.leaving() == .send)
    }

    @Test func firstPositionSetsAnUnknownBaseline() {
        // The prompt appeared before the reader knew where it was: the
        // first position reported is where it was, not a move.
        var hold = offered(at: nil)
        #expect(hold.readerMoved(to: 70) == false)
        #expect(hold.offerBaseline == 70)
        #expect(hold.leaving() == .discard)
        #expect(hold.readerMoved(to: 75) == true)
    }

    @Test func leavingDuringACheckEndsItAndSends() {
        var hold = PositionHold()
        let round = hold.startCheck(chapterId: 10)
        #expect(hold.leaving() == .send)
        #expect(hold.check == nil)
        #expect(!hold.isHolding)
        // Its late answer changes nothing: no prompt.
        #expect(hold.resolveCheck(round, offered: true, at: 40) == .keep)
        #expect(!hold.offerShown)
        // It runs again on coming back, once.
        #expect(hold.checkCutShort)
        #expect(hold.takeCutShort() == true)
        #expect(hold.takeCutShort() == false)
    }

    @Test func onlyAnAutomaticCheckCutShortRunsAgain() {
        // Nothing running: nothing to run again.
        var idle = PositionHold()
        _ = idle.leaving()
        #expect(idle.takeCutShort() == false)

        // A manual check just ends.
        var manual = PositionHold()
        _ = manual.startCheck(chapterId: 10, manual: true)
        #expect(manual.leaving() == .send)
        #expect(manual.takeCutShort() == false)

        // A check that answered before leaving isn't cut short.
        var answered = PositionHold()
        _ = answered.resolveCheck(answered.startCheck(chapterId: 10), offered: false)
        _ = answered.leaving()
        #expect(answered.takeCutShort() == false)

        // A new check clears it (it is running again).
        var restarted = PositionHold()
        _ = restarted.startCheck(chapterId: 10)
        _ = restarted.leaving()
        _ = restarted.startCheck(chapterId: 10)
        #expect(!restarted.checkCutShort)
    }

    @Test func aLookUpIsNeverCheckedAgain() {
        var hold = PositionHold()
        hold.startLookup()
        _ = hold.startCheck(chapterId: 10)
        #expect(hold.leaving() == .discard)
        #expect(hold.takeCutShort() == false)
    }

    @Test func aLookUpsEndCountsOnlyOnceTheReaderHasMoved() {
        var hold = PositionHold()
        // Ordinary reading waits for nothing.
        #expect(hold.endCounts())
        hold.startLookup()
        // On screen as it opens, or after the app went to the passage.
        #expect(!hold.endCounts())
        // Leaving and coming back, or a position the app's own scroll reports, is no move.
        _ = hold.leaving()
        _ = hold.readerMoved(to: 90)
        #expect(!hold.endCounts())
        // Read aloud to its end.
        #expect(hold.endCounts(finished: true))
        hold.movedByHand()
        #expect(hold.endCounts())
        #expect(hold.lookup && hold.isHolding)

        // Taking the place of a reader that had moved (the layout was swapped).
        var replaced = PositionHold()
        replaced.startLookup(moved: true)
        #expect(replaced.lookup && replaced.endCounts())
        // The next chapter is read as usual.
        var next = PositionHold()
        next.startLookup()
        _ = next.moveOn()
        #expect(next.endCounts())
    }

    @Test func leavingALookUpDiscards() {
        var hold = PositionHold()
        hold.startLookup()
        #expect(hold.leaving() == .discard)
        #expect(hold.isHolding)
    }

    @Test func answeringResetsTheMoveBaseline() {
        var hold = offered(at: 40)
        _ = hold.readerMoved(to: 42)
        _ = hold.stay()
        #expect(hold.offerBaseline == nil)
        #expect(!hold.movedSinceOffer)
    }

    @Test func movingOnIsAnImplicitStayAndEndsTheCheck() {
        var offered = PositionHold()
        _ = offered.resolveCheck(offered.startCheck(chapterId: 10), offered: true)
        #expect(offered.moveOn() == .send)
        #expect(!offered.isHolding)

        var waiting = PositionHold()
        let round = waiting.startCheck(chapterId: 10)
        #expect(waiting.moveOn() == .send)
        #expect(!waiting.isCurrent(round))
        // The late answer for the chapter left behind changes nothing.
        #expect(waiting.resolveCheck(round, offered: true) == .keep)
        #expect(!waiting.offerShown)
    }

    @Test func reachingTheEndDismissesTheOffer() {
        var hold = PositionHold()
        _ = hold.resolveCheck(hold.startCheck(chapterId: 10), offered: true)
        #expect(hold.dismissOffer() == .send)
        #expect(!hold.isHolding)
    }

    @Test func newerCheckSupersedesAnOlderOne() {
        var hold = PositionHold()
        let first = hold.startCheck(chapterId: 10)
        let second = hold.startCheck(chapterId: 11)
        #expect(hold.resolveCheck(first, offered: true) == .keep) // stale: ignored
        #expect(!hold.offerShown)
        #expect(hold.isHolding)
        #expect(hold.resolveCheck(second, offered: false) == .send)
        #expect(hold.resolveCheck(second, offered: false) == .keep) // already ended
    }

    @Test func answeringWhileANewCheckWaitsKeepsHolding() {
        var hold = PositionHold()
        _ = hold.resolveCheck(hold.startCheck(chapterId: 10), offered: true)
        let round = hold.startCheck(chapterId: 10)
        #expect(hold.stay() == .keep)
        #expect(hold.isHolding)
        #expect(hold.resolveCheck(round, offered: false) == .send)

        var discard = PositionHold()
        _ = discard.resolveCheck(discard.startCheck(chapterId: 10), offered: true)
        _ = discard.startCheck(chapterId: 10)
        #expect(discard.goToLatest() == .discard)
        #expect(discard.isHolding)
    }

    @Test func checkFailingAfterAnOfferStillShownKeepsHolding() {
        var hold = PositionHold()
        _ = hold.resolveCheck(hold.startCheck(chapterId: 10), offered: true)
        #expect(hold.resolveCheck(hold.startCheck(chapterId: 10), offered: false) == .keep)
        #expect(hold.offerShown)
    }

    @Test func recheckAfterAMinuteInTheBackground() {
        let left = Date(timeIntervalSince1970: 1_800_000_000)
        #expect(!LatestPosition.shouldRecheck(backgroundedAt: nil, now: left))
        #expect(!LatestPosition.shouldRecheck(backgroundedAt: left, now: left.addingTimeInterval(59.9)))
        #expect(LatestPosition.shouldRecheck(backgroundedAt: left, now: left.addingTimeInterval(60)))
        #expect(LatestPosition.shouldRecheck(backgroundedAt: left, now: left.addingTimeInterval(3_600)))
    }

    @Test func unsentWriteCountsOnlyForItsOwnChapter() {
        func write(_ kind: PendingWrite.Kind) -> PendingWrite {
            PendingWrite(id: UUID(), kind: kind, recordedAt: Date(), novelId: 4)
        }
        let writes = [
            write(.progress(chapterId: 1, progress: 30, read: false)),
            write(.setRead(chapterId: 2, read: false)),
            write(.bulkRead(.upTo(3, novelId: 4, read: true))),
        ]
        #expect(PendingWrite.containsChapterWrite(writes, chapterId: 1))
        #expect(PendingWrite.containsChapterWrite(writes, chapterId: 2))
        #expect(!PendingWrite.containsChapterWrite(writes, chapterId: 3)) // bulk marking doesn't count
        #expect(!PendingWrite.containsChapterWrite(writes, chapterId: 9))
        #expect(!PendingWrite.containsChapterWrite([], chapterId: 1))
    }
}

@Suite("Device identity")
struct DeviceIdentityTests {
    private func freshDefaults() throws -> (UserDefaults, String) {
        let suite = "novarr-tests-\(UUID().uuidString)"
        return (try #require(UserDefaults(suiteName: suite)), suite)
    }

    @Test func idIsStableAcrossLaunches() throws {
        let (defaults, suite) = try freshDefaults()
        defer { defaults.removePersistentDomain(forName: suite) }
        let first = DeviceIdentity.loadOrCreate(defaults: defaults, name: "iPhone")
        // A relaunch reads the same defaults domain from a new instance.
        let relaunched = try #require(UserDefaults(suiteName: suite))
        let second = DeviceIdentity.loadOrCreate(defaults: relaunched, name: "iPhone")
        #expect(first.id == second.id)
        #expect(first.id.hasPrefix("i_"))
        #expect(DeviceIdentity.isValidID(first.id))
    }

    @Test func invalidStoredIdIsReplaced() throws {
        let (defaults, suite) = try freshDefaults()
        defer { defaults.removePersistentDomain(forName: suite) }
        defaults.set("bad id!", forKey: DeviceIdentity.idDefaultsKey)
        let identity = DeviceIdentity.loadOrCreate(defaults: defaults, name: "iPad")
        #expect(identity.id != "bad id!")
        #expect(DeviceIdentity.isValidID(identity.id))
        #expect(defaults.string(forKey: DeviceIdentity.idDefaultsKey) == identity.id)
    }

    @Test func generatedIdsAreUniqueAndValid() {
        let ids = (0..<50).map { _ in DeviceIdentity.makeID() }
        #expect(Set(ids).count == 50)
        #expect(ids.allSatisfy { DeviceIdentity.isValidID($0) && $0.count <= 64 && $0.count >= 8 })
        #expect(!DeviceIdentity.isValidID("short"))
        #expect(!DeviceIdentity.isValidID(String(repeating: "a", count: 65)))
        #expect(DeviceIdentity.isValidID("k_8f3a-B_9"))
    }

    @Test func nameFromIdiom() {
        #expect(DeviceIdentity.name(isPad: false, onMac: false) == "iPhone")
        #expect(DeviceIdentity.name(isPad: true, onMac: false) == "iPad")
        #expect(DeviceIdentity.name(isPad: true, onMac: true) == "Mac")
        #expect(DeviceIdentity.name(isPad: false, onMac: true) == "Mac")
    }

    @Test func everyWriteCarriesDeviceHeadersIncludingReplays() async {
        let seen = HeaderLog()
        let device = DeviceIdentity(id: "i_testDevice01", name: "iPad")
        let client = StubURLProtocol.client(device: device) { request, _ in
            seen.append(path: request.url?.path ?? "",
                        id: request.value(forHTTPHeaderField: "X-Novarr-Device"),
                        name: request.value(forHTTPHeaderField: "X-Novarr-Device-Name"))
            return (200, Data(#"{"success":true}"#.utf8))
        }
        let file = temporaryFile()
        let offline = WriteQueue(fileURL: file)
        await offline.enqueue(.progress(chapterId: 7, progress: 42, read: false), novelId: 1)
        await offline.enqueue(.setRead(chapterId: 8, read: true), novelId: 1)
        await offline.enqueue(.bulkRead(.upTo(9, novelId: 1, read: true)), novelId: 1)

        // Replayed after a relaunch, from the persisted queue.
        let outcome = await WriteQueue(fileURL: file).flush(using: client)
        #expect(outcome == .drained(sent: 3, dropped: 0))
        let entries = seen.entries
        #expect(entries.count == 3)
        #expect(entries.allSatisfy { $0.id == "i_testDevice01" && $0.name == "iPad" })
    }

    @Test func clientWithoutDeviceSendsNoHeaders() async throws {
        let seen = HeaderLog()
        let client = StubURLProtocol.client { request, _ in
            seen.append(path: "", id: request.value(forHTTPHeaderField: "X-Novarr-Device"), name: nil)
            return (200, Data("{}".utf8))
        }
        try await client.send(.setRead(chapterId: 1, read: true), age: 0)
        #expect(seen.entries.first?.id == nil)
    }
}

private final class HeaderLog: @unchecked Sendable {
    struct Entry { var path: String; var id: String?; var name: String? }
    private let lock = NSLock()
    private var _entries: [Entry] = []
    var entries: [Entry] { lock.withLock { _entries } }
    func append(path: String, id: String?, name: String?) {
        lock.withLock { _entries.append(Entry(path: path, id: id, name: name)) }
    }
}

@Suite("Furthest place")
struct FurthestPlaceTests {
    static let me = LatestPositionTests.me
    static let at = LatestPositionTests.at

    /// Another device's furthest place: chapter 20 at 40%, ahead of here.
    static func furthest(chapter: Int = 20, progress: Int? = 40, device: String? = "b_boox1234",
                         at: Date? = at, ahead: Bool = true) -> ReadingPosition {
        ReadingPosition(chapterId: chapter, chapterLabel: "Chapter 21: The Gate", chapterNumber: "21",
                        progress: progress, downloaded: true, deviceId: device, deviceName: "Boox",
                        at: at, ageSeconds: 7200, ahead: ahead)
    }

    /// The latest write (whoever it was); only its presence matters here.
    static let latest = LatestPositionTests.position(chapter: 5, device: "b_boox1234")

    private func manual(_ furthest: ReadingPosition?, position: ReadingPosition? = latest,
                        chapter: Int = 10, local: Int? = nil, canOpen: Bool = true) -> LatestPosition.ManualOutcome {
        LatestPosition.manualFurthestDecision(position: position, furthest: furthest, chapterID: chapter,
                                              localProgress: local, canOpen: canOpen)
    }

    private func offer(_ furthest: ReadingPosition?, chapter: Int = 10, local: Int? = nil,
                       declinedAt: Date? = nil, canOpen: Bool = true) -> Bool {
        LatestPosition.shouldOfferFurthest(furthest: furthest, deviceID: Self.me, chapterID: chapter,
                                           localProgress: local, declinedAt: declinedAt, canOpen: canOpen)
    }

    // MARK: Jump to latest

    @Test func aheadInAnotherChapterGoes() {
        let target = Self.furthest()
        let result = manual(target, local: 80)
        #expect(result == LatestPosition.ManualOutcome(decision: .go, target: target))
    }

    @Test func goesEvenWhenThisDeviceWroteLast() {
        // The latest write is this device's own (an older chapter): the furthest still wins.
        let mine = LatestPositionTests.position(chapter: 10, device: Self.me)
        #expect(manual(Self.furthest(), position: mine).decision == .go)
    }

    @Test func behindIsOwn() {
        // The Boox opened an older chapter and wrote last: never backwards.
        let result = manual(Self.furthest(chapter: 5, ahead: false))
        #expect(result == LatestPosition.ManualOutcome(decision: .own))
        #expect(LatestPosition.manualMessage(result.decision, position: result.target)
                == "You're already at the furthest place you've read.")
    }

    @Test func nothingFurtherFromAnotherDeviceIsOwn() {
        #expect(manual(nil).decision == .own)
    }

    @Test(arguments: [
        // (their progress, my progress, decision)
        (40 as Int?, 40 as Int?, LatestPosition.ManualDecision.own),
        (41, 40, .own),        // within 1 point
        (42, 40, .go),         // more than 1 point on
        (2, nil, .go),         // I'm at the top
        (1, nil, .own),
        (nil, 30, .own),       // no percentage: nothing to go to
        (30, 60, .own),        // behind here (whatever `ahead` says)
    ])
    func sameChapter(theirs: Int?, mine: Int?, expected: LatestPosition.ManualDecision) {
        let result = manual(Self.furthest(chapter: 10, progress: theirs), chapter: 10, local: mine)
        #expect(result.decision == expected)
        if expected == .go { #expect(result.target?.chapterId == 10) }
    }

    @Test func notOpenableIsUnavailable() {
        let target = Self.furthest()
        let result = manual(target, canOpen: false)
        #expect(result == LatestPosition.ManualOutcome(decision: .unavailable, target: target))
    }

    @Test func nothingSavedAnywhere() {
        #expect(manual(nil, position: nil) == LatestPosition.ManualOutcome(decision: .nothingSaved))
    }

    // MARK: The prompt

    @Test func offeredWhenAheadElsewhere() {
        #expect(offer(Self.furthest()))
        #expect(offer(Self.furthest(chapter: 20, progress: nil)))
    }

    @Test func notOfferedWhenBehind() {
        #expect(!offer(Self.furthest(chapter: 5, ahead: false)))
        #expect(!offer(nil))
    }

    @Test func notOfferedOnceDeclined() {
        #expect(!offer(Self.furthest(), declinedAt: Self.at))
        #expect(!offer(Self.furthest(at: nil), declinedAt: Self.at))
        #expect(offer(Self.furthest(at: Self.at.addingTimeInterval(1)), declinedAt: Self.at))
    }

    @Test func notOfferedForThisOrAnUnknownDevice() {
        #expect(!offer(Self.furthest(device: Self.me)))
        #expect(!offer(Self.furthest(device: nil)))
    }

    @Test(arguments: [
        // (their progress, my progress, offer?)
        (44 as Int?, 40 as Int?, false),  // gap < 5
        (45, 40, true),
        (40, 45, false),                  // behind here
        (4, nil, false),
        (5, nil, true),
        (nil, 10, false),
    ])
    func sameChapterNeedsFivePointsOn(theirs: Int?, mine: Int?, expected: Bool) {
        #expect(offer(Self.furthest(chapter: 10, progress: theirs), chapter: 10, local: mine) == expected)
    }

    @Test func notOfferedWhenNotOpenable() {
        #expect(!offer(Self.furthest(), canOpen: false))
    }

    // MARK: Older servers (no `furthest` key)

    @Test func fallbackKeepsTheOldRules() throws {
        let envelope = try Fixture.decode(PositionEnvelope.self, json: #"""
        {"position":{"chapter_id":5,"progress":40,"device_id":"b_boox1234","age_seconds":60}}
        """#)
        #expect(!envelope.hasFurthest)
        // The old rules still offer and jump to the latest write, even backwards.
        #expect(LatestPosition.shouldOffer(position: envelope.position, deviceID: Self.me, chapterID: 10,
                                           localProgress: 80, localNewer: false, declinedAt: nil, canOpen: true))
        let outcome = LatestPosition.manualDecision(position: envelope.position, deviceID: Self.me, chapterID: 10,
                                                    localProgress: 80, localNewer: false, canOpen: true)
        #expect(outcome.decision == .go)
        #expect(outcome.target?.chapterId == 5)
    }
}
