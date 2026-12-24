package au.com.atomicinsights.novarr.domain

import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import au.com.atomicinsights.novarr.api.CatalogueLink

/** The "Details" links of a request, title or book series (the web's `catalogueLinks()` in requests-logic.js). */
object CatalogueLinks {
    /** Links shown on one line, at most (the web's cap). */
    const val MAX_CATALOGUE_LINKS = 4

    /** `http://` or `https://` in any case, then the start of a host. */
    private val WEB_ADDRESS = Regex("^https?://[^/?#\\\\\\s]", RegexOption.IGNORE_CASE)

    /**
     * The links to show, in the server's order and with its labels as sent:
     * those with a label and an absolute http(s) address, the first
     * [MAX_CATALOGUE_LINKS] of them.
     */
    fun shown(links: List<CatalogueLink>): List<CatalogueLink> =
        links.filter { it.label.isNotBlank() && isWebAddress(it.url) }.take(MAX_CATALOGUE_LINKS)

    /** [url] when it can be opened in a browser: an absolute http(s) address. */
    fun webAddress(url: String?): String? = url?.takeIf(::isWebAddress)

    /** The pattern refuses what the parser would repair ("https:x", "https:///x"); the parser, a host that isn't one. */
    private fun isWebAddress(url: String): Boolean = WEB_ADDRESS.containsMatchIn(url) && url.toHttpUrlOrNull() != null

    /** What TalkBack says for a link. */
    fun spoken(link: CatalogueLink): String = "${link.label}, opens in your browser"
}
