package au.com.atomicinsights.novarr.domain

/**
 * The rules, pure, for how far the player's items can be trusted. The
 * listening model puts a book's parts on the player ("prepares" it) and
 * notes which book that was; a download that finishes or is removed clears
 * the note while the old items stay on the player, so that the next play
 * prepares again with the right files.
 *
 * While the note is cleared the model does not read the player's position,
 * so nothing may play around the model then: it would later save the place
 * it knew before, dated now, and that stale place would win everywhere.
 */
object PreparedItems {
    /** A part's media id, by which [bookOf] knows whose items are on the player. */
    fun mediaId(audiobookId: Int, partIndex: Int): String = "$PREFIX$audiobookId:$partIndex"

    /** The audiobook a media id made by [mediaId] belongs to; null for anything else. */
    fun bookOf(mediaId: String?): Int? =
        mediaId?.takeIf { it.startsWith(PREFIX) }?.removePrefix(PREFIX)?.substringBefore(':')?.toIntOrNull()

    /** Whether playing [current] starts with preparing the player ([itemCount]: what is on it now). */
    fun needsPrepare(current: Int?, preparedFor: Int?, itemCount: Int): Boolean =
        current != null && (preparedFor != current || itemCount == 0)

    /**
     * Whether a finished or removed download of [changed] (null: all of them)
     * makes the loaded book [current] prepare again. Another book's download
     * says nothing about this one's files, and playback is never interrupted.
     */
    fun invalidatedBy(changed: Int?, current: Int, playing: Boolean): Boolean =
        !playing && (changed == null || changed == current)

    /**
     * Which book the player counts as prepared for, after a look at it. Items
     * of the [current] book that are already playing although the model did
     * not prepare them (the audio focus came back by itself, say) are taken
     * as they are, so that the player's real position is followed and saved.
     */
    fun adopt(current: Int, preparedFor: Int?, playerBook: Int?, playing: Boolean): Int? =
        if (playing && playerBook == current) current else preparedFor

    /**
     * Whether a stop of the player may be recorded as [current]'s position:
     * only when the player was playing it. Otherwise the position the model
     * holds is an old one, and recording it would date it now.
     */
    fun mayRecordStop(current: Int?, preparedFor: Int?): Boolean = current != null && preparedFor == current

    private const val PREFIX = "audiobook:"
}
