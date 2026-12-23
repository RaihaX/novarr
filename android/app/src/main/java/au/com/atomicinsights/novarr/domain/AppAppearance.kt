package au.com.atomicinsights.novarr.domain

/** Settings' "Appearance": the app's light or dark theme (the reader keeps its own). E-ink mode wins over it. */
enum class AppAppearance(val title: String) {
    SYSTEM("System"), LIGHT("Light"), DARK("Dark");

    /** Whether the app is dark, given Android's own setting. */
    fun isDark(systemDark: Boolean): Boolean = when (this) {
        SYSTEM -> systemDark
        LIGHT -> false
        DARK -> true
    }

    companion object {
        fun from(raw: String?): AppAppearance = entries.firstOrNull { it.name == raw } ?: SYSTEM
    }
}
