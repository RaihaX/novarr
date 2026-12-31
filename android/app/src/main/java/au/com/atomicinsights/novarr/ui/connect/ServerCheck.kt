package au.com.atomicinsights.novarr.ui.connect

import java.io.IOException
import java.net.UnknownHostException
import java.security.cert.CertificateException
import javax.net.ssl.SSLPeerUnverifiedException
import okhttp3.HttpUrl
import okhttp3.OkHttpClient
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.ServerMeta
import au.com.atomicinsights.novarr.api.ServerUrl
import au.com.atomicinsights.novarr.api.rethrowIfCancellation

/**
 * Finds the Novarr server behind what the reader typed (ConnectScreen): asks
 * each of [ServerUrl.candidates] for its meta, in order, and says which
 * address to save.
 */
object ServerCheck {
    sealed interface Result {
        /** [url] is the address to save; [unencrypted]: ask the reader before a password goes there. */
        data class Found(val url: String, val meta: ServerMeta, val unencrypted: Boolean) : Result

        /** [badCertificate]: https was tried for the reader and its certificate is not trusted here. */
        data class Failed(val error: ApiError, val badCertificate: Boolean = false) : Result
    }

    suspend fun find(typed: String, http: OkHttpClient): Result {
        val candidates = ServerUrl.candidates(typed)
        var failure: ApiError? = null
        for ((index, candidate) in candidates.withIndex()) {
            val attempt = Attempt()
            try {
                val meta = ApiClient(candidate, attempt.watching(http)).meta()
                val url = attempt.answeredBy?.let { ServerUrl.answered(candidate, it) } ?: candidate
                return Result.Found(url, meta, ServerUrl.isUnencryptedPublic(url))
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                failure = moreUseful(failure, error)
                if (index < candidates.lastIndex && !attempt.allowsNext(error)) {
                    return Result.Failed(failure, badCertificate = attempt.badCertificate)
                }
            }
        }
        return Result.Failed(failure ?: ApiError.InvalidServerUrl)
    }

    /**
     * An answer says more than no answer (and the first answer, https, is
     * kept); of two without an answer, the last one tried is told.
     */
    private fun moreUseful(first: ApiError?, second: ApiError): ApiError = when {
        first == null || second is ApiError.ApiTooOld -> second
        first.isConnectivity -> second
        else -> first
    }

    /** What happened on the wire during one candidate's meta request. */
    private class Attempt {
        /** The URL that gave the final answer, after any redirects. */
        @Volatile var answeredBy: HttpUrl? = null
        @Volatile private var connected = false
        @Volatile private var failure: IOException? = null

        fun watching(http: OkHttpClient): OkHttpClient = http.newBuilder().apply {
            // First in the list, so it sees the answer after redirects.
            interceptors().add(0) { chain ->
                try {
                    chain.proceed(chain.request()).also { answeredBy = it.request.url }
                } catch (e: IOException) {
                    failure = e
                    throw e
                }
            }
            // Network interceptors only run once there is a connection (TLS included).
            addNetworkInterceptor { chain ->
                connected = true
                chain.proceed(chain.request())
            }
        }.build()

        val badCertificate: Boolean
            get() = generateSequence<Throwable>(failure) { it.cause }.take(10)
                .any { it is CertificateException || it is SSLPeerUnverifiedException }

        /**
         * Whether http may be tried after https failed with [error]: when
         * nothing speaks https there, or something that isn't Novarr does.
         * Not when https works but is slow, broken off or badly certified
         * (that would be a silent downgrade), nor when the name doesn't exist.
         */
        fun allowsNext(error: ApiError): Boolean = when {
            error is ApiError.ApiTooOld -> false
            !error.isConnectivity -> true
            else -> !connected && !badCertificate && failure !is UnknownHostException
        }
    }
}
