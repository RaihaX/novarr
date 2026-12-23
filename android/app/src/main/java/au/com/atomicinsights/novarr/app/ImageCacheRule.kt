package au.com.atomicinsights.novarr.app

import coil3.annotation.ExperimentalCoilApi
import coil3.network.CacheStrategy
import coil3.network.CacheStrategy.ReadResult
import coil3.network.CacheStrategy.WriteResult
import coil3.network.NetworkRequest
import coil3.network.NetworkResponse
import coil3.request.Options

/**
 * Only images are kept in the image cache. Coil's own rule also keeps a
 * failure (a page the server didn't have yet: 404) and answers from it ever
 * after, so "Try again" could never work and the page stayed missing once
 * the server had it. A failure an earlier version kept is passed over too.
 */
@OptIn(ExperimentalCoilApi::class)
object ImageCacheRule : CacheStrategy {
    override suspend fun read(cacheResponse: NetworkResponse, networkRequest: NetworkRequest, options: Options): ReadResult =
        if (isImage(cacheResponse.code)) CacheStrategy.DEFAULT.read(cacheResponse, networkRequest, options) else ReadResult(networkRequest)

    override suspend fun write(
        cacheResponse: NetworkResponse?,
        networkRequest: NetworkRequest,
        networkResponse: NetworkResponse,
        options: Options,
    ): WriteResult =
        if (isImage(networkResponse.code) || networkResponse.code == NOT_MODIFIED) {
            CacheStrategy.DEFAULT.write(cacheResponse, networkRequest, networkResponse, options)
        } else {
            WriteResult.DISABLED
        }

    fun isImage(status: Int): Boolean = status in 200..299

    private const val NOT_MODIFIED = 304
}
