--[[--
Series by author (1.17.0, when the server has it: meta series_authors):

    the authors of the library's book series (More > Series by author)
    an author's page: their series in the library, and those Hardcover
        lists that it lacks (also "More by …" on a book's page)
    a Hardcover series: its books, in the library or missing. A reader
        requests a missing one; the owner adds it, or all of them, to the
        wanted list

Text lists only (rows and wordings: authors.lua). Opening a screen never
asks for Wi-Fi: the authors are kept for offline (cache key
"series_authors"); an author's page is not, so offline it shows their
library series from that list. Adding is an explicit action: it asks for
the network like Sync, and nothing is queued offline.
]]

local UIManager = require("ui/uimanager")
local _ = require("gettext")
local T = require("ffi/util").template

local Authors = require("novarr.authors")
local Collections = require("novarr.collections")
local Requests = require("novarr.requests")
local Session = require("novarr.session")
local UI = require("novarr.ui_common")

local UIAuthors = {}

-- A row that only says something.
local function noteRow(text)
    return { text = text, dim = true, select_enabled = false, callback = function() end }
end

--- The library's books of a series, from the saved library; each opens its page.
local function showLibrarySeries(session, name)
    local lib = session:cached("novels")
    local books = Collections.booksOfSeries(lib and lib.novels or {}, name)
    if #books == 0 then
        UI.info(lib and _("This device's library has no book of this series to read (it may be audiobooks only: listen in the Novarr app).")
            or _("The library hasn't been loaded yet."))
        return
    end
    require("novarr.ui_library").showSeries(session, { name = name, books = books }, { page = true })
end

-- authors.lua rows as menu items; choose(row) for those that open something.
local function toItems(rows, choose)
    local items = {}
    for _i, row in ipairs(rows) do
        if row.kind == "heading" then
            table.insert(items, UI.headerRow(row.text))
        elseif row.kind == "state" then
            table.insert(items, noteRow(row.text))
        else
            table.insert(items, { text = row.text, mandatory = row.mandatory, bold = row.kind == "add_all" or nil,
                callback = function() choose(row) end })
        end
    end
    return items
end

-- ---------------------------------------------------------------- a Hardcover series

local Entries = {}
Entries.__index = Entries

--- The series as the author's page has it now (read again after an Add).
function Entries:current()
    return Authors.findSeries(self.author.data, self.series.hardcover_id) or self.series
end

function Entries:items()
    local items = toItems(Authors.entries(self:current(), self.author:canAdd(), Authors.uncertain(self.author.data)), function(row)
        if row.kind == "add_all" then
            self:askAddAll()
        elseif row.kind == "add_all_off" then
            UI.info(row.info)
        else
            self:choose(row.entry)
        end
    end)
    if #items == 0 then table.insert(items, noteRow(_("Hardcover lists no books in this series."))) end
    return items
end

function Entries:rebuild()
    if self.menu then UI.setItems(self.menu, self:items()) end
end

function Entries:choose(entry)
    local s = self.session
    local title = entry.title or ""
    local action = Authors.entryAction(entry, self.author:canAdd(), s:feature("requests"))
    if action == "open" then
        s:showNovel(tonumber(entry.novel_id))
    elseif action == "elsewhere" then
        UI.info(T(_("%1 is in the library as an audiobook: listen in the Novarr app."), title))
    elseif action == "asked" then
        UI.info(title .. "\n\n" .. Authors.entryState(entry))
    elseif action == "request" then
        self:search(entry)
    elseif action == "add" then
        UI.choice(title, {
            { text = _("Add to the wanted list"), callback = function() self:add(entry) end },
            { text = _("Search for an edition…"), callback = function() self:search(entry) end },
        })
    else
        UI.info(T(_("%1 isn't in the library, and this Novarr server doesn't take requests."), title))
    end
end

--- The reader's own request search ("Request a book"), for this book.
function Entries:search(entry)
    local UIRequests = require("novarr.ui_requests")
    -- A title and author too long to search for: the title alone, else it is typed.
    local q = Requests.cleanQuery(Authors.requestQuery(entry, self.author:name())) or Requests.cleanQuery(entry.title)
    if not q then return UIRequests.ask(self.session, "book") end
    UIRequests.last_query.book = q -- what "Search again…" starts from
    UIRequests.search(self.session, "book", q)
end

--[[--
Sends an Add (call(api) -> data, e), reads the author's page again and
shows the server's words. not_found: what a 404 means here (nil: the usual).
]]
function Entries:send(call, not_found)
    local s = self.session
    s:whenConnected(function()
        local closer = UI.loading(_("Adding to the wanted list…"))
        local data, e = call(s.api)
        closer()
        if not data then
            UI.info(not_found and e and e.kind == "not_found" and not_found or s:errorText(e))
            return
        end
        self.author:fetch({ quiet = true })
        self:rebuild()
        UI.info(data.message or _("Added to the wanted list."))
    end, function()
        UI.info(_("No network connection: nothing can be added now."))
    end)
end

function Entries:add(entry)
    self:send(function(api)
        return api:wantedAdd(entry.title, Authors.entryAuthor(entry, self.author:name()), entry.cover_url)
    end, _("This Novarr server doesn't take requests (they may be turned off)."))
end

function Entries:askAddAll()
    local series = self:current()
    UI.confirm({
        text = Authors.addAllQuestion(series, self.author.data.add_all_note),
        ok_text = _("Add all"),
        ok = function()
            self:send(function(api) return api:wantedAddSeries(self.author:name(), series.hardcover_id) end)
        end,
    })
end

local function showEntries(author, series)
    local self = setmetatable({ session = author.session, kind = "author_entries", author = author, series = series }, Entries)
    self.menu = UI.showMenu(author.session, { title = series.name or "", items = self:items(), screen = self,
        multi_line = true })
    return self
end

-- ---------------------------------------------------------------- a plain list of series

--- rows: Authors.libraryRows / moreRows; choose(row).
local function showSeriesList(session, title, rows, choose)
    local screen = { session = session, kind = "author_series" }
    screen.menu = UI.showMenu(session, { title = title, items = toItems(rows, choose), screen = screen,
        multi_line = true })
    return screen
end

-- ---------------------------------------------------------------- an author

local Author = {}
Author.__index = Author

--- The author's name as the server writes it, once it answered.
function Author:name()
    local a = self.data and self.data.author
    return type(a) == "table" and a.name or self.asked
end

function Author:canAdd()
    return self.data ~= nil and self.data.can_add == true
end

function Author:items()
    local s = self.session
    local function choose(row) self:choose(row) end
    if self.data then
        local items = toItems(Authors.page(self.data), choose)
        if self.failed then table.insert(items, 1, UI.offlineRow(self.fetched_at)) end
        return items
    end
    -- Not read (yet): what the saved authors list knows of them.
    local items = {}
    local list, fetched_at = s:cached("series_authors")
    local kept = Authors.byName(list, self.asked)
    if self.failed then
        if kept then table.insert(items, UI.offlineRow(fetched_at)) end
        table.insert(items, { text = _("Connect to see everything by this author…"), callback = function()
            s:whenConnected(function() self:fetch() end, function()
                UI.info(_("No network connection."))
            end)
        end })
    end
    if kept then
        for _i, item in ipairs(toItems(Authors.page({ library = kept.series }), choose)) do table.insert(items, item) end
    else
        table.insert(items, noteRow(self.failed and _("This author's page hasn't been loaded: connect to load it.") or _("Loading…")))
    end
    return items
end

function Author:rebuild()
    if self.menu then UI.setItems(self.menu, self:items()) end
end

function Author:choose(row)
    if row.kind == "library" then
        showLibrarySeries(self.session, row.series.name)
    elseif row.kind == "more" then
        showEntries(self, row.series)
    elseif row.kind == "minor_fold" then
        showSeriesList(self.session, self:name(), Authors.moreRows(row.series),
            function(r) showEntries(self, r.series) end)
    end
end

--- Reads the page (already connected). opts.quiet: a failure keeps what is shown and says nothing.
function Author:fetch(opts)
    local s = self.session
    local closer = UI.loading(_("Loading…"))
    local data, e = s.api:authorCatalogue(self:name())
    closer()
    if data then
        self.data, self.failed, self.fetched_at = data, nil, Session.nowMs()
    else
        self.failed = true
        if not (opts and opts.quiet) then
            UI.info(e and e.kind == "not_found" and _("Novarr has no books by this author.") or s:errorText(e))
        end
    end
    self:rebuild()
end

--- Opens an author's page. name: as a book or the authors list writes it.
function UIAuthors.showAuthor(session, name)
    local self = setmetatable({ session = session, kind = "author", asked = name }, Author)
    self.menu = UI.showMenu(session, { title = name, items = self:items(), screen = self, multi_line = true })
    UIManager:nextTick(Session.wrap(function()
        session:whenOnline(function() self:fetch() end, function()
            self.failed = true
            self:rebuild()
        end)
    end))
    return self
end

-- ---------------------------------------------------------------- the authors

local List = {}
List.__index = List

function List:items()
    local s = self.session
    local data, fetched_at = s:cached("series_authors")
    local items = {}
    if s.last_errors.series_authors and data then table.insert(items, UI.offlineRow(fetched_at)) end
    if not data then
        table.insert(items, noteRow(_("The authors haven't been loaded yet: connect to load them.")))
        return items
    end
    table.insert(items, {
        text = self.query ~= "" and T(_("Search: %1"), self.query) or _("Find an author or a series…"),
        callback = function() self:askQuery() end,
    })
    if self.query ~= "" then
        table.insert(items, { text = _("Show all"), callback = function()
            self.query = ""
            self:rebuild()
        end })
    end
    local rows = Authors.list(data, self.query)
    for _i, item in ipairs(toItems(rows, function(row) self:choose(row) end)) do table.insert(items, item) end
    if #rows == 0 then
        table.insert(items, noteRow(self.query ~= "" and _("No author or series matches.") or _("No book series in the library yet.")))
    end
    return items
end

function List:rebuild()
    if self.menu then UI.setItems(self.menu, self:items()) end
end

function List:askQuery()
    UI.input({
        title = _("Find an author or a series"),
        value = self.query,
        hint = _("Author or series"),
        ok_text = _("Search"),
        callback = function(text)
            self.query = Authors.cleanQuery(text)
            self:rebuild()
        end,
    })
end

function List:choose(row)
    local s = self.session
    if row.key ~= "" then return UIAuthors.showAuthor(s, row.name) end
    -- "Unknown author" has no page: just the series.
    local unknown = Authors.byKey(s:cached("series_authors"), "")
    showSeriesList(s, row.name, Authors.libraryRows(unknown and unknown.series),
        function(r) showLibrarySeries(s, r.series.name) end)
end

function List:refresh()
    local s = self.session
    s:whenOnline(function()
        local closer = UI.loading(_("Loading…"))
        local _d, e = s:fetchInto("series_authors", function() return s.api:seriesAuthors() end, false)
        closer()
        if e and e.kind ~= "offline" then UI.info(s:errorText(e)) end
        self:rebuild()
    end, function()
        s.last_errors.series_authors = s.last_errors.series_authors or { time = Session.nowMs(), kind = "offline" }
        self:rebuild()
    end)
end

--- Opens Series by author.
function UIAuthors.show(session)
    local self = setmetatable({ session = session, kind = "series_authors", query = "" }, List)
    self.menu = UI.showMenu(session, { title = _("Series by author"), items = self:items(), screen = self })
    UIManager:nextTick(Session.wrap(function() self:refresh() end))
    return self
end

return UIAuthors
