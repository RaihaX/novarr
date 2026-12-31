package au.com.atomicinsights.novarr.domain

/**
 * Whether a 401 is really Novarr saying "sign in". A captive portal or a
 * proxy asking for its own password can answer 401 in its place, and must
 * not cost the reader their sign-in. Same rule as the Kindle plugin
 * (Api.foreignAnswer): Novarr's own API answers a JSON object.
 */
object SignedOutReply {
    /**
     * [jsonObject]: the body is a JSON object. [tokenDropped]: the request
     * was redirected to another address, where the token is not sent, so the
     * answer says nothing about it.
     */
    fun isNovarrs(contentType: String?, jsonObject: Boolean, tokenDropped: Boolean): Boolean =
        !tokenDropped && jsonObject && QueuedReply.isNovarrs(contentType)
}
