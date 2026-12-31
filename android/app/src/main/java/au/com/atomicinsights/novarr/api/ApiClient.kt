package au.com.atomicinsights.novarr.api

import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlin.coroutines.resume
import kotlin.coroutines.resumeWithException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext
import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.put
import okhttp3.CacheControl
import okhttp3.Call
import okhttp3.Callback
import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrl
import okhttp3.MediaType
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okhttp3.RequestBody.Companion.toRequestBody
import okhttp3.Response
import okio.BufferedSink
import okio.ForwardingSink
import okio.buffer
import okio.source
import au.com.atomicinsights.novarr.domain.AudiobookUploads
import au.com.atomicinsights.novarr.domain.PlayedTime
import au.com.atomicinsights.novarr.domain.QueuedReply
import au.com.atomicinsights.novarr.domain.SignedOutReply
import au.com.atomicinsights.novarr.store.WriteKind

/**
 * The single client for the Novarr API v1. Immutable: a new one is made
 * whenever the server or the signed-in account changes, so a request can
 * never carry another account's token.
 */
class ApiClient(
    /** Normalised base URL without a trailing slash (ServerUrl.normalize). */
    val baseUrl: String,
    private val http: OkHttpClient,
    /** Identifies this install on writes and sign-in; null sends no device headers. */
    val device: DeviceIdentity? = null,
    token: String? = null,
    /**
     * Called with the token that was rejected when an authenticated request
     * gets 401 from Novarr itself ([SignedOutReply]), so the app can forget
     * it and ask for a sign-in.
     */
    private val onUnauthorized: ((rejectedToken: String?) -> Unit)? = null,
) {
    val token: String? = token?.takeIf { it.isNotEmpty() }

    /** One request ready to go, with its own overall timeout. */
    data class Prepared(val request: Request, val timeoutSeconds: Long)

    // Reads

    /** Verifies the server: it must say it is Novarr and speak a supported API version. */
    suspend fun meta(): ServerMeta {
        val meta = try {
            // Public: never carries the token.
            get("meta", ServerMeta.serializer(), timeout = 10, authenticated = false)
        } catch (e: ApiError) {
            // An HTML page, a 404 or anything unparseable means "not Novarr".
            if (e is ApiError.Decoding || (e is ApiError.Http && e.status == 404)) throw ApiError.NotNovarr
            throw e
        }
        if (!meta.app.equals("novarr", ignoreCase = true)) throw ApiError.NotNovarr
        if (meta.apiVersion < MINIMUM_API_VERSION) throw ApiError.ApiTooOld(meta.apiVersion, MINIMUM_API_VERSION)
        return meta
    }

    /** Novels and manga together; the app separates them itself. */
    suspend fun novels(): List<NovelSummary> =
        get("novels", NovelsEnvelope.serializer(), query = mapOf("medium" to "all")).novels

    suspend fun home(): HomeFeed = get("home", HomeFeed.serializer(), query = mapOf("medium" to "all"))

    /** Shows or hides Home's "Create your first category" card for this account: 200 {category_prompt}. Never queued. */
    suspend fun setCategoryPrompt(show: Boolean): HomePreferences =
        decode(HomePreferences.serializer(), execute(prepare("PATCH", "home/preferences", body = buildJsonObject { put("category_prompt", show) })))

    suspend fun novel(id: Int): NovelDetail = get("novels/$id", NovelEnvelope.serializer()).novel

    suspend fun chapters(novelId: Int): List<ChapterListItem> =
        get("novels/$novelId/chapters", ChaptersEnvelope.serializer(), timeout = 60).chapters

    suspend fun chapter(id: Int): ChapterContent = get("chapters/$id", ChapterEnvelope.serializer(), timeout = 30).chapter

    suspend fun mangaPages(id: Int): MangaPages = get("chapters/$id/pages", MangaPages.serializer(), timeout = 30)

    /**
     * Where the series was last read, on any device; null when nobody has read
     * it yet or the server predates the endpoint (404). Short timeout: the
     * reader opens regardless and only prompts if this answers in time.
     * [timeoutSeconds]: longer when the reader asked ("Jump to latest").
     */
    suspend fun latestPosition(novelId: Int, timeoutSeconds: Long = 3): ReadingPosition? =
        latestPositions(novelId, timeoutSeconds = timeoutSeconds).position

    /**
     * The same answer whole: the latest position and, when that is this
     * device's own, the other device's before it ("Jump to latest"), and the
     * furthest place another device has reached (newer servers). All null
     * when nobody has read the series or the server predates the endpoint.
     * [chapterId] and [progress] (0–100): where this device is now, so the
     * server can say whether `furthest` is ahead of it; either may be left out.
     */
    suspend fun latestPositions(
        novelId: Int,
        chapterId: Int? = null,
        progress: Int? = null,
        timeoutSeconds: Long = 3,
    ): PositionEnvelope = try {
        val query = buildMap {
            if (chapterId != null) {
                put("chapter", chapterId.toString())
                if (progress != null) put("progress", progress.coerceIn(0, 100).toString())
            }
        }
        // The device headers: the server leaves this device out of `furthest`
        // (and only sends `other` to the device that holds the latest place).
        get("novels/$novelId/position", PositionEnvelope.serializer(), query = query, timeout = timeoutSeconds, fresh = true, headers = device?.headers.orEmpty())
    } catch (e: ApiError.Http) {
        if (e.status == 404) PositionEnvelope() else throw e
    }

    // Writes

    /** Sends one queued write. `age` is how many milliseconds ago it was recorded. */
    suspend fun send(kind: WriteKind, age: Long) {
        val headers = device?.headers.orEmpty()
        when (kind) {
            is WriteKind.Progress -> post("chapters/${kind.chapterId}/progress", progressBody(kind, age), headers)
            is WriteKind.SetRead -> post(
                "chapters/${kind.chapterId}/read",
                buildJsonObject { put("read", kind.read); put("age", age) },
                headers,
            )
            is WriteKind.BulkRead -> post("chapters/bulk-read", bulkBody(kind.request, age), headers)
            // 201 new, 200 when the chapter already had this excerpt (its note is replaced).
            is WriteKind.CreateHighlight -> post("highlights", highlightBody(kind), headers)
            // The app sends these through ListeningModel.sendBookmark, which needs the answer.
            is WriteKind.CreateBookmark -> createAudiobookBookmark(kind.audiobookId, kind.positionMs, kind.note)
        }
    }

    // Checks

    suspend fun check(novelId: Int): NovelCheck = get("novels/$novelId/check", CheckEnvelope.serializer()).check

    /** Starts a check, or joins the one already running (202 either way). */
    suspend fun startCheck(novelId: Int): NovelCheck =
        decode(CheckEnvelope.serializer(), execute(prepare("POST", "novels/$novelId/check", body = JsonObject(emptyMap()), timeout = 60))).check

    // Highlights

    suspend fun highlights(novelId: Int? = null, page: Int = 1, perPage: Int = 50): HighlightsPage {
        val query = buildMap {
            if (novelId != null) put("novel_id", novelId.toString())
            put("page", page.toString())
            put("per_page", perPage.toString())
        }
        return get("highlights", HighlightsPage.serializer(), query = query)
    }

    /** 204 even when it was already gone; a 404 means the same thing here. */
    suspend fun deleteHighlight(id: Int) {
        try {
            execute(prepare("DELETE", "highlights/$id"))
        } catch (e: ApiError.Http) {
            if (e.status != 404) throw e
        }
    }

    // Search inside chapters (meta `search`)

    /**
     * Chapters whose title or text has [query] (2 to 200 characters), 40 a
     * page, in the whole library or in one series. The server allows 30 a
     * minute per reader, so it is only asked when the reader submits a
     * search or scrolls to the next page. Long timeout: a big series is read through.
     */
    suspend fun searchChapters(query: String, novelId: Int? = null, page: Int = 1): ChapterHitsPage {
        val parameters = buildMap {
            put("q", query.trim())
            if (novelId != null) put("novel_id", novelId.toString())
            put("page", page.toString())
        }
        return get("search", ChapterHitsPage.serializer(), query = parameters, timeout = 60, fresh = true)
    }

    // Reader requests (search every source, request, the owner decides).
    // Writes here are never queued: they need an answer now, so offline they
    // simply fail and the screen says so.

    /** Starts a search: 202 {search}. 429 (busy, running, rate limited) carries Retry-After. */
    suspend fun startRequestSearch(query: String, medium: String): RequestSearch {
        val body = buildJsonObject { put("q", query); put("medium", medium) }
        return decode(SearchEnvelope.serializer(), execute(prepare("POST", "requests/searches", body = body))).flagged
    }

    /** One poll of a running search; 404 `search_expired` once it is gone. Never from the HTTP cache. */
    suspend fun requestSearch(id: String): RequestSearch =
        get("requests/searches/$id", SearchEnvelope.serializer(), fresh = true).flagged

    /** `scope` mine | all (the admin view); `status` pending | approved | declined | available. */
    suspend fun requests(scope: String = "mine", status: String? = null, page: Int = 1): RequestsPage {
        val query = buildMap {
            put("scope", scope)
            if (status != null) put("status", status)
            put("page", page.toString())
        }
        return get("requests", RequestsPage.serializer(), query = query, fresh = true)
    }

    /**
     * Requests a search result: 201 {request, joined: false}. For a series
     * someone else already asked for ("Me too", no note) the server joins
     * their request instead: 200 {request, joined: true}; an older server
     * refuses with 409 `already_requested`.
     */
    suspend fun createRequest(searchId: String, key: String, note: String?, categories: List<Int>? = null, format: String? = null): CreatedRequest {
        val body = buildJsonObject {
            put("search_id", searchId)
            put("key", key)
            note?.let { put("note", it) }
            // The categories to add it to once it is in the library (sent only when chosen, so older servers see nothing new).
            categories?.let { put("categories", it.toJsonArray()) }
            // "audiobook" asks for a book's audiobook; absent is the ePub (as before).
            format?.let { put("format", it) }
        }
        return decode(CreatedRequest.serializer(), execute(prepare("POST", "requests", body = body)))
    }

    /** A request typed in by hand ("Request it anyway"): 201 {request}. */
    suspend fun createFreeTextRequest(title: String, medium: String, link: String?, note: String?): ReaderRequest {
        val body = buildJsonObject {
            put("title", title)
            put("medium", medium)
            link?.let { put("link", it) }
            note?.let { put("note", it) }
        }
        return decode(RequestEnvelope.serializer(), execute(prepare("POST", "requests", body = body))).request
    }

    /**
     * A page of the Discover shelf: [list] null is the medium's first list.
     * 502 `browse_unavailable`, 503 `browse_busy` (+ Retry-After), 422 a list
     * the shelf doesn't offer. Never from the HTTP cache (the app keeps its own copy).
     * [genre] (Books: `fiction`, `nonfiction`, `fiction:fantasy`) null is all books.
     */
    suspend fun requestBrowse(medium: String, list: String?, page: Int = 1, genre: String? = null): BrowsePage {
        val query = buildMap {
            put("medium", medium)
            if (list != null) put("list", list)
            if (genre != null) put("genre", genre)
            put("page", page.toString())
        }
        return get("requests/browse", BrowsePage.serializer(), query = query, timeout = 45, fresh = true)
    }

    /**
     * Requests a shelf result: the same answers as [createRequest] (201 new, 200 joined).
     * [genre]: the genre page it came from (else the server looks on the wrong page).
     */
    suspend fun createRequestFromBrowse(medium: String, list: String, page: Int, key: String, note: String?, categories: List<Int>? = null, format: String? = null, genre: String? = null): CreatedRequest {
        val body = buildJsonObject {
            put("list", list)
            put("page", page)
            put("key", key)
            put("medium", medium)
            genre?.let { put("genre", it) }
            note?.let { put("note", it) }
            categories?.let { put("categories", it.toJsonArray()) }
            format?.let { put("format", it) }
        }
        return decode(CreatedRequest.serializer(), execute(prepare("POST", "requests", body = body)))
    }

    // Ask for the audiobook

    /** Puts the book's audiobook on the owner's wanted list: the server's message. 422 when it cannot be asked for. */
    suspend fun askAudiobook(novelId: Int): String =
        decode(AudiobookAskAnswer.serializer(), execute(prepare("POST", "novels/$novelId/audiobook/ask", body = JsonObject(emptyMap())))).message
            ?: "Asked for. The audiobook shows up on this book once it is here."

    // Send to my Kindle / email

    /** The last send of this series ({status: null} when none). */
    suspend fun sendState(novelId: Int): SendState =
        get("novels/$novelId/send", SendEnvelope.serializer(), fresh = true).send ?: SendState()

    /** Starts a send: 202 queued. 422 `no_address` (with `account_url`) / `manga`, 429 `too_many`. */
    suspend fun startSend(novelId: Int): SendState =
        decode(SendEnvelope.serializer(), execute(prepare("POST", "novels/$novelId/send", body = JsonObject(emptyMap())))).send ?: SendState(status = "queued")

    /** Cancels a pending request (204); for a request this account joined, leaves it (204). */
    suspend fun cancelRequest(id: Int) {
        execute(prepare("DELETE", "requests/$id"))
    }

    /**
     * Approves with a shortlist [candidate] (its `index`), or a series page
     * [url] for a request without one. [force] adds it even though the library
     * seems to have it (after 409 `duplicate`).
     */
    suspend fun approveRequest(id: Int, candidate: Int? = null, url: String? = null, title: String? = null, force: Boolean = false): ApproveResult {
        val body = buildJsonObject {
            candidate?.let { put("candidate", it) }
            url?.let { put("url", it) }
            title?.let { put("title", it) }
            if (force) put("force", true)
        }
        return decode(ApproveResult.serializer(), execute(prepare("POST", "requests/$id/approve", body = body, timeout = 60)))
    }

    suspend fun declineRequest(id: Int, reason: String?): ReaderRequest {
        val body = buildJsonObject { reason?.let { put("reason", it) } }
        return decode(RequestEnvelope.serializer(), execute(prepare("POST", "requests/$id/decline", body = body))).request
    }

    /** Rebuilds a manga request's shortlist in the background (202). */
    suspend fun rerankRequest(id: Int): ReaderRequest =
        decode(RequestEnvelope.serializer(), execute(prepare("POST", "requests/$id/rerank", body = JsonObject(emptyMap())))).request

    /**
     * The notification feed after [since] (an opaque cursor; null: the last
     * 24 hours). [reportUnauthorized] false keeps a background poll's 401
     * from ending the session: it is simply tried again next time.
     */
    suspend fun notifications(since: String?, reportUnauthorized: Boolean = true): NotificationFeed {
        val prepared = prepare("GET", "notifications", query = since?.let { mapOf("since" to it) }.orEmpty(), fresh = true)
        return decode(NotificationFeed.serializer(), execute(prepared, reportUnauthorized = reportUnauthorized))
    }

    // New chapters (one combined notification)

    /**
     * Series with something new to read since [since] (opaque cursor; null:
     * no series, just a cursor to start from). [reportUnauthorized] false
     * keeps the background check's 401 from ending the session.
     */
    suspend fun updates(since: String?, reportUnauthorized: Boolean = true): UpdatesFeed {
        val prepared = prepare("GET", "updates", query = since?.let { mapOf("since" to it) }.orEmpty(), fresh = true)
        return decode(UpdatesFeed.serializer(), execute(prepared, reportUnauthorized = reportUnauthorized))
    }

    // Reading lists. Never queued: offline the lists are read-only.

    suspend fun lists(): List<ReadingList> = get("lists", ListsEnvelope.serializer(), fresh = true).lists

    /** 201 {list}; 422 with a message for a blank, duplicate or too long name, or too many lists. */
    suspend fun createList(name: String): ReadingList =
        decode(ListEnvelope.serializer(), execute(prepare("POST", "lists", body = buildJsonObject { put("name", name) }))).list

    suspend fun renameList(id: Int, name: String): ReadingList =
        decode(ListEnvelope.serializer(), execute(prepare("PATCH", "lists/$id", body = buildJsonObject { put("name", name) }))).list

    /** 204; a list already gone (404) counts as deleted. */
    suspend fun deleteList(id: Int) {
        try {
            execute(prepare("DELETE", "lists/$id"))
        } catch (e: ApiError.Http) {
            if (e.status != 404) throw e
        }
    }

    /** Adds ([add]) or removes a series; idempotent either way, answers the whole list. */
    suspend fun setListMembership(listId: Int, novelId: Int, add: Boolean): ReadingList {
        val method = if (add) "PUT" else "DELETE"
        return decode(ListEnvelope.serializer(), execute(prepare(method, "lists/$listId/novels/$novelId", body = if (add) JsonObject(emptyMap()) else null))).list
    }

    /** Hides a category from Home's sections, or shows it again (built-ins too): 200 {list}. */
    suspend fun setListHiddenOnHome(id: Int, hidden: Boolean): ReadingList =
        decode(ListEnvelope.serializer(), execute(prepare("PATCH", "lists/$id", body = buildJsonObject { put("hidden_on_home", hidden) }))).list

    /**
     * The reader's order: [ids] first, in this order (any left out keep
     * their relative order after them). Answers the whole index, sorted.
     */
    suspend fun reorderLists(ids: List<Int>): List<ReadingList> =
        decode(ListsEnvelope.serializer(), execute(prepare("PATCH", "lists/order", body = buildJsonObject { put("ids", ids.toJsonArray()) }))).lists

    /**
     * Puts every series of [novelIds] in each of [add] and takes it out of
     * each of [remove], in one round trip (a multi-select's "Set
     * categories"). Idempotent; answers the whole index. 422 when a list is
     * full or an id is in both, 404 for a list or series that isn't there.
     */
    suspend fun setMemberships(novelIds: List<Int>, add: List<Int>, remove: List<Int>): List<ReadingList> {
        val body = buildJsonObject {
            put("novel_ids", novelIds.toJsonArray())
            put("add", add.toJsonArray())
            put("remove", remove.toJsonArray())
        }
        return decode(ListsEnvelope.serializer(), execute(prepare("PUT", "lists/memberships", body = body))).lists
    }

    /** Marks whole series read ([read]) or unread: every chapter of each. Never queued (the caller queues when offline). */
    suspend fun bulkReadNovels(ids: List<Int>, read: Boolean): BulkReadAnswer {
        val body = buildJsonObject {
            put("ids", ids.toJsonArray())
            put("read", read)
        }
        return decode(BulkReadAnswer.serializer(), execute(prepare("POST", "novels/bulk-read", body = body)))
    }

    /** Replaces the categories this account chose on a request it made or joined ([] clears them): 200 {request}. */
    suspend fun setRequestCategories(id: Int, categories: List<Int>): ReaderRequest =
        decode(RequestEnvelope.serializer(), execute(prepare("PUT", "requests/$id/categories", body = buildJsonObject { put("categories", categories.toJsonArray()) }))).request

    /** The whole "Want to read", every medium, newest first, each with started. */
    suspend fun wantToRead(): WantToReadEnvelope =
        get("want-to-read", WantToReadEnvelope.serializer(), query = mapOf("medium" to "all"), fresh = true)

    // Book series

    /**
     * A book series by [name]: its books in order, in the library or not.
     * 404 (ApiError.Http) when the library has no work of that series, and
     * from servers that predate the route: callers treat both alike.
     */
    suspend fun bookSeries(name: String): BookSeriesDetail =
        get("series", BookSeriesEnvelope.serializer(), query = mapOf("name" to name), fresh = true).series

    /**
     * Every book series of the library under its authors. 404
     * (ApiError.Http) from servers that predate the route.
     */
    suspend fun seriesByAuthor(): SeriesByAuthorAnswer =
        get("series/authors", SeriesByAuthorAnswer.serializer(), fresh = true, large = true)

    /**
     * An author's page: [author] as a book's or a series' page gives it,
     * maybe several people (the answer is the first one's and names the
     * others). 404 `unknown_author` when the library has nothing by them,
     * 404 without that code from servers that predate the route.
     */
    suspend fun authorCatalogue(author: String): AuthorCatalogueAnswer =
        get("authors/catalogue", AuthorCatalogueAnswer.serializer(), query = mapOf("author" to author.trim()), fresh = true, large = true)

    /**
     * The owner: a book straight onto the wanted list. Refused with 409
     * `in_library`, 422 `invalid_title`, 503 `busy`, 404 `requests_disabled`.
     */
    suspend fun addWanted(title: String, author: String?, coverUrl: String?): WantedAnswer {
        val body = buildJsonObject {
            put("title", title)
            author?.let { put("author", it) }
            coverUrl?.let { put("cover_url", it) }
        }
        return decode(WantedAnswer.serializer(), execute(prepare("POST", "wanted", body = body)))
    }

    /**
     * The owner: the missing books of a series on [author]'s page (its own
     * name for them) onto the wanted list. Refused with 404 `unknown_series`
     * or `unknown_author`, 422 `too_many`. Long timeout: it adds them one by one.
     */
    suspend fun addWantedSeries(author: String, hardcoverId: Int): WantedSeriesAnswer {
        val body = buildJsonObject {
            put("author", author)
            put("hardcover_id", hardcoverId)
        }
        return decode(WantedSeriesAnswer.serializer(), execute(prepare("POST", "wanted/series", body = body, timeout = 60)))
    }

    // Audiobooks (meta `audiobooks`)

    /** Every audiobook the reader can see (books' and standalone ones), a page at a time. */
    suspend fun audiobooks(page: Int = 1, search: String? = null, status: String? = null): AudiobooksPage {
        val query = buildMap {
            put("page", page.toString())
            search?.takeIf { it.isNotBlank() }?.let { put("search", it.trim()) }
            status?.let { put("status", it) }
        }
        return get("audiobooks", AudiobooksPage.serializer(), query = query, fresh = true)
    }

    /** One audiobook with its (pre-signed) parts, chapters, bookmarks and progress. Fresh: the part URLs expire. */
    suspend fun audiobook(id: Int): AudiobookDetail = get("audiobooks/$id", AudiobookEnvelope.serializer(), fresh = true).audiobook

    /** Started and not finished, newest progress first (up to 12). */
    suspend fun continueListening(): List<AudiobookSummary> =
        get("audiobooks/continue", AudiobooksEnvelope.serializer(), fresh = true).audiobooks

    /**
     * Saves a whole-book position. [recordedAtIso] is when it was recorded on
     * this device: the server keeps the newest by it and answers `stale` for an
     * older one. Device headers like chapter progress. Sent from a queue
     * ([au.com.atomicinsights.novarr.store.ListeningStore]), so it returns
     * once Novarr accepted it, even if the body can't be read.
     */
    suspend fun saveAudiobookProgress(
        id: Int,
        positionMs: Long,
        speed: Float,
        finished: Boolean,
        recordedAtIso: String,
        playedMs: Long = 0,
    ): AudiobookProgressResult {
        val body = audiobookProgressBody(positionMs, speed, finished, recordedAtIso, playedMs)
        val prepared = prepare("PUT", "audiobooks/$id/progress", body = body, headers = device?.headers.orEmpty())
        val answer = deliver(prepared)
        return runCatching { decode(AudiobookProgressResult.serializer(), answer) }.getOrDefault(AudiobookProgressResult())
    }

    /**
     * 201 {bookmark}. Sent from the write queue, so it returns once Novarr
     * accepted it; null when its answer can't be read. The server makes
     * another one each time (it does not recognise a repeat).
     */
    suspend fun createAudiobookBookmark(id: Int, positionMs: Long, note: String?): AudiobookBookmark? {
        val body = buildJsonObject {
            put("position_ms", positionMs.coerceAtLeast(0))
            note?.trim()?.takeIf { it.isNotEmpty() }?.let { put("note", it.take(500)) }
        }
        val answer = deliver(prepare("POST", "audiobooks/$id/bookmarks", body = body))
        return runCatching { decode(AudiobookBookmarkEnvelope.serializer(), answer) }.getOrNull()?.bookmark
    }

    /**
     * The reader's bookmarks in an audiobook, asked for by the write queue:
     * only Novarr's own answer counts (anything else throws as unreachable,
     * so the queue keeps the write). Empty when that answer can't be read.
     */
    suspend fun audiobookBookmarks(id: Int): List<AudiobookBookmark> {
        val answer = deliver(prepare("GET", "audiobooks/$id", fresh = true))
        return runCatching { decode(AudiobookEnvelope.serializer(), answer) }.getOrNull()?.audiobook?.bookmarks.orEmpty()
    }

    /** 204; already gone (404) counts as deleted. */
    suspend fun deleteAudiobookBookmark(id: Int, bookmarkId: Int) {
        try {
            execute(prepare("DELETE", "audiobooks/$id/bookmarks/$bookmarkId"))
        } catch (e: ApiError.Http) {
            if (e.status != 404) throw e
        }
    }

    /** Admin: the drop-in folder (waiting entries, failed ones with their reason). */
    suspend fun audiobookInbox(): AudiobookInbox = get("audiobooks/inbox", AudiobookInbox.serializer(), fresh = true)

    /** Admin: links an audiobook to a book ([novelId]) or leaves it standalone (null). */
    suspend fun matchAudiobook(id: Int, novelId: Int?) {
        val body = buildJsonObject { if (novelId != null) put("novel_id", novelId) else put("novel_id", JsonNull) }
        execute(prepare("POST", "audiobooks/$id/match", body = body))
    }

    /**
     * Owner: books of the library that audiobook [id] may be. [title] null
     * (the first call) sends no parameters: the server searches the
     * audiobook's own title and author and answers with what it searched.
     * Otherwise both always go, an empty [author] as `author=` (title alone).
     * 404 (ApiError.Http) from a server that predates it.
     */
    suspend fun bookMatches(id: Int, title: String? = null, author: String? = null): BookMatches =
        get("audiobooks/$id/book-matches", BookMatches.serializer(), query = bookMatchesQuery(title, author), fresh = true)

    /**
     * Owner: asks for the ebook of audiobook [id] by [title] and [author] (a
     * wanted book request); the audiobook is matched to it when it arrives.
     * 201 {request, joined, message}; refused: 422 (ApiError.Http, `code`
     * `in_library` with the body's `novel_id` when the book is already here).
     */
    suspend fun askEbook(id: Int, title: String, author: String): AskEbookAnswer {
        val body = buildJsonObject {
            put("title", title.trim())
            put("author", author.trim())
        }
        return decode(AskEbookAnswer.serializer(), execute(prepare("POST", "audiobooks/$id/ask-ebook", body = body)))
    }

    /** Admin: queues a scan of the drop-in folder now. */
    suspend fun scanAudiobooks() {
        execute(prepare("POST", "audiobooks/scan", body = JsonObject(emptyMap())))
    }

    // A series as an ePub (domain/EpubDownload decides what to do with each answer)

    /** 422 for manga and comics. */
    suspend fun epub(novelId: Int): EpubState = get("novels/$novelId/epub", EpubEnvelope.serializer(), fresh = true).epub

    /** Starts a build unless one is running or the file is up to date. Not for a book: its ePub is the uploaded file, there is nothing to build. */
    suspend fun buildEpub(novelId: Int): EpubState =
        decode(EpubEnvelope.serializer(), execute(prepare("POST", "novels/$novelId/epub", body = JsonObject(emptyMap())))).epub

    /**
     * Downloads the ePub at [url] (EpubDownload.fileUrl: this server's own
     * address) into [file]. [onProgress] gets (bytes so far, total or -1) on
     * OkHttp's thread. LocalFileException: this device couldn't write it.
     */
    suspend fun downloadEpub(url: HttpUrl, file: File, onProgress: (Long, Long) -> Unit) {
        // Not under /api/v1, but built from prepare() so the sign-in is added in its one place.
        val prepared = prepare("GET", "", timeout = 0)
        val request = prepared.request.newBuilder().url(url).cacheControl(CacheControl.Builder().noStore().build()).build()
        exchange(prepared.copy(request = request)) { response ->
            if (!response.isSuccessful) return@exchange response.body.string()
            val total = response.body.contentLength()
            val source = response.body.source()
            val buffer = ByteArray(64 * 1024)
            var done = 0L
            local { file.outputStream() }.use { out ->
                while (true) {
                    val read = source.read(buffer)
                    if (read < 0) break
                    local { out.write(buffer, 0, read) }
                    done += read
                    onProgress(done, total)
                }
            }
            ""
        }
    }

    // Books sent from the app ("Share to Novarr")

    /** One ePub to send: [open] is called each time OkHttp writes the part (again on a retried connection). */
    class UploadFile(val name: String, /** Bytes, or -1 when unknown (then the body is sent chunked). */ val size: Long, val open: () -> java.io.InputStream)

    /**
     * Sends ePubs to the owner's approval queue: one multipart part `epub[]`
     * per file, streamed from [UploadFile.open] (never held in memory), and an
     * optional [note]. 201, or 422 with `sent`/`refused` when none were taken,
     * both answer a [BookUploadResponse]; anything else (a validation 422
     * without `sent`, 404 `requests_disabled`, 404 from a server without the
     * route, 401, 413) throws ApiError.Http — domain/BookUploads explains it.
     * [onProgress] gets (bytes written, total or -1) on OkHttp's thread.
     */
    suspend fun uploadBooks(files: List<UploadFile>, note: String?, onProgress: ((Long, Long) -> Unit)? = null): BookUploadResponse {
        val multipart = MultipartBody.Builder().setType(MultipartBody.FORM).apply {
            files.forEach { addFormDataPart("epub[]", it.name, StreamedBody(EPUB, it.size, it.open)) }
            note?.takeIf { it.isNotBlank() }?.let { addFormDataPart("note", it) }
        }.build()
        val body = if (onProgress != null) CountingBody(multipart, onProgress) else multipart
        // No overall call timeout: up to 20 x 50 MB over a phone connection.
        // Writes and the server's answer (it reads every ePub) each get their own.
        val prepared = prepare("POST", "books/uploads", rawBody = body, timeout = 0)
        val answer = try {
            execute(prepared, via = uploadHttp)
        } catch (e: ApiError.Http) {
            // None were taken: still the per-file answer. A validation 422 has no `sent`.
            if (e.status == 422 && e.body?.containsKey("sent") == true) {
                return NovarrJson.decodeFromJsonElement(BookUploadResponse.serializer(), e.body)
            }
            throw e
        }
        return decode(BookUploadResponse.serializer(), answer)
    }

    // Audiobooks uploaded by readers (chunked, resumable: playback/AudiobookUploads)

    /**
     * Starts an upload: `POST audiobook-uploads {files:[{name,size}], novel_id?, note?}`
     * → 201 `{upload:{id, chunk_size}}`. 422 (limits, types, space, too many
     * pending) and 404 (an older server) throw ApiError.Http.
     */
    suspend fun createAudiobookUpload(files: List<Pair<String, Long>>, novelId: Int?, note: String?): AudiobookUploads.ServerUpload {
        val body = buildJsonObject {
            put("files", JsonArray(files.map { (name, size) -> buildJsonObject { put("name", name); put("size", size) } }))
            novelId?.let { put("novel_id", it) }
            note?.trim()?.takeIf { it.isNotEmpty() }?.let { put("note", it.take(AudiobookUploads.NOTE_MAX)) }
        }
        val answer = execute(prepare("POST", "audiobook-uploads", body = body, timeout = 60, headers = device?.headers.orEmpty()))
        val upload = AudiobookUploads.parseUpload(errorBody(answer)) ?: throw ApiError.Decoding("no upload")
        if (upload.id == null || !SAFE_PATH_SEGMENT.matches(upload.id)) throw ApiError.Decoding("upload without a usable id")
        return upload
    }

    /** Which chunks the server has, and the upload's status. Never from the HTTP cache. */
    suspend fun audiobookUpload(id: String): AudiobookUploads.ServerUpload {
        val answer = execute(prepare("GET", "audiobook-uploads/${uploadSegment(id)}", fresh = true))
        return AudiobookUploads.parseUpload(errorBody(answer)) ?: throw ApiError.Decoding("no upload")
    }

    /**
     * One chunk: `PUT audiobook-uploads/{id}/files/{file}/chunks/{n}` with the
     * raw bytes, `Content-Range: bytes start-end/size` (and `?offset=`) → 204.
     * Idempotent, so a retried chunk is harmless.
     */
    suspend fun putAudiobookChunk(id: String, chunk: AudiobookUploads.Chunk, body: RequestBody) {
        val prepared = prepare(
            "PUT",
            "audiobook-uploads/${uploadSegment(id)}/files/${chunk.file}/chunks/${chunk.index}",
            query = mapOf("offset" to chunk.offset.toString()),
            headers = mapOf("Content-Range" to chunk.contentRange),
            rawBody = body,
            // 8 MB on a slow phone uplink; writes have their own (uploadHttp) timeout too.
            timeout = 300,
        )
        execute(prepared, via = uploadHttp)
    }

    /**
     * Every chunk is there: the server assembles, verifies and probes the
     * files → 200 (pending, or still working) / 422 why not. Long timeout: it
     * reads gigabytes.
     */
    suspend fun completeAudiobookUpload(id: String): AudiobookUploads.ServerUpload? {
        val answer = execute(prepare("POST", "audiobook-uploads/${uploadSegment(id)}/complete", body = JsonObject(emptyMap()), timeout = 600), via = uploadHttp)
        return AudiobookUploads.parseUpload(errorBody(answer))
    }

    /** The reader cancels (the server deletes the files): 204; already gone (404) counts as cancelled. */
    suspend fun cancelAudiobookUpload(id: String) {
        try {
            execute(prepare("DELETE", "audiobook-uploads/${uploadSegment(id)}", timeout = 30))
        } catch (e: ApiError.Http) {
            if (e.status != 404) throw e
        }
    }

    private fun uploadSegment(id: String): String {
        if (!SAFE_PATH_SEGMENT.matches(id)) throw ApiError.Decoding("unusable upload id")
        return id
    }

    private val uploadHttp: OkHttpClient by lazy {
        http.newBuilder().writeTimeout(2, TimeUnit.MINUTES).readTimeout(5, TimeUnit.MINUTES).build()
    }

    // Accounts

    /**
     * Password sign-in; `username` may also be the email. Signed, or (401
     * `second_step_required`) a sign-in code is needed with the returned
     * challenge. 422/429 and 403 `second_step_unavailable` throw Http with
     * the server's message; a 401 here never ends a session.
     */
    suspend fun signIn(username: String, password: String, device: DeviceIdentity): SignInAnswer {
        val body = buildJsonObject {
            put("username", username)
            put("password", password)
            put("device_id", device.id)
            put("device_name", device.name)
        }
        val answer = try {
            execute(prepare("POST", "auth/token", body = body, authenticated = false), reportUnauthorized = false)
        } catch (e: ApiError.Http) {
            if (e.status == 401 && e.code == AuthCodes.SECOND_STEP_REQUIRED) {
                val required = e.body?.let { runCatching { NovarrJson.decodeFromJsonElement(SecondStepRequired.serializer(), it) }.getOrNull() }
                if (required == null || required.challenge.isBlank()) throw ApiError.Decoding("second_step_required without a challenge")
                return SignInAnswer.SecondStep(required)
            }
            throw e
        }
        return SignInAnswer.Signed(decode(AuthTokenResponse.serializer(), answer))
    }

    /**
     * Emails a sign-in code for [challenge]: 204; 404 `challenge_expired`,
     * 429 `throttled` throw Http. [device] must be the one sent with
     * `POST auth/token` (another or none answers 404).
     */
    suspend fun sendSignInCode(challenge: String, device: DeviceIdentity) {
        val body = buildJsonObject {
            put("challenge", challenge)
            put("device_id", device.id)
        }
        execute(prepare("POST", "auth/token/email-code", body = body, authenticated = false), reportUnauthorized = false)
    }

    /**
     * Finishes a sign-in with a code; [method] is "totp", "email" or
     * "recovery". 422 `wrong_code` (with `tries_left`), 404
     * `challenge_expired` and 429 throw Http. [device] must be the one sent
     * with `POST auth/token` (another or none answers 404).
     */
    suspend fun finishSignIn(challenge: String, method: String, code: String, device: DeviceIdentity): AuthTokenResponse {
        val body = buildJsonObject {
            put("challenge", challenge)
            put("method", method)
            put("code", code)
            put("device_id", device.id)
        }
        return decode(
            AuthTokenResponse.serializer(),
            execute(prepare("POST", "auth/token/second-step", body = body, authenticated = false), reportUnauthorized = false),
        )
    }

    /** Asks for a link code (201); limited by the server to 10 an hour per network address (429). */
    suspend fun startPairing(device: DeviceIdentity): PairingStart {
        val body = buildJsonObject {
            put("device_id", device.id)
            put("device_name", device.name)
        }
        return decode(
            PairingStart.serializer(),
            execute(prepare("POST", "auth/pairings", body = body, authenticated = false), reportUnauthorized = false),
        )
    }

    /** One poll of a link code: pending or linked (the token is handed over once); 404 once it is gone. */
    suspend fun pairingStatus(secret: String): PairingStatus {
        // It goes into the path: only URL-safe characters (domain/Pairing checks this first).
        if (!SAFE_PATH_SEGMENT.matches(secret)) throw ApiError.Decoding("unusable pairing secret")
        val prepared = prepare("GET", "auth/pairings/$secret", fresh = true, authenticated = false)
        return decode(PairingStatus.serializer(), execute(prepared, reportUnauthorized = false))
    }

    /**
     * The reader's own stats over the last [range] days (30, 90 or 365; the
     * heatmap, year and milestones are always the same). Always fresh: the
     * last answer is kept offline per range by the caller. An older server
     * answers 404.
     */
    suspend fun stats(range: Int): ReadingStats =
        get("stats", ReadingStats.serializer(), query = mapOf("range" to range.toString()), fresh = true)

    suspend fun me(): AuthUser = get("auth/me", AuthUserEnvelope.serializer(), fresh = true).user

    /**
     * Revokes the token in use. A 401 here means it is already gone, which is
     * what signing out wants, so it is not reported as a lost session.
     */
    suspend fun signOut() {
        execute(prepare("DELETE", "auth/token", timeout = 10), reportUnauthorized = false)
    }

    // Plumbing

    fun url(path: String, query: Map<String, String> = emptyMap()): HttpUrl =
        "$baseUrl/api/v1/$path".toHttpUrl().newBuilder().apply {
            query.forEach { (k, v) -> addQueryParameter(k, v) }
        }.build()

    /**
     * Every request to the server is built here, so the bearer token is added
     * in exactly one place. `authenticated = false` is for the public
     * endpoints (meta, password sign-in).
     */
    fun prepare(
        method: String,
        path: String,
        query: Map<String, String> = emptyMap(),
        body: JsonObject? = null,
        timeout: Long = DEFAULT_TIMEOUT,
        fresh: Boolean = false,
        authenticated: Boolean = true,
        headers: Map<String, String> = emptyMap(),
        /** A body that is not JSON (multipart); wins over [body]. */
        rawBody: RequestBody? = null,
    ): Prepared {
        val builder = Request.Builder()
            .url(url(path, query))
            .header("Accept", "application/json")
        headers.forEach { (k, v) -> builder.header(k, v) }
        if (authenticated && token != null) builder.header(AUTHORIZATION, "Bearer $token")
        if (fresh) builder.cacheControl(CacheControl.FORCE_NETWORK)
        val requestBody = rawBody ?: body?.toString()?.toRequestBody(JSON)
        builder.method(method, requestBody ?: if (method == "GET") null else ByteArray(0).toRequestBody(null))
        return Prepared(builder.build(), timeout)
    }

    private suspend fun <T> get(
        path: String,
        strategy: DeserializationStrategy<T>,
        query: Map<String, String> = emptyMap(),
        timeout: Long = DEFAULT_TIMEOUT,
        fresh: Boolean = false,
        authenticated: Boolean = true,
        headers: Map<String, String> = emptyMap(),
        /** An answer that can be several MB: decoded off the caller's (main) thread. */
        large: Boolean = false,
    ): T {
        val prepared = prepare("GET", path, query, timeout = timeout, fresh = fresh, authenticated = authenticated, headers = headers)
        val body = execute(prepared, reportUnauthorized = authenticated)
        return if (large) withContext(Dispatchers.Default) { decode(strategy, body) } else decode(strategy, body)
    }

    private suspend fun post(path: String, body: JsonObject, headers: Map<String, String>) {
        deliver(prepare("POST", path, body = body, headers = headers))
    }

    /** Sends a queued write: returns (the body) only when Novarr itself accepted it, since the queue then forgets it. */
    private suspend fun deliver(prepared: Prepared): String {
        val reply = exchange(prepared)
        if (!QueuedReply.isDelivered(reply.status, reply.contentType)) {
            // A Wi-Fi sign-in page answering "200 OK": the server was not reached.
            throw ApiError.Unreachable("Something other than Novarr answered (HTTP ${reply.status}, ${reply.contentType ?: "no type"})")
        }
        return reply.body
    }

    private fun <T> decode(strategy: DeserializationStrategy<T>, body: String): T = try {
        NovarrJson.decodeFromString(strategy, body)
    } catch (e: Exception) {
        throw ApiError.Decoding(e.message ?: "Bad JSON")
    }

    /** Runs the request; returns the body of a 2xx, throws ApiError otherwise. */
    suspend fun execute(prepared: Prepared, reportUnauthorized: Boolean = true, via: OkHttpClient = http): String =
        exchange(prepared, reportUnauthorized, via).body

    /** [execute], with the status and type of the 2xx too. */
    private suspend fun exchange(
        prepared: Prepared,
        reportUnauthorized: Boolean = true,
        via: OkHttpClient = http,
        read: (Response) -> String = { it.body.string() },
    ): Reply {
        val reply = try {
            via.newCall(prepared.request).apply { timeout().timeout(prepared.timeoutSeconds, TimeUnit.SECONDS) }.await(read)
        } catch (e: IOException) {
            throw ApiError.from(e)
        }
        val status = reply.status
        if (status !in 200..299) {
            val json = errorBody(reply.body)
            if (status == 401 && reportUnauthorized) {
                if (!SignedOutReply.isNovarrs(reply.contentType, jsonObject = json != null, tokenDropped = reply.tokenDropped)) {
                    // A sign-in page or a proxy's own password: the server was not reached.
                    throw ApiError.Unreachable("Something other than Novarr answered (HTTP 401, ${reply.contentType ?: "no type"})")
                }
                onUnauthorized?.invoke(token)
            }
            throw ApiError.Http(
                status,
                json?.get("message").stringOrNull(),
                code = json?.get("code").stringOrNull(),
                retryAfter = reply.retryAfter,
                body = json,
                contentType = reply.contentType,
            )
        }
        return reply
    }

    companion object {
        const val MINIMUM_API_VERSION = 1
        const val AUTHORIZATION = "Authorization"
        const val DEFAULT_TIMEOUT = 20L
        private val JSON = "application/json".toMediaType()
        val EPUB = "application/epub+zip".toMediaType()

        /**
         * RFC 3986 unreserved characters only, so a server value can be put
         * into a path as is; never starting with a dot (no "." or "..").
         */
        val SAFE_PATH_SEGMENT = Regex("^[A-Za-z0-9_~-][A-Za-z0-9._~-]{0,511}$")

        fun progressBody(write: WriteKind.Progress, age: Long): JsonObject = buildJsonObject {
            write.progress?.let { put("progress", it) }
            // `read` only when true: the server reads its presence as "mark read".
            if (write.read) put("read", true)
            // A look-up's mark: read, but not the series' latest position.
            if (write.lookup) put("lookup", true)
            put("age", age)
        }

        /**
         * Speed is kept within the contract's 0.5–3.0 and rounded to two decimals (decimal 3,2).
         * played_ms (real time played since the last acknowledged write) is always sent, within
         * 0..24 h; servers that predate it ignore it.
         */
        fun audiobookProgressBody(
            positionMs: Long,
            speed: Float,
            finished: Boolean,
            recordedAtIso: String,
            playedMs: Long = 0,
        ): JsonObject = buildJsonObject {
            put("position_ms", positionMs.coerceAtLeast(0))
            put("speed", Math.round(speed.coerceIn(0.5f, 3.0f) * 100) / 100.0)
            put("finished", finished)
            put("recorded_at", recordedAtIso)
            put("played_ms", PlayedTime.toSend(playedMs))
        }

        /** [ApiClient.bookMatches]' query: nothing on the first call ([title] null), else both, trimmed, author kept when empty. */
        fun bookMatchesQuery(title: String?, author: String?): Map<String, String> =
            if (title == null) emptyMap() else mapOf("q" to title.trim(), "author" to author.orEmpty().trim())

        fun highlightBody(write: WriteKind.CreateHighlight): JsonObject = buildJsonObject {
            put("chapter_id", write.chapterId)
            put("excerpt", write.excerpt)
            write.note?.let { put("note", it) }
        }

        fun bulkBody(request: BulkReadRequest, age: Long): JsonObject {
            val encoded = NovarrJson.encodeToJsonElement(BulkReadRequest.serializer(), request).jsonObject
            return JsonObject(encoded + ("age" to kotlinx.serialization.json.JsonPrimitive(age)))
        }

        /** `{"message": "..."}` from an error body, if any. */
        fun errorMessage(body: String): String? = errorBody(body)?.get("message").stringOrNull()

        /** An error body as a JSON object; null for HTML, empty or malformed bodies. */
        fun errorBody(body: String): JsonObject? = runCatching { NovarrJson.parseToJsonElement(body) as? JsonObject }.getOrNull()

        private fun JsonElement?.stringOrNull(): String? =
            (this as? JsonPrimitive)?.takeIf { it !is JsonNull }?.content?.takeIf { it.isNotBlank() }
    }
}

/** A file part copied straight from its stream into the request: never read into memory. */
private class StreamedBody(
    private val type: MediaType,
    private val size: Long,
    private val open: () -> java.io.InputStream,
) : RequestBody() {
    override fun contentType(): MediaType = type
    override fun contentLength(): Long = size
    override fun writeTo(sink: BufferedSink) {
        open().source().use { sink.writeAll(it) }
    }
}

/** Reports how much of [delegate] has been written; starts over when OkHttp writes it again. */
private class CountingBody(private val delegate: RequestBody, private val onProgress: (Long, Long) -> Unit) : RequestBody() {
    override fun contentType(): MediaType? = delegate.contentType()
    override fun contentLength(): Long = delegate.contentLength()
    override fun writeTo(sink: BufferedSink) {
        val total = contentLength()
        var written = 0L
        val counting = object : ForwardingSink(sink) {
            override fun write(source: okio.Buffer, byteCount: Long) {
                super.write(source, byteCount)
                written += byteCount
                onProgress(written, total)
            }
        }.buffer()
        delegate.writeTo(counting)
        counting.flush()
    }
}

/** Ids as a JSON array of numbers (the bulk endpoints' bodies). */
private fun List<Int>.toJsonArray(): JsonArray = JsonArray(map { JsonPrimitive(it) })

private class Reply(
    val status: Int,
    val body: String,
    val retryAfter: String?,
    val contentType: String?,
    /** A redirect to another address answered: OkHttp takes the token off the request there. */
    val tokenDropped: Boolean,
)

/** This device couldn't write a downloaded file (not the network's fault, so not an IOException). */
class LocalFileException(cause: IOException) : Exception(cause)

private inline fun <T> local(write: () -> T): T = try {
    write()
} catch (e: IOException) {
    throw LocalFileException(e)
}

/** The whole reply; [read] takes the body on OkHttp's thread. */
private suspend fun Call.await(read: (Response) -> String): Reply = suspendCancellableCoroutine { cont ->
    cont.invokeOnCancellation { cancel() }
    enqueue(object : Callback {
        override fun onFailure(call: Call, e: IOException) {
            if (!cont.isCancelled) cont.resumeWithException(e)
        }

        override fun onResponse(call: Call, response: Response) {
            val result = try {
                response.use {
                    Reply(
                        it.code,
                        read(it),
                        it.header("Retry-After"),
                        it.header("Content-Type") ?: it.body.contentType()?.toString(),
                        tokenDropped = call.request().header(ApiClient.AUTHORIZATION) != null && it.request.header(ApiClient.AUTHORIZATION) == null,
                    )
                }
            } catch (e: Exception) {
                cont.resumeWithException(e)
                return
            }
            cont.resume(result)
        }
    })
}
