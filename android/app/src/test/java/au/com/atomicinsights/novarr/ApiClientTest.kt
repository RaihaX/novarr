package au.com.atomicinsights.novarr

import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.Interceptor
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Request
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import okio.Buffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.api.DeviceIdentity
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.SignInAnswer
import au.com.atomicinsights.novarr.store.WriteKind

/** Answers every request locally and records it; nothing touches the network. */
class FakeServer(var respond: (Request) -> Pair<Int, String> = { 200 to "{}" }) : Interceptor {
    val requests = mutableListOf<Request>()
    val bodies = mutableListOf<String>()

    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        requests += request
        bodies += request.body?.let { body -> Buffer().also { body.writeTo(it) }.readUtf8() }.orEmpty()
        val (code, body) = respond(request)
        return Response.Builder()
            .request(request)
            .protocol(Protocol.HTTP_1_1)
            .code(code)
            .message("test")
            .body(body.toResponseBody("application/json".toMediaType()))
            .build()
    }

    val client: OkHttpClient get() = OkHttpClient.Builder().addInterceptor(this).build()
}

class ApiClientTest {
    private val device = DeviceIdentity("a_TESTDEVICE123", "Pixel 8")

    @Test
    fun authenticatedRequestsCarryTheBearerToken() = runTest {
        val server = FakeServer { 200 to """{"novels":[]}""" }
        ApiClient("http://host:8080", server.client, device, token = "tok123").novels()
        val request = server.requests.single()
        assertEquals("Bearer tok123", request.header("Authorization"))
        assertEquals("application/json", request.header("Accept"))
        assertEquals("http://host:8080/api/v1/novels?medium=all", request.url.toString())
    }

    @Test
    fun seriesByAuthorAsksForTheWholeList() = runTest {
        // The server still sends `author` and `filtered`, which nothing here reads.
        val server = FakeServer { 200 to """{"authors":[{"key":"ada wren","name":"Ada Wren","series":[]}],"author":null,"filtered":false}""" }
        val answer = ApiClient("http://host", server.client, device, token = "t").seriesByAuthor()
        assertEquals("http://host/api/v1/series/authors", server.requests.single().url.toString())
        assertEquals("Ada Wren", answer.authors.single().name)
    }

    @Test
    fun seriesByAuthorFromAnOlderServerIsA404() = runTest {
        val server = FakeServer { 404 to """{"message":"Not found."}""" }
        val error = runCatching { ApiClient("http://host", server.client, device, token = "t").seriesByAuthor() }.exceptionOrNull()
        assertEquals(404, (error as ApiError.Http).status)
    }

    @Test
    fun anAuthorsPageAsksForTheWholeField() = runTest {
        val server = FakeServer { 200 to """{"author":{"name":"Ada Wren","key":"ada wren"},"also":["Bo Lark"]}""" }
        val answer = ApiClient("http://host", server.client, device, token = "t").authorCatalogue(" Ada Wren, Bo Lark ")
        val request = server.requests.single()
        assertEquals("GET", request.method)
        assertEquals("/api/v1/authors/catalogue", request.url.encodedPath)
        assertEquals("Ada Wren, Bo Lark", request.url.queryParameter("author"))
        assertEquals("Ada Wren", answer.author?.name)
        assertEquals(listOf("Bo Lark"), answer.also)
    }

    @Test
    fun anUnknownAuthorAndAnOlderServerAreToldApart() = runTest {
        val server = FakeServer { 404 to """{"message":"The library has no book or audiobook by that author.","code":"unknown_author"}""" }
        val client = ApiClient("http://host", server.client, device, token = "t")
        val unknown = runCatching { client.authorCatalogue("Cy Finch") }.exceptionOrNull() as ApiError.Http
        assertEquals("unknown_author", unknown.code)
        assertEquals("The library has no book or audiobook by that author.", unknown.serverMessage)
        server.respond = { 404 to """{"message":"Not found."}""" }
        val older = runCatching { client.authorCatalogue("Cy Finch") }.exceptionOrNull() as ApiError.Http
        assertEquals(404, older.status)
        assertNull(older.code)
    }

    @Test
    fun addPutsABookOnTheWantedList() = runTest {
        val server = FakeServer { 200 to """{"state":"added","message":"Undertow is on the wanted list.","label":"On the wanted list","request_id":7}""" }
        val client = ApiClient("http://host", server.client, device, token = "t")
        val answer = client.addWanted("Undertow", "Ada Wren", "https://covers.example/undertow.jpg")
        client.addWanted("Undertow", null, null)
        assertEquals("On the wanted list", answer.label)
        assertEquals("Undertow is on the wanted list.", answer.message)
        assertEquals(7, answer.requestId)
        assertEquals(listOf("POST /api/v1/wanted", "POST /api/v1/wanted"), server.requests.map { "${it.method} ${it.url.encodedPath}" })
        assertEquals("""{"title":"Undertow","author":"Ada Wren","cover_url":"https://covers.example/undertow.jpg"}""", server.bodies[0])
        assertEquals("""{"title":"Undertow"}""", server.bodies[1])
    }

    @Test
    fun aRefusedAddKeepsItsMessageAndCode() = runTest {
        val server = FakeServer { 409 to """{"message":"Undertow is in the library.","code":"in_library","novel_id":12}""" }
        val error = runCatching { ApiClient("http://host", server.client, device, token = "t").addWanted("Undertow", "Ada Wren", null) }.exceptionOrNull() as ApiError.Http
        assertEquals(409, error.status)
        assertEquals("in_library", error.code)
        assertEquals("Undertow is in the library.", error.serverMessage)
    }

    @Test
    fun addAllNamesTheAuthorAndTheSeries() = runTest {
        val server = FakeServer { 200 to """{"added":2,"already":1,"refused":[{"title":"Ebb","message":"No.","code":"in_library"}],"message":"2 books added.","last_search_at":null}""" }
        val client = ApiClient("http://host", server.client, device, token = "t")
        val answer = client.addWantedSeries("Ada Wren", 92)
        assertEquals("POST /api/v1/wanted/series", server.requests.single().let { "${it.method} ${it.url.encodedPath}" })
        assertEquals("""{"author":"Ada Wren","hardcover_id":92}""", server.bodies.single())
        assertEquals(2, answer.added)
        assertEquals(1, answer.already)
        assertEquals("Ebb", answer.refused.single().title)
        assertEquals("2 books added.", answer.message)

        server.respond = { 422 to """{"message":"That is too many at once.","code":"too_many"}""" }
        val error = runCatching { client.addWantedSeries("Ada Wren", 92) }.exceptionOrNull() as ApiError.Http
        assertEquals("too_many", error.code)
        assertEquals("That is too many at once.", error.serverMessage)
    }

    @Test
    fun noTokenMeansNoAuthorizationHeader() = runTest {
        val server = FakeServer { 200 to """{"novels":[]}""" }
        ApiClient("http://host", server.client, device, token = "").novels()
        assertNull(server.requests.single().header("Authorization"))
    }

    @Test
    fun publicEndpointsNeverCarryTheToken() = runTest {
        val server = FakeServer { request ->
            if (request.url.encodedPath.endsWith("meta")) 200 to """{"app":"novarr","api_version":1}"""
            else 200 to """{"token":"new","user":{"id":2,"username":"reader","role":"reader"}}"""
        }
        val client = ApiClient("http://host", server.client, device, token = "old")
        client.meta()
        val response = client.signIn("reader", "pw", device) as SignInAnswer.Signed
        assertEquals("new", response.response.token)
        server.requests.forEach { assertNull(it.header("Authorization")) }
        val body = NovarrJson.parseToJsonElement(server.bodies[1]).jsonObject
        assertEquals("reader", body["username"]?.jsonPrimitive?.content)
        assertEquals("a_TESTDEVICE123", body["device_id"]?.jsonPrimitive?.content)
        assertEquals("Pixel 8", body["device_name"]?.jsonPrimitive?.content)
    }

    @Test
    fun writesCarryDeviceHeadersAndAge() = runTest {
        val server = FakeServer { 200 to """{"success":true}""" }
        val client = ApiClient("http://host", server.client, device, token = "t")
        client.send(WriteKind.Progress(5, 40, false), age = 1234)
        client.send(WriteKind.Progress(5, 100, true), age = 0)
        client.send(WriteKind.SetRead(6, false), age = 10)
        client.send(WriteKind.BulkRead(BulkReadRequest.upTo(9, 2, true)), age = 7)

        server.requests.forEach {
            assertEquals("a_TESTDEVICE123", it.header("X-Novarr-Device"))
            assertEquals("Pixel 8", it.header("X-Novarr-Device-Name"))
            assertEquals("Bearer t", it.header("Authorization"))
            assertEquals("POST", it.method)
        }
        assertEquals("/api/v1/chapters/5/progress", server.requests[0].url.encodedPath)
        assertEquals("""{"progress":40,"age":1234}""", server.bodies[0])
        assertEquals("""{"progress":100,"read":true,"age":0}""", server.bodies[1])
        assertEquals("/api/v1/chapters/6/read", server.requests[2].url.encodedPath)
        assertEquals("""{"read":false,"age":10}""", server.bodies[2])
        assertEquals("/api/v1/chapters/bulk-read", server.requests[3].url.encodedPath)
        val bulk = NovarrJson.parseToJsonElement(server.bodies[3]).jsonObject
        assertEquals("up_to", bulk["scope"]?.jsonPrimitive?.content)
        assertEquals("9", bulk["anchor_id"]?.jsonPrimitive?.content)
        assertEquals("7", bulk["age"]?.jsonPrimitive?.content)
    }

    @Test
    fun unauthorizedReportsTheRejectedTokenOnce() = runTest {
        val server = FakeServer { 401 to """{"message":"Unauthenticated.","code":"unauthenticated"}""" }
        val rejected = mutableListOf<String?>()
        val client = ApiClient("http://host", server.client, device, token = "stale") { rejected += it }
        try {
            client.home()
            fail("expected 401")
        } catch (e: ApiError) {
            assertTrue(e.isUnauthenticated)
            assertFalse(e.isRetryable)
        }
        assertEquals(listOf<String?>("stale"), rejected)
    }

    /** Answers every request with a 401 of [type]; [redirected]: as OkHttp leaves it after a redirect to another address. */
    private fun unauthorized(body: String, type: String, redirected: Boolean = false) = OkHttpClient.Builder().addInterceptor { chain ->
        val request = chain.request()
        val answered = if (redirected) request.newBuilder().url("https://elsewhere/").removeHeader("Authorization").build() else request
        Response.Builder().request(answered).protocol(Protocol.HTTP_1_1).code(401).message("test")
            .body(body.toResponseBody(type.toMediaType())).build()
    }.build()

    @Test
    fun a401ThatIsNotNovarrsDoesNotSignOut() = runTest {
        val json = """{"message":"Sign in to continue.","code":"unauthenticated"}"""
        val foreign = listOf(
            unauthorized("<html>Hotel Wi-Fi</html>", "text/html"),
            unauthorized("Unauthorized", "application/json"),
            unauthorized(json, "text/html"),
            unauthorized(json, "application/json", redirected = true),
        )
        for (http in foreign) {
            var reported = 0
            val error = runCatching { ApiClient("http://host", http, device, token = "t") { reported++ }.home() }.exceptionOrNull() as ApiError
            assertEquals(0, reported)
            assertTrue(error.isConnectivity)
            assertTrue(error.isRetryable)
        }
        var reported = 0
        runCatching { ApiClient("http://host", unauthorized(json, "application/json"), device, token = "t") { reported++ }.home() }
        assertEquals(1, reported)
    }

    @Test
    fun unauthorizedWithoutTokenIsReportedToo() = runTest {
        // Sign-in was switched on while the app had no account: the server now asks for one.
        val server = FakeServer { 401 to """{"message":"Unauthenticated."}""" }
        val rejected = mutableListOf<String?>()
        val client = ApiClient("http://host", server.client, device, token = null) { rejected += it }
        runCatching { client.novels() }
        assertEquals(listOf<String?>(null), rejected)
    }

    @Test
    fun signOutAndPublicCallsDoNotReport401() = runTest {
        val server = FakeServer { 401 to "{}" }
        var reported = 0
        val client = ApiClient("http://host", server.client, device, token = "t") { reported++ }
        runCatching { client.signOut() }
        runCatching { client.signIn("a", "b", device) }
        assertEquals(0, reported)
        assertEquals("DELETE", server.requests[0].method)
        assertEquals("Bearer t", server.requests[0].header("Authorization"))
    }

    @Test
    fun forbiddenShowsTheServersMessage() = runTest {
        val server = FakeServer { 403 to """{"message":"Readers can't do that.","code":"forbidden"}""" }
        val error = runCatching { ApiClient("http://host", server.client, device, "t").startCheck(1) }.exceptionOrNull() as ApiError
        assertTrue(error.isForbidden)
        assertEquals("Readers can't do that.", error.userMessage)
    }

    @Test
    fun metaRejectsOtherServers() = runTest {
        val html = FakeServer { 200 to "<html>hi</html>" }
        assertEquals(ApiError.NotNovarr, runCatching { ApiClient("http://host", html.client).meta() }.exceptionOrNull())
        val other = FakeServer { 200 to """{"app":"sonarr","api_version":3}""" }
        assertEquals(ApiError.NotNovarr, runCatching { ApiClient("http://host", other.client).meta() }.exceptionOrNull())
        val old = FakeServer { 200 to """{"app":"novarr","api_version":0}""" }
        assertTrue(runCatching { ApiClient("http://host", old.client).meta() }.exceptionOrNull() is ApiError.ApiTooOld)
    }

    @Test
    fun missingPositionEndpointMeansNoPosition() = runTest {
        val server = FakeServer { 404 to "{}" }
        assertNull(ApiClient("http://host", server.client, device, "t").latestPosition(3))
        val both = ApiClient("http://host", server.client, device, "t").latestPositions(3)
        assertNull(both.position)
        assertNull(both.other)
    }

    @Test
    fun latestPositionsHandBackTheOtherDevicesPosition() = runTest {
        val server = FakeServer {
            200 to """{"position":{"chapter_id":100,"progress":30,"device_id":"a_me"},
                "other":{"chapter_id":124,"progress":40,"device_id":"k_1","ahead":true}}"""
        }
        val client = ApiClient("http://host", server.client, device, "t")
        val both = client.latestPositions(3, timeoutSeconds = 8)
        assertEquals("novels/3/position", server.requests.last().url.encodedPath.substringAfter("/api/v1/"))
        assertEquals(100, both.position?.chapterId)
        assertEquals(124, both.other?.chapterId)
        assertTrue(both.other!!.ahead)
        // The prompt's call still gives just the latest position.
        assertEquals(100, client.latestPosition(3)?.chapterId)
    }

    @Test
    fun latestPositionsSendTheCurrentPlaceAndReadFurthest() = runTest {
        val server = FakeServer {
            200 to """{"position":{"chapter_id":90,"progress":10,"device_id":"b_1"},"other":null,
                "furthest":{"chapter_id":124,"progress":40,"device_id":"k_1","ahead":true}}"""
        }
        val client = ApiClient("http://host", server.client, device, "t")
        val answer = client.latestPositions(3, chapterId = 100, progress = 30, timeoutSeconds = 8)
        val url = server.requests.last().url
        assertEquals("100", url.queryParameter("chapter"))
        assertEquals("30", url.queryParameter("progress"))
        // The device id goes with it, so the server leaves this device out of `furthest`.
        assertEquals("a_TESTDEVICE123", server.requests.last().header("X-Novarr-Device"))
        assertTrue(answer.hasFurthest)
        assertEquals(124, answer.furthest?.chapterId)
        // No place known here yet: the progress is left out.
        client.latestPositions(3, chapterId = 100)
        assertEquals("100", server.requests.last().url.queryParameter("chapter"))
        assertNull(server.requests.last().url.queryParameter("progress"))
    }

    @Test
    fun retryRules() {
        assertTrue(ApiError.Unreachable("x").isRetryable)
        assertTrue(ApiError.TimedOut.isRetryable)
        assertTrue(ApiError.Http(503, null).isRetryable)
        assertTrue(ApiError.Http(429, null).isRetryable)
        assertFalse(ApiError.Http(422, null).isRetryable)
        assertFalse(ApiError.Http(404, null).isRetryable)
        assertFalse(ApiError.Http(401, null).isRetryable)
    }
}
