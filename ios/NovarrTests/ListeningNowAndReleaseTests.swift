import Foundation
import Testing
@testable import Novarr

/// Stats' "Listening now" (`listening_now`) and requests for titles that are
/// not out yet (`release_date`, `unreleased`).
@Suite("Listening now and unreleased requests")
struct ListeningNowAndReleaseTests {
    // Listening now: decoding

    @Test func listeningNowDecodes() throws {
        let stats = try Fixture.decode(ReadingStats.self, json: """
        {"range":30,"listening_now":[
          {"audiobook_id":4,"title":"Dune","author":"Frank Herbert","novel_id":12,"position_ms":16080000,
           "duration_ms":21060000,"percent":76,"speed":1.8,"updated_at":"2026-11-30T20:00:00Z"},
          {"audiobook_id":"9","title":"Emma","author":null,"novel_id":null,"position_ms":1000,"duration_ms":0,
           "percent":"0","speed":1,"updated_at":"2026-11-29T20:00:00Z"}
        ]}
        """)
        #expect(stats.listeningNow.count == 2)
        let dune = stats.listeningNow[0]
        #expect(dune == StatsListeningNow(audiobookId: 4, title: "Dune", author: "Frank Herbert", novelId: 12,
                                          positionMs: 16_080_000, durationMs: 21_060_000, percent: 76, speed: 1.8,
                                          updatedAt: "2026-11-30T20:00:00Z"))
        #expect(stats.listeningNow[1].audiobookId == 9)
        #expect(stats.listeningNow[1].author == nil)
        // Listening to something is not an empty screen.
        #expect(!stats.isEmpty)
    }

    @Test func listeningNowEmptyOrAbsentIsNothing() throws {
        #expect(try Fixture.decode(ReadingStats.self, json: #"{"range":30,"listening_now":[]}"#).listeningNow.isEmpty)
        #expect(try Fixture.decode(ReadingStats.self, json: #"{"range":30}"#).listeningNow.isEmpty)
        #expect(try Fixture.decode(ReadingStats.self, json: #"{"range":30,"listening_now":null}"#).listeningNow.isEmpty)
        #expect(try Fixture.decode(ReadingStats.self, json: #"{"range":30,"listening_now":"soon"}"#).listeningNow.isEmpty)
    }

    @Test func aMalformedItemIsDroppedNotFatal() throws {
        let stats = try Fixture.decode(ReadingStats.self, json: """
        {"range":30,"listening_now":[{"title":"No id"},"junk",{"audiobook_id":3,"title":"Kept","percent":150,"speed":0}]}
        """)
        #expect(stats.listeningNow.map(\.audiobookId) == [3])
        #expect(stats.listeningNow[0].percent == 99)
        #expect(stats.listeningNow[0].speed == 1)
    }

    @Test func listeningNowSurvivesTheCache() throws {
        let stats = ReadingStats(listeningNow: [StatsListeningNow(audiobookId: 4, title: "Dune", positionMs: 1, durationMs: 2,
                                                                  percent: 50, speed: 1.25)])
        let data = try JSONCoding.encoder().encode(stats)
        #expect(try JSONCoding.decoder().decode(ReadingStats.self, from: data).listeningNow == stats.listeningNow)
    }

    // Listening now: the lines

    @Test func theProgressLine() {
        let item = StatsListeningNow(audiobookId: 1, positionMs: (4 * 60 + 28) * 60_000, durationMs: (5 * 60 + 51) * 60_000,
                                     percent: 76, speed: 1.8)
        #expect(StatsFormat.listeningProgress(item) == "4 h 28 min of 5 h 51 min · 76%")
        #expect(abs(StatsFormat.listeningFraction(item) - Double(268) / Double(351)) < 0.0001)
        // No known length: where it is and the percent.
        let unknown = StatsFormat.listeningProgress(StatsListeningNow(audiobookId: 1, positionMs: 45 * 60_000, percent: 12))
        #expect(unknown == "45 min · 12%")
    }

    @Test func theRestTakesLineOnlyAtAnotherSpeed() {
        // 83 minutes of book left at 1.8×: about 46 minutes.
        let fast = StatsListeningNow(audiobookId: 1, positionMs: (4 * 60 + 28) * 60_000, durationMs: (5 * 60 + 51) * 60_000,
                                     percent: 76, speed: 1.8)
        #expect(StatsFormat.listeningRest(fast) == "At 1.8× the rest takes about 46 min.")
        var slow = fast
        slow.speed = 0.75
        #expect(StatsFormat.listeningRest(slow) == "At 0.75× the rest takes about 1 h 51 min.")
        var normal = fast
        normal.speed = 1
        #expect(StatsFormat.listeningRest(normal) == nil)
        // Nothing left, or no length: no line.
        #expect(StatsFormat.listeningRest(StatsListeningNow(audiobookId: 1, positionMs: 10, durationMs: 10, speed: 2)) == nil)
        #expect(StatsFormat.listeningRest(StatsListeningNow(audiobookId: 1, positionMs: 10, durationMs: 0, speed: 2)) == nil)
    }

    // Unreleased requests

    @Test func releaseFieldsDecode() throws {
        let due = try Fixture.decode(ReaderRequest.self, json: #"{"id":1,"status":"pending","release_date":"2027-03-12","unreleased":true}"#)
        #expect(due.releaseDate == "2027-03-12")
        #expect(due.unreleased)
        let old = try Fixture.decode(ReaderRequest.self, json: #"{"id":2,"status":"pending"}"#)
        #expect(old.releaseDate == nil)
        #expect(!old.unreleased)
        let odd = try Fixture.decode(ReaderRequest.self, json: #"{"id":3,"release_date":null,"unreleased":"1"}"#)
        #expect(odd.releaseDate == nil)
        #expect(odd.unreleased)
    }

    @Test func theNotOutYetLine() {
        let gb = Locale(identifier: "en_GB")
        let due = ReaderRequest(id: 1, status: "pending", releaseDate: "2027-03-12", unreleased: true)
        #expect(Requests.unreleasedLine(due, locale: gb) == "Not out yet · out 12 Mar 2027")
        // No date (or one that can't be read): just "Not out yet".
        #expect(Requests.unreleasedLine(ReaderRequest(id: 2, status: "pending", unreleased: true), locale: gb) == "Not out yet")
        #expect(Requests.unreleasedLine(ReaderRequest(id: 3, status: "pending", releaseDate: "March", unreleased: true),
                                        locale: gb) == "Not out yet")
        // Released, or no longer pending: nothing.
        #expect(Requests.unreleasedLine(ReaderRequest(id: 4, status: "pending", releaseDate: "2020-01-01"), locale: gb) == nil)
        #expect(Requests.unreleasedLine(ReaderRequest(id: 5, status: "approved", releaseDate: "2027-03-12", unreleased: true),
                                        locale: gb) == nil)
        // The month in the device's language; the day never shifts with the time zone.
        #expect(Requests.releaseDay("2027-01-01", locale: Locale(identifier: "fr_FR"))?.hasPrefix("1 janv") == true)
    }
}
