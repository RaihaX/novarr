import Foundation
import Testing
@testable import Novarr

/// A book with several audiobooks: `audiobooks` on a novel payload, the older
/// server's single `audiobook`, the offline cache round trip and the Listen row labels.
@Suite("Audiobook parts")
struct AudiobookPartsTests {
    static let collectionJSON = """
        {"id": 7, "name": "Skyward Flight: the Collection", "medium": "book",
         "audiobook": {"id": 12, "duration_ms": 21600000},
         "audiobooks": [
           {"id": 12, "duration_ms": 21600000, "title": "Sunreach", "series_index": 1.0},
           {"id": 14, "duration_ms": 23400000, "title": "ReDawn", "series_index": 2.0},
           {"id": 13, "duration_ms": 25200000, "title": "Evershore", "series_index": null, "future": true}
         ]}
        """

    @Test func severalAudiobooksDecodeInTheServersOrder() throws {
        let novel = try Fixture.decode(NovelSummary.self, json: Self.collectionJSON)
        #expect(novel.audiobookParts.map(\.id) == [12, 14, 13])
        #expect(novel.audiobookParts.map(\.title) == ["Sunreach", "ReDawn", "Evershore"])
        #expect(novel.audiobookParts.map(\.seriesIndex) == [1.0, 2.0, nil])
        #expect(novel.audiobookParts[1].durationMs == 23_400_000)
        #expect(novel.audiobook?.id == 12)
        #expect(novel.hasAudiobook)
    }

    @Test func anEmptyListMeansNoAudiobook() throws {
        let novel = try Fixture.decode(NovelSummary.self,
                                       json: #"{"id": 7, "name": "B", "audiobook": null, "audiobooks": []}"#)
        #expect(novel.audiobookParts.isEmpty)
        #expect(!novel.hasAudiobook)
    }

    @Test func anOlderServerSendsOnlyTheOneAudiobook() throws {
        let one = try Fixture.decode(NovelSummary.self,
                                     json: #"{"id": 7, "name": "B", "audiobook": {"id": 12, "duration_ms": 1000}}"#)
        #expect(one.audiobookParts == [AudiobookRef(id: 12, durationMs: 1000)])
        #expect(one.audiobookParts.first?.title == nil)
        #expect(one.hasAudiobook)

        let none = try Fixture.decode(NovelSummary.self, json: #"{"id": 7, "name": "B"}"#)
        #expect(none.audiobookParts.isEmpty)
        #expect(!none.hasAudiobook)
    }

    @Test func oddShapesNeverBreakTheNovel() throws {
        let odd = try Fixture.decode(NovelSummary.self, json: """
            {"id": 7, "name": "B", "audiobook": {"id": 12},
             "audiobooks": [{"id": 12, "title": null, "series_index": "2.5"}, {"title": "no id"}, "nonsense"]}
            """)
        #expect(odd.audiobookParts.map(\.id) == [12])
        #expect(odd.audiobookParts[0].title == nil)
        #expect(odd.audiobookParts[0].seriesIndex == 2.5)

        let wrongType = try Fixture.decode(NovelSummary.self,
                                           json: #"{"id": 7, "audiobook": {"id": 12}, "audiobooks": "x"}"#)
        #expect(wrongType.audiobookParts.map(\.id) == [12])
    }

    @Test func theOfflineCacheKeepsTheList() throws {
        let novel = try Fixture.decode(NovelSummary.self, json: Self.collectionJSON)
        let data = try JSONCoding.encoder().encode([novel])
        let again = try JSONCoding.decoder().decode([NovelSummary].self, from: data)
        #expect(again == [novel])
        #expect(again[0].audiobookParts.map(\.title) == ["Sunreach", "ReDawn", "Evershore"])
        #expect(again[0].audiobookParts.map(\.seriesIndex) == [1.0, 2.0, nil])

        // A library cached before this version has no `audiobooks`: its one audiobook still shows.
        var old = makeNovel(id: 3, name: "Old")
        old.audiobook = AudiobookRef(id: 9, durationMs: 60_000)
        var object = try #require(JSONSerialization.jsonObject(with: JSONCoding.encoder().encode(old)) as? [String: Any])
        object.removeValue(forKey: "audiobooks")
        let fromOldCache = try JSONCoding.decoder().decode(
            NovelSummary.self, from: JSONSerialization.data(withJSONObject: object))
        #expect(fromOldCache.audiobookParts.map(\.id) == [9])
    }

    @Test func rowLabels() {
        #expect(AudiobookRef.partLabel(title: "Sunreach", durationMs: 21_600_000, position: 1) == "Sunreach · 6 h")
        #expect(AudiobookRef.partLabel(title: "ReDawn", durationMs: 23_400_000, position: 2) == "ReDawn · 6 h 30 min")
        #expect(AudiobookRef.partLabel(title: "Evershore", durationMs: 0, position: 3) == "Evershore")
        #expect(AudiobookRef.partLabel(title: nil, durationMs: 2_700_000, position: 2) == "Part 2 · 45 min")
        #expect(AudiobookRef.partLabel(title: "  ", durationMs: 0, position: 3) == "Part 3")
        #expect(AudiobookRef.partLabel(title: " Sunreach\n", durationMs: 0, position: 1) == "Sunreach")
    }

    @Test func rowAccessibilityLabels() {
        #expect(AudiobookRef.partAccessibilityLabel(title: "Evershore", durationMs: 0, position: 3) == "Listen to Evershore")
        #expect(AudiobookRef.partAccessibilityLabel(title: nil, durationMs: 0, position: 2) == "Listen to Part 2")
        let spoken = AudiobookRef.partAccessibilityLabel(title: "Sunreach", durationMs: 21_600_000, position: 1)
        #expect(spoken.hasPrefix("Listen to Sunreach, 6"))
    }
}
