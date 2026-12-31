package au.com.atomicinsights.novarr.api

import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull

object ServerUrl {
    /**
     * Turns what the user typed into a base URL without a trailing slash:
     * trims whitespace, assumes `http://` when there is no scheme, drops the
     * query, fragment, trailing slashes and a pasted `/api` or `/api/v1`
     * suffix. Null if no usable http(s) host remains.
     */
    fun normalize(raw: String): String? {
        var text = raw.trim()
        if (text.isEmpty() || text.any { it.isWhitespace() }) return null
        if (!text.contains("://")) text = "http://$text"
        val url = text.toHttpUrlOrNull() ?: return null
        if (url.host.isEmpty()) return null

        var path = url.encodedPath.trimEnd('/')
        for (suffix in listOf("/api/v1", "/api")) {
            if (path.lowercase().endsWith(suffix)) {
                path = path.dropLast(suffix.length)
                break
            }
        }
        path = path.trimEnd('/')

        val built = url.newBuilder()
            .query(null)
            .fragment(null)
            .encodedPath(if (path.isEmpty()) "/" else path)
            .build()
            .toString()
        return built.trimEnd('/')
    }

    /**
     * The addresses to try for what the reader typed, in order: only the
     * typed one when it has a scheme, `http://` for a host at home
     * ([isLocalHost]), and `https://` before `http://` for any other. Empty
     * when [normalize] finds no usable host.
     */
    fun candidates(raw: String): List<String> {
        val plain = normalize(raw) ?: return emptyList()
        val text = raw.trim()
        if (text.contains("://")) return listOf(plain)
        val host = plain.toHttpUrlOrNull()?.host ?: return emptyList()
        if (isLocalHost(host)) return listOf(plain)
        return listOfNotNull(normalize("https://$text"), plain)
    }

    /**
     * Whether [host] (no port; IPv6 with or without brackets) is one on the
     * reader's own network, where plain http is normal: a private, loopback,
     * link-local or Tailscale (100.64/10) address, a name without a dot, or
     * a name under [LOCAL_SUFFIXES]. `*.ts.net` is not: it has certificates.
     */
    fun isLocalHost(host: String): Boolean {
        var name = host.trim().lowercase().removeSurrounding("[", "]").removeSuffix(".")
        if (name.isEmpty()) return false
        // OkHttp's canonical form: shortened, and an IPv4 address when it maps one.
        if (':' in name) name = "http://[$name]".toHttpUrlOrNull()?.host ?: return false
        if (':' in name) {
            val first = name.substringBefore(':').toIntOrNull(16) ?: 0
            return name == "::1" || (first and 0xffc0) == 0xfe80 || (first and 0xfe00) == 0xfc00
        }
        val parts = name.split('.')
        val octets = parts.mapNotNull { it.toIntOrNull()?.takeIf { n -> n in 0..255 } }
        if (parts.size == 4 && octets.size == 4) {
            val (a, b) = octets
            return a == 10 || a == 127 ||
                (a == 172 && b in 16..31) ||
                (a == 192 && b == 168) ||
                (a == 169 && b == 254) ||
                (a == 100 && b in 64..127)
        }
        return parts.size == 1 || LOCAL_SUFFIXES.any { name.endsWith(it) }
    }

    private val LOCAL_SUFFIXES = listOf(".local", ".lan", ".home.arpa", ".internal")

    /**
     * Whether a password sent to [base] would cross the internet in the
     * clear. Not for a Tailscale name (`*.ts.net`): plain http to one still
     * travels inside the tailnet's own encryption.
     */
    fun isUnencryptedPublic(base: String): Boolean {
        val url = base.toHttpUrlOrNull() ?: return false
        if (url.isHttps || isLocalHost(url.host)) return false
        return !url.host.lowercase().removeSuffix(".").endsWith(".ts.net")
    }

    /**
     * The base URL to save when [candidate]'s meta request was answered by
     * [final]. A redirect to the other scheme on the same host is taken over
     * (a sign-in POST would not survive it); any other redirect leaves
     * [candidate] as it is.
     */
    fun answered(candidate: String, final: HttpUrl): String {
        val asked = candidate.toHttpUrlOrNull() ?: return candidate
        if (final.host != asked.host || final.scheme == asked.scheme) return candidate
        val meta = "/api/v1/meta"
        val path = if (final.encodedPath.endsWith(meta)) final.encodedPath.removeSuffix(meta) else asked.encodedPath
        return normalize(final.newBuilder().encodedPath(path.ifEmpty { "/" }).build().toString()) ?: candidate
    }

    /**
     * A filesystem-safe key per server (same rule as the iOS app), so cached
     * data and tokens from one server never show up for another.
     */
    fun storageKey(base: String): String =
        base.lowercase()
            .map { if (it.isLetterOrDigit() && it.code < 128) it else '_' }
            .joinToString("")
            .replace(Regex("__+"), "_")
}
