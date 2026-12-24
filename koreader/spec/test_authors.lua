local T = ...
local A = require("novarr.authors")

local function field(rows, name)
    local out = {}
    for i, r in ipairs(rows) do out[i] = r[name] end
    return out
end

local LIST = { authors = {
    { key = "", name = "Unknown author", series = { { name = "Orphans", held = 1, works = 1, theirs = 1 } } },
    { key = "b v larson", name = "B. V. Larson", series = { { name = "Undying Mercenaries" }, { name = "Star Force" }, { name = "Rebel Fleet" } } },
    { key = "frank herbert", name = "Frank Herbert", series = { { name = "Dune" } } },
} }

T.it("list: a row per author with its number of series, Unknown author last", function()
    T.eq(A.list(LIST), {
        { name = "B. V. Larson", key = "b v larson", text = "B. V. Larson", mandatory = "3 series" },
        { name = "Frank Herbert", key = "frank herbert", text = "Frank Herbert", mandatory = "1 series" },
        { name = "Unknown author", key = "", text = "Unknown author", mandatory = "1 series" },
    })
    T.eq(A.list(nil), {})
    T.eq(A.list({}), {})
end)

T.it("list: the query keeps authors by their name or a series' name, capitals and outer spaces aside", function()
    T.eq(field(A.list(LIST, "HERB"), "name"), { "Frank Herbert" })
    T.eq(field(A.list(LIST, " star force "), "name"), { "B. V. Larson" })
    T.eq(A.list(LIST, "star force")[1].mandatory, "3 series", "the author keeps all of theirs")
    T.eq(field(A.list(LIST, "r"), "name"), { "B. V. Larson", "Frank Herbert", "Unknown author" })
    T.eq(field(A.list(LIST, "."), "name"), { "B. V. Larson" }, "plain text, not a pattern")
    T.eq(A.list(LIST, "nobody"), {})
    T.eq(#A.list(LIST, "  "), 3, "blank: everyone")
end)

T.it("byKey / byName: an author of the list; a name is never Unknown author", function()
    T.eq(A.byKey(LIST, "").series[1].name, "Orphans")
    T.eq(A.byKey(LIST, "nobody"), nil)
    T.eq(A.byName(LIST, "frank HERBERT").key, "frank herbert")
    T.eq(A.byName(LIST, "Unknown author"), nil)
    T.eq(A.byName(LIST, ""), nil)
    T.eq(A.byName(nil, "Frank Herbert"), nil)
end)

T.it("seriesLine: x of y when known, else books, and the co-written part", function()
    T.eq(A.seriesLine({ held = 3, listed = 9, known = true, works = 3, theirs = 3 }), "3 of 9")
    T.eq(A.seriesLine({ held = 3, listed = 3, known = false, works = 3, theirs = 3 }), "3 books")
    T.eq(A.seriesLine({ held = 1, listed = 1, known = false, works = 1, theirs = 1 }), "1 book")
    T.eq(A.seriesLine({ held = 3, listed = 9, known = true, works = 3, theirs = 1 }), "3 of 9 · 1 by this author")
    T.eq(A.seriesLine({ held = 2, known = false, works = 2, theirs = 1 }), "2 books · 1 by this author")
    T.eq(A.seriesLine({ held = 3.0, listed = 9.0, known = true }), "3 of 9", "whole numbers without a decimal")
end)

local function entries(n)
    local out = {}
    for i = 1, n do out[i] = { position = i, title = "Book " .. i } end
    return out
end

local PAGE = {
    author = { name = "Frank Herbert", key = "frank herbert" },
    catalogue = { state = "found" },
    library = { { name = "Dune", held = 3, listed = 6, known = true, works = 3, theirs = 3 } },
    more = {
        { hardcover_id = 7, name = "WorShip", held = 1, books_count = 9, entries = entries(4) },
        { hardcover_id = 8, name = "ConSentiency", held = 0, entries = entries(2) },
        { hardcover_id = 9, name = "Lone", held = 0, entries = entries(1) },
    },
    minor = { { hardcover_id = 10, name = "Obscure", held = 0, entries = entries(3) } },
}

T.it("page: the library, what it lacks, then the fold", function()
    local rows = A.page(PAGE)
    T.eq(field(rows, "kind"), { "heading", "library", "heading", "more", "more", "more", "minor_fold" })
    T.eq(field(rows, "text"), { "In the library", "Dune", "More on Hardcover", "WorShip", "ConSentiency", "Lone",
        "1 more that hardly anyone on Hardcover has" })
    T.eq(rows[2].mandatory, "3 of 6")
    T.eq(rows[2].series, PAGE.library[1])
    T.eq(rows[4].mandatory, "1 of 4", "of the books listed, not Hardcover's own count")
    T.eq(rows[4].series, PAGE.more[1])
    T.eq(rows[5].mandatory, "2 books")
    T.eq(rows[6].mandatory, "1 book")
    T.eq(rows[7].series, PAGE.minor)
    T.eq(field(A.moreRows(PAGE.minor), "mandatory"), { "3 books" })
end)

T.it("page: a line while looking and for none; the others say nothing", function()
    local function first(state)
        return A.page({ catalogue = { state = state }, library = PAGE.library })[1]
    end
    T.eq(first("looking"), { kind = "state", text = "Looking this author up on Hardcover. Open again in a minute." })
    T.eq(first("none"), { kind = "state", text = "Hardcover lists no series for this author." })
    for _i, state in ipairs({ "off", "hidden", "found" }) do T.eq(first(state).kind, "heading", state) end
end)

T.it("page: an author picked by name alone says so, above the series", function()
    local rows = A.page({ catalogue = { state = "found", uncertain = true }, library = PAGE.library, more = PAGE.more })
    T.eq(rows[1], { kind = "state", text = "Hardcover's author was picked by name alone and may be another writer of that name." })
    T.eq(rows[2].kind, "heading")
end)

T.it("page: no heading over nothing, and never an empty screen", function()
    T.eq(field(A.page({ catalogue = { state = "found" }, library = {}, more = PAGE.more }), "kind"),
        { "heading", "more", "more", "more" })
    T.eq(A.page({ catalogue = { state = "off" }, library = {}, more = {}, minor = {} }),
        { { kind = "state", text = "No series to show for this author." } })
    T.eq(#A.page(nil), 1)
end)

T.it("findSeries: among more and minor, by its Hardcover id", function()
    T.eq(A.findSeries(PAGE, 8).name, "ConSentiency")
    T.eq(A.findSeries(PAGE, "10").name, "Obscure")
    T.eq(A.findSeries(PAGE, 99), nil)
    T.eq(A.findSeries(nil, 7), nil)
end)

local SERIES = { name = "WorShip", missing = 4, to_add = 2, entries = {
    { position = 1, title = "Destination: Void", in_library = true, novel_id = 5 },
    { position = 2.5, title = "The Jesus Incident", in_library = false },
    { title = "Extras", in_library = false, wanted = true },
    { position = 4, title = "The Ascension Factor", in_library = false, wanted = false },
} }

T.it("position: as the website prints it", function()
    T.eq(A.position(1), "1")
    T.eq(A.position(2.5), "2.5")
    T.eq(A.position(10), "10")
    T.eq(A.position(100.0), "100")
    T.eq(A.position(0), "0")
    T.eq(A.position(1.25), "1.25")
    T.eq(A.position(nil), nil)
end)

T.it("entries: number and title, with where each book stands", function()
    local rows = A.entries(SERIES, false)
    T.eq(field(rows, "kind"), { "entry", "entry", "entry", "entry" })
    T.eq(field(rows, "text"), { "1  Destination: Void", "2.5  The Jesus Incident", "Extras", "4  The Ascension Factor" })
    T.eq(field(rows, "mandatory"), { "In the library", "Missing", "On the wanted list", "Waiting for review" })
    T.eq(rows[1].entry, SERIES.entries[1])
end)

T.it("entries: Add all first, for the owner, while some can be added", function()
    local rows = A.entries(SERIES, true)
    T.eq({ rows[1].kind, rows[1].text }, { "add_all", "Add the other 2" })
    T.eq(#rows, 5)
    T.eq(A.entries({ missing = 3, to_add = 3 }, true)[1].text, "Add all 3 missing")
    T.eq(A.entries({ missing = 3, to_add = 0 }, true), {}, "all asked for already")
    T.eq(A.entries({ missing = 3, to_add = 3 }, false), {}, "a reader")
    -- A book held in a set of the library is missing, but not one Add all adds.
    T.eq(A.entries({ missing = 5, in_sets = 3, to_add = 2 }, true)[1].text, "Add all 2 missing")
    T.eq(A.entries({ missing = 5, in_sets = 3, to_add = 1 }, true)[1].text, "Add the other 1")
end)

T.it("entries: no Add all for an author picked by name alone", function()
    local rows = A.entries(SERIES, true, true)
    T.eq({ rows[1].kind, rows[1].text }, { "add_all_off", "Add all: confirm the author first" })
    T.eq(rows[1].info:find("This is the right author", 1, true) ~= nil, true)
    T.eq(#rows, 5)
    T.eq(A.entries(SERIES, false, true)[1].kind, "entry", "a reader has no word of it")
    T.eq(A.entries({ missing = 3, to_add = 0 }, true, true), {}, "nothing to add anyway")
    T.eq(A.uncertain({ catalogue = { state = "found", uncertain = true } }), true)
    T.eq(A.uncertain({ catalogue = { state = "found", uncertain = false } }), false)
    T.eq(A.uncertain({ catalogue = { state = "found" } }), false, "an older server")
    T.eq(A.uncertain(nil), false)
end)

T.it("entryState: a book held only in a set says so", function()
    T.eq(A.entryState({ in_library = false, in_set = { novel_id = 7, title = "Omnibus (1-3)" } }), "In a set you have")
    T.eq(A.entryState({ in_library = false, wanted = true, in_set = { novel_id = 7 } }), "On the wanted list")
    T.eq(A.entryState({ in_library = false }), "Missing")
end)

T.it("entryAction: what choosing a book does", function()
    local e = SERIES.entries
    T.eq(A.entryAction(e[1], true, true), "open")
    T.eq(A.entryAction({ in_library = true }, true, true), "elsewhere", "an audiobook only")
    T.eq(A.entryAction(e[2], true, true), "add")
    T.eq(A.entryAction(e[2], false, true), "request")
    T.eq(A.entryAction(e[2], false, false), "none")
    T.eq(A.entryAction(e[3], true, true), "asked")
    T.eq(A.entryAction(e[4], true, true), "asked")
end)

T.it("addAllQuestion: the number, the series and what the server says it costs", function()
    local note = "They are searched one every 48 minutes, after everything else that is wanted. Books added this way use at most 30 of the day's 60 searches."
    T.eq(A.addAllQuestion({ name = "WorShip", to_add = 4 }, note), "Add 4 books of “WorShip” to the wanted list? " .. note)
    T.eq(A.addAllQuestion({ name = "100%1", to_add = 1 }, "100%1 sure."), "Add 1 book of “100%1” to the wanted list? 100%1 sure.")
    -- An older server gives none: nothing is promised.
    T.eq(A.addAllQuestion({ name = "WorShip", to_add = 2 }), "Add 2 books of “WorShip” to the wanted list? They are searched one after another.")
    T.eq(A.addAllQuestion({ name = "WorShip", to_add = 2 }, ""), "Add 2 books of “WorShip” to the wanted list? They are searched one after another.")
end)

T.it("requestQuery: the title and the book's first author, else the page's", function()
    T.eq(A.requestQuery({ title = "The Jesus Incident", authors = { "Bill Ransom", "Frank Herbert" } }, "Frank Herbert"),
        "The Jesus Incident Bill Ransom")
    T.eq(A.requestQuery({ title = "Dune", authors = {} }, "Frank Herbert"), "Dune Frank Herbert")
    T.eq(A.requestQuery({ title = "Dune" }, nil), "Dune")
end)

T.it("isNobody: the names the server reads as nobody", function()
    for _i, name in ipairs({ "Various", " VARIOUS AUTHORS ", "N/A", "n.a.", "Anonymous (editor)", "[Unknown]", "Unknown [ed.] Author",
            "", "  ", "(editor)" }) do
        T.eq(A.isNobody(name), true, name)
    end
    T.eq(A.isNobody(nil), true)
    T.eq(A.isNobody(7), true)
    for _i, name in ipairs(A.NOBODY) do T.eq(A.isNobody(name), true, name) end
    -- A name in another script is somebody: the server reads it letter by letter.
    for _i, name in ipairs({ "Anna Various", "Unknown Soldier", "Frank Herbert", "Nona", "Émile Zola", "Лев Толстой", "村上春樹", "Ñ Na" }) do
        T.eq(A.isNobody(name), false, name)
    end
end)

T.it("pageState: no page for this author (404) is not being offline", function()
    T.eq(A.pageState(false, nil, true, true), { missing = true, body = "kept" }, "no offline row, no Connect")
    T.eq(A.pageState(false, nil, true, false), { missing = true })
    T.eq(A.pageState(true, nil, true, false), { missing = true }, "a page read before it went")
    T.eq(A.pageState(false, true, nil, true), { offline = true, connect = true, body = "kept" })
    T.eq(A.pageState(false, true, nil, false), { connect = true, body = "unloaded" })
    T.eq(A.pageState(true, true, nil, false), { offline = true, body = "page" })
    T.eq(A.pageState(true, nil, nil, true), { body = "page" }, "read")
    T.eq(A.pageState(false, nil, nil, true), { body = "kept" }, "being read")
    T.eq(A.pageState(false, nil, nil, false), { body = "loading" })
end)

T.it("addFailedText: Add all without an answer may have added some; else the usual words", function()
    T.eq(A.addFailedText({ kind = "offline" }, true, true, "words"),
        "Novarr didn't answer in time. Some of the books may have been added: the list shows what is on the wanted list now.")
    T.eq(A.addFailedText({ kind = "offline" }, true, false, "words"),
        "Novarr didn't answer in time. Some of the books may have been added: open this author again to see what was added.")
    T.eq(A.addFailedText({ kind = "server", status = 504 }, true, true, "words"),
        "Novarr answered with an error. Some of the books may have been added: the list shows what is on the wanted list now.")
    T.eq(A.addFailedText({ kind = "offline" }, nil, true, "words"), "words", "one book")
    T.eq(A.addFailedText({ kind = "forbidden" }, true, true, "words"), "words")
    T.eq(A.addFailedText(nil, true, true, "words"), "words")
end)
