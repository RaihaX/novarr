package au.com.atomicinsights.novarr

import java.io.IOException
import java.net.ConnectException
import java.net.InetAddress
import java.net.ServerSocket
import java.net.SocketTimeoutException
import java.net.UnknownHostException
import java.security.cert.CertificateException
import javax.net.ssl.SSLHandshakeException
import kotlin.concurrent.thread
import kotlinx.coroutines.test.runTest
import okhttp3.Dns
import okhttp3.Interceptor
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.ui.connect.ServerCheck

/** Which address the Connect screen settles on; nothing leaves this machine. */
class ServerCheckTest {
    private val novarr = """{"app":"novarr","api_version":1}"""
    private val asked = mutableListOf<String>()

    private class Answer(val status: Int = 200, val body: String, val redirectedTo: String? = null)

    /** [answers] by origin (`https://host`): an Answer, or the IOException the attempt ends in. */
    private fun client(vararg answers: Pair<String, Any>): OkHttpClient {
        val byOrigin = answers.toMap()
        return OkHttpClient.Builder().addInterceptor(Interceptor { chain ->
            val request = chain.request()
            val origin = request.url.toString().removeSuffix("/api/v1/meta")
            asked += origin
            val answer = byOrigin.getValue(origin)
            if (answer is IOException) throw answer
            answer as Answer
            Response.Builder()
                // OkHttp's answer after a redirect carries the last request.
                .request(answer.redirectedTo?.let { request.newBuilder().url(it).build() } ?: request)
                .protocol(Protocol.HTTP_1_1)
                .code(answer.status)
                .message("test")
                .body(answer.body.toResponseBody("application/json".toMediaType()))
                .build()
        }).build()
    }

    private suspend fun find(typed: String, vararg answers: Pair<String, Any>) = ServerCheck.find(typed, client(*answers))

    private fun found(result: ServerCheck.Result) = (result as ServerCheck.Result.Found).let { it.url to it.unencrypted }
    private fun error(result: ServerCheck.Result) = (result as ServerCheck.Result.Failed).error

    @Test
    fun httpsThatAnswersIsSavedAndHttpIsNeverAsked() = runTest {
        assertEquals("https://a.example" to false, found(find("a.example", "https://a.example" to Answer(body = novarr))))
        assertEquals(listOf("https://a.example"), asked)
    }

    @Test
    fun httpsThatRefusesFallsBackToHttpWithTheWarning() = runTest {
        for (failure in listOf(ConnectException("refused"), SocketTimeoutException("timeout"), SSLHandshakeException("not TLS"))) {
            val result = find("a.example:8000", "https://a.example:8000" to failure, "http://a.example:8000" to Answer(body = novarr))
            assertEquals("http://a.example:8000" to true, found(result))
        }
    }

    @Test
    fun httpThatRedirectsToHttpsIsSavedAsHttps() = runTest {
        val redirected = Answer(body = novarr, redirectedTo = "https://a.example/api/v1/meta")
        assertEquals("https://a.example" to false, found(find("http://a.example", "http://a.example" to redirected)))
        assertEquals("https://a.example" to false, found(find("a.example", "https://a.example" to ConnectException("refused"), "http://a.example" to redirected)))
    }

    @Test
    fun aRedirectToAnotherHostKeepsTheTypedAddress() = runTest {
        val redirected = Answer(body = novarr, redirectedTo = "https://b.example/api/v1/meta")
        assertEquals("http://a.example" to true, found(find("http://a.example", "http://a.example" to redirected)))
    }

    @Test
    fun anotherSiteOnHttpsStillTriesHttp() = runTest {
        val result = find("a.example", "https://a.example" to Answer(body = "<html>"), "http://a.example" to Answer(body = novarr))
        assertEquals("http://a.example" to true, found(result))
    }

    @Test
    fun whenNeitherWorksTheMoreUsefulErrorIsTold() = runTest {
        val refused = ConnectException("refused")
        val site = Answer(body = "<html>")
        val old = Answer(body = """{"app":"novarr","api_version":0}""")
        assertEquals(ApiError.NotNovarr, error(find("a.example", "https://a.example" to site, "http://a.example" to refused)))
        assertEquals(ApiError.NotNovarr, error(find("a.example", "https://a.example" to refused, "http://a.example" to site)))
        assertEquals(502, (error(find("a.example", "https://a.example" to Answer(502, ""), "http://a.example" to site)) as ApiError.Http).status)
        assertTrue(error(find("a.example", "https://a.example" to site, "http://a.example" to old)) is ApiError.ApiTooOld)
        assertTrue(error(find("a.example", "https://a.example" to SocketTimeoutException("timeout"), "http://a.example" to refused)) is ApiError.Unreachable)
    }

    @Test
    fun aBadCertificateOrAnUnknownNameNeverFallsBack() = runTest {
        val untrusted = SSLHandshakeException("untrusted").apply { initCause(CertificateException("no trust anchor")) }
        val certificate = find("a.example", "https://a.example" to untrusted) as ServerCheck.Result.Failed
        assertTrue(certificate.badCertificate)
        val unknown = find("a.example", "https://a.example" to UnknownHostException("a.example")) as ServerCheck.Result.Failed
        assertFalse(unknown.badCertificate)
        assertTrue(unknown.error is ApiError.Unreachable)
        assertEquals(listOf("https://a.example", "https://a.example"), asked)
    }

    @Test
    fun localAddressesAreHttpWithoutAWarningAndATypedSchemeIsKept() = runTest {
        assertEquals("http://192.168.0.10:8080" to false, found(find("192.168.0.10:8080", "http://192.168.0.10:8080" to Answer(body = novarr))))
        assertTrue(error(find("https://a.example", "https://a.example" to ConnectException("refused"))) is ApiError.Unreachable)
        assertEquals("http://a.example" to true, found(find("http://a.example", "http://a.example" to Answer(body = novarr))))
        assertEquals(listOf("http://192.168.0.10:8080", "https://a.example", "http://a.example"), asked)
    }

    @Test
    fun junkIsNotAnAddress() = runTest {
        assertEquals(ApiError.InvalidServerUrl, error(find("my server")))
    }

    /** Real sockets: a plain http server on a public-looking name, where the https attempt meets something that isn't TLS. */
    @Test
    fun aRealPlainHttpServerIsFoundAfterTheTlsHandshakeFails() = runTest {
        ServerSocket(0, 50, InetAddress.getLoopbackAddress()).use { server ->
            thread(isDaemon = true) {
                while (true) {
                    val socket = runCatching { server.accept() }.getOrNull() ?: break
                    runCatching {
                        socket.use {
                            val line = it.getInputStream().bufferedReader(Charsets.ISO_8859_1).readLine().orEmpty()
                            val (status, body) = if (line.startsWith("GET /api/v1/meta ")) "200 OK" to novarr else "400 Bad Request" to ""
                            it.getOutputStream().write("HTTP/1.1 $status\r\nContent-Length: ${body.length}\r\nConnection: close\r\n\r\n$body".toByteArray())
                        }
                    }
                }
            }
            val http = OkHttpClient.Builder().dns(object : Dns {
                override fun lookup(hostname: String) = listOf(InetAddress.getLoopbackAddress())
            }).build()
            val address = "novarr.example.com:${server.localPort}"
            assertEquals("http://$address" to true, found(ServerCheck.find(address, http)))
        }
    }
}
