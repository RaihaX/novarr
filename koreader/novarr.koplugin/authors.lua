--[[--
Pure helpers (1.17.0) for "Series by author" and an author's page: the
server's answers turned into rows, with every wording. No KOReader
dependencies (unit tested: spec/test_authors.lua); the screens are in
ui_authors.lua.

Server shapes (API v1):
    GET series/authors      {authors = [{key, name, initial, series = [library series]}]}
                            in order; key "" = "Unknown author", last
    GET authors/catalogue   {author = {name, key}, catalogue = {state = off|looking|none|hidden|found},
                             can_add, add_all_spacing_minutes,
                             library = [library series], more = [series], minor = [series]}
        library series: {key, name, held, listed, known, works, theirs}
        series:         {hardcover_id, name, books_count, held, missing, to_add, entries = [entry]}
        entry:          {position, title, authors, in_library, novel_id, cover_url, wanted}
                        wanted (the owner): true on the wanted list, false an
                        upload waiting for review, nil not asked for
]]

-- gettext inside KOReader; identity in the unit tests.
local has_gettext, gettext = pcall(require, "gettext")
local _ = has_gettext and gettext or function(text) return text end

local Authors = {}

-- %1, %2 replaced (like ffi/util's template, which the tests don't have).
local function fill(text, ...)
    local args = { ... }
    return (text:gsub("%%(%d)", function(n) return tostring(args[tonumber(n)]) end))
end

local function int(value)
    return math.floor(tonumber(value) or 0)
end

-- A whole number as text (never "3.0").
local function digits(value)
    return string.format("%d", int(value))
end

local function rows(list)
    return type(list) == "table" and list or {}
end

local function lower(text)
    return type(text) == "string" and text:lower() or ""
end

local function booksText(n)
    return int(n) == 1 and _("1 book") or fill(_("%1 books"), digits(n))
end

-- ---------------------------------------------------------------- the authors

--- What was typed in the find box, trimmed ("" for nothing).
function Authors.cleanQuery(query)
    if type(query) ~= "string" then return "" end
    return (query:gsub("^%s+", ""):gsub("%s+$", ""))
end

-- By the author's name or the name of any of their series.
local function matches(author, q)
    if lower(author.name):find(q, 1, true) then return true end
    for _i, s in ipairs(rows(author.series)) do
        if lower(s.name):find(q, 1, true) then return true end
    end
    return false
end

--[[--
The authors as rows {name, key, text, mandatory = "3 series"}, in the
server's order with "Unknown author" (key "") last. query (optional): only
the authors whose name, or one of whose series, contains it (capitals
aside, as everywhere in the plugin; accents count).
]]
function Authors.list(data, query)
    local q = lower(Authors.cleanQuery(query))
    local out, unknown = {}, {}
    for _i, a in ipairs(rows(type(data) == "table" and data.authors)) do
        if q == "" or matches(a, q) then
            local n = #rows(a.series)
            local key = a.key or ""
            local name = a.name or _("Unknown author")
            table.insert(key == "" and unknown or out, { name = name, key = key, text = name,
                mandatory = n == 1 and _("1 series") or fill(_("%1 series"), digits(n)) })
        end
    end
    for _i, row in ipairs(unknown) do table.insert(out, row) end
    return out
end

--- An author of the authors list by key, or nil.
function Authors.byKey(data, key)
    for _i, a in ipairs(rows(type(data) == "table" and data.authors)) do
        if (a.key or "") == key then return a end
    end
    return nil
end

--- An author of the authors list by name (capitals aside), or nil; never "Unknown author".
function Authors.byName(data, name)
    local wanted = lower(Authors.cleanQuery(name))
    if wanted == "" then return nil end
    for _i, a in ipairs(rows(type(data) == "table" and data.authors)) do
        if (a.key or "") ~= "" and lower(a.name) == wanted then return a end
    end
    return nil
end

-- ---------------------------------------------------------------- an author's page

--- How much of a library series is held: "3 of 9", or "3 books", and " · 1 by this author" when co-written.
function Authors.seriesLine(s)
    local line = s.known and fill(_("%1 of %2"), digits(s.held), digits(s.listed)) or booksText(s.held)
    if int(s.theirs) < int(s.works) then
        line = line .. " · " .. fill(_("%1 by this author"), digits(s.theirs))
    end
    return line
end

--- Rows (kind "library") of library series.
function Authors.libraryRows(series)
    local out = {}
    for _i, s in ipairs(rows(series)) do
        table.insert(out, { kind = "library", text = s.name or "", mandatory = Authors.seriesLine(s), series = s })
    end
    return out
end

--- Rows (kind "more") of Hardcover series the library lacks: "6 of 14", or "14 books" when it has none.
function Authors.moreRows(series)
    local out = {}
    for _i, s in ipairs(rows(series)) do
        -- The books listed, as on the website; Hardcover's own count can differ.
        local total = type(s.entries) == "table" and #s.entries or int(s.books_count)
        table.insert(out, { kind = "more", text = s.name or "", series = s,
            mandatory = int(s.held) > 0 and fill(_("%1 of %2"), digits(s.held), digits(total)) or booksText(total) })
    end
    return out
end

--[[--
An author's screen as flat rows, each {kind, text, mandatory, ...}: a state
line (kind "state") while Hardcover's list is missing for a reason worth
saying, "In the library" (kind "heading") and its series (kind "library",
series), "More on Hardcover" and its series (kind "more", series), and one
row (kind "minor_fold", series = the list) for those hardly anyone has.
]]
function Authors.page(data)
    data = type(data) == "table" and data or {}
    local out = {}
    local function add(list)
        for _i, row in ipairs(list) do table.insert(out, row) end
    end
    local state = type(data.catalogue) == "table" and data.catalogue.state or nil
    if state == "looking" then
        table.insert(out, { kind = "state", text = _("Looking this author up on Hardcover. Open again in a minute.") })
    elseif state == "none" then
        table.insert(out, { kind = "state", text = _("Hardcover lists no series for this author.") })
    end
    if Authors.uncertain(data) then
        table.insert(out, { kind = "state", text = _("Hardcover's author was picked by name alone and may be another writer of that name.") })
    end
    local library, more, minor = Authors.libraryRows(data.library), Authors.moreRows(data.more), rows(data.minor)
    if #library > 0 then
        table.insert(out, { kind = "heading", text = _("In the library") })
        add(library)
    end
    if #more > 0 then
        table.insert(out, { kind = "heading", text = _("More on Hardcover") })
        add(more)
    end
    if #minor > 0 then
        table.insert(out, { kind = "minor_fold", series = minor,
            text = fill(_("%1 more that hardly anyone on Hardcover has"), digits(#minor)) })
    end
    if #out == 0 then
        table.insert(out, { kind = "state", text = _("No series to show for this author.") })
    end
    return out
end

--- Whether Hardcover's author was picked by the name alone (catalogue.uncertain): no "Add all" until the owner confirms it on the website.
function Authors.uncertain(data)
    return type(data) == "table" and type(data.catalogue) == "table" and data.catalogue.uncertain == true
end

--- A Hardcover series of an author's page (more or minor) by its id, or nil.
function Authors.findSeries(data, hardcover_id)
    data = type(data) == "table" and data or {}
    for _i, list in ipairs({ rows(data.more), rows(data.minor) }) do
        for _j, s in ipairs(list) do
            if tonumber(s.hardcover_id) == tonumber(hardcover_id) then return s end
        end
    end
    return nil
end

-- ---------------------------------------------------------------- one Hardcover series

--- A book's number as the website prints it: "1", "2.5"; nil without one.
function Authors.position(value)
    local n = tonumber(value)
    if not n then return nil end
    return (string.format("%.2f", n):gsub("0+$", ""):gsub("%.$", ""))
end

--- What the right of a book's row says.
function Authors.entryState(entry)
    if entry.in_library then return _("In the library") end
    if entry.wanted == true then return _("On the wanted list") end
    if entry.wanted == false then return _("Waiting for review") end
    -- Not held by itself, but inside a set of the series the library has (an omnibus of books 1 to 3).
    if type(entry.in_set) == "table" then return _("In a set you have") end
    return _("Missing")
end

--[[--
The books of one Hardcover series as rows (kind "entry", entry), after
"Add all N missing" (kind "add_all") for the owner while some can be added:
the missing ones in no set of the library and not asked for yet (to_add).
With an author picked by name alone (uncertain) the row says why there is
no Add all instead (kind "add_all_off", info: what choosing it tells).
]]
function Authors.entries(series, can_add, uncertain)
    local out = {}
    local to_add = int(series.to_add)
    if can_add and to_add > 0 and uncertain then
        table.insert(out, { kind = "add_all_off", text = _("Add all: confirm the author first"),
            info = _("Hardcover's author was picked by name alone and may be another writer of that name. Open this author's page on the Novarr website and choose “This is the right author”; then the books can be added all at once.") })
    elseif can_add and to_add > 0 then
        table.insert(out, { kind = "add_all", series = series,
            text = fill(to_add < int(series.missing) - int(series.in_sets) and _("Add the other %1") or _("Add all %1 missing"), digits(to_add)) })
    end
    for _i, e in ipairs(rows(series.entries)) do
        local n = Authors.position(e.position)
        table.insert(out, { kind = "entry", entry = e, text = (n and (n .. "  ") or "") .. (e.title or ""),
            mandatory = Authors.entryState(e) })
    end
    return out
end

--[[--
What choosing a book does:
    "open"       in the library, with a book to read: its page
    "elsewhere"  in the library, but only as an audiobook
    "asked"      on the wanted list, or an upload under review: say so
    "add"        missing, the owner: add it, or search for an edition
    "request"    missing, a reader, and the server takes requests: search
    "none"       missing, and nothing can be asked for
]]
function Authors.entryAction(entry, can_add, can_request)
    if entry.in_library then return tonumber(entry.novel_id) and "open" or "elsewhere" end
    if entry.wanted ~= nil then return "asked" end
    if can_add then return "add" end
    return can_request and "request" or "none"
end

--[[--
The question before "Add all": what it costs is the server's own sentence
(add_all_note: how the books are searched and how many of the day's
searches they can use), so the Kindle never promises what the server does
not do; without one, only that they are searched one after another.
]]
function Authors.addAllQuestion(series, note)
    local how = type(note) == "string" and note ~= "" and note or _("They are searched one after another.")
    return fill(_("Add %1 of “%2” to the wanted list?"), booksText(series.to_add), series.name or "") .. " " .. how
end

--- The author a missing book is asked for under: its first one, else the page's.
function Authors.entryAuthor(entry, author_name)
    local first = rows(entry.authors)[1]
    if type(first) == "string" and first ~= "" then return first end
    return author_name
end

--- What to search for to request a missing book: its title and author.
function Authors.requestQuery(entry, author_name)
    return Authors.cleanQuery((entry.title or "") .. " " .. (Authors.entryAuthor(entry, author_name) or ""))
end

return Authors
