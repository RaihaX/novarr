local T = ...
local Api = require("novarr.api")
local Json = require("novarr.json")

-- URL normalisation table (mirrors the iOS app's ServerURL.normalize).
local cases = {
    { "192.168.1.34", "http://192.168.1.34" },
    { "  192.168.1.34:8080  ", "http://192.168.1.34:8080" },
    { "192.168.1.34:8080/", "http://192.168.1.34:8080" },
    { "http://192.168.1.34:8080/api/v1", "http://192.168.1.34:8080" },
    { "http://192.168.1.34:8080/api/v1/", "http://192.168.1.34:8080" },
    { "http://192.168.1.34:8080/api", "http://192.168.1.34:8080" },
    { "HTTPS://Novarr.Example.TS.net", "https://novarr.example.ts.net" },
    { "https://host/novarr/", "https://host/novarr" },
    { "https://host/novarr/API/V1", "https://host/novarr" },
    { "host///", "http://host" },
    { "http://host/?x=1#frag", "http://host" },
    { "[fd7a::1]:8137", "http://[fd7a::1]:8137" },
    { "localhost:08137", "http://localhost:8137" },
    { "", nil },
    { "   ", nil },
    { "ftp://host", nil },
    { "http://", nil },
    { "http://host:abc", nil },
    { "http://host:70000", nil },
    { "two words", nil },
    { "http://user:pw@host", nil },
    { "http://ho$t", nil },
}
for _, c in ipairs(cases) do
    T.it("normalizeUrl " .. string.format("%q", c[1]), function()
        T.eq(Api.normalizeUrl(c[1]), c[2])
    end)
end

-- A fake transport that records requests and returns canned answers.
local function fake(responses)
    local log = {}
    local transport = function(req)
        table.insert(log, req)
        local r = responses[#log] or responses.default
        if type(r) == "function" then return r(req) end
        if r == "offline" then return nil, "connection refused" end
        return r
    end
    return transport, log
end

local function json(status, value, headers)
    return { status = status, headers = headers or {}, body = Json.encode(value) }
end

T.it("request sends Accept, User-Agent, JSON body and parses JSON", function()
    local transport, log = fake({ json(200, { success = true }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local ok = api:sendWrite({ kind = "progress", chapter_id = 5, progress = 40 }, 1234)
    T.truthy(ok)
    T.eq(log[1].method, "POST")
    T.eq(log[1].url, "http://h/api/v1/chapters/5/progress")
    T.eq(log[1].headers["Accept"], "application/json")
    T.eq(log[1].headers["Content-Type"], "application/json")
    T.contains(log[1].headers["User-Agent"], "NovarrKOReader/")
    local body = Json.decode(log[1].body)
    T.eq(body, { progress = 40, age = 1234 })
end)

T.it("progress with read sends read=true", function()
    local transport, log = fake({ json(200, { success = true }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    api:sendWrite({ kind = "progress", chapter_id = 5, progress = 100, read = true }, 0)
    T.eq(Json.decode(log[1].body), { progress = 100, read = true, age = 0 })
end)

T.it("set_read and bulk_read bodies", function()
    local transport, log = fake({ json(200, { success = true }), json(200, { success = true }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    api:sendWrite({ kind = "set_read", chapter_id = 9, read = false }, 7)
    api:sendWrite({ kind = "bulk_read", bulk = { read = true, scope = "up_to", novel_id = 2, anchor_id = 30 } }, 8)
    T.eq(log[1].url, "http://h/api/v1/chapters/9/read")
    T.eq(Json.decode(log[1].body), { read = false, age = 7 })
    T.eq(log[2].url, "http://h/api/v1/chapters/bulk-read")
    T.eq(Json.decode(log[2].body), { read = true, scope = "up_to", novel_id = 2, anchor_id = 30, age = 8 })
end)

T.it("ETag: sends If-None-Match and reports 304", function()
    local transport, log = fake({ { status = 304, headers = { etag = '"abc"' }, body = "" } })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local data, e, info = api:novels('"abc"')
    T.eq(data, nil)
    T.eq(e, nil)
    T.truthy(info.not_modified)
    T.eq(log[1].headers["If-None-Match"], '"abc"')
end)

T.it("returns the ETag of a 200", function()
    local transport = fake({ json(200, { novels = {} }, { etag = '"v2"' }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local data, _, info = api:novels()
    T.truthy(data)
    T.eq(info.etag, '"v2"')
    T.truthy(info.body:find("novels", 1, true))
end)

local classify = {
    { "offline", "offline" },
    { { status = 404, headers = {}, body = '{"message":"No query results"}' }, "not_found" },
    { { status = 422, headers = {}, body = '{"message":"The read field is required."}' }, "invalid" },
    { { status = 500, headers = {}, body = "oops" }, "server" },
    { { status = 503, headers = {}, body = "" }, "server" },
    { { status = 200, headers = {}, body = "<html>Captive portal</html>" }, "server" },
    { { status = 404, headers = {}, body = "<html>404 Not Found</html>" }, "server" },
    { { status = 404, headers = {}, body = "" }, "server" },
    { { status = 400, headers = {}, body = "<html>Bad Request</html>" }, "server" },
    { { status = 405, headers = {}, body = "<html>Method Not Allowed</html>" }, "server" },
    { { status = 401, headers = {}, body = "<html>Router login</html>" }, "server" },
    { { status = 405, headers = {}, body = '{"message":"Method Not Allowed"}' }, "invalid" },
    { { status = 429, headers = {}, body = '{"message":"Too Many Attempts."}' }, "invalid" },
}
for i, c in ipairs(classify) do
    T.it("classifies failure " .. i .. " as " .. c[2], function()
        local api = Api.new({ base_url = "http://h", transport = fake({ c[1] }) })
        local data, e = api:chapter(1)
        T.eq(data, nil)
        T.eq(e.kind, c[2])
    end)
end

T.it("422 keeps the server message", function()
    local api = Api.new({ base_url = "http://h", transport = fake({ classify[3][1] }) })
    local _, e = api:chapter(1)
    T.eq(e.message, "The read field is required.")
end)

T.it("meta: accepts Novarr, rejects others", function()
    local api = Api.new({ base_url = "http://h", transport = fake({
        json(200, { app = "novarr", api_version = 1 }),
        json(200, { app = "something" }),
        { status = 404, headers = {}, body = "<html>nope</html>" },
        { status = 200, headers = {}, body = "<html>router</html>" },
        "offline",
        json(200, { app = "Novarr", api_version = 0 }),
    }) })
    T.truthy(api:meta())
    local _, e2 = api:meta(); T.eq(e2.kind, "not_novarr")
    local _, e3 = api:meta(); T.eq(e3.kind, "not_novarr")
    local _, e4 = api:meta(); T.eq(e4.kind, "not_novarr")
    local _, e5 = api:meta(); T.eq(e5.kind, "offline")
    local _, e6 = api:meta(); T.eq(e6.kind, "not_novarr")
end)

T.it("simulated offline never calls the transport", function()
    local transport, log = fake({ json(200, {}) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    Api.simulate_offline = true
    local data, e = api:home()
    Api.simulate_offline = false
    T.eq(data, nil)
    T.eq(e.kind, "offline")
    T.eq(#log, 0)
end)

T.it("retryable classes", function()
    T.truthy(Api.isRetryable({ kind = "offline" }))
    T.truthy(Api.isRetryable({ kind = "server" }))
    T.falsy(Api.isRetryable({ kind = "not_found" }))
    T.falsy(Api.isRetryable({ kind = "invalid" }))
    for _, status in ipairs({ 408, 425, 429 }) do
        T.truthy(Api.isRetryable({ kind = "invalid", status = status }), status)
    end
    for _, status in ipairs({ 400, 405, 409, 422 }) do
        T.falsy(Api.isRetryable({ kind = "invalid", status = status }), status)
    end
    T.falsy(Api.isRetryable({ kind = "not_found", status = 404 }))
end)

T.it("a Novarr 404 (unknown address or missing record) stays not_found for the callers that try an endpoint", function()
    for _, message in ipairs({ "The route api/v1/x could not be found.", "No query results for model [App\\Models\\Novel] 7", "" }) do
        local api = Api.new({ base_url = "http://h", transport = fake({ default = json(404, { message = message }) }) })
        T.eq(api:position(7), false)
        T.eq(api:stats(), false)
        local calls = {
            function() return api:searchStart({ type = "popular", source = "nb", page = 1 }) end,
            function() return api:searchStatus("a") end,
            function() return api:checkStatus(7) end,
            function() return api:highlights(7, 1, 50) end,
            function() return api:pairingStatus("s") end,
            function() return api:requestSearchStart("q", "novel") end,
            function() return api:authorCatalogue("A") end,
            function() return api:wantedAdd("T") end,
            function() return api:pluginManifest() end,
            function() return api:pluginFile("main.lua") end,
        }
        for i, call in ipairs(calls) do
            local data, e = call()
            T.eq(data, nil, "call " .. i)
            T.eq({ e.kind, e.status }, { "not_found", 404 }, "call " .. i)
        end
    end
end)

T.it("a router's 404 page says nothing about what the server offers", function()
    local api = Api.new({ base_url = "http://h",
        transport = fake({ default = { status = 404, headers = {}, body = "<html>404</html>" } }) })
    for _, name in ipairs({ "stats", "position", "pluginManifest" }) do
        local data, e = api[name](api, 7)
        T.eq(data, nil, name)
        T.eq(e.kind, "server", name)
    end
end)

T.it("a 401 after a redirect that lost the token never unlinks; an ordinary one still does", function()
    local told = 0
    local answer = json(401, { message = "Unauthenticated.", code = "unauthenticated" })
    answer.credentials_dropped = true
    local api = Api.new({ base_url = "http://h", transport = fake({ answer, json(401, { message = "Unauthenticated." }) }),
        auth = { token = function() return "tok" end, on_unauthenticated = function() told = told + 1 end } })
    local _d, e = api:novels()
    T.eq(e.kind, "server")
    T.eq(told, 0)
    _d, e = api:novels()
    T.eq(e.kind, "unauthenticated")
    T.eq(told, 1)
end)

T.it("JSON null becomes nil", function()
    local v = Json.decode('{"a":null,"b":[1,null],"c":{"d":null,"e":1}}')
    T.eq(v.a, nil)
    T.eq(v.c.d, nil)
    T.eq(v.c.e, 1)
    T.eq(Json.decode("not json"), nil)
    T.eq(Json.decode(""), nil)
    T.eq(Json.encode(Json.array({})), "[]")
end)

-- ---------------------------------------------------------------- discover, add, check

T.it("browse: query string encoded, long timeouts, type/source/q/page/per_page", function()
    local transport, log = fake({ json(200, { items = {}, page = 2, has_more = false }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local data = api:browse({ type = "search", source = "novelfull", q = "Shadow & Slave/é", page = 2, per_page = 20 })
    T.truthy(data)
    T.eq(log[1].method, "GET")
    T.eq(log[1].url, "http://h/api/v1/discover/browse?type=search&source=novelfull&q=Shadow%20%26%20Slave%2F%C3%A9&page=2&per_page=20")
    T.truthy(log[1].total_timeout >= 120, "total timeout at least 120 s")
    T.truthy(log[1].block_timeout >= 120, "block timeout as long (the server holds the answer)")
end)

T.it("browse: empty values are left out of the query", function()
    local transport, log = fake({ json(200, { items = {} }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    api:browse({ type = "popular", q = "", page = 1 })
    T.eq(log[1].url, "http://h/api/v1/discover/browse?type=popular&page=1")
end)

T.it("browse: 502 is a server error carrying the server's message apart", function()
    local api = Api.new({ base_url = "http://h", transport = fake({
        { status = 502, headers = {}, body = '{"message":"Couldn\'t load this list from the source. Try again later."}' } }) })
    local data, e = api:browse({ type = "popular" })
    T.eq(data, nil)
    T.eq(e.kind, "server")
    T.eq(e.status, 502)
    T.eq(e.message, nil)
    T.eq(e.server_message, "Couldn't load this list from the source. Try again later.")
end)

T.it("addNovel: POST title and url; 201 and 200 both return the novel", function()
    local transport, log = fake({
        json(201, { novel = { id = 9, name = "Shadow Slave" }, already_in_library = false }),
        json(200, { novel = { id = 2, name = "Shadow Slave" }, already_in_library = true }),
        { status = 422, headers = {}, body = '{"message":"The url field must be a valid URL.","errors":{"url":["x"]}}' },
        { status = 503, headers = {}, body = '{"message":"Another novel is being added right now. Try again in a moment."}' },
    })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local d1, _e1, i1 = api:addNovel("Shadow Slave", "https://novelping.com/novel/shadow-slave")
    T.eq(log[1].method, "POST")
    T.eq(log[1].url, "http://h/api/v1/novels")
    T.eq(Json.decode(log[1].body), { title = "Shadow Slave", url = "https://novelping.com/novel/shadow-slave" })
    T.eq(d1.novel.id, 9)
    T.eq(i1.status, 201)
    local d2 = api:addNovel("Shadow Slave", "u")
    T.truthy(d2.already_in_library)
    local _d3, e3 = api:addNovel("x", "bad")
    T.eq(e3.kind, "invalid")
    T.eq(e3.message, "The url field must be a valid URL.")
    local _d4, e4 = api:addNovel("x", "u")
    T.eq(e4.status, 503)
    T.contains(e4.server_message, "Another novel")
end)

T.it("addNovel: 409 is a duplicate with the existing novel; force sends force=1", function()
    local transport, log = fake({
        json(409, { message = "Shadow Slave is already in the library (from novelfull.com).",
            duplicate = { id = 42, title = "Shadow Slave", source = "novelfull.com" } }),
        json(201, { novel = { id = 43, name = "Shadow Slave" }, already_in_library = false }),
        json(409, { message = "x" }),
    })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local d, e = api:addNovel("Shadow Slave", "https://novelping.com/novel/shadow-slave")
    T.eq(d, nil)
    T.eq(e.kind, "duplicate")
    T.eq(e.status, 409)
    T.eq(e.duplicate, { id = 42, title = "Shadow Slave", source = "novelfull.com" })
    T.eq(Json.decode(log[1].body).force, nil, "no force the first time")
    local d2 = api:addNovel("Shadow Slave", "https://novelping.com/novel/shadow-slave", true)
    T.eq(d2.novel.id, 43)
    T.eq(Json.decode(log[2].body), { title = "Shadow Slave", url = "https://novelping.com/novel/shadow-slave", force = 1 })
    local _d3, e3 = api:addNovel("x", "u")
    T.eq(e3.kind, "duplicate")
    T.eq(e3.duplicate.id, nil, "a 409 without the duplicate object")
end)

T.it("a manga chapter fetched as text (422 medium manga) is its own kind", function()
    local api = Api.new({ base_url = "http://h", transport = fake({
        json(422, { message = "This chapter belongs to a manga: it has page images, not text. Use /api/v1/chapters/5/pages.",
            medium = "manga" }),
        json(422, { message = "Something else." }),
    }) })
    local _d, e = api:chapter(5)
    T.eq(e.kind, "manga")
    T.eq(e.status, 422)
    T.falsy(Api.isRetryable(e))
    local _d2, e2 = api:chapter(5)
    T.eq(e2.kind, "invalid")
end)

T.it("a comic chapter fetched as text (422 medium comic, 1.14.0) is a page chapter too", function()
    local api = Api.new({ base_url = "http://h", transport = fake({
        json(422, { message = "This chapter belongs to a comic.", medium = "comic", pages = true }),
        json(422, { message = "Manga.", medium = "manga", pages = true }),
    }) })
    local _d, e = api:chapter(7)
    T.eq(e.kind, "manga")
    T.eq(e.medium, "comic")
    T.eq(e.status, 422)
    T.falsy(Api.isRetryable(e))
    local _d2, e2 = api:chapter(7)
    T.eq(e2.kind, "manga")
    T.eq(e2.medium, "manga")
end)

T.it("foreignAnswer: anything but a JSON object where JSON was expected", function()
    T.truthy(Api.foreignAnswer({ status = 200, body = "<html>Hotel login</html>" }))
    T.truthy(Api.foreignAnswer({ status = 302, body = "" }))
    T.truthy(Api.foreignAnswer({ status = 401, body = "<html>Login</html>" }))
    T.falsy(Api.foreignAnswer({ status = 200, body = '{"novels":[]}' }))
    T.falsy(Api.foreignAnswer({ status = 404, body = '{"message":"Not Found"}' }))
    T.falsy(Api.foreignAnswer({ status = 304, body = "" }))
    T.falsy(Api.foreignAnswer({ status = 204, body = "" }))
    T.falsy(Api.foreignAnswer(nil))
end)

T.it("check: POST starts, GET reads, the check object is returned", function()
    local transport, log = fake({
        json(202, { check = { status = "running", new_chapters = 0 } }),
        json(200, { check = { status = "done", new_chapters = 3 } }),
        json(200, { nothing = true }),
    })
    local api = Api.new({ base_url = "http://h", transport = transport })
    T.eq(api:checkStart(7).status, "running")
    T.eq(log[1].method, "POST")
    T.eq(log[1].url, "http://h/api/v1/novels/7/check")
    T.eq(api:checkStatus(7).new_chapters, 3)
    T.eq(log[2].method, "GET")
    local c, e = api:checkStatus(7)
    T.eq(c, nil)
    T.eq(e.kind, "server")
end)

T.it("searchStart: POST /discover/searches with the browse parameters; searchStatus: GET by id", function()
    local transport, log = fake({
        json(202, { search = { id = "a-b_1", status = "running" } }),
        json(200, { search = { id = "a-b_1", status = "done", result = { items = {}, page = 1, has_more = false } } }),
        json(200, { nothing = true }),
        json(404, {}),
        json(405, { message = "Method Not Allowed" }),
    })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local st = api:searchStart({ type = "search", source = "nb", q = "sword", page = 2, per_page = 20 })
    T.eq(st, { id = "a-b_1", status = "running" })
    T.eq(log[1].method, "POST")
    T.eq(log[1].url, "http://h/api/v1/discover/searches")
    T.eq(Json.decode(log[1].body), { type = "search", source = "nb", q = "sword", page = 2, per_page = 20 })
    T.eq(api:searchStatus("a-b_1").status, "done")
    T.eq(log[2].method, "GET")
    T.eq(log[2].url, "http://h/api/v1/discover/searches/a-b_1")
    local s, e = api:searchStatus("a-b_1")
    T.eq(s, nil)
    T.eq(e.kind, "server")
    local _s, e404 = api:searchStart({ type = "popular", source = "nb", page = 1, per_page = 20 })
    T.eq(e404.kind, "not_found")
    T.eq(Json.decode(log[4].body).q, nil, "no q for a list")
    local _s2, e405 = api:searchStart({ type = "popular", source = "nb", page = 1 })
    T.eq({ e405.kind, e405.status }, { "invalid", 405 })
end)

T.it("highlight writes: POST with chapter, excerpt, note (null when cleared); DELETE answers 204", function()
    local transport, log = fake({
        json(201, { highlight = { id = 12, chapter_id = 5 } }),
        json(200, { highlight = { id = 12 } }),
        { status = 204, headers = {}, body = "" },
        json(404, {}),
    })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local ok, data = api:sendWrite({ kind = "highlight", chapter_id = 5, excerpt = "Text", note = "n", hkey = "5:x" }, 10)
    T.truthy(ok)
    T.eq(data.highlight.id, 12)
    T.eq(log[1].url, "http://h/api/v1/highlights")
    T.eq(Json.decode(log[1].body), { chapter_id = 5, excerpt = "Text", note = "n" })
    api:sendWrite({ kind = "highlight", chapter_id = 5, excerpt = "Text", hkey = "5:x", note_cleared = true }, 10)
    T.contains(log[2].body, '"note":null')
    T.truthy(api:sendWrite({ kind = "highlight_delete", id = 12 }, 10))
    T.eq(log[3].method, "DELETE")
    T.eq(log[3].url, "http://h/api/v1/highlights/12")
    local gone, e = api:sendWrite({ kind = "highlight_delete", id = 13 }, 10)
    T.eq(gone, nil)
    T.eq(e.kind, "not_found")
end)

T.it("highlights list: GET with novel_id, page, per_page", function()
    local transport, log = fake({ json(200, { highlights = {}, page = 2, has_more = false }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    T.eq(api:highlights(42, 2, 50).page, 2)
    T.eq(log[1].url, "http://h/api/v1/highlights?novel_id=42&page=2&per_page=50")
end)

-- ---------------------------------------------------------------- device headers (1.8.0)

local DEVICE = { id = "k_AbCdEfGhIjKlMnOpQrStUv", name = "Kindle PaperWhite 5" }

T.it("every write carries X-Novarr-Device and X-Novarr-Device-Name; bodies unchanged", function()
    local transport, log = fake({ default = json(200, { success = true, highlight = { id = 3 } }) })
    local api = Api.new({ base_url = "http://h", transport = transport, device = DEVICE })
    api:sendWrite({ kind = "progress", chapter_id = 5, progress = 40 }, 12)
    api:sendWrite({ kind = "set_read", chapter_id = 9, read = true }, 7)
    api:sendWrite({ kind = "bulk_read", bulk = { read = true, scope = "all", novel_id = 2 } }, 8)
    api:sendWrite({ kind = "highlight", chapter_id = 5, excerpt = "x", hkey = "k" }, 1)
    T.eq(#log, 4)
    for i = 1, 4 do
        T.eq(log[i].headers["X-Novarr-Device"], DEVICE.id, "request " .. i)
        T.eq(log[i].headers["X-Novarr-Device-Name"], "Kindle PaperWhite 5", "request " .. i)
        T.contains(log[i].headers["User-Agent"], "NovarrKOReader/")
    end
    T.eq(Json.decode(log[1].body), { progress = 40, age = 12 })
    T.eq(Json.decode(log[2].body), { read = true, age = 7 })
end)

T.it("reads do not carry the device headers", function()
    local transport, log = fake({ json(200, { novels = {} }) })
    local api = Api.new({ base_url = "http://h", transport = transport, device = DEVICE })
    api:novels()
    T.eq(log[1].headers["X-Novarr-Device"], nil)
end)

T.it("no device (or an invalid id): writes work as before, without the headers", function()
    for _, device in ipairs({ false, { id = "short" }, { id = "bad id with spaces" } }) do
        local transport, log = fake({ json(200, { success = true }) })
        local api = Api.new({ base_url = "http://h", transport = transport, device = device or nil })
        T.truthy(api:sendWrite({ kind = "progress", chapter_id = 5, progress = 40 }, 0))
        T.eq(log[1].headers["X-Novarr-Device"], nil)
        T.eq(log[1].headers["X-Novarr-Device-Name"], nil)
    end
end)

T.it("device name header: printable ASCII, at most 40 characters, left out when empty", function()
    local transport, log = fake({ default = json(200, { success = true }) })
    local api = Api.new({ base_url = "http://h", transport = transport,
        device = { id = DEVICE.id, name = "  Kindle\n" .. string.rep("x", 60) } })
    api:sendWrite({ kind = "progress", chapter_id = 5, progress = 1 }, 0)
    T.eq(log[1].headers["X-Novarr-Device-Name"], ("Kindle" .. string.rep("x", 60)):sub(1, 40))
    api.device = { id = DEVICE.id, name = "\226\128\162" }
    api:sendWrite({ kind = "progress", chapter_id = 5, progress = 1 }, 0)
    T.eq(log[2].headers["X-Novarr-Device"], DEVICE.id)
    T.eq(log[2].headers["X-Novarr-Device-Name"], nil)
end)

T.it("writes queued by 1.7.0 (no device in the entry) get the headers when replayed", function()
    local Queue = require("novarr.queue")
    local Sync = require("novarr.sync")
    local saved = {
        { kind = "progress", chapter_id = 5, novel_id = 1, progress = 30, at = 1000, seq = 1 },
        { kind = "set_read", chapter_id = 6, novel_id = 1, read = true, at = 2000, seq = 2 },
    }
    local q = Queue.new({ load = function() return saved end, save = function() end, now = function() return 5000 end })
    local transport, log = fake({ default = json(200, { success = true }) })
    local api = Api.new({ base_url = "http://h", transport = transport, device = DEVICE })
    local r = Sync.flush({ api = api, queue = q, now = function() return 5000 end })
    T.eq(r.sent, 2)
    T.eq(log[1].headers["X-Novarr-Device"], DEVICE.id)
    T.eq(log[2].headers["X-Novarr-Device"], DEVICE.id)
    T.eq(Json.decode(log[1].body), { progress = 30, age = 4000 })
end)

-- ---------------------------------------------------------------- latest position

T.it("position: GET novels/{id}/position with a short timeout", function()
    local p = { chapter_id = 123, chapter_label = "Chapter 124: The Gate", chapter_number = "124", progress = 40,
        downloaded = true, device_id = "w_12345678", device_name = "iPhone", at = "2026-11-18T02:10:00+00:00",
        age_seconds = 7200 }
    local transport, log = fake({ json(200, { position = p }) })
    local api = Api.new({ base_url = "http://h", transport = transport, device = DEVICE })
    local got = api:position(7)
    T.eq(log[1].method, "GET")
    T.eq(log[1].url, "http://h/api/v1/novels/7/position")
    T.truthy(log[1].block_timeout <= 3)
    T.truthy(log[1].total_timeout <= 3)
    T.eq(got.chapter_id, 123)
    T.eq(got.age_seconds, 7200)
end)

T.it("position: null, an older server (404) -> false; offline / garbage -> nil, err", function()
    local api = Api.new({ base_url = "http://h", transport = fake({ json(200, { position = Json.null }) }) })
    T.eq(api:position(7), false)
    api = Api.new({ base_url = "http://h", transport = fake({ { status = 404, headers = {}, body = '{"message":"Not Found"}' } }) })
    T.eq(api:position(7), false)
    api = Api.new({ base_url = "http://h", transport = fake({ "offline" }) })
    local p, e = api:position(7)
    T.eq(p, nil)
    T.eq(e.kind, "offline")
    api = Api.new({ base_url = "http://h", transport = fake({ json(200, { position = { chapter_id = "x" } }) }) })
    p, e = api:position(7)
    T.eq(p, nil)
    T.eq(e.kind, "server")
    api = Api.new({ base_url = "http://h", transport = fake({ { status = 500, headers = {}, body = "" } }) })
    T.eq(api:position(7), nil)
end)

T.it("position: sends this device's headers, where it is, and returns the furthest place", function()
    local p = { chapter_id = 100, progress = 10, device_id = DEVICE.id, device_name = "Kindle", at = "x", age_seconds = 5 }
    local f = { chapter_id = 123, chapter_label = "Chapter 1188", progress = 100, downloaded = true,
        device_id = "i_phone1234567", device_name = "iPhone", at = "y", age_seconds = 60, ahead = true }
    local transport, log = fake({ json(200, { position = p, other = Json.null, furthest = f }) })
    local api = Api.new({ base_url = "http://h", transport = transport, device = DEVICE })
    local got, e, furthest = api:position(7, 100, 9.6)
    T.eq(log[1].url, "http://h/api/v1/novels/7/position?chapter=100&progress=10")
    T.eq(log[1].headers["X-Novarr-Device"], DEVICE.id)
    T.eq(log[1].headers["X-Novarr-Device-Name"], DEVICE.name)
    T.eq(got.chapter_id, 100)
    T.eq(e, nil)
    T.eq(furthest.chapter_id, 123)
    T.eq(furthest.ahead, true)
end)

T.it("position: progress clamped and optional; furthest null or missing -> nil", function()
    local transport, log = fake({ json(200, { position = Json.null, furthest = Json.null }),
        json(200, { position = { chapter_id = 5 } }), json(200, { position = { chapter_id = 5 }, furthest = { chapter_id = "x" } }) })
    local api = Api.new({ base_url = "http://h", transport = transport, device = DEVICE })
    local got, _e, furthest = api:position(7, 100, 250)
    T.eq(log[1].url, "http://h/api/v1/novels/7/position?chapter=100&progress=100")
    T.eq(got, false)
    T.eq(furthest, nil)
    got, _e, furthest = api:position(7, 100)
    T.eq(log[2].url, "http://h/api/v1/novels/7/position?chapter=100")
    T.eq(got.chapter_id, 5)
    T.eq(furthest, nil, "an older server")
    got, _e, furthest = api:position(7, 100, -3)
    T.eq(log[3].url, "http://h/api/v1/novels/7/position?chapter=100&progress=0")
    T.eq(furthest, nil, "garbage")
end)

T.it("position: furthest without a position of this device's own", function()
    local f = { chapter_id = 123, progress = 50, device_id = "i_phone1234567", at = "y", ahead = true }
    local api = Api.new({ base_url = "http://h", transport = fake({ json(200, { position = Json.null, furthest = f }) }) })
    local got, _e, furthest = api:position(7, 100, 0)
    T.eq(got, false)
    T.eq(furthest.chapter_id, 123)
end)

-- ---------------------------------------------------------------- books (1.12.0)

T.it("books: only a meta saying books = true supports them", function()
    T.eq(Api.supportsBooks({ app = "novarr", books = true }), true)
    T.eq(Api.supportsBooks({ app = "novarr" }), false, "older server: no key")
    T.eq(Api.supportsBooks({ app = "novarr", books = false }), false)
    T.eq(Api.supportsBooks({ app = "novarr", books = "yes" }), false, "only a real true")
    T.eq(Api.supportsBooks(nil), false)
end)

T.it("books: the text medium only when the server has books", function()
    T.eq(Api.textMedium(true), "text")
    T.eq(Api.textMedium(false), nil)
    T.eq(Api.textMedium(nil), nil)
end)

T.it("books: novels and home send medium=text when asked, nothing otherwise", function()
    local transport, log = fake({ default = json(200, { novels = {} }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    api:novels(nil, Api.textMedium(true))
    api:home(Api.textMedium(true))
    -- An older server: exactly the requests of 1.11 (it answers 422 to unknown media).
    api:novels(nil, Api.textMedium(false))
    api:home(Api.textMedium(false))
    api:novels()
    T.eq(log[1].url, "http://h/api/v1/novels?medium=text")
    T.eq(log[2].url, "http://h/api/v1/home?medium=text")
    T.eq(log[3].url, "http://h/api/v1/novels")
    T.eq(log[4].url, "http://h/api/v1/home")
    T.eq(log[5].url, "http://h/api/v1/novels")
end)

T.it("books: the ETag still goes with medium=text", function()
    local transport, log = fake({ { status = 304, headers = { etag = '"t1"' }, body = "" } })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local _d, _e, info = api:novels('"t1"', "text")
    T.truthy(info.not_modified)
    T.eq(log[1].headers["If-None-Match"], '"t1"')
    T.eq(log[1].url, "http://h/api/v1/novels?medium=text")
end)

-- ---------------------------------------------------------------- 1.13.0

T.it("features: each from meta, false on an older server", function()
    local f = Api.features({ app = "novarr", lists = true, favourites = true, requests = true, updates = true,
        manga_cbz = true, audiobooks = true })
    T.eq(f, { lists = true, want_to_read = true, favourites = true, requests = true, updates = true,
        stats = false, manga_cbz = true, comics = false, audiobooks = true, series_authors = false,
        author_catalogue = false })
    T.eq(Api.features({ app = "novarr" }), { lists = false, want_to_read = false, favourites = false,
        requests = false, updates = false, stats = false, manga_cbz = false, comics = false, audiobooks = false,
        series_authors = false, author_catalogue = false })
    T.eq(Api.features(nil).lists, false)
    T.eq(Api.features({ requests = "yes" }).requests, false, "only a real true")
    T.eq(Api.features({ stats = true }).stats, true)
    T.eq(Api.features({ stats = { enabled = true } }).stats, true, "an object for stats counts")
    T.eq(Api.features({ stats = { enabled = false } }).stats, false)
    T.eq(Api.features({ stats = {} }).stats, false)
end)

T.it("features (1.14.0): comics only when meta says comics = true", function()
    T.eq(Api.features({ app = "novarr", comics = true, manga_cbz = true }).comics, true)
    T.eq(Api.features({ app = "novarr", manga_cbz = true }).comics, false, "an older server")
    T.eq(Api.features({ comics = "yes" }).comics, false, "only a real true")
end)

T.it("library medium: all with manga as CBZ, else as 1.12.0", function()
    T.eq(Api.libraryMedium(true, true), "all")
    T.eq(Api.libraryMedium(false, true), "all")
    T.eq(Api.libraryMedium(true, false), "text")
    T.eq(Api.libraryMedium(false, false), nil)
end)

T.it("lists: GET lists, want-to-read, favourites (medium optional)", function()
    local transport, log = fake({ default = json(200, { lists = {}, items = {} }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    api:lists()
    api:wantToRead()
    api:favourites("book")
    T.eq(log[1].url, "http://h/api/v1/lists")
    T.eq(log[1].method, "GET")
    T.eq(log[2].url, "http://h/api/v1/want-to-read")
    T.eq(log[3].url, "http://h/api/v1/favourites?medium=book")
end)

T.it("lists: toggles are PUT on / DELETE off, with the device headers", function()
    local transport, log = fake({ default = json(200, { want_to_read = true, list = { id = 1 } }) })
    local api = Api.new({ base_url = "http://h", transport = transport, device = { id = "abcdef123456", name = "Kindle" } })
    T.truthy(api:setWantToRead(5, true))
    api:setWantToRead(5, false)
    api:setFavourite(6, true)
    api:setFavourite(6, false)
    api:setInList(3, 7, true)
    api:setInList(3, 7, false)
    T.eq({ log[1].method, log[1].url }, { "PUT", "http://h/api/v1/novels/5/want-to-read" })
    T.eq({ log[2].method, log[2].url }, { "DELETE", "http://h/api/v1/novels/5/want-to-read" })
    T.eq({ log[3].method, log[3].url }, { "PUT", "http://h/api/v1/novels/6/favourite" })
    T.eq({ log[4].method, log[4].url }, { "DELETE", "http://h/api/v1/novels/6/favourite" })
    T.eq({ log[5].method, log[5].url }, { "PUT", "http://h/api/v1/lists/3/novels/7" })
    T.eq({ log[6].method, log[6].url }, { "DELETE", "http://h/api/v1/lists/3/novels/7" })
    T.eq(log[1].headers["X-Novarr-Device"], "abcdef123456")
    T.eq(log[1].body, nil, "no body")
end)

T.it("lists: createList POSTs the name; a 422 keeps the server's message", function()
    local transport, log = fake({ json(201, { list = { id = 9, name = "Beach" } }),
        json(422, { message = "You already have a list called Beach." }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local data = api:createList("Beach")
    T.eq(data.list.id, 9)
    T.eq(Json.decode(log[1].body), { name = "Beach" })
    local none, e = api:createList("Beach")
    T.eq(none, nil)
    T.eq(e.kind, "invalid")
    T.eq(e.message, "You already have a list called Beach.")
end)

T.it("requests: search start POSTs q and medium; status GETs by id", function()
    local transport, log = fake({ json(202, { search = { id = "s1", status = "running" } }),
        json(200, { search = { id = "s1", status = "done", results = {} } }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local s = api:requestSearchStart("Dune", "book")
    T.eq(s.id, "s1")
    T.eq(log[1].method, "POST")
    T.eq(log[1].url, "http://h/api/v1/requests/searches")
    T.eq(Json.decode(log[1].body), { q = "Dune", medium = "book" })
    local done = api:requestSearchStatus("s1")
    T.eq(done.status, "done")
    T.eq(log[2].url, "http://h/api/v1/requests/searches/s1")
end)

T.it("requests: a search answer without a search object is a server error; 429 keeps its message", function()
    local api = Api.new({ base_url = "http://h", transport = fake({ json(202, { nope = true }),
        json(429, { message = "A search is already running.", code = "search_running" }) }) })
    local s, e = api:requestSearchStart("x", "novel")
    T.eq(s, nil)
    T.eq(e.kind, "server")
    s, e = api:requestSearchStart("x", "novel")
    T.eq(e.kind, "invalid")
    T.eq(e.status, 429)
    T.eq(e.message, "A search is already running.")
end)

T.it("requests: create sends search_id, key and a note only when given", function()
    local transport, log = fake({ json(201, { request = { id = 4 }, joined = false }),
        json(200, { request = { id = 4 }, joined = true }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local data, _e, info = api:requestCreate("s1", "k1", "")
    T.eq(data.joined, false)
    T.eq(info.status, 201)
    T.eq(Json.decode(log[1].body), { search_id = "s1", key = "k1" })
    data = api:requestCreate("s1", "k1", "the 2nd edition")
    T.eq(data.joined, true)
    T.eq(Json.decode(log[2].body), { search_id = "s1", key = "k1", note = "the 2nd edition" })
end)

T.it("requests: mine with scope=mine; cancel is DELETE (204)", function()
    local transport, log = fake({ json(200, { requests = {}, page = 1, has_more = false }),
        { status = 204, headers = {}, body = "" } })
    local api = Api.new({ base_url = "http://h", transport = transport })
    api:requests()
    T.eq(log[1].url, "http://h/api/v1/requests?scope=mine")
    T.truthy(api:requestCancel(12))
    T.eq({ log[2].method, log[2].url }, { "DELETE", "http://h/api/v1/requests/12" })
end)

T.it("feeds: notifications and updates send the cursor only when there is one, with short timeouts", function()
    local transport, log = fake({ default = json(200, { cursor = "c2", items = {}, series = {} }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    api:notifications(nil)
    api:notifications("rn1:Mg")
    api:updates(nil)
    api:updates("u1:abc=")
    T.eq(log[1].url, "http://h/api/v1/notifications")
    T.eq(log[2].url, "http://h/api/v1/notifications?since=rn1%3AMg")
    T.eq(log[3].url, "http://h/api/v1/updates")
    T.eq(log[4].url, "http://h/api/v1/updates?since=u1%3Aabc%3D")
    T.eq(log[1].total_timeout, Api.FEED_TOTAL_TIMEOUT)
end)

T.it("stats: the answer, false on a server without them (404), nil, err otherwise", function()
    local api = Api.new({ base_url = "http://h", transport = fake({ json(200, { stats = { streak = 3 } }),
        json(404, { message = "The route api/v1/stats could not be found." }), "offline" }) })
    T.eq(api:stats().stats.streak, 3)
    T.eq(api:stats(), false)
    local none, e = api:stats()
    T.eq(none, nil)
    T.eq(e.kind, "offline")
end)

T.it("manga: chapter pages GET; the CBZ path carries width and grey only when given", function()
    local transport, log = fake({ json(200, { chapter = { id = 5 }, pages = {} }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    api:chapterPages(5)
    T.eq(log[1].url, "http://h/api/v1/chapters/5/pages")
    T.eq(Api.cbzPath(5, 1236, true), "/api/v1/chapters/5/cbz?max_width=1236&gray=1")
    T.eq(Api.cbzPath(5, 1072.6, false), "/api/v1/chapters/5/cbz?max_width=1072")
    T.eq(Api.cbzPath(5), "/api/v1/chapters/5/cbz")
end)

-- ---------------------------------------------------------------- 1.17.0: series by author

T.it("features (1.17.0): series_authors and author_catalogue, only a real true", function()
    local f = Api.features({ app = "novarr", series_authors = true, author_catalogue = true })
    T.eq({ f.series_authors, f.author_catalogue }, { true, true })
    f = Api.features({ app = "novarr", series_authors = true, author_catalogue = false })
    T.eq({ f.series_authors, f.author_catalogue }, { true, false }, "Hardcover is not set up")
    f = Api.features({ series_authors = "yes" })
    T.eq({ f.series_authors, f.author_catalogue }, { false, false })
end)

T.it("series by author: GET series/authors, and an author's page with the name encoded", function()
    local transport, log = fake({ json(200, { authors = {} }), json(200, { author = { name = "B. V. Larson" } }),
        { status = 404, headers = {}, body = Json.encode({ message = "None.", code = "unknown_author" }) } })
    local api = Api.new({ base_url = "http://h", transport = transport })
    T.truthy(api:seriesAuthors())
    T.eq({ log[1].method, log[1].url }, { "GET", "http://h/api/v1/series/authors" })
    T.eq(api:authorCatalogue("B. V. Larson & é").author.name, "B. V. Larson")
    T.eq({ log[2].method, log[2].url }, { "GET", "http://h/api/v1/authors/catalogue?author=B.%20V.%20Larson%20%26%20%C3%A9" })
    local none, e = api:authorCatalogue("Nobody")
    T.eq(none, nil)
    T.eq(e.kind, "not_found")
end)

T.it("wanted: the owner's Add sends only what there is; refusals keep the server's words", function()
    local transport, log = fake({ json(200, { state = "added", message = "Added.", request_id = 4 }),
        json(200, { state = "already" }), json(403, { message = "Only the owner." }),
        json(409, { message = "In the library already.", code = "in_library" }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    T.eq(api:wantedAdd("Dune", "Frank Herbert", "http://c/1.jpg").message, "Added.")
    T.eq({ log[1].method, log[1].url }, { "POST", "http://h/api/v1/wanted" })
    T.eq(Json.decode(log[1].body), { title = "Dune", author = "Frank Herbert", cover_url = "http://c/1.jpg" })
    api:wantedAdd("Dune", "", nil)
    T.eq(Json.decode(log[2].body), { title = "Dune" })
    local none, e = api:wantedAdd("Dune")
    T.eq({ none, e.kind, e.message }, { nil, "forbidden", "Only the owner." })
    none, e = api:wantedAdd("Dune")
    T.eq({ e.kind, e.status, e.message }, { "invalid", 409, "In the library already." })
end)

T.it("wanted: Add all sends the author and the Hardcover series", function()
    local transport, log = fake({ json(200, { added = 2, already = 0, refused = {}, message = "Added 2 books." }), "offline" })
    local api = Api.new({ base_url = "http://h", transport = transport })
    T.eq(api:wantedAddSeries("Frank Herbert", 77).added, 2)
    T.eq({ log[1].method, log[1].url }, { "POST", "http://h/api/v1/wanted/series" })
    T.eq(Json.decode(log[1].body), { author = "Frank Herbert", hardcover_id = 77 })
    local none, e = api:wantedAddSeries("Frank Herbert", 77)
    T.eq({ none, e.kind }, { nil, "offline" })
end)

T.it("seriesAuthors: sends If-None-Match and reports 304; no ETag, no header", function()
    local transport, log = fake({ { status = 304, headers = { etag = '"abc"' }, body = "" }, json(200, { authors = {} }) })
    local api = Api.new({ base_url = "http://h", transport = transport })
    local data, e, info = api:seriesAuthors('"abc"')
    T.eq({ data, e }, {})
    T.truthy(info.not_modified)
    T.eq(log[1].headers["If-None-Match"], '"abc"')
    data, e, info = api:seriesAuthors()
    T.truthy(data)
    T.eq(log[2].headers["If-None-Match"], nil)
    T.eq(info.etag, nil, "an older server")
end)

-- A two-address router that switches to the second address when told of a failure.
local function twoAddresses()
    local r = { active = "http://home", failures = {} }
    function r:base() return self.active end
    function r:hasTwo() return true end
    function r:failed(base)
        table.insert(self.failures, base)
        self.active = "http://away"
        return self.active
    end
    return r
end

T.it("no_resend: a POST without an answer goes out once, and the router is told", function()
    local transport, log = fake({ "offline", default = json(200, { ok = true }) })
    local router = twoAddresses()
    local api = Api.new({ router = router, transport = transport })
    local data, e = api:request("x", { method = "POST", body = { a = 1 }, no_resend = true })
    T.eq({ data, e.kind }, { nil, "offline" })
    T.eq(#log, 1)
    T.eq(log[1].no_resend, nil, "not the transport's business")
    T.eq(router.failures, { "http://home" })
    T.truthy(api:request("x"))
    T.eq(log[2].url, "http://away/api/v1/x", "the next request goes to the other address")
end)

T.it("without no_resend a POST without an answer is sent again on the other address", function()
    local transport, log = fake({ "offline", default = json(200, { ok = true }) })
    local router = twoAddresses()
    local api = Api.new({ router = router, transport = transport })
    T.truthy(api:request("x", { method = "POST", body = { a = 1 } }))
    T.eq({ #log, log[1].url, log[2].url }, { 2, "http://home/api/v1/x", "http://away/api/v1/x" })
    T.eq(router.failures, { "http://home" })
end)

T.it("no_resend: a captive portal's page is still retried on the other address", function()
    local transport, log = fake({ { status = 200, headers = {}, body = "<html>Hotel login</html>" }, json(200, { ok = true }) })
    local api = Api.new({ router = twoAddresses(), transport = transport })
    T.truthy(api:request("x", { method = "POST", body = { a = 1 }, no_resend = true }))
    T.eq(#log, 2)
end)

T.it("no_resend: a gateway's error page is not: the server may still be working", function()
    local transport, log = fake({ { status = 504, headers = {}, body = "<html>Gateway Time-out</html>" }, json(200, { ok = true }) })
    local router = twoAddresses()
    local api = Api.new({ router = router, transport = transport })
    local data, e = api:request("x", { method = "POST", body = { a = 1 }, no_resend = true })
    T.eq({ data, e.kind, e.status }, { nil, "server", 504 })
    T.eq(#log, 1)
    T.eq(router.failures, { "http://home" }, "the router is told all the same")
    -- Without the option it is sent again, as before.
    local transport2, log2 = fake({ { status = 504, headers = {}, body = "<html>Gateway Time-out</html>" }, json(200, { ok = true }) })
    T.truthy(Api.new({ router = twoAddresses(), transport = transport2 }):request("x", { method = "POST", body = { a = 1 } }))
    T.eq(#log2, 2)
end)

T.it("wanted: an Add and Add all are never sent twice; Add all waits longer", function()
    local transport, log = fake({ default = "offline" })
    local router = twoAddresses()
    local api = Api.new({ router = router, transport = transport })
    local _d, e = api:wantedAddSeries("Frank Herbert", 77)
    T.eq({ #log, e.kind }, { 1, "offline" })
    T.eq({ log[1].block_timeout, log[1].total_timeout }, { 60, 120 })
    T.eq(#router.failures, 1)
    router.active = "http://home"
    _d, e = api:wantedAdd("Dune")
    T.eq({ #log, e.kind }, { 2, "offline" })
    T.eq({ log[2].block_timeout, log[2].total_timeout }, {}, "the usual time-outs")
    T.eq(#router.failures, 2)
end)
