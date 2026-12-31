local T = ...
local Sync = require("novarr.sync")
local Queue = require("novarr.queue")
local Store = require("novarr.store")
local Api = require("novarr.api")
local Json = require("novarr.json")
local lfs = require("libkoreader-lfs")

local function setup(responses)
    local root = T.tmpdir()
    local clock = { t = 1000 }
    local now = function() return clock.t end
    local store = Store.new({ root = root, lfs = lfs, json = Json, now = now })
    local queue = Queue.new({ load = function() return store:loadQueue() end,
        save = function(items) store:saveQueue(items) end, now = now })
    local sent = {}
    local api = Api.new({ base_url = "http://h", transport = function(req)
        table.insert(sent, req)
        local r = responses[#sent]
        if r == "offline" then return nil, "timeout" end
        if type(r) == "table" then return { status = r[1], headers = {}, body = r[2] } end
        return { status = r, headers = {}, body = r == 200 and '{"success":true}' or '{"message":"x"}' }
    end })
    return { api = api, queue = queue, store = store, now = now }, clock, sent, root
end

T.it("drains the queue, drops 404/422, marks the overlay delivered", function()
    local ctx, clock, sent = setup({ 200, 404, 422, 200 })
    ctx.store:setOverlay(1, 10, { progress = 50 })
    ctx.queue:enqueue({ kind = "progress", chapter_id = 10, novel_id = 1, progress = 50 })
    ctx.queue:enqueue({ kind = "set_read", chapter_id = 11, novel_id = 1, read = true })
    ctx.queue:enqueue({ kind = "set_read", chapter_id = 12, novel_id = 1, read = true })
    ctx.queue:enqueue({ kind = "bulk_read", novel_id = 1, bulk = { read = true, scope = "all", novel_id = 1 } })
    clock.t = 5000
    local r = Sync.flush(ctx)
    T.eq(r.sent, 2)
    T.eq(r.dropped, 2)
    T.eq(r.remaining, 0)
    T.eq(#sent, 4)
    T.eq(Json.decode(sent[1].body).age, 4000)
    T.eq(ctx.store:getOverlay(1)["10"].sent_at, 5000)
    -- the persisted queue is empty
    T.eq(#ctx.store:loadQueue(), 0)
end)

T.it("stops when the connection drops and keeps the rest for later", function()
    local ctx, _, sent = setup({ 200, "offline" })
    for i = 1, 3 do ctx.queue:enqueue({ kind = "set_read", chapter_id = i, novel_id = 1, read = true }) end
    local r = Sync.flush(ctx)
    T.eq(r.sent, 1)
    T.truthy(r.stalled)
    T.eq(r.error.kind, "offline")
    T.eq(#sent, 2)
    T.eq(#ctx.store:loadQueue(), 2)
    -- a fresh queue object (after a restart) sees the same two entries
    local q2 = Queue.new({ load = function() return ctx.store:loadQueue() end, save = function() end })
    T.eq(q2:count(), 2)
    T.eq(q2.items[1].chapter_id, 2)
end)

T.it("a 500 is retried later, not dropped", function()
    local ctx = setup({ 500 })
    ctx.queue:enqueue({ kind = "set_read", chapter_id = 1, novel_id = 1, read = true })
    local r = Sync.flush(ctx)
    T.eq(r.remaining, 1)
    T.eq(r.dropped, 0)
end)

T.it("a router's 4xx page (another Wi-Fi) drops nothing: every write stays, the overlay is not marked sent", function()
    for _, status in ipairs({ 400, 404, 405, 422 }) do
        local ctx, _, sent = setup({ { status, "<html>Router</html>" }, 200, 200 })
        ctx.store:setOverlay(1, 1, { progress = 50 })
        for i = 1, 2 do ctx.queue:enqueue({ kind = "progress", chapter_id = i, novel_id = 1, progress = 50 }) end
        local r = Sync.flush(ctx)
        T.eq({ r.sent, r.dropped, r.remaining, r.stalled }, { 0, 0, 2, true }, status)
        T.eq(r.error.kind, "server", status)
        T.eq(#sent, 1, "stops at the first one")
        T.eq(#ctx.store:loadQueue(), 2)
        T.eq(ctx.store:getOverlay(1)["1"].sent_at, nil)
        -- Back on the home Wi-Fi: both arrive.
        T.eq(Sync.flush(ctx).sent, 2, status)
    end
end)

T.it("408, 425 and 429 are retried later, also with Novarr's JSON", function()
    for _, status in ipairs({ 408, 425, 429 }) do
        for _, body in ipairs({ '{"message":"Too Many Attempts."}', "<html>Slow down</html>" }) do
            local ctx = setup({ { status, body } })
            ctx.queue:enqueue({ kind = "set_read", chapter_id = 1, novel_id = 1, read = true })
            local r = Sync.flush(ctx)
            T.eq({ r.dropped, r.remaining, r.stalled }, { 0, 1, true }, status)
        end
    end
end)

T.it("max_entries limits one quiet flush", function()
    local ctx, _, sent = setup({ 200, 200, 200 })
    for i = 1, 3 do ctx.queue:enqueue({ kind = "set_read", chapter_id = i, novel_id = 1, read = true }) end
    ctx.max_entries = 2
    local r = Sync.flush(ctx)
    T.eq(r.sent, 2)
    T.eq(r.remaining, 1)
    T.eq(#sent, 2)
end)

T.it("on_sent gets every sent write with the server's answer; highlights leave the overlay alone", function()
    local root = T.tmpdir()
    local now = function() return 1000 end
    local store = Store.new({ root = root, lfs = lfs, json = Json, now = now })
    local queue = Queue.new({ load = function() return nil end, save = function() end, now = now })
    local answers = { '{"highlight":{"id":77}}', '{"success":true}' }
    local n = 0
    local api = Api.new({ base_url = "http://h", transport = function()
        n = n + 1
        return { status = n == 1 and 201 or 200, headers = {}, body = answers[n] }
    end })
    queue:enqueue({ kind = "highlight", chapter_id = 5, novel_id = 1, hkey = "5:x", excerpt = "E" })
    queue:enqueue({ kind = "set_read", chapter_id = 6, novel_id = 1, read = true })
    local seen = {}
    local r = Sync.flush({ api = api, queue = queue, store = store, now = now,
        on_sent = function(entry, data) table.insert(seen, { entry.kind, data }) end })
    T.eq(r.sent, 2)
    T.eq(seen[1], { "highlight", { highlight = { id = 77 } } })
    T.eq(seen[2][1], "set_read")
    T.eq(store:getOverlay(1)["5"], nil, "no overlay entry for a highlight")
end)
