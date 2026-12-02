package studio.visns.novarr.domain

/** Settings' "E-ink mode": Auto (on for Onyx Boox devices), On or Off. */
enum class EinkMode(val title: String) {
    AUTO("Auto"), ON("On"), OFF("Off");

    companion object {
        fun from(raw: String?): EinkMode = entries.firstOrNull { it.name == raw } ?: AUTO
    }
}

/** E-ink mode: whether it is on, and the reader defaults that follow it. Pure, for tests. */
object Eink {
    /** An Onyx Boox (Build.MANUFACTURER or Build.BRAND is "ONYX"). */
    fun isOnyx(manufacturer: String?, brand: String?): Boolean =
        manufacturer.equals("ONYX", ignoreCase = true) || brand.equals("ONYX", ignoreCase = true)

    fun resolve(mode: EinkMode, manufacturer: String?, brand: String?): Boolean = when (mode) {
        EinkMode.ON -> true
        EinkMode.OFF -> false
        EinkMode.AUTO -> isOnyx(manufacturer, brand)
    }

    /** Reader's "Bolder text": the reader's choice, else on in e-ink mode only. */
    fun bolderText(stored: Boolean?, eink: Boolean): Boolean = stored ?: eink

    /** Reader's "Clock and progress" line: the reader's choice, else on in e-ink mode only. */
    fun statusLine(stored: Boolean?, eink: Boolean): Boolean = stored ?: eink

    /** Reader's "Sharper text": the reader's choice, else on in e-ink mode only. */
    fun sharperText(stored: Boolean?, eink: Boolean): Boolean = stored ?: eink

    /** Settings' "Light app icon": the owner's choice, else the light icon on an Onyx Boox and the standard one elsewhere. */
    fun lightIcon(stored: Boolean?, onyx: Boolean): Boolean = stored ?: onyx
}

/**
 * The launcher entries: two activity-aliases of RootActivity, one enabled at a
 * time. [STANDARD] (".MainActivity", the dark icon, enabled in the manifest) and
 * [LIGHT] (".MainActivityLight", the Boox-style white icon, disabled in the manifest).
 */
object LauncherIcon {
    const val STANDARD = ".MainActivity"
    const val LIGHT = ".MainActivityLight"

    /** What to do to the package manager: enable [enable] first, then disable [disable]. */
    data class Switch(val enable: String, val disable: String)

    /**
     * The switch that gives the [light] icon (or the standard one), given whether
     * each alias is enabled now; null when it already matches (nothing to call).
     * Both enabled or both disabled count as not matching, so it is repaired.
     */
    fun plan(light: Boolean, standardEnabled: Boolean, lightEnabled: Boolean): Switch? {
        val wanted = if (light) LIGHT else STANDARD
        val other = if (light) STANDARD else LIGHT
        val wantedOn = if (light) lightEnabled else standardEnabled
        val otherOn = if (light) standardEnabled else lightEnabled
        return if (wantedOn && !otherOn) null else Switch(enable = wanted, disable = other)
    }
}

/**
 * "Sharper text": the chapter's text is drawn into its own layer, and the
 * layer's alpha is steepened as it is composited, so the soft grey edges of
 * anti-aliased letters go to solid or to nothing (they dither into a blur on
 * a colour e-ink panel). Colour is untouched: the layer holds only text, so
 * its alpha is the letters' coverage.
 */
object SharpText {
    /** How much steeper the edges get (1 = unchanged). */
    const val GAIN = 3.0f

    /** The coverage (0..1) that stays as it is: darker edges go solid, lighter ones fade out. */
    const val PIVOT = 0.4f

    /**
     * The 4x5 colour matrix (row-major, values 0..255 as Android's ColorMatrix)
     * for `a' = gain * (a - pivot) + pivot`, red, green and blue untouched.
     */
    fun matrix(gain: Float = GAIN, pivot: Float = PIVOT): FloatArray = floatArrayOf(
        1f, 0f, 0f, 0f, 0f,
        0f, 1f, 0f, 0f, 0f,
        0f, 0f, 1f, 0f, 0f,
        0f, 0f, 0f, gain, 255f * pivot * (1f - gain),
    )
}

/**
 * "Full refresh" on an Onyx Boox: every N page turns the text reader asks the
 * screen for a full refresh, which clears the ghosts of earlier pages.
 */
object FullRefresh {
    /** The choices offered: 0 is never. */
    val CHOICES = listOf(0, 5, 10, 20)

    /** After a turn: the turns counted since the last refresh, and whether to refresh now. */
    data class Turn(val count: Int, val refresh: Boolean)

    /**
     * One more page turn after [count] turns, refreshing every [every] turns
     * (0 or less: never, and nothing is counted). A count already at or past
     * a lowered [every] refreshes on the next turn. After a refresh it starts again from zero.
     */
    fun turn(count: Int, every: Int): Turn {
        if (every <= 0) return Turn(0, false)
        val next = count.coerceAtLeast(0) + 1
        return if (next >= every) Turn(0, true) else Turn(next, false)
    }
}

/**
 * Hardware keys that turn pages in the readers: page up/down, the arrow keys,
 * space (shift+space goes back) and, when allowed, the volume keys (down = next).
 * Key codes are android.view.KeyEvent's.
 */
object PageKeyMap {
    const val DPAD_UP = 19
    const val DPAD_DOWN = 20
    const val DPAD_LEFT = 21
    const val DPAD_RIGHT = 22
    const val VOLUME_UP = 24
    const val VOLUME_DOWN = 25
    const val SPACE = 62
    const val PAGE_UP = 92
    const val PAGE_DOWN = 93

    /** True: forward (next page), false: back, null: not a page key here. Reading direction never changes it. */
    fun direction(keyCode: Int, shift: Boolean, volumeKeys: Boolean): Boolean? = when (keyCode) {
        PAGE_DOWN, DPAD_RIGHT, DPAD_DOWN -> true
        PAGE_UP, DPAD_LEFT, DPAD_UP -> false
        SPACE -> !shift
        VOLUME_DOWN -> if (volumeKeys) true else null
        VOLUME_UP -> if (volumeKeys) false else null
        else -> null
    }

    /**
     * Whether the volume keys turn pages in a reader. Settings' switch wins once
     * touched; untouched, they do in every mode in e-ink mode, and otherwise only
     * in the novel Pages mode (as before 1.8).
     */
    fun volumeKeys(stored: Boolean?, eink: Boolean, novelPaged: Boolean): Boolean = stored ?: (eink || novelPaged)

    /** How far one key press scrolls a continuous reader: a screen, less [overlap] so the last lines stay in view. */
    fun scrollStep(viewport: Int, overlap: Int): Int =
        (viewport - overlap.coerceAtLeast(0)).coerceAtLeast(viewport / 2).coerceAtLeast(1)
}
