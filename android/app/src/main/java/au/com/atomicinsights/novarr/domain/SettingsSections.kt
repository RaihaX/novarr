package au.com.atomicinsights.novarr.domain

/**
 * Settings opens on a short list of its sections, each with a line saying
 * what is inside, and each opening a screen of its own (the controls are
 * the ones the single long page had, in the same order).
 */
object SettingsSections {
    enum class Section(val title: String) {
        SERVER("Server"),
        HOME("Home"),
        READING("Reading"),
        DISPLAY("Display"),
        NOTIFICATIONS("Notifications"),
        LISTENING("Listening"),
        OFFLINE("Offline"),
        ABOUT("About");

        companion object {
            /** A route's [name]; an unknown one (an older or mistyped route) is null. */
            fun from(name: String?): Section? = entries.firstOrNull { it.name == name }
        }
    }

    /**
     * The sections shown: Listening only on servers with audiobooks;
     * Notifications only when it has a switch in it ([notifications]: always
     * in the self-updating build, which has the app-update switch; in the
     * Google Play build only when the server offers requests or new chapters).
     */
    fun visible(audiobooks: Boolean, notifications: Boolean = true): List<Section> =
        Section.entries.filter { (it != Section.LISTENING || audiobooks) && (it != Section.NOTIFICATIONS || notifications) }

    /** A section's title: Server is "Server & account" when signed in (with sign-in off there is no account). */
    fun title(section: Section, signedIn: Boolean): String =
        if (section == Section.SERVER && signedIn) "Server & account" else section.title

    /** Server: "10.0.2.2:8150 · Connected", or "Not set · Unreachable" (the scheme left off: it fits one line). */
    fun serverSummary(address: String?, reachable: Boolean): String {
        val shown = address?.trim()?.removePrefix("https://")?.removePrefix("http://")?.trimEnd('/')?.takeIf { it.isNotEmpty() } ?: "Not set"
        return "$shown · ${if (reachable) "Connected" else "Unreachable"}"
    }

    /** Home: "Start on Library · Continue on" (Continue being the 1.16 shelf brought back from here). */
    fun homeSummary(startOn: String, showContinue: Boolean): String =
        "Start on $startOn · Continue ${if (showContinue) "on" else "off"}"

    /** Reading: what is inside, the volume keys' state ("on" when untouched, as the switch shows). */
    fun readingSummary(volumeKeys: Boolean?): String =
        "Reader defaults · Volume keys turn pages ${if (volumeKeys != false) "on" else "off"}"

    /** Display: "Appearance System · E-ink mode Auto". */
    fun displaySummary(appearance: String, einkMode: String): String = "Appearance $appearance · E-ink mode $einkMode"

    /**
     * Notifications: the kinds this server offers, each on or off
     * ([on] already false while Android blocks it, as its switch shows):
     * "App updates on · Requests off · New chapters on". [updates] is null
     * in the Google Play build (no app-update switch there).
     */
    fun notificationsSummary(updates: Boolean?, requests: Boolean?, newChapters: Boolean?): String = listOfNotNull(
        updates?.let { "App updates ${onOff(it)}" },
        requests?.let { "Requests ${onOff(it)}" },
        newChapters?.let { "New chapters ${onOff(it)}" },
    ).joinToString(" · ")

    /** Listening: "Skip back 15 s, forward 30 s · Wi-Fi only downloads". */
    fun listeningSummary(back: Int, forward: Int, wifiOnlyDownloads: Boolean): String =
        "Skip back $back s, forward $forward s" + if (wifiOnlyDownloads) " · Wi-Fi only downloads" else ""

    /**
     * Offline: "Downloaded 120 MB · All saved data 180 MB" ([downloaded] and
     * [total] null while measuring: "…"), or the updates waiting to
     * sync first when there are any: they matter more than sizes.
     */
    fun offlineSummary(downloaded: String?, total: String?, pending: Int): String {
        val sizes = "Downloaded ${downloaded ?: "…"} · All saved data ${total ?: "…"}"
        return if (pending > 0) "${waitingToSync(pending)} · $sizes" else sizes
    }

    /** "3 updates waiting to sync": reading and listening progress not sent yet. */
    fun waitingToSync(pending: Int): String = if (pending == 1) "1 update waiting to sync" else "$pending updates waiting to sync"

    /** About: "Version 2.4.0" or "Version 2.4.0 · Update available". */
    fun aboutSummary(version: String, updateAvailable: Boolean): String =
        "Version $version" + if (updateAvailable) " · Update available" else ""

    /** The privacy page the connected server serves (public, no sign-in); null without a server. */
    fun privacyUrl(server: String?): String? = server?.trim()?.trimEnd('/')?.takeIf { it.isNotEmpty() }?.let { "$it/privacy" }

    private fun onOff(on: Boolean) = if (on) "on" else "off"
}
