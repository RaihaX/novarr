import Foundation
import SwiftUI
import Testing
import UIKit
@testable import Novarr

/// An author's page: the answer, its wording, its rows, what an Add changes, and the calls.
@Suite("Author's page")
struct AuthorPageTests {
    static let fullJSON = """
        {"author": {"name": "Ada Wren", "key": "ada wren"}, "also": ["Bo Lark"],
         "catalogue": {"state": "found", "name": "A. Wren", "url": "https://hardcover.app/authors/the-author",
                       "checked_at": "2026-12-24T10:00:00+00:00", "linked_by_owner": false},
         "can_add": true, "add_all_spacing_minutes": 45,
         "library": [{"key": "sea", "name": "Sea", "held": 1, "listed": 3, "known": true, "works": 1, "theirs": 1,
                      "description": "Salt.", "completed": false, "cover_url": null, "hardcover_name": "Sea Saga"}],
         "more": [{"hardcover_id": 92, "name": "Anthology", "url": "https://hardcover.app/series/series-92", "description": null,
                   "books_count": 5, "completed": null, "years": [2010, 2012], "cover_url": null, "held": 1, "missing": 3, "to_add": 2,
                   "entries": [
                     {"position": 1, "title": "Tide", "authors": ["Ada Wren"], "year": 2010, "cover_url": null, "in_library": true, "novel_id": 12, "wanted": null},
                     {"position": 2, "title": "Undertow", "authors": ["Cy Finch", "Ada Wren"], "year": 2011, "cover_url": "https://covers.example/2.jpg", "in_library": false, "novel_id": null, "wanted": null},
                     {"position": 2.5, "title": "Ebb", "authors": [], "year": null, "cover_url": null, "in_library": false, "novel_id": null, "wanted": true},
                     {"position": null, "title": "Drift", "authors": ["Ada Wren"], "year": 2012, "cover_url": null, "in_library": false, "novel_id": null, "wanted": null}]}],
         "minor": [{"hardcover_id": 93, "name": "Oddments", "url": null, "description": "Bits.", "books_count": 1, "completed": true,
                    "years": null, "cover_url": null, "held": 0, "missing": 1, "to_add": 1,
                    "entries": [{"position": 1, "title": "Scrap", "authors": ["Ada Wren"], "year": null, "cover_url": null, "in_library": false, "novel_id": null, "wanted": null}]}]}
        """

    private static func answer(_ json: String) throws -> AuthorCatalogueAnswer {
        try Fixture.decode(AuthorCatalogueAnswer.self, json: json)
    }

    private static func page(_ json: String = fullJSON) throws -> AuthorPage.Page {
        AuthorPage.page(try answer(json), asked: " Asked For ")
    }

    private static func held(_ have: Int, of listed: Int, known: Bool = true, theirs: Int? = nil,
                             complete: Bool = false, hardcoverName: String? = nil) -> AuthorPage.Held {
        AuthorPage.Held(id: "id", series: AuthorSeries(key: "sea", name: "Sea", held: have, listed: listed, known: known,
                                                       works: have, theirs: theirs ?? have),
                        complete: complete, hardcoverName: hardcoverName)
    }

    // MARK: The answer

    @Test func decodesTheFullAnswer() throws {
        let page = try Self.page()
        #expect(page.name == "Ada Wren")
        #expect(page.also == ["Bo Lark"])
        #expect(page.state == .found)
        #expect(page.catalogueName == "A. Wren")
        #expect(page.catalogueURL?.absoluteString == "https://hardcover.app/authors/the-author")
        #expect(page.canAdd)
        // Fields an older server doesn't send.
        #expect(!page.uncertain && page.addAllNote == nil)
        #expect(page.more[0].inSets == 0 && page.more[0].entries.allSatisfy { $0.inSet == nil })

        let sea = try #require(page.library.first)
        #expect(sea.series == AuthorSeries(key: "sea", name: "Sea", held: 1, listed: 3, known: true, works: 1, theirs: 1))
        #expect(sea.description == "Salt.")
        #expect(!sea.complete && sea.coverURL == nil)

        let card = try #require(page.more.first)
        #expect(card.hardcoverID == 92)
        #expect(card.years == AuthorPage.Years(from: 2010, until: 2012))
        #expect(!card.complete)
        #expect(card.held == 1 && card.missing == 3 && card.toAdd == 2)
        #expect(card.entries.map(\.number) == ["1", "2", "2.5", nil])
        #expect(card.entries[0].novelID == 12)
        #expect(card.entries.map(\.asked) == [nil, nil, "On the wanted list", nil])
        // Looked for by its first author, or the page's when it names none.
        #expect(card.entries.map(\.author) == ["Ada Wren", "Cy Finch", "Ada Wren", "Ada Wren"])

        let minor = try #require(page.minor.first)
        #expect(minor.complete && minor.years == nil && minor.url == nil)
    }

    @Test func theSavedCopyReadsBackTheSame() throws {
        let answer = try Self.answer(Self.fullJSON)
        let again = try JSONCoding.decoder().decode(AuthorCatalogueAnswer.self, from: JSONCoding.encoder().encode(answer))
        #expect(again == answer)
    }

    @Test func looseAndWrongTypedFieldsNeverFailTheAnswer() throws {
        let page = try Self.page("""
            {"author": "Ada", "also": ["Bo Lark", " ", {"x": 1}, null, "Bo Lark"], "catalogue": {"state": 5, "url": "javascript:alert(1)"},
             "can_add": 1, "add_all_note": {"x": 1},
             "library": [{"key": 7, "name": "Sea", "held": "2", "listed": {"n": 1}, "known": true}, {"held": 3}, "sea"],
             "more": [{"hardcover_id": "92", "name": "Anthology", "url": "ftp://x", "years": "2010", "completed": "perhaps",
                       "entries": [{"title": "Tide", "position": "x", "year": [], "authors": "Ada", "in_library": "true", "novel_id": "12", "wanted": "maybe"},
                                   {"title": " "}, 4, {"title": "Undertow", "authors": [null, "Cy Finch"]}]},
                      {"hardcover_id": 1}, null],
             "minor": {"a": 1}}
            """)
        #expect(page.name == "Asked For")
        #expect(page.also == ["Bo Lark"])
        #expect(page.state == .off)
        #expect(page.catalogueURL == nil)
        #expect(page.canAdd)
        #expect(page.addAllNote == nil)
        #expect(page.library.map(AuthorPage.libraryLine) == ["2 books"])
        #expect(page.more.count == 1)
        let card = try #require(page.more.first)
        #expect(card.hardcoverID == 92)
        #expect(card.url == nil && card.years == nil && !card.complete)
        #expect(card.entries.map(\.title) == ["Tide", "Undertow"])
        #expect(card.entries[0].inLibrary && card.entries[0].novelID == 12)
        #expect(card.entries[0].number == nil && card.entries[0].year == nil && card.entries[0].asked == nil)
        #expect(card.entries[1].author == "Cy Finch")
        // The figures left out are counted from the books.
        #expect(card.held == 1 && card.missing == 1 && card.toAdd == 1)
        #expect(page.minor.isEmpty)
    }

    @Test func missingFieldsReadAsNothing() throws {
        let empty = try Self.page("{}")
        #expect(empty.name == "Asked For")
        #expect(empty.state == .off && !empty.canAdd && !empty.uncertain && empty.addAllNote == nil)
        #expect(empty.also.isEmpty && empty.library.isEmpty && empty.more.isEmpty && empty.minor.isEmpty)
        #expect(AuthorPage.rows(empty, expanded: [], minorShown: false).isEmpty)
    }

    /// Five books: one held, two in a set (one without a title), one asked for, one missing.
    static let setsJSON = """
        {"author": {"name": "Ada Wren"}, "can_add": true, "add_all_note": " It costs little. ",
         "catalogue": {"state": "found", "uncertain": true},
         "more": [{"hardcover_id": 92, "name": "Anthology", "years": [2010, 2014], "completed": true,
                   "held": 1, "missing": 4, "in_sets": 2, "to_add": 1,
                   "entries": [{"title": "Tide", "in_library": true, "novel_id": 12, "in_set": null},
                               {"title": "Undertow", "in_set": {"novel_id": 40, "title": " Sea Omnibus "}},
                               {"title": "Ebb", "in_set": {"novel_id": 41, "title": " "}},
                               {"title": "Drift", "wanted": true},
                               {"title": "Foam"}]}]}
        """

    @Test func readsTheUncertainAuthorTheNoteAndTheSets() throws {
        let page = try Self.page(Self.setsJSON)
        #expect(page.uncertain)
        #expect(page.addAllNote == "It costs little.")
        let card = page.more[0]
        #expect(card.inSets == 2)
        #expect(card.entries.map(\.inSet) == [nil, AuthorPage.HeldSet(novelID: 40, title: "Sea Omnibus"),
                                              AuthorPage.HeldSet(novelID: 41, title: nil), nil, nil])
        let blank = try Self.page(Self.setsJSON.replacingOccurrences(of: " It costs little. ", with: "  "))
        #expect(blank.addAllNote == nil)
        let answer = try Self.answer(Self.setsJSON)
        #expect(try JSONCoding.decoder().decode(AuthorCatalogueAnswer.self, from: JSONCoding.encoder().encode(answer)) == answer)
    }

    @Test func aMalformedSetIsNone() throws {
        for sent in [#""Sea Omnibus""#, "[1]", "5", "true"] {
            let page = try Self.page(#"{"more": [{"name": "Anthology", "entries": [{"title": "Tide", "in_set": \#(sent)}]}]}"#)
            #expect(page.more.first?.entries.map(\.title) == ["Tide"])
            #expect(page.more.first?.entries.first?.inSet == nil && page.more.first?.inSets == 0)
        }
    }

    /// As Android and the Kindle: an object is a set, whatever is readable in it.
    @Test func aSetWithNothingReadableIsStillASet() throws {
        for sent in ["{}", #"{"novel_id": [], "title": {}}"#] {
            let page = try Self.page(#"{"more": [{"name": "Anthology", "entries": [{"title": "Tide", "in_set": \#(sent)}]}]}"#)
            let entry = try #require(page.more.first?.entries.first)
            #expect(entry.inSet == AuthorPage.HeldSet(novelID: nil, title: nil))
            #expect(AuthorPage.setNote(entry) == "In a set you have" && page.more.first?.inSets == 1)
        }
    }

    @Test func figuresLeftOutAreCountedWithoutTheSets() throws {
        let json = Self.setsJSON.replacingOccurrences(of: #""held": 1, "missing": 4, "in_sets": 2, "to_add": 1,"#, with: "")
        #expect(json != Self.setsJSON)
        let card = try Self.page(json).more[0]
        #expect(card.held == 1 && card.missing == 4 && card.inSets == 2 && card.toAdd == 1)
        let negative = Self.setsJSON.replacingOccurrences(of: #""in_sets": 2"#, with: #""in_sets": -2"#)
        #expect(try Self.page(negative).more[0].inSets == 0)
    }

    @Test func uncertainOnlyWhenTheAuthorIsFound() throws {
        #expect(try AuthorPage.uncertainLine(Self.page(Self.setsJSON))
                == "Hardcover's author was picked by name alone and may be another writer of that name.")
        #expect(try AuthorPage.uncertainLine(Self.page()) == nil)
        for state in ["looking", "none", "hidden", "off"] {
            let page = try Self.page(Self.setsJSON.replacingOccurrences(of: #""found""#, with: "\"\(state)\""))
            #expect(!page.uncertain && AuthorPage.uncertainLine(page) == nil)
        }
    }

    // MARK: Rows

    private static func kind(_ row: AuthorPage.Row) -> String {
        switch row {
        case .heading(let text): text
        case .library(let held, let first): "library \(held.series.name) \(first)"
        case .series(let card, let first): "series \(card.name) \(first)"
        case .books(_, let expanded): "books \(expanded)"
        case .book(_, let entry): entry.title
        case .addAll: "add all"
        case .addAllOff: "add all off"
        case .minor(let count, let expanded): "minor \(count) \(expanded)"
        }
    }

    @Test func booksAndMinorSeriesShowOnlyWhenOpened() throws {
        let page = try Self.page()
        let folded = AuthorPage.rows(page, expanded: [], minorShown: false)
        #expect(folded.map(Self.kind) == ["In the library", "library Sea true", "More on Hardcover", "series Anthology true",
                                          "books false", "add all", "minor 1 false"])
        let open = AuthorPage.rows(page, expanded: [page.more[0].id], minorShown: true)
        #expect(open.map(Self.kind) == ["In the library", "library Sea true", "More on Hardcover", "series Anthology true",
                                        "books true", "Tide", "Undertow", "Ebb", "Drift", "add all",
                                        "minor 1 true", "series Oddments true", "books false", "add all"])
        #expect(Set(open.map(\.id)).count == open.count)
    }

    @Test func rowIDsAreUniqueEvenWhenTheServerRepeatsItselfAndTheSameAfterAReload() throws {
        var answer = try Self.answer(Self.fullJSON)
        answer.library += answer.library
        answer.more += answer.more
        answer.minor = answer.more
        let twice = AuthorPage.page(answer, asked: "x")
        let ids = AuthorPage.rows(twice, expanded: Set((twice.more + twice.minor).map(\.id)), minorShown: true).map(\.id)
        #expect(Set(ids).count == ids.count)
        #expect(try Self.page().more[0].entries.map(\.id) == Self.page().more[0].entries.map(\.id))
    }

    @Test func addAllIsTheOwnersWhileSomethingIsLeftToAdd() throws {
        func offered(_ page: AuthorPage.Page) -> Bool {
            AuthorPage.rows(page, expanded: [], minorShown: false).map(Self.kind).contains("add all")
        }
        var page = try Self.page()
        #expect(offered(page))
        page.more[0].toAdd = 0
        #expect(!offered(page))
        var reader = try Self.page()
        reader.canAdd = false
        #expect(!offered(reader))
        var unnumbered = try Self.page()
        unnumbered.more[0].hardcoverID = nil
        #expect(!offered(unnumbered))
    }

    @Test func addAllIsOffWhileTheAuthorIsUncertain() throws {
        func kinds(_ page: AuthorPage.Page) -> [String] {
            AuthorPage.rows(page, expanded: [], minorShown: false).map(Self.kind)
        }
        var page = try Self.page(Self.setsJSON)
        #expect(kinds(page) == ["More on Hardcover", "series Anthology true", "books false", "add all off"])
        #expect(AuthorPage.rows(page, expanded: [], minorShown: false).last?.id == "\(page.more[0].id)/all")
        #expect(AuthorPage.addAllOff == "Add all is off until the author is confirmed: open this author's page on the Novarr website and choose “This is the right author”.")
        var reader = page
        reader.canAdd = false
        #expect(kinds(reader) == ["More on Hardcover", "series Anthology true", "books false"])
        page.more[0].toAdd = 0
        #expect(kinds(page) == ["More on Hardcover", "series Anthology true", "books false"])
    }

    @Test func aBookInASetSaysSoAndKeepsItsButtons() throws {
        let entries = try Self.page(Self.setsJSON).more[0].entries
        #expect(entries.map(AuthorPage.setNote) == [nil, "In a set you have: Sea Omnibus", "In a set you have", nil, nil])
        #expect(AuthorPage.offer(entries[1], canAdd: true, requestsOffered: true) == .add)
        #expect(AuthorPage.offer(entries[1], canAdd: false, requestsOffered: true) == .request)
    }

    @Test func whatABookOffers() throws {
        let entries = try Self.page().more[0].entries
        let (tide, missing, ebb) = (entries[0], entries[1], entries[2])
        #expect(AuthorPage.offer(tide, canAdd: true, requestsOffered: true) == .said("In the library"))
        #expect(AuthorPage.offer(tide, canAdd: false, requestsOffered: false) == .said("In the library"))
        #expect(AuthorPage.offer(missing, canAdd: true, requestsOffered: true) == .add)
        #expect(AuthorPage.offer(ebb, canAdd: true, requestsOffered: true) == .said("On the wanted list"))
        #expect(AuthorPage.offer(missing, canAdd: false, requestsOffered: true) == .request)
        #expect(AuthorPage.offer(missing, canAdd: false, requestsOffered: false) == .nothing)
        let json = Self.fullJSON.replacingOccurrences(of: #""wanted": true"#, with: #""wanted": false"#)
        let waiting = try Self.page(json).more[0].entries[2]
        #expect(AuthorPage.offer(waiting, canAdd: true, requestsOffered: true) == .said("Waiting for review"))
    }

    @Test func requestsIsSearchedForTheTitleAndItsAuthor() throws {
        let entries = try Self.page().more[0].entries
        #expect(AuthorPage.query(entries[1]) == "Undertow Cy Finch")
        #expect(AuthorPage.query(entries[2]) == "Ebb Ada Wren")
    }

    // MARK: An Add

    @Test func anAddedBookSaysSoAndLeavesOneLessToAdd() throws {
        let page = try Self.page()
        let undertow = page.more[0].entries[1].id
        let after = AuthorPage.added(page, entryID: undertow, label: "Waiting for review")
        #expect(after.more[0].toAdd == 1)
        #expect(after.more[0].entries.map(\.asked) == [nil, "Waiting for review", "On the wanted list", nil])
        // Nothing else changed.
        var restored = after
        restored.more = page.more
        #expect(restored == page)
        // Said again, or for a book gone from the page: the same page.
        #expect(AuthorPage.added(after, entryID: undertow, label: "On the wanted list") == after)
        #expect(AuthorPage.added(page, entryID: "gone", label: "On the wanted list") == page)
    }

    @Test func leftToAddNeverGoesBelowNoneAndMinorSeriesCountToo() throws {
        var none = try Self.page()
        none.more[0].toAdd = 0
        #expect(AuthorPage.added(none, entryID: none.more[0].entries[1].id, label: nil).more[0].toAdd == 0)
        let page = try Self.page()
        let minor = AuthorPage.added(page, entryID: page.minor[0].entries[0].id, label: nil).minor[0]
        #expect(minor.toAdd == 0)
        #expect(minor.entries[0].asked == "On the wanted list")
    }

    @Test func addingASetsBookLeavesAsManyToAdd() throws {
        let page = try Self.page(Self.setsJSON)
        let entries = page.more[0].entries
        let set = AuthorPage.added(page, entryID: entries[1].id, label: nil).more[0]
        #expect(set.toAdd == 1 && set.entries[1].asked == "On the wanted list")
        let ordinary = AuthorPage.added(page, entryID: entries[4].id, label: nil).more[0]
        #expect(ordinary.toAdd == 0 && ordinary.entries[4].asked == "On the wanted list")
    }

    /// The server goes by title and author, whatever the series.
    @Test func anAddedBookIsMarkedInEverySeriesThatListsIt() throws {
        let page = try Self.page("""
            {"author": {"name": "Ada Wren"}, "can_add": true,
             "more": [{"hardcover_id": 1, "name": "Sea", "to_add": 2,
                       "entries": [{"title": "Été  Tide", "authors": ["Ada Wren"]}, {"title": "Foam"}]},
                      {"hardcover_id": 2, "name": "Anthology", "to_add": 3,
                       "entries": [{"title": " ete tide ", "authors": [" ADA WREN "]},
                                   {"title": "Été Tide", "authors": ["Bo Lark"]},
                                   {"title": "Été Tide", "wanted": false}, {"title": "Drift"}]},
                      {"hardcover_id": 3, "name": "Omnibus", "to_add": 1,
                       "entries": [{"title": "Été Tide", "in_set": {"novel_id": 40}}, {"title": "Ebb"}]}],
             "minor": [{"hardcover_id": 4, "name": "Oddments", "to_add": 1, "entries": [{"title": "ÉTÉ TIDE"}]},
                       {"hardcover_id": 5, "name": "Held", "to_add": 0,
                        "entries": [{"title": "Été Tide", "in_library": true}]}]}
            """)
        let after = AuthorPage.added(page, entryID: page.more[0].entries[0].id, label: "Asked")
        #expect(after.more[0].entries.map(\.asked) == ["Asked", nil])
        // Not Bo Lark's book of that title, nor the one asked for before.
        #expect(after.more[1].entries.map(\.asked) == ["Asked", nil, "Waiting for review", nil])
        #expect(after.more[2].entries.map(\.asked) == ["Asked", nil])
        #expect(after.minor.flatMap(\.entries).map(\.asked) == ["Asked", nil])
        // A set's book was never counted.
        #expect(after.more.map(\.toAdd) == [1, 2, 1])
        #expect(after.minor.map(\.toAdd) == [0, 0])
        // Bo Lark's marks its own row only.
        let other = AuthorPage.added(page, entryID: page.more[1].entries[1].id, label: "Asked")
        #expect(other.more.map(\.toAdd) == [2, 2, 1] && other.minor == page.minor)
    }

    // MARK: Wording

    @Test func theTotalsLine() throws {
        let page = try Self.page()
        #expect(AuthorPage.totals(page) == "1 series in the library · 2 more on Hardcover")
        var none = page
        none.more = []
        none.minor = []
        #expect(AuthorPage.totals(none) == "1 series in the library")
        var hidden = page
        hidden.state = .hidden
        #expect(AuthorPage.totals(hidden) == "1 series in the library")
        var many = page
        many.library = []
        many.more = Array(repeating: page.more[0], count: 1199)
        #expect(AuthorPage.totals(many) == "0 series in the library · \(1200.formatted()) more on Hardcover")
    }

    @Test func theNoteAboutHardcoversList() throws {
        func note(_ state: String, name: String = "null") throws -> String? {
            AuthorPage.stateNote(try Self.page(#"{"author": {"name": "Ada Wren"}, "catalogue": {"state": "\#(state)", "name": \#(name)}}"#))
        }
        #expect(try note("found", name: #""A. Wren""#) == "Series list from Hardcover: A. Wren")
        #expect(try note("found") == "Series list from Hardcover: Ada Wren")
        #expect(try note("looking") == "Looking this author up on Hardcover. Pull down to refresh in a minute.")
        #expect(try note("none") == "Hardcover lists no series for this author.")
        #expect(try note("hidden") == nil)
        #expect(try note("off") == nil)
        #expect(try note("something new") == nil)
    }

    @Test func theLibraryLine() throws {
        let sea = try Self.page().library[0]
        #expect(AuthorPage.libraryLine(sea) == "1 of 3 · “Sea Saga” on Hardcover")
        #expect(AuthorPage.spokenLibraryLine(sea) == "1 of 3 in your library, “Sea Saga” on Hardcover")
        #expect(AuthorPage.libraryLine(Self.held(1, of: 1, known: false)) == "1 book")
        #expect(AuthorPage.libraryLine(Self.held(3, of: 9, theirs: 1, complete: true, hardcoverName: "Sea Saga"))
                == "3 of 9 · 1 by this author · Complete · “Sea Saga” on Hardcover")
    }

    @Test func theLineOfASeriesOnHardcover() throws {
        let page = try Self.page()
        var card = page.more[0]
        #expect(AuthorPage.moreLine(card, canAdd: true) == "1 of 4 in the library · 1 asked for · 2010–2012")
        #expect(AuthorPage.spokenMoreLine(card, canAdd: true) == "1 of 4 in the library, 1 asked for, 2010 to 2012")
        // What was asked for is the owner's to see.
        #expect(AuthorPage.moreLine(card, canAdd: false) == "1 of 4 in the library · 2010–2012")
        card.held = 0
        card.years = AuthorPage.Years(from: 2010, until: 2010)
        #expect(AuthorPage.moreLine(card, canAdd: false) == "4 books · none in the library · 2010")
        #expect(AuthorPage.moreLine(page.minor[0], canAdd: true) == "1 book · none in the library · Complete")
    }

    @Test func theLineAndAddAllLeaveTheSetsOut() throws {
        var card = try Self.page(Self.setsJSON).more[0]
        #expect(AuthorPage.moreLine(card, canAdd: true)
                == "1 of 5 in the library · 2 in a set of the library · 1 asked for · 2010–2014 · Complete")
        #expect(AuthorPage.spokenMoreLine(card, canAdd: true)
                == "1 of 5 in the library, 2 in a set of the library, 1 asked for, 2010 to 2014, Complete")
        #expect(AuthorPage.moreLine(card, canAdd: false)
                == "1 of 5 in the library · 2 in a set of the library · 2010–2014 · Complete")
        #expect(AuthorPage.addAllLabel(card) == "Add the other 1")
        card.toAdd = 2
        #expect(AuthorPage.addAllLabel(card) == "Add all 2 missing")
        #expect(AuthorPage.moreLine(card, canAdd: true)
                == "1 of 5 in the library · 2 in a set of the library · 2010–2014 · Complete")
    }

    @Test func addAllSaysHowManyAndAsksFirst() throws {
        var card = try Self.page().more[0]
        #expect(AuthorPage.addAllLabel(card) == "Add the other 2")
        #expect(AuthorPage.addAllText(card, note: "It costs little.") == "Add 2 books of “Anthology” to the wanted list? It costs little.")
        #expect(AuthorPage.addAllText(card, note: nil)
                == "Add 2 books of “Anthology” to the wanted list? They are searched one after another.")
        card.toAdd = 1
        #expect(AuthorPage.addAllText(card, note: nil)
                == "Add 1 book of “Anthology” to the wanted list? They are searched one after another.")
        card.toAdd = 3
        #expect(AuthorPage.addAllLabel(card) == "Add all 3 missing")
    }

    @Test func theMinorSeriesLine() {
        #expect(AuthorPage.minorLabel(1234) == "\(1234.formatted()) more that hardly anyone on Hardcover has")
    }

    // MARK: The endpoints

    private struct Sent {
        var method: String?
        var url: URL?
        var body: Data?
        var timeout: TimeInterval
    }

    private static func client(_ status: Int, _ json: String) -> (client: APIClient, sent: Locked<[Sent]>) {
        let sent = Locked<[Sent]>([])
        let client = StubURLProtocol.client(token: "tok") { request, body in
            sent.mutate { $0.append(Sent(method: request.httpMethod, url: request.url, body: body, timeout: request.timeoutInterval)) }
            return (status, Data(json.utf8))
        }
        return (client, sent)
    }

    /// The JSON body's fields, each value as text.
    private static func fields(_ sent: Sent?) throws -> [String: String] {
        let body = try #require(sent?.body)
        let object = try JSONSerialization.jsonObject(with: body) as? [String: Any] ?? [:]
        return object.mapValues { (value: Any) -> String in "\(value)" }
    }

    @Test func anAuthorsPageAsksForTheWholeField() async throws {
        let (client, sent) = Self.client(200, Self.fullJSON)
        let answer = try await client.authorCatalogue(author: " Ada Wren, Bo + Lark ")
        #expect(answer.author?.name == "Ada Wren")
        let request = try #require(sent.value.first)
        let url = try #require(request.url)
        #expect(request.method == "GET")
        #expect(url.path == "/api/v1/authors/catalogue")
        #expect(URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems
                == [URLQueryItem(name: "author", value: "Ada Wren, Bo + Lark")])
        #expect(url.absoluteString.contains("%2B"))
    }

    @Test func anUnknownAuthorAndAnOlderServerAreToldApart() async throws {
        let unknown = await #expect(throws: APIError.self) {
            _ = try await Self.client(404, #"{"message":"Nobody.","code":"unknown_author"}"#).client.authorCatalogue(author: "Cy Finch")
        }
        #expect(unknown?.code == "unknown_author" && unknown?.serverMessage == "Nobody.")
        let older = await #expect(throws: APIError.self) {
            _ = try await Self.client(404, #"{"message":"Not found."}"#).client.authorCatalogue(author: "Cy Finch")
        }
        #expect(older?.status == 404 && older?.code == nil)
    }

    @Test func addPutsABookOnTheWantedList() async throws {
        let (client, sent) = Self.client(200, """
            {"state":"added","message":"Undertow is on the wanted list.","label":"On the wanted list","request_id":7}
            """)
        let answer = try await client.addWanted(title: "Undertow", author: "Ada Wren",
                                                coverURL: URL(string: "https://covers.example/undertow.jpg"))
        _ = try await client.addWanted(title: "Undertow", author: nil, coverURL: nil)
        #expect(answer.label == "On the wanted list")
        #expect(answer.message == "Undertow is on the wanted list.")
        #expect(answer.requestId == 7)
        #expect(sent.value.map(\.method) == ["POST", "POST"])
        #expect(sent.value.allSatisfy { $0.url?.path == "/api/v1/wanted" })
        #expect(try Self.fields(sent.value.first) == ["title": "Undertow", "author": "Ada Wren",
                                                      "cover_url": "https://covers.example/undertow.jpg"])
        #expect(try Self.fields(sent.value.last) == ["title": "Undertow"])
    }

    @Test func aRefusedAddKeepsItsMessageAndCode() async throws {
        let client = Self.client(409, #"{"message":"Undertow is in the library.","code":"in_library","novel_id":12}"#).client
        let error = await #expect(throws: APIError.self) {
            _ = try await client.addWanted(title: "Undertow", author: "Ada Wren", coverURL: nil)
        }
        #expect(error?.status == 409 && error?.code == "in_library")
        #expect(error?.serverMessage == "Undertow is in the library.")
    }

    @Test func addAllNamesTheAuthorAndTheSeries() async throws {
        let (client, sent) = Self.client(200, """
            {"added":2,"already":1,"refused":[{"title":"Ebb","message":"No.","code":"in_library"}],"message":"2 books added.","last_search_at":null}
            """)
        let answer = try await client.addWantedSeries(author: "Ada Wren", hardcoverID: 92)
        #expect(answer.added == 2 && answer.already == 1)
        #expect(answer.refused.map(\.title) == ["Ebb"])
        #expect(answer.message == "2 books added.")
        #expect(sent.value.first?.method == "POST")
        #expect(sent.value.first?.url?.path == "/api/v1/wanted/series")
        #expect(sent.value.first?.timeout == 60)
        #expect(try Self.fields(sent.value.first) == ["author": "Ada Wren", "hardcover_id": "92"])

        let refused = await #expect(throws: APIError.self) {
            _ = try await Self.client(422, #"{"message":"That is too many at once.","code":"too_many"}"#).client
                .addWantedSeries(author: "Ada Wren", hardcoverID: 92)
        }
        #expect(refused?.code == "too_many" && refused?.serverMessage == "That is too many at once.")
    }

    // MARK: Meta and the saved copy

    @Test func metaSaysWhetherAuthorsPagesAreOffered() throws {
        func meta(_ more: String) throws -> ServerMeta {
            try Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1\#(more)}"#)
        }
        let both = try meta(#","series_authors":true,"author_catalogue":true"#)
        #expect(both.seriesAuthors && both.authorCatalogue)
        let list = try meta(#","series_authors":true,"author_catalogue":false"#)
        #expect(list.seriesAuthors && !list.authorCatalogue)
        #expect(try !meta("").seriesAuthors)
        #expect(try !meta(#","series_authors":null"#).seriesAuthors)
    }

    @Test func theSavedCopyIsKeptPerAuthor() {
        func path(_ author: String) -> String { AuthorModel.cacheKey(author).relativePath }
        #expect(path("Ada Wren") == path(" ada  wren"))
        #expect(path("Ada Wren") != path("Bo Lark"))
        #expect(path("Ada Wren") != path("Ada Wren, Bo Lark"))
        #expect(path("Ада") != path("Ева"))
        #expect(path("Ada Wren") != SeriesByAuthorModel.cacheKey.relativePath)
        let long = String(repeating: "Ада, ", count: 100)
        #expect(path(long + "Ева") != path(long + "Ия"))
        #expect(path(long).count < 120 && !path("../a/b").contains(".."))
    }
}

/// The screen: its loads, the owner's Add and Add all, and where it is offered.
@Suite("Author's page: the screen")
@MainActor
struct AuthorScreenTests {
    private static func app(_ handler: @escaping StubURLProtocol.Handler) -> AppModel {
        let app = SavedCopyRetryTests.makeApp(handler)
        app.serverProbe.sleep = { _ in try await Task.sleep(for: .seconds(3600)) }
        return app
    }

    private static func model(_ author: String = "Ada Wren, Bo Lark") -> AuthorModel {
        AuthorModel(route: AuthorRoute(author: author))
    }

    nonisolated private static func isCatalogue(_ request: URLRequest) -> Bool {
        request.url?.path.hasSuffix("/authors/catalogue") == true
    }

    @Test func showsTheAuthorAndFoldsTheBooks() async throws {
        let model = Self.model()
        #expect(model.title == "Ada Wren, Bo Lark" && model.rows.isEmpty)
        await model.load(app: Self.app { _, _ in (200, Data(AuthorPageTests.fullJSON.utf8)) })
        #expect(model.title == "Ada Wren")
        #expect(!model.fromCache && model.failure == nil && model.unknown == nil)
        #expect(model.rows.count == 7)
        let card = try #require(model.page?.more.first)
        model.toggleBooks(card)
        #expect(model.rows.count == 11)
        model.toggleMinor()
        #expect(model.rows.count == 14)
        model.toggleBooks(card)
        model.toggleMinor()
        #expect(model.rows.count == 7)
    }

    @Test func anUnknownAuthorIsSaidInTheServersWords() async {
        let known = Locked(true)
        let app = Self.app { _, _ in
            known.value ? (200, Data(AuthorPageTests.fullJSON.utf8))
                : (404, Data(#"{"message":"Nobody by that name.","code":"unknown_author"}"#.utf8))
        }
        let model = Self.model()
        await model.load(app: app)
        #expect(model.page != nil)
        // Their last book went: the page goes with it.
        known.mutate { $0 = false }
        await model.load(app: app)
        #expect(model.page == nil && model.unknown == "Nobody by that name." && model.failure == nil)
        #expect(!model.fromCache && !model.retry.fetchFailed)
        // And its saved copy, so the old page doesn't flash on the next open.
        #expect(await app.cached(AuthorCatalogueAnswer.self, AuthorModel.cacheKey(model.asked)) == nil)
    }

    @Test func anOlderServerIsSaidSo() async {
        let model = Self.model()
        await model.load(app: Self.app { _, _ in (404, Data(#"{"message":"Not found"}"#.utf8)) })
        #expect(model.failure == AuthorPage.unsupported && model.unknown == nil)
        #expect(!model.retry.fetchFailed)
    }

    @Test func anOlderServerLeavesTheSavedCopy() async {
        let offered = Locked(true)
        let app = Self.app { _, _ in
            offered.value ? (200, Data(AuthorPageTests.fullJSON.utf8)) : (404, Data(#"{"message":"Not found"}"#.utf8))
        }
        let shown = Self.model()
        await shown.load(app: app)
        offered.mutate { $0 = false }
        let opened = Self.model()
        for model in [shown, opened] {
            await model.load(app: app)
            // Shown as a saved copy, but the server answered: no offline note, no asking again by itself.
            #expect(model.page?.name == "Ada Wren" && model.fromCache && !model.retry.fetchFailed)
            #expect(model.failure == nil && model.unknown == nil)
        }
        #expect(await app.cached(AuthorCatalogueAnswer.self, AuthorModel.cacheKey(shown.asked)) != nil)
    }

    @Test func aGatewaysStatusIsNoAnswer() {
        #expect([502, 504, 520, 524, 527].allSatisfy { !AuthorPage.isAnswer(status: $0) })
        #expect([403, 404, 409, 422, 500, 503].allSatisfy { AuthorPage.isAnswer(status: $0) })
    }

    /// A gateway's 504 to Add all: the server may have run it, so it is said and the page loads again.
    @Test func addAllAnsweredByAGatewayLoadsThePageAgain() async throws {
        let loads = Locked(0)
        let app = Self.app { request, _ in
            guard Self.isCatalogue(request) else { return (504, Data("<html>Gateway time-out</html>".utf8)) }
            loads.mutate { $0 += 1 }
            return (200, Data(AuthorPageTests.fullJSON.utf8))
        }
        let model = Self.model()
        await model.load(app: app)
        let card = try #require(model.page?.more.first)
        await model.addAll(card, app: app)
        #expect(model.notice == AuthorPage.addAllNoAnswer && loads.value == 2)
        #expect(model.adding.isEmpty)
    }

    @Test func offlineShowsTheSavedCopyOfThatAuthorOnly() async {
        let up = Locked(true)
        let app = Self.app { _, _ in
            guard up.value else { throw URLError(.cannotConnectToHost) }
            return (200, Data(AuthorPageTests.fullJSON.utf8))
        }
        await Self.model("Ada Wren").load(app: app)
        up.mutate { $0 = false }
        let model = Self.model("ada wren")
        await model.load(app: app)
        #expect(model.page?.name == "Ada Wren" && model.fromCache && model.failure == nil && model.retry.fetchFailed)
        let other = Self.model("Bo Lark")
        await other.load(app: app)
        #expect(other.page == nil && !other.fromCache && other.failure != nil && other.failure != AuthorPage.unsupported)
        up.mutate { $0 = true }
        app.noteSuccess()
        #expect(model.retry.isDue(showingSaved: model.retry.fetchFailed, app: app))
        await model.retry.reload { await model.load(app: app) }
        #expect(!model.fromCache && !model.retry.fetchFailed)
    }

    @Test func addShowsTheAnswerOnTheRow() async throws {
        let up = Locked(true)
        let app = Self.app { request, _ in
            guard up.value else { throw URLError(.cannotConnectToHost) }
            return Self.isCatalogue(request) ? (200, Data(AuthorPageTests.fullJSON.utf8))
                : (200, Data(#"{"state":"already","message":"It was asked for.","label":"Waiting for review"}"#.utf8))
        }
        let model = Self.model()
        await model.load(app: app)
        let entry = try #require(model.page?.more.first?.entries[1])
        await model.add(entry, app: app)
        #expect(model.notice == "It was asked for.")
        #expect(model.adding.isEmpty)
        #expect(model.page?.more.first?.entries[1].asked == "Waiting for review")
        #expect(model.page?.more.first?.toAdd == 1)
        // A later load that fails keeps it, though the saved copy is from before.
        up.mutate { $0 = false }
        await model.load(app: app)
        #expect(model.fromCache && model.page?.more.first?.toAdd == 1)
        // And an Add that fails says so and changes nothing.
        let drift = try #require(model.page?.more.first?.entries[3])
        await model.add(drift, app: app)
        #expect(model.page?.more.first?.entries[3].asked == nil)
        #expect(model.notice != nil && model.notice != "It was asked for.")
        #expect(!app.isReachable)
    }

    @Test func aBookTheLibraryHasByNowLoadsThePageAgain() async throws {
        let loads = Locked(0)
        let app = Self.app { request, _ in
            guard Self.isCatalogue(request) else {
                return (409, Data(#"{"message":"Undertow is in the library.","code":"in_library"}"#.utf8))
            }
            loads.mutate { $0 += 1 }
            return (200, Data(AuthorPageTests.fullJSON.utf8))
        }
        let model = Self.model()
        await model.load(app: app)
        await model.add(try #require(model.page?.more.first?.entries[1]), app: app)
        #expect(model.notice == "Undertow is in the library.")
        #expect(loads.value == 2)
        #expect(model.adding.isEmpty)
    }

    @Test func addAllRefusedForAnUncertainAuthorLoadsThePageAgain() async throws {
        let refused = Locked(false)
        let app = Self.app { request, _ in
            if Self.isCatalogue(request) {
                let json = AuthorPageTests.fullJSON
                return (200, Data((refused.value
                    ? json.replacingOccurrences(of: #""linked_by_owner": false"#, with: #""linked_by_owner": false, "uncertain": true"#)
                    : json).utf8))
            }
            refused.mutate { $0 = true }
            return (409, Data(#"{"message":"Confirm the author first.","code":"author_uncertain"}"#.utf8))
        }
        let model = Self.model()
        await model.load(app: app)
        let card = try #require(model.page?.more.first)
        #expect(model.rows.contains(.addAll(card)))
        await model.addAll(card, app: app)
        #expect(model.notice == "Confirm the author first.")
        #expect(model.adding.isEmpty)
        #expect(model.page?.uncertain == true)
        #expect(model.rows.contains(.addAllOff(card)) && !model.rows.contains(.addAll(card)))
    }

    @Test func addAllSaysWhatItDidAndLoadsThePageAgain() async throws {
        let added = Locked(false)
        let app = Self.app { request, _ in
            if Self.isCatalogue(request) {
                let json = AuthorPageTests.fullJSON
                return (200, Data((added.value ? json.replacingOccurrences(of: #""to_add": 2"#, with: #""to_add": 0"#) : json).utf8))
            }
            added.mutate { $0 = true }
            return (200, Data(#"{"added":2,"already":1,"refused":[],"message":"2 books added."}"#.utf8))
        }
        let model = Self.model()
        await model.load(app: app)
        let card = try #require(model.page?.more.first)
        model.confirming = card
        await model.addAll(card, app: app)
        #expect(model.confirming == nil && model.adding.isEmpty)
        #expect(model.notice == "2 books added.")
        #expect(model.page?.more.first?.toAdd == 0)
        #expect(!model.rows.contains { $0.id == "\(card.id)/all" })
    }

    /// Waits until `done`, for ten seconds at most.
    private static func wait(until done: () -> Bool) async throws {
        for _ in 0..<1000 where !done() { try await Task.sleep(for: .milliseconds(10)) }
        try #require(done())
    }

    @Test(arguments: [URLError.Code.timedOut, .networkConnectionLost])
    func addAllWithoutAnAnswerSaysSoAndLoadsThePageAgain(_ code: URLError.Code) async throws {
        let loads = Locked(0)
        let reload = StubURLProtocol.Held(body: AuthorPageTests.fullJSON.replacingOccurrences(of: #""to_add": 2"#, with: #""to_add": 0"#))
        let app = Self.app { request, _ in
            guard Self.isCatalogue(request) else { throw URLError(code) }
            loads.mutate { $0 += 1 }
            if loads.value > 1 { throw reload }
            return (200, Data(AuthorPageTests.fullJSON.utf8))
        }
        let model = Self.model()
        await model.load(app: app)
        let card = try #require(model.page?.more.first)
        let adding = Task { await model.addAll(card, app: app) }
        try await Self.wait { loads.value == 2 }
        // Only the load says whether the server is there.
        #expect(app.isReachable)
        #expect(model.notice == "No answer from the server. Some of the books may have been added.")
        #expect(model.adding == [card.id])
        reload.release()
        await adding.value
        #expect(model.adding.isEmpty && model.page?.more.first?.toAdd == 0)
        #expect(app.isReachable && !model.fromCache)
    }

    @Test func addAllRefusedSaysWhyAndLeavesThePage() async throws {
        let loads = Locked(0)
        let app = Self.app { request, _ in
            guard Self.isCatalogue(request) else {
                return (422, Data(#"{"message":"That is too many at once.","code":"too_many"}"#.utf8))
            }
            loads.mutate { $0 += 1 }
            return (200, Data(AuthorPageTests.fullJSON.utf8))
        }
        let model = Self.model()
        await model.load(app: app)
        await model.addAll(try #require(model.page?.more.first), app: app)
        #expect(model.notice == "That is too many at once." && loads.value == 1)
    }

    @Test func anAnswerFromBeforeAnAddIsNotShown() async throws {
        let loads = Locked(0)
        let (old, new) = (StubURLProtocol.Held(body: AuthorPageTests.fullJSON), StubURLProtocol.Held(body: Self.undertowAsked))
        let app = Self.app { request, _ in
            guard Self.isCatalogue(request) else { return (200, Data(#"{"label":"On the wanted list"}"#.utf8)) }
            loads.mutate { $0 += 1 }
            switch loads.value {
            case 1: return (200, Data(AuthorPageTests.fullJSON.utf8))
            case 2: throw old
            default: throw new
            }
        }
        let model = Self.model()
        await model.load(app: app)
        let refresh = Task { await model.load(app: app) }
        try await Self.wait { loads.value == 2 }
        await model.add(try #require(model.page?.more.first?.entries[1]), app: app)
        old.release()
        // Asked for again, and the Add button is not back meanwhile.
        try await Self.wait { loads.value == 3 }
        #expect(model.page?.more.first?.entries[1].asked == "On the wanted list" && model.page?.more.first?.toAdd == 1)
        new.release()
        await refresh.value
        #expect(model.page?.more.first?.entries[1].asked == "On the wanted list" && model.page?.more.first?.toAdd == 1)
        // The new answer, not only the marked page.
        #expect(model.page?.library.first?.description == "Salt and foam.")
        #expect(loads.value == 3 && !model.fromCache)
    }

    /// `fullJSON` once Undertow was added.
    private static let undertowAsked = AuthorPageTests.fullJSON
        .replacingOccurrences(of: #""year": 2011, "cover_url": "https://covers.example/2.jpg", "in_library": false, "novel_id": null, "wanted": null"#,
                              with: #""year": 2011, "cover_url": null, "in_library": false, "novel_id": null, "wanted": true"#)
        .replacingOccurrences(of: #""to_add": 2"#, with: #""to_add": 1"#)
        .replacingOccurrences(of: "Salt.", with: "Salt and foam.")

    @Test func addAllLoadsThePageThoughALoadIsRunning() async throws {
        let loads = Locked(0)
        let old = StubURLProtocol.Held(body: AuthorPageTests.fullJSON)
        let app = Self.app { request, _ in
            guard Self.isCatalogue(request) else { return (200, Data(#"{"added":2,"message":"2 books added."}"#.utf8)) }
            loads.mutate { $0 += 1 }
            switch loads.value {
            case 1: return (200, Data(AuthorPageTests.fullJSON.utf8))
            case 2: throw old
            default: return (200, Data(AuthorPageTests.fullJSON.replacingOccurrences(of: #""to_add": 2"#, with: #""to_add": 0"#).utf8))
            }
        }
        let model = Self.model()
        await model.load(app: app)
        let refresh = Task { await model.load(app: app) }
        try await Self.wait { loads.value == 2 }
        // Its own load, not the one still waiting.
        await model.addAll(try #require(model.page?.more.first), app: app)
        #expect(loads.value == 3 && model.page?.more.first?.toAdd == 0)
        old.release()
        await refresh.value
        #expect(loads.value == 4 && model.page?.more.first?.toAdd == 0)
    }

    @Test func nothingLeadsThereUntilTheServerOffersIt() throws {
        let app = Self.app { _, _ in (404, Data("{}".utf8)) }
        let url = try #require(app.serverURL)
        #expect(!app.seriesAuthorsOffered)
        app.apply(try Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1,"series_authors":true}"#), for: url)
        #expect(app.seriesAuthorsOffered)
        app.apply(try Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1}"#), for: url)
        #expect(!app.seriesAuthorsOffered)
    }

    /// Known before meta answers, so an offline launch still leads to the saved copies.
    @Test func whatTheServerOffersIsRemembered() throws {
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)"))
        defaults.set("http://offline.test", forKey: AppModel.serverDefaultsKey)
        func launch() -> AppModel {
            AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()),
                     storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(UUID().uuidString)"),
                     refreshMetaOnLaunch: false)
        }
        let first = launch()
        #expect(!first.seriesAuthorsOffered)
        first.apply(try Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1,"series_authors":true}"#),
                    for: try #require(first.serverURL))
        #expect(launch().seriesAuthorsOffered)
    }

    @Test func theScreenLoadsOnce() async throws {
        let asked = Locked(0)
        let app = Self.app { request, _ in
            guard Self.isCatalogue(request) else { return (404, Data("{}".utf8)) }
            asked.mutate { $0 += 1 }
            return (200, Data(AuthorPageTests.fullJSON.utf8))
        }
        let window = UIWindow(windowScene: try await windowScene())
        window.rootViewController = UIHostingController(rootView: NavigationStack {
            AuthorView(route: AuthorRoute(author: "Ada Wren"))
        }.environment(app))
        window.isHidden = false
        defer { window.isHidden = true }
        for _ in 0..<100 where asked.value == 0 { try await Task.sleep(for: .milliseconds(50)) }
        try await Task.sleep(for: .seconds(1))
        #expect(asked.value == 1)
    }
}
