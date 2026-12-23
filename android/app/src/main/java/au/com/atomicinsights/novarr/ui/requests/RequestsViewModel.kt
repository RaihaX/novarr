package au.com.atomicinsights.novarr.ui.requests

import android.os.SystemClock
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.intOrNull
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.BrowseGenres
import au.com.atomicinsights.novarr.api.BrowseList
import au.com.atomicinsights.novarr.api.BrowsePage
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.api.RequestSearch
import au.com.atomicinsights.novarr.api.SearchResult
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.domain.BookGenres
import au.com.atomicinsights.novarr.domain.Categories
import au.com.atomicinsights.novarr.domain.ComingSoon
import au.com.atomicinsights.novarr.domain.DecidedRequests
import au.com.atomicinsights.novarr.domain.DecidedRequests.ReviewList
import au.com.atomicinsights.novarr.domain.RequestFormats
import au.com.atomicinsights.novarr.domain.RequestFormats.Format
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.domain.Requests.Medium
import au.com.atomicinsights.novarr.domain.Requests.Section
import au.com.atomicinsights.novarr.domain.RetryAfter

/** "Request it anyway": a request typed in by hand. */
data class FreeTextDraft(
    val title: String = "",
    val medium: Medium = Medium.DEFAULT,
    val link: String = "",
    val note: String = "",
    /** Book and/or Audiobook, offered only for Books when the server takes audiobook requests. */
    val formats: Set<Format> = setOf(Format.EBOOK),
)

/** A 409 `duplicate` on approve: the server's sentence, and "Add anyway" resends with force. */
data class DuplicatePrompt(val request: ReaderRequest, val message: String)

/**
 * The Requests screen: search (kept by the app per session, so it survives
 * leaving the screen), my requests, and the owner's review queue. Writes go
 * straight to the server, never through the offline write queue.
 *
 * A running search is polled every [Requests.POLL_MS] only while the screen
 * is started ([setVisible]); returning picks the polling up again.
 */
/**
 * [initialQuery]: opened to find one book (a book series' missing book): the
 * Search part, Books, that title already searched for.
 */
class RequestsViewModel(private val app: AppModel, initial: Section, initialQuery: String = "") : ViewModel() {
    private val sessionId = app.active?.id
    private val client: ApiClient? get() = app.active?.takeIf { it.id == sessionId }?.client

    var section by mutableStateOf(initial)

    // Search

    var query by mutableStateOf("")

    /** The picker's medium: Books unless the reader chose another (remembered on this device). Set with [selectMedium]. */
    var medium by mutableStateOf(Medium.DEFAULT)
        private set
    private var mediumChosen = false

    /** The picker's options: Comics only when the server knows them (meta `comics`). */
    val mediums: List<Medium> get() = Medium.offered(app.comicsOffered.value)
    var search by mutableStateOf<RequestSearch?>(null)
        private set
    var starting by mutableStateOf(false)
        private set
    var searchError by mutableStateOf<String?>(null)
        private set
    var slow by mutableStateOf(false)
        private set

    /** Search results with "Me too" running (their buttons show progress). */
    var joining by mutableStateOf(setOf<String>())
        private set

    /**
     * Whether "Me too" is offered: false once the server answered one with
     * 409 `already_requested` (a server from before "Me too").
     */
    var canJoin by mutableStateOf(true)
        private set

    /** The search button waits until then (elapsedRealtime) after a 429. */
    var blockedUntil by mutableStateOf<Long?>(null)
        private set
    private var startedAt = 0L
    private var pollJob: Job? = null
    private var visible = false

    val searching: Boolean get() = starting || search?.isRunning == true

    // Lists

    var mine by mutableStateOf<List<ReaderRequest>>(emptyList())
        private set
    var pendingLimit by mutableStateOf<Int?>(null)
        private set
    var canDecide by mutableStateOf(false)
        private set

    /** The owner (sign-in off counts): the hints say what happens for them, not "the owner" ([OwnerWording]). */
    val isOwner: Boolean get() = app.isAdmin
    var review by mutableStateOf<List<ReaderRequest>>(emptyList())
        private set
    var listsLoaded by mutableStateOf(false)
        private set
    var listsFailure by mutableStateOf<String?>(null)
        private set
    var refreshing by mutableStateOf(false)
        private set
    private var rankJob: Job? = null

    /** The review part's list on screen; the switch is only there while [canDecide]. Set with [selectReviewList]. */
    var reviewList by mutableStateOf(ReviewList.QUEUE)
        private set

    /** Everyone's decided requests, the pages loaded so far; null until the first answer. */
    var decided by mutableStateOf<DecidedRequests.Loaded?>(null)
        private set

    /** The page of [decided] being fetched; null while none is. */
    private var decidedFetching by mutableStateOf<Int?>(null)

    /** The rows on screen are being replaced by a fresh first page. */
    val decidedRefreshing: Boolean get() = decidedFetching == 1 && decided != null
    val decidedLoadingMore: Boolean get() = decidedFetching?.let { it > 1 } == true
    var decidedFailure by mutableStateOf<String?>(null)
        private set
    private var decidedJob: Job? = null

    /** Requests with an action running (their buttons show progress). */
    var busy by mutableStateOf(setOf<Int>())
        private set

    /** The chosen shortlist candidate per request; unset means the best one. */
    val choices = mutableStateMapOf<Int, Int>()

    /** The series page URL typed for a request without a shortlist. */
    val urls = mutableStateMapOf<Int, String>()

    // Sheets and dialogs (here, so they survive rotation)

    var requestSheet by mutableStateOf<SearchResult?>(null)
    var requestFromShelf by mutableStateOf(false)
        private set
    var requestNote by mutableStateOf("")

    /** The request sheet's "What would you like?" chips (only shown when [requestChoices] isn't empty). */
    var requestFormats by mutableStateOf(setOf(Format.EBOOK))
    var freeText by mutableStateOf<FreeTextDraft?>(null)
    var declineSheet by mutableStateOf<ReaderRequest?>(null)
    var declineReason by mutableStateOf("")
    var confirmCancel by mutableStateOf<ReaderRequest?>(null)
    var confirmLeave by mutableStateOf<ReaderRequest?>(null)
    var duplicate by mutableStateOf<DuplicatePrompt?>(null)
    var sending by mutableStateOf(false)
        private set
    var sheetError by mutableStateOf<String?>(null)
    var errorDialog by mutableStateOf<String?>(null)

    /** Search / shelf results with "Ask for the audiobook" running (their buttons show progress). */
    var askingAudiobook by mutableStateOf(setOf<String>())
        private set

    /** `audiobook_requests` of the last GET /requests and of the shelf's page (the search carries its own). */
    private var listsAudiobooks by mutableStateOf(false)
    private var browseAudiobooks by mutableStateOf(false)

    /** Whether a result (of the search, or of the shelf) can be asked for as an audiobook: the server said so. */
    fun audiobookRequests(fromShelf: Boolean): Boolean = if (fromShelf) browseAudiobooks else search?.audiobookRequests == true

    /** The free-text form offers Book / Audiobook when any answer said the server takes audiobook requests. */
    val freeTextAudiobooks: Boolean get() = listsAudiobooks || browseAudiobooks || search?.audiobookRequests == true

    /** The request sheet's chips for its result; empty: no choice (the sheet as before). */
    fun requestChoices(result: SearchResult): List<RequestFormats.Choice> =
        RequestFormats.choices(result, audiobookRequests(requestFromShelf), canJoin)

    /** The free-text form's chips: only for Books on a server that takes audiobook requests. */
    fun freeTextChoices(draft: FreeTextDraft): List<RequestFormats.Choice> =
        if (freeTextAudiobooks && draft.medium == Medium.BOOK) RequestFormats.FREE_TEXT_CHOICES else emptyList()

    /** A one-off line for the snackbar; the screen clears it once shown. */
    var notice by mutableStateOf<String?>(null)

    // Discover shelf (GET /requests/browse), following [medium]

    /** The medium the shelf shows (it follows [medium]). */
    var browseMedium by mutableStateOf<Medium?>(null)
        private set
    var browseLists by mutableStateOf<List<BrowseList>>(emptyList())
        private set

    /** The chosen list's id; null until the server said which list is first. */
    var browseList by mutableStateOf<String?>(null)
        private set
    var browseResults by mutableStateOf<List<SearchResult>>(emptyList())
        private set
    var browseSourceName by mutableStateOf<String?>(null)
        private set
    var browseHasMore by mutableStateOf(false)
        private set
    var browseLoading by mutableStateOf(false)
        private set
    var browseLoadingMore by mutableStateOf(false)
        private set
    var browseError by mutableStateOf<String?>(null)
        private set

    /** The shelf is the saved copy (the server couldn't be reached). */
    var browseFromCache by mutableStateOf(false)
        private set
    var browseLoaded by mutableStateOf(false)
        private set
    private var browsePage = 1

    /**
     * Books: the chosen genre (`fiction`, `fiction:fantasy`; null: all books).
     * Kept here like [browseList], so it survives rotation and a trip to another medium.
     */
    var browseGenre by mutableStateOf<String?>(null)
        private set

    /** Books: the shelves and genres the server offers; null (no controls) until a Books page brought them. */
    var browseGenres by mutableStateOf<BrowseGenres?>(null)
        private set

    /** The charts of the last all-books page, so going back to All books keeps a chart it has. */
    private var allBooksLists: List<BrowseList> = emptyList()

    /** The Books shelf shows the All books / Fiction / Non-fiction choice (the server sent `genres`). */
    val genresShown: Boolean get() = browseMedium == Medium.BOOK && BookGenres.offered(browseGenres)

    /** "Fantasy · Most read": what the Books shelf shows; null when there is no genre choice. */
    val browseHeading: String? get() = if (genresShown) BookGenres.heading(browseGenres, browseGenre, browseLists, browseList) else null

    /** The genre sent with a browse or a shelf request: Books only. */
    private fun genreFor(target: Medium): String? = browseGenre.takeIf { target == Medium.BOOK }

    /** The page each shelf result came from: a request from the shelf names it. */
    private val browsePageOf = mutableMapOf<String, Int>()
    private var browseJob: Job? = null
    private var browseGeneration = 0

    init {
        // The same session's last search, as it was left.
        val memory = app.requestSearchMemory?.takeIf { it.first == sessionId }?.second
        val asked = Requests.searchText(initialQuery)
        if (asked.isNotEmpty()) {
            // A book series' missing book: search Books for it straight away (the reader's
            // saved medium is left as it was; a wait after a 429 still applies).
            section = Section.SEARCH
            query = asked
            medium = Medium.BOOK
            mediumChosen = true
            blockedUntil = memory?.blockedUntil?.takeIf { it > SystemClock.elapsedRealtime() }
            searchError = memory?.blockedMessage.takeIf { blockedUntil != null }
            loadBrowse()
            startSearch()
        } else if (memory != null) {
            query = memory.query
            medium = memory.medium
            mediumChosen = true
            search = memory.search
            startedAt = memory.startedAt
            blockedUntil = memory.blockedUntil?.takeIf { it > SystemClock.elapsedRealtime() }
            searchError = memory.blockedMessage.takeIf { blockedUntil != null }
            loadBrowse()
        } else {
            viewModelScope.launch {
                // The reader's last choice on this device (Books by default).
                val saved = runCatching { app.prefs.string(MEDIUM_PREF) }.getOrNull()
                // A saved Comics on a server without comics is Books.
                if (!mediumChosen) medium = Medium.from(saved).takeIf { it in mediums } ?: Medium.DEFAULT
                loadBrowse()
            }
        }
    }

    /** The picker: remembered on this device; the shelf follows. */
    fun selectMedium(next: Medium) {
        mediumChosen = true
        if (next == medium && browseMedium == next) return
        medium = next
        remember()
        viewModelScope.launch { runCatching { app.prefs.setString(MEDIUM_PREF, next.wire) } }
        loadBrowse()
    }

    /** A list chip of the shelf. */
    fun selectBrowseList(id: String) {
        if (id == browseList && browseMedium == medium && browseResults.isNotEmpty()) return
        loadBrowse(id)
    }

    /**
     * All books (null), a shelf (`fiction`) or a genre (`fiction:fantasy`): the
     * chart stays when the new page offers it, else the first one.
     */
    fun selectBrowseGenre(genre: String?) {
        if (genre == browseGenre && browseMedium == Medium.BOOK && browseResults.isNotEmpty()) return
        val chart = BookGenres.chart(browseList, BookGenres.charts(genre, browseGenres, allBooksLists))
        browseGenre = genre
        browseList = chart
        browseResults = emptyList()
        browseHasMore = false
        browsePageOf.clear()
        loadBrowse(chart)
    }

    /**
     * Page 1 of [list] (null: the medium's first) for the current medium
     * (and, for Books, [browseGenre]), cached per medium, genre and list;
     * offline, the saved copy shows.
     */
    fun loadBrowse(list: String? = null) {
        val target = medium
        val sameMedium = browseMedium == target
        browseJob?.cancel()
        val generation = ++browseGeneration
        if (!target.hasDiscover) {
            // No Discover lists for this medium (Comics): no request, no shelf.
            browseMedium = target
            browseList = null
            browseLists = emptyList()
            browseResults = emptyList()
            browseHasMore = false
            browseSourceName = null
            browseAudiobooks = false
            browseError = null
            browseFromCache = false
            browseLoading = false
            browseLoaded = true
            return
        }
        if (!sameMedium) {
            browseLists = emptyList()
            browseSourceName = null
            browseLoaded = false
        }
        if (!sameMedium || (list != null && list != browseList)) {
            browseResults = emptyList()
            browseHasMore = false
        }
        browseMedium = target
        browseList = list ?: browseList.takeIf { sameMedium }
        browseError = null
        browseLoading = true
        val wanted = browseList
        val genre = genreFor(target)
        browseJob = viewModelScope.launch {
            try {
                val key = OfflineStore.Key.requestBrowse(target.wire, wanted, genre)
                val loaded = app.load(key) { it.requestBrowse(target.wire, wanted, genre = genre) }
                val page = loaded.value
                if (generation != browseGeneration) return@launch
                if (page != null) {
                    // Saved under its own list too, so choosing that chip later shows it offline.
                    if (wanted == null && !loaded.fromCache) page.list?.let { id -> app.active?.store?.save(page, OfflineStore.Key.requestBrowse(target.wire, id, genre)) }
                    showBrowse(page, append = false)
                    browseFromCache = loaded.fromCache
                    if (!loaded.fromCache) browseRetried = false
                    browseError = if (loaded.fromCache) loaded.error?.let(Requests::message) else null
                } else if ((loaded.error as? ApiError.Http)?.status == 404) {
                    // A server from before the shelf (or with it switched off): no shelf, no error.
                    browseLists = emptyList()
                    browseResults = emptyList()
                    browseError = null
                } else {
                    browseError = loaded.error?.let(Requests::message) ?: "Couldn't load this list right now."
                }
            } finally {
                if (generation == browseGeneration) {
                    browseLoading = false
                    browseLoaded = true
                }
            }
        }
    }

    /** Discover was asked for again by itself since it last loaded ([serverIsBack]). */
    private var browseRetried = false

    /**
     * The server can be reached again: what failed meanwhile is asked for
     * once more. Discover only once until it loads: it waits on an outside
     * source, and one that keeps timing out must not be asked for ever.
     */
    fun serverIsBack() {
        if (listsFailure != null) loadLists()
        if (decidedFailure != null) loadDecided()
        if (browseError != null && !browseRetried) {
            browseRetried = true
            loadBrowse(browseList)
        }
    }

    /** The next page of the chosen list (not cached). */
    fun loadMoreBrowse() {
        val client = client ?: return
        val list = browseList ?: return
        val target = browseMedium ?: return
        if (browseLoadingMore || browseLoading || !browseHasMore || browsePage >= Requests.BROWSE_MAX_PAGE) return
        val genre = genreFor(target)
        browseLoadingMore = true
        viewModelScope.launch {
            try {
                val next = client.requestBrowse(target.wire, list, browsePage + 1, genre)
                app.noteSuccess()
                if (browseMedium == target && browseList == list && genreFor(target) == genre) showBrowse(next, append = true)
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                notice = Requests.message(error)
            } finally {
                browseLoadingMore = false
            }
        }
    }

    private fun showBrowse(page: BrowsePage, append: Boolean) {
        browseLists = page.lists
        browseList = page.list ?: browseList ?: page.lists.firstOrNull()?.id
        browseSourceName = page.sourceName?.takeIf { it.isNotBlank() }
        browseHasMore = page.hasMore
        browseAudiobooks = page.audiobookRequests
        if (browseMedium == Medium.BOOK) {
            // The genre the page is for, as the server says (it ignores one it doesn't know);
            // an answer without `genres` (an older server) has no genre choice.
            browseGenres = page.genres?.takeIf { BookGenres.offered(it) }
            browseGenre = if (browseGenres != null) page.genre?.takeIf { it.isNotBlank() } else null
            if (browseGenre == null && page.lists.isNotEmpty()) allBooksLists = page.lists
        }
        browsePage = page.page.coerceAtLeast(1)
        if (!append) browsePageOf.clear()
        page.results.forEach { browsePageOf.putIfAbsent(it.key, browsePage) }
        browseResults = if (append) (browseResults + page.results).distinctBy { it.key } else page.results.distinctBy { it.key }
    }

    private fun remember() {
        val id = sessionId ?: return
        app.requestSearchMemory = id to Requests.SearchMemory(query, medium, search, startedAt, blockedUntil, searchError.takeIf { blockedUntil != null })
    }

    /** The screen is started (true) or stopped: polling runs only in between. */
    fun setVisible(on: Boolean) {
        visible = on
        if (on) {
            pollSearch()
            scheduleRankingRefresh()
        } else {
            pollJob?.cancel()
            rankJob?.cancel()
            remember()
        }
    }

    // Search

    fun startSearch() {
        val text = Requests.searchText(query)
        val client = client ?: return
        if (text.isEmpty() || searching || isBlocked()) return
        pollJob?.cancel()
        searchError = null
        slow = false
        starting = true
        viewModelScope.launch {
            try {
                val started = client.startRequestSearch(text, medium.wire)
                app.noteSuccess()
                search = started
                startedAt = SystemClock.elapsedRealtime()
                remember()
                pollSearch()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                if (error is ApiError.Http && error.status == 429) {
                    blockedUntil = SystemClock.elapsedRealtime() + RetryAfter.seconds(error.retryAfter, System.currentTimeMillis()) * 1000
                }
                searchError = Requests.message(error)
                remember()
            } finally {
                starting = false
            }
        }
    }

    /** "Try again" after a search that couldn't reach a source: the same title once more. */
    fun retrySearch(text: String) {
        if (text.isNotBlank()) query = text
        startSearch()
    }

    fun isBlocked(now: Long = SystemClock.elapsedRealtime()): Boolean = RetryAfter.remaining(blockedUntil, now) > 0

    /** Called by the countdown once Retry-After has passed. */
    fun unblock() {
        if (isBlocked()) return
        if (blockedUntil != null) {
            blockedUntil = null
            searchError = null
            remember()
        }
    }

    private fun pollSearch() {
        pollJob?.cancel()
        val current = search ?: return
        if (!visible || !current.isRunning) return
        pollJob = viewModelScope.launch {
            var id = current.id
            while (isActive) {
                slow = SystemClock.elapsedRealtime() - startedAt >= Requests.SLOW_AFTER_MS
                delay(Requests.POLL_MS)
                val client = client ?: break
                try {
                    val next = client.requestSearch(id)
                    app.noteSuccess()
                    search = next
                    id = next.id
                    if (!next.isRunning) break
                } catch (e: Exception) {
                    e.rethrowIfCancellation()
                    val error = ApiError.from(e)
                    app.noteFailure(error)
                    // Offline for a moment: keep asking; the search goes on without us.
                    if (error.isConnectivity) continue
                    // 404 search_expired (or anything else): say so; the user searches again.
                    search = null
                    searchError = Requests.message(error)
                    break
                }
            }
            slow = false
            remember()
        }
    }

    /** [fromShelf]: the result is one of the Discover shelf's, requested by its list and page. */
    fun openRequestSheet(result: SearchResult, fromShelf: Boolean = false) {
        requestSheet = result
        requestFromShelf = fromShelf
        requestNote = ""
        requestFormats = RequestFormats.defaultSelection(requestChoices(result)).ifEmpty { setOf(Format.EBOOK) }
        sheetError = null
    }

    /** A chip of the request sheet (the last checked one stays checked). */
    fun toggleRequestFormat(format: Format) {
        val result = requestSheet ?: return
        requestFormats = RequestFormats.toggle(requestFormats, format, requestChoices(result))
    }

    /** A chip of the free-text form. */
    fun toggleFreeTextFormat(format: Format) {
        val draft = freeText ?: return
        freeText = draft.copy(formats = RequestFormats.toggle(draft.formats, format, freeTextChoices(draft)))
    }

    fun openFreeText() {
        // A pasted link is not a title: the free-text form starts empty then (the link goes in its own field).
        val typed = search?.query ?: query.trim()
        val isLink = Requests.looksLikeUrl(typed)
        freeText = FreeTextDraft(
            title = if (isLink) "" else typed.take(255),
            medium = Medium.from(search?.medium, medium),
            link = if (isLink) typed.take(Requests.LINK_MAX) else "",
        )
        sheetError = null
    }

    /** POST /requests for a shelf result: its medium, list, genre (Books) and page, and the key. */
    private suspend fun createFromShelf(client: ApiClient, result: SearchResult, note: String?, categories: List<Int>? = null, format: String? = null) =
        (browseMedium ?: medium).let { target ->
            client.createRequestFromBrowse(
                target.wire,
                browseList ?: error("no list"),
                browsePageOf[result.key] ?: 1,
                result.key,
                note,
                categories,
                format,
                genreFor(target),
            )
        }

    fun sendRequest() {
        val result = requestSheet ?: return
        if (sending) return
        val shelf = requestFromShelf
        val searchId = search?.id
        if (!shelf && searchId == null) return
        val client = client ?: return
        val choices = requestChoices(result)
        val formats = RequestFormats.effective(requestFormats, choices)
        // The audiobook chosen (alone or with the book): one POST per format. Book only, or no choice offered: as before.
        if (Format.AUDIOBOOK in formats) return sendFormats(client, result, shelf, searchId, formats)
        // Choices shown but none can be chosen (the button is disabled then): nothing to send.
        if (choices.isNotEmpty() && formats.isEmpty()) return
        sending = true
        sheetError = null
        viewModelScope.launch {
            try {
                val note = requestNote.trim().takeIf { it.isNotEmpty() }?.take(Requests.NOTE_MAX)
                val created = if (shelf) createFromShelf(client, result, note) else client.createRequest(searchId!!, result.key, note)
                app.noteSuccess()
                updateResults { Requests.markRequested(it, result.key) }
                requestSheet = null
                // Not out yet: the line says it's under Coming soon.
                notice = ComingSoon.requestedNotice(created.request, isOwner = app.isAdmin)
                loadLists()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                if (correctCard(error, result)) requestSheet = null else sheetError = Requests.message(error)
            } finally {
                sending = false
            }
        }
    }

    /**
     * One POST per chosen format, the book first, each with the sheet's note.
     * Something worked: the sheet closes and one line says what (and what
     * didn't, with the server's reason). Nothing worked: the sheet stays
     * open with the reasons. Cards out of date are corrected either way.
     */
    private fun sendFormats(client: ApiClient, result: SearchResult, shelf: Boolean, searchId: String?, formats: List<Format>) {
        sending = true
        sheetError = null
        viewModelScope.launch {
            try {
                val note = requestNote.trim().takeIf { it.isNotEmpty() }?.take(Requests.NOTE_MAX)
                val sent = formats.map { format -> postFormat(client, result, shelf, searchId, format, note) }
                val message = RequestFormats.outcomeMessage(sent, isOwner = app.isAdmin)
                if (sent.any { it.ok }) {
                    requestSheet = null
                    notice = message
                    loadLists()
                } else {
                    sheetError = message
                }
            } finally {
                sending = false
            }
        }
    }

    /**
     * One format's POST: on success its card shows it requested; a refusal
     * that means the card was out of date corrects it. Never throws (but a
     * cancellation).
     */
    private suspend fun postFormat(client: ApiClient, result: SearchResult, shelf: Boolean, searchId: String?, format: Format, note: String?): RequestFormats.Sent {
        // The book is the request as before (no `format`); the audiobook says so.
        val wire = if (format == Format.AUDIOBOOK) format.wire else null
        return try {
            val created = if (shelf) createFromShelf(client, result, note, format = wire) else client.createRequest(searchId!!, result.key, note, format = wire)
            app.noteSuccess()
            updateResults {
                if (format == Format.AUDIOBOOK) RequestFormats.markAudiobookRequested(it, result.key, byMe = true) else Requests.markRequested(it, result.key)
            }
            RequestFormats.Sent(format, joined = created.joined, request = created.request)
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            val error = ApiError.from(e)
            app.noteFailure(error)
            correctFormat(error, result, format)
            RequestFormats.Sent(format, failure = Requests.message(error))
        }
    }

    /** Corrects [result]'s card for [format] after `in_library` / `already_requested` (no dialog: the caller says why). */
    private fun correctFormat(error: ApiError, result: SearchResult, format: Format) {
        val body = (error as? ApiError.Http)?.body
        when (Requests.code(error)) {
            "in_library" -> if (format == Format.AUDIOBOOK) {
                val audiobookId = (body?.get("audiobook_id") as? JsonPrimitive)?.intOrNull
                updateResults { RequestFormats.markAudiobookInLibrary(it, result.key, audiobookId) }
            } else {
                val novelId = (body?.get("novel_id") as? JsonPrimitive)?.intOrNull
                updateResults { list -> list.map { if (it.key == result.key) it.copy(inLibrary = true, novelId = novelId ?: it.novelId) else it } }
            }
            "already_requested" -> {
                val byMe = (body?.get("by_me") as? JsonPrimitive)?.booleanOrNull ?: false
                updateResults {
                    if (format == Format.AUDIOBOOK) RequestFormats.markAudiobookRequested(it, result.key, byMe) else Requests.markTaken(it, result.key, byMe)
                }
            }
        }
    }

    /**
     * "Ask for the audiobook" on a card whose book is already in the library
     * or requested: the POST with `format: audiobook`, no note (it joins
     * someone else's audiobook request when there is one).
     */
    fun askAudiobook(result: SearchResult, fromShelf: Boolean = false) {
        val searchId = search?.id
        if (!fromShelf && searchId == null) return
        val client = client ?: return
        if (result.key in askingAudiobook) return
        askingAudiobook = askingAudiobook + result.key
        viewModelScope.launch {
            try {
                val sent = postFormat(client, result, fromShelf, searchId, Format.AUDIOBOOK, null)
                val message = RequestFormats.outcomeMessage(listOf(sent), isOwner = app.isAdmin)
                if (sent.ok) {
                    notice = message
                    loadLists()
                } else {
                    errorDialog = message
                }
            } finally {
                askingAudiobook = askingAudiobook - result.key
            }
        }
    }

    /**
     * "Me too" on someone else's request: the same POST as Request, without
     * a note. The server joins their request (200, joined), so this account
     * is told when it's ready; an older server refuses with 409
     * `already_requested`, and then the card just says "Requested".
     */
    fun meToo(result: SearchResult, fromShelf: Boolean = false) {
        val searchId = search?.id
        if (!fromShelf && searchId == null) return
        val client = client ?: return
        if (result.key in joining) return
        joining = joining + result.key
        viewModelScope.launch {
            try {
                val created = if (fromShelf) createFromShelf(client, result, null) else client.createRequest(searchId!!, result.key, null)
                app.noteSuccess()
                updateResults { Requests.markRequested(it, result.key) }
                notice = if (created.joined) Requests.JOINED_NOTICE else ComingSoon.requestedNotice(created.request, isOwner = app.isAdmin)
                loadLists()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                if (Requests.code(error) == "already_requested") canJoin = false
                if (!correctCard(error, result)) errorDialog = Requests.message(error)
            } finally {
                joining = joining - result.key
            }
        }
    }

    /**
     * A refusal that means the card was out of date (in the library now,
     * already requested): corrects the card and says why. False for any
     * other error, which the caller shows.
     */
    private fun correctCard(error: ApiError, result: SearchResult): Boolean {
        val body = (error as? ApiError.Http)?.body
        return when (Requests.code(error)) {
            "in_library" -> {
                val novelId = (body?.get("novel_id") as? JsonPrimitive)?.intOrNull
                updateResults { list -> list.map { if (it.key == result.key) it.copy(inLibrary = true, novelId = novelId ?: it.novelId) else it } }
                errorDialog = Requests.message(error)
                true
            }
            "already_requested" -> {
                val byMe = (body?.get("by_me") as? JsonPrimitive)?.booleanOrNull ?: false
                updateResults { Requests.markTaken(it, result.key, byMe) }
                errorDialog = Requests.message(error)
                true
            }
            else -> false
        }
    }

    fun sendFreeText() {
        val draft = freeText ?: return
        val client = client ?: return
        if (draft.title.isBlank() || sending) return
        val formats = RequestFormats.effective(draft.formats, freeTextChoices(draft))
        // The audiobook chosen (a book on a server that takes audiobook requests): one POST per format. Otherwise as before.
        if (Format.AUDIOBOOK in formats) return sendFreeTextFormats(client, draft, formats)
        sending = true
        sheetError = null
        viewModelScope.launch {
            try {
                val created = client.createFreeTextRequest(
                    draft.title.trim(),
                    draft.medium.wire,
                    draft.link.trim().takeIf { it.isNotEmpty() },
                    draft.note.trim().takeIf { it.isNotEmpty() }?.take(Requests.NOTE_MAX),
                )
                app.noteSuccess()
                freeText = null
                notice = ComingSoon.requestedNotice(created, isOwner = app.isAdmin)
                loadLists()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                app.noteFailure(ApiError.from(e))
                sheetError = Requests.message(e)
            } finally {
                sending = false
            }
        }
    }

    /** The free-text form's Book and/or Audiobook: one POST each (the audiobook as medium `audiobook`), the book first. */
    private fun sendFreeTextFormats(client: ApiClient, draft: FreeTextDraft, formats: List<Format>) {
        sending = true
        sheetError = null
        viewModelScope.launch {
            try {
                val title = draft.title.trim()
                val link = draft.link.trim().takeIf { it.isNotEmpty() }
                val note = draft.note.trim().takeIf { it.isNotEmpty() }?.take(Requests.NOTE_MAX)
                val sent = formats.map { format ->
                    try {
                        val created = client.createFreeTextRequest(title, if (format == Format.AUDIOBOOK) RequestFormats.AUDIOBOOK_MEDIUM else draft.medium.wire, link, note)
                        app.noteSuccess()
                        RequestFormats.Sent(format, request = created)
                    } catch (e: Exception) {
                        e.rethrowIfCancellation()
                        app.noteFailure(ApiError.from(e))
                        RequestFormats.Sent(format, failure = Requests.message(e))
                    }
                }
                val message = RequestFormats.outcomeMessage(sent, isOwner = app.isAdmin)
                if (sent.any { it.ok }) {
                    freeText = null
                    notice = message
                    loadLists()
                } else {
                    sheetError = message
                }
            } finally {
                sending = false
            }
        }
    }

    // My requests: "Categories"

    /** The request whose categories are being changed (null: closed). */
    var requestCategories by mutableStateOf<ReaderRequest?>(null)
        private set
    var requestCategoriesSending by mutableStateOf(false)
        private set

    fun openRequestCategories(request: ReaderRequest) {
        requestCategories = request
    }

    fun closeRequestCategories() {
        if (!requestCategoriesSending) requestCategories = null
    }

    /** An available request's series was changed by the series' own sheet ("Set categories"). */
    fun requestCategoriesSaved() {
        requestCategories = null
        notice = "Saved."
    }

    /** An open request's Save: replaces the categories remembered for it. */
    fun saveRequestCategories(chosen: Set<Int>) {
        val request = requestCategories ?: return
        val client = client ?: return
        if (requestCategoriesSending) return
        requestCategoriesSending = true
        viewModelScope.launch {
            try {
                val saved = client.setRequestCategories(request.id, chosen.sorted())
                app.noteSuccess()
                mine = mine.map { if (it.id == saved.id) saved else it }
                requestCategories = null
                if (Requests.status(saved) == Requests.Status.AVAILABLE) {
                    // It arrived while the sheet was open: the server put it in them straight away.
                    notice = "Saved."
                    app.lists.refresh()
                    app.libraryChanged()
                } else {
                    notice = if (chosen.isEmpty()) "Saved." else "Saved: it goes into your categories once it's in the library."
                }
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                errorDialog = Requests.message(error)
                // Decided against (409 not_open), or gone, since the list was loaded: show how it is now.
                if (error is ApiError.Http && (error.status == 409 || error.status == 404)) {
                    requestCategories = null
                    loadLists()
                }
            } finally {
                requestCategoriesSending = false
            }
        }
    }

    // Long-press a card: "Add to category"

    /** The card whose "Add to category" sheet is open (null: closed). */
    var categorySheet by mutableStateOf<SearchResult?>(null)
        private set
    private var categoryFromShelf = false
    var categorySending by mutableStateOf(false)
        private set

    fun openCategorySheet(result: SearchResult, fromShelf: Boolean) {
        categorySheet = result
        categoryFromShelf = fromShelf
    }

    fun closeCategorySheet() {
        if (!categorySending) categorySheet = null
    }

    /**
     * The sheet's Save: in the library, one memberships call; not yet, a
     * request (new, "Me too", or the reader's own updated) carrying the
     * categories, which the server fills once the series arrives. The
     * card then shows where it went (greyed, "In …" / "Requested · …").
     */
    fun confirmCategories(chosen: Set<Int>) {
        val result = categorySheet ?: return
        val action = Categories.browseAction(result, chosen)
        val fromShelf = categoryFromShelf
        val searchId = search?.id
        val client = client ?: return
        when (action) {
            Categories.BrowseAction.Nothing -> categorySheet = null
            is Categories.BrowseAction.Memberships -> {
                categorySending = true
                viewModelScope.launch {
                    val failure = app.lists.setMemberships(listOf(action.novelId), action.add, action.remove)
                    categorySending = false
                    if (failure == null) {
                        updateResults { list -> list.map { if (it.key == result.key) Categories.afterBrowse(it, action) else it } }
                        categorySheet = null
                        notice = "Saved."
                    } else {
                        notice = failure
                    }
                }
            }
            is Categories.BrowseAction.Request -> {
                if (!fromShelf && searchId == null) return
                categorySending = true
                viewModelScope.launch {
                    try {
                        val created = if (fromShelf) createFromShelf(client, result, null, action.categories) else client.createRequest(searchId!!, result.key, null, action.categories)
                        app.noteSuccess()
                        updateResults { list -> list.map { if (it.key == result.key) Categories.afterBrowse(it, action) else it } }
                        categorySheet = null
                        notice = when {
                            created.joined -> "Me too: you'll be told when it's ready, and it goes into your categories."
                            else -> "Requested. Once it's in the library it goes into your categories."
                        }
                        loadLists()
                    } catch (e: Exception) {
                        e.rethrowIfCancellation()
                        val error = ApiError.from(e)
                        app.noteFailure(error)
                        val body = (error as? ApiError.Http)?.body
                        when (Requests.code(error)) {
                            // In the library already: the server put it in the categories straight away.
                            "in_library" -> {
                                val novelId = (body?.get("novel_id") as? JsonPrimitive)?.intOrNull
                                val added = ids(body, "added_to_categories") ?: action.categories
                                updateResults { list ->
                                    list.map { if (it.key == result.key) it.copy(inLibrary = true, novelId = novelId ?: it.novelId, inCategories = (it.inCategories + added).distinct().sorted()) else it }
                                }
                                categorySheet = null
                                notice = "It's in the library already, so it was added to your categories."
                                app.lists.refresh()
                                app.libraryChanged()
                            }
                            // Asked for already: the server updated (or, by someone else on an older server, kept) the choice.
                            "already_requested" -> {
                                val byMe = (body?.get("by_me") as? JsonPrimitive)?.booleanOrNull ?: false
                                val remembered = ids(body, "requested_categories")
                                updateResults { list ->
                                    Requests.markTaken(list, result.key, byMe).map {
                                        if (it.key == result.key && remembered != null) it.copy(requestedCategories = remembered) else it
                                    }
                                }
                                categorySheet = null
                                notice = if (remembered != null) "Saved: it goes into your categories once it's in the library." else Requests.message(error)
                            }
                            else -> notice = Requests.message(error)
                        }
                    } finally {
                        categorySending = false
                    }
                }
            }
        }
    }

    /** An array of ids in an error body ([key]); null when the server sent none (an older server). */
    private fun ids(body: kotlinx.serialization.json.JsonObject?, key: String): List<Int>? =
        (body?.get(key) as? kotlinx.serialization.json.JsonArray)?.mapNotNull { (it as? JsonPrimitive)?.intOrNull }

    /** Applies to the search's results and the shelf's alike (a group key names the same series in both). */
    private fun updateResults(transform: (List<SearchResult>) -> List<SearchResult>) {
        search = search?.let { it.copy(results = transform(it.results)) }
        browseResults = transform(browseResults)
        // The open request sheet shows the same card (its chips follow it).
        requestSheet = requestSheet?.let { open -> transform(listOf(open)).firstOrNull() ?: open }
        remember()
    }

    // Lists

    fun loadLists(pull: Boolean = false) {
        val client = client ?: return
        if (pull) refreshing = true
        viewModelScope.launch {
            try {
                val first = client.requests("mine")
                val all = first.requests.toMutableList()
                var page = first
                while (page.hasMore && page.page < MAX_PAGES) {
                    page = client.requests("mine", page = page.page + 1)
                    all += page.requests
                }
                mine = all.distinctBy { it.id }
                pendingLimit = first.pendingLimit
                listsAudiobooks = first.audiobookRequests
                canDecide = first.canDecide
                if (!first.canDecide) clearDecided()
                review = if (first.canDecide) loadReview(client) else emptyList()
                listsFailure = null
                app.noteSuccess()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                listsFailure = Requests.message(error)
            } finally {
                listsLoaded = true
                refreshing = false
            }
            scheduleRankingRefresh()
        }
    }

    /** Everyone's pending requests, every page, oldest first. */
    private suspend fun loadReview(client: ApiClient): List<ReaderRequest> {
        val all = mutableListOf<ReaderRequest>()
        var page = 0
        do {
            val next = client.requests("all", status = "pending", page = ++page)
            all += next.requests
        } while (next.hasMore && page < MAX_PAGES)
        return Requests.reviewQueue(all)
    }

    /** To review / Decided. Decided is loaded again each time it is chosen: a decision may just have been made. */
    fun selectReviewList(next: ReviewList) {
        if (next == reviewList) return
        reviewList = next
        if (next == ReviewList.DECIDED) loadDecided()
    }

    /** Pull to refresh on Decided: the queue too (its count, and whether this account still decides here). */
    fun refreshDecided() {
        loadLists(pull = true)
        loadDecided()
    }

    /**
     * Everyone's decided requests: [page] 1 starts the list again, a later
     * one is added. Never asked for unless the server said this account
     * decides here.
     */
    fun loadDecided(page: Int = 1) {
        val client = client ?: return
        if (!canDecide) return
        decidedJob?.cancel()
        decidedFetching = page
        decidedFailure = null
        decidedJob = viewModelScope.launch {
            try {
                val answer = client.requests("all", page = page)
                app.noteSuccess()
                decided = DecidedRequests.merge(decided, answer, page)
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                // Rows already on screen stay, with the reason in the snackbar.
                if (decided == null) decidedFailure = Requests.message(error) else notice = Requests.message(error)
            }
            // Not in a finally: a cancelled load has been replaced by another, or cleared.
            decidedFetching = null
        }
    }

    /** "Show more": the next page. */
    fun loadMoreDecided() {
        val loaded = decided ?: return
        if (decidedFetching == null && loaded.hasMore) loadDecided(loaded.page + 1)
    }

    /** This account doesn't decide here (any more): nothing of the list is kept. */
    private fun clearDecided() {
        decidedJob?.cancel()
        reviewList = ReviewList.QUEUE
        decided = null
        decidedFetching = null
        decidedFailure = null
    }

    /** While a manga shortlist is being ranked, look again every few seconds (screen visible only). */
    private fun scheduleRankingRefresh() {
        rankJob?.cancel()
        if (!visible || review.none(Requests::rankingPending)) return
        rankJob = viewModelScope.launch {
            delay(RANK_REFRESH_MS)
            loadLists()
        }
    }

    // Actions

    private fun act(request: ReaderRequest, block: suspend (ApiClient) -> Unit) {
        val client = client ?: return
        if (request.id in busy) return
        busy = busy + request.id
        viewModelScope.launch {
            try {
                block(client)
                app.noteSuccess()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                if (Requests.code(error) == "duplicate") {
                    duplicate = DuplicatePrompt(request, Requests.message(error))
                } else {
                    errorDialog = Requests.message(error)
                }
            } finally {
                busy = busy - request.id
            }
        }
    }

    fun cancel(request: ReaderRequest) {
        confirmCancel = null
        act(request) { client ->
            client.cancelRequest(request.id)
            mine = mine.filterNot { it.id == request.id }
            notice = "Request cancelled."
            loadLists()
        }
    }

    /** Leaves a request this account joined with "Me too" (DELETE, 204): no longer told about it. */
    fun leave(request: ReaderRequest) {
        confirmLeave = null
        act(request) { client ->
            client.cancelRequest(request.id)
            mine = mine.filterNot { it.id == request.id }
            notice = "You left the request for ${request.title}."
            loadLists()
        }
    }

    /** [force]: "Add anyway" after a 409 duplicate. */
    fun approve(request: ReaderRequest, force: Boolean = false) {
        duplicate = null
        // An audiobook request is filled by the server once its audiobook arrives (the card offers no Approve).
        if (!Requests.approvableInApp(request)) return
        val url = urls[request.id]?.trim().orEmpty()
        val needsUrl = Requests.needsUrl(request)
        if (needsUrl && url.isEmpty()) return
        act(request) { client ->
            val result = if (needsUrl) {
                client.approveRequest(request.id, url = url, title = request.title, force = force)
            } else {
                client.approveRequest(request.id, candidate = Requests.selectedCandidate(request.candidates, choices[request.id]), force = force)
            }
            review = review.filterNot { it.id == request.id }
            notice = if (result.created) "Approved. ${request.title} is being added to the library." else "Approved. ${request.title} is already in the library."
            app.libraryChanged()
            loadLists()
        }
    }

    fun openDecline(request: ReaderRequest) {
        declineSheet = request
        declineReason = ""
        sheetError = null
    }

    fun decline() {
        val request = declineSheet ?: return
        val client = client ?: return
        sending = true
        sheetError = null
        viewModelScope.launch {
            try {
                client.declineRequest(request.id, declineReason.trim().takeIf { it.isNotEmpty() }?.take(Requests.NOTE_MAX))
                app.noteSuccess()
                declineSheet = null
                review = review.filterNot { it.id == request.id }
                notice = "Declined."
                loadLists()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                app.noteFailure(ApiError.from(e))
                sheetError = Requests.message(e)
            } finally {
                sending = false
            }
        }
    }

    fun rerank(request: ReaderRequest) = act(request) { client ->
        val updated = client.rerankRequest(request.id)
        review = review.map { if (it.id == updated.id) updated else it }
        scheduleRankingRefresh()
    }

    private companion object {
        const val MEDIUM_PREF = "requests.medium"
        const val MAX_PAGES = 10
        const val RANK_REFRESH_MS = 5_000L
    }
}
