package au.com.atomicinsights.novarr.domain

/**
 * The language badge on an audiobook that isn't in the library's language
 * ("German" beside English ones). The server decides which audiobooks are
 * foreign and names the language (`foreign_language`); the app only shows it.
 */
object AudiobookLanguage {
    /** The badge's text: the server's language name, trimmed; null (no badge) when it sends none or a blank one. */
    fun badge(foreignLanguage: String?): String? = foreignLanguage?.trim()?.takeIf { it.isNotEmpty() }

    /** What a screen reader says for the badge: "In German". */
    fun description(language: String): String = "In $language"
}
