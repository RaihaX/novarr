package au.com.atomicinsights.novarr.api

import kotlinx.serialization.KSerializer
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.builtins.serializer
import kotlinx.serialization.descriptors.SerialDescriptor
import kotlinx.serialization.descriptors.buildClassSerialDescriptor
import kotlinx.serialization.descriptors.nullable
import kotlinx.serialization.encoding.Decoder
import kotlinx.serialization.encoding.Encoder
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonDecoder
import kotlinx.serialization.json.JsonEncoder
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject

// Audiobooks (API v1, meta `audiobooks: true`). Like the rest of the models,
// only ids are required so an older or newer server never breaks decoding.

/**
 * One audiobook of a book on a novel payload: `audiobook` (the first, null
 * without one or from an older server) and each entry of `audiobooks`.
 * [title] and [seriesIndex] come only in `audiobooks`: the audiobook's own
 * title ("Sunreach" of "Skyward Flight: the Collection") and its number in
 * its series; both may be null.
 */
@Serializable
data class AudiobookRef(
    val id: Int,
    @SerialName("duration_ms") val durationMs: Long = 0,
    @Serializable(with = StringOrNull::class) val title: String? = null,
    @SerialName("series_index") @Serializable(with = DoubleOrNull::class) val seriesIndex: Double? = null,
    /** As on [AudiobookSummary.foreignLanguage], when the server sends it here too. */
    @SerialName("foreign_language") @Serializable(with = LooseString::class) val foreignLanguage: String? = null,
)

/** Where the reader is in an audiobook (whole-book position). */
@Serializable
data class AudiobookProgress(
    @SerialName("position_ms") val positionMs: Long = 0,
    val finished: Boolean = false,
    /** ISO 8601; when the server recorded it (last write wins by the client's recorded_at). */
    @SerialName("updated_at") val updatedAt: String? = null,
    /** Not in the summary's contract, but the PUT answer may carry it. */
    val speed: Double? = null,
)

/** One audiobook in a list (`GET /audiobooks`, `/audiobooks/continue`). */
@Serializable
data class AudiobookSummary(
    val id: Int,
    @SerialName("novel_id") val novelId: Int? = null,
    val title: String = "Untitled",
    val author: String? = null,
    val narrator: String? = null,
    @SerialName("cover_url") val coverUrl: String? = null,
    @SerialName("duration_ms") val durationMs: Long = 0,
    @Serializable(with = AudiobookProgressOrNull::class) val progress: AudiobookProgress? = null,
    // The detail's Audible fields (AudiobookPresenter::detail); a list item has none today.
    @Serializable(with = LooseString::class) val series: String? = null,
    @SerialName("series_index") @Serializable(with = LooseString::class) val seriesIndex: String? = null,
    @Serializable(with = LooseString::class) val asin: String? = null,
    /**
     * The audiobook's language by name ("German") when it isn't the
     * library's language; null when it is, or from a server that doesn't say
     * (only this decides the language badge, never the ISO `language` code).
     */
    @SerialName("foreign_language") @Serializable(with = LooseString::class) val foreignLanguage: String? = null,
    /** "ready", "unmatched", … (any new one is kept as text); null from a server that predates it. */
    @Serializable(with = LooseString::class) val status: String? = null,
    /** Owner: its ebook has been asked for and has not arrived; false from a server that predates it. */
    @SerialName("ebook_asked") @Serializable(with = LooseFlag::class) val ebookAsked: Boolean = false,
    /** Its book's genres, as on [NovelSummary.genres]; empty without a book, or from an older server. */
    @Serializable(with = StringList::class) val genres: List<String> = emptyList(),
    /** Its book's [NovelSummary.fiction]; null when unknown, without a book, or from an older server. */
    @Serializable(with = BooleanOrNull::class) val fiction: Boolean? = null,
) {
    val authorOrNull: String? get() = author?.takeIf { it.isNotBlank() }

    /** "Series #N" (or just the series); null without one. */
    val seriesLabel: String? get() = au.com.atomicinsights.novarr.domain.Requests.seriesLabel(series, seriesIndex)

    /** [seriesIndex] as a number (it travels as text); null when missing or not a number. */
    val seriesNumber: Double? get() = seriesIndex?.trim()?.toDoubleOrNull()?.takeIf { it.isFinite() }
    val narratorOrNull: String? get() = narrator?.takeIf { it.isNotBlank() }

    /** 0..1 through the book; finished counts as all of it. */
    val fraction: Float
        get() = when {
            progress == null -> 0f
            progress.finished -> 1f
            durationMs <= 0 -> 0f
            else -> (progress.positionMs.toFloat() / durationMs).coerceIn(0f, 1f)
        }

    val started: Boolean get() = progress != null && (progress.positionMs > 0 || progress.finished)
}

/** A file of the audiobook. [url] is pre-signed (valid 24 h): it plays without headers. */
@Serializable
data class AudiobookPart(
    val index: Int,
    val url: String = "",
    val mime: String? = null,
    @SerialName("duration_ms") val durationMs: Long = 0,
    @SerialName("start_ms") val startMs: Long = 0,
    @SerialName("size_bytes") val sizeBytes: Long = 0,
)

/** A chapter: positions in the WHOLE book, across parts. */
@Serializable
data class AudiobookChapter(
    val index: Int,
    val title: String = "",
    @SerialName("start_ms") val startMs: Long = 0,
    @SerialName("end_ms") val endMs: Long = 0,
) {
    val label: String get() = title.ifBlank { "Chapter ${index + 1}" }
}

@Serializable
data class AudiobookBookmark(
    val id: Int,
    @SerialName("position_ms") val positionMs: Long = 0,
    val note: String? = null,
    @SerialName("created_at") val createdAt: String? = null,
) {
    val noteOrNull: String? get() = note?.takeIf { it.isNotBlank() }
}

/** The detail-only fields of `GET /audiobooks/{id}`, beside the summary's. */
@Serializable
data class AudiobookExtras(
    val description: String? = null,
    val year: String? = null,
    @SerialName("size_bytes") val sizeBytes: Long = 0,
    @Serializable(with = AudiobookPartList::class) val parts: List<AudiobookPart> = emptyList(),
    @Serializable(with = AudiobookChapterList::class) val chapters: List<AudiobookChapter> = emptyList(),
    @Serializable(with = AudiobookBookmarkList::class) val bookmarks: List<AudiobookBookmark> = emptyList(),
    /** The audiobook's pages on its catalogues ("Details"); empty when there are none or on an older server. */
    @SerialName("catalogue_links") @Serializable(with = CatalogueLinkList::class) val catalogueLinks: List<CatalogueLink> = emptyList(),
)

/** `GET /audiobooks/{id}`: Summary + extras, flattened in one JSON object. */
@Serializable(with = AudiobookDetailSerializer::class)
data class AudiobookDetail(val summary: AudiobookSummary, val extras: AudiobookExtras = AudiobookExtras()) {
    val id: Int get() = summary.id
    val parts: List<AudiobookPart> get() = extras.parts.sortedBy { it.index }
    val chapters: List<AudiobookChapter> get() = extras.chapters.sortedBy { it.startMs }
    val bookmarks: List<AudiobookBookmark> get() = extras.bookmarks
    val description: String? get() = extras.description?.takeIf { it.isNotBlank() }
}

@Serializable
data class AudiobooksPage(
    @Serializable(with = AudiobookSummaryList::class) val audiobooks: List<AudiobookSummary>,
    val page: Int = 1,
    @SerialName("has_more") val hasMore: Boolean = false,
)

@Serializable
data class AudiobooksEnvelope(@Serializable(with = AudiobookSummaryList::class) val audiobooks: List<AudiobookSummary>)

@Serializable
data class AudiobookEnvelope(val audiobook: AudiobookDetail)

/** `PUT /audiobooks/{id}/progress`: what the server now has; [stale] when ours was older and ignored. */
@Serializable
data class AudiobookProgressResult(
    @Serializable(with = AudiobookProgressOrNull::class) val progress: AudiobookProgress? = null,
    val stale: Boolean = false,
)

@Serializable
data class AudiobookBookmarkEnvelope(val bookmark: AudiobookBookmark)

/**
 * Admin: `GET /audiobooks/inbox`. The contract only says "pending entries +
 * failed with reasons", so every field is optional and both lists are lossy.
 */
@Serializable
data class AudiobookInbox(
    @Serializable(with = InboxEntryList::class) val pending: List<AudiobookInboxEntry> = emptyList(),
    @Serializable(with = InboxEntryList::class) val failed: List<AudiobookInboxEntry> = emptyList(),
)

@Serializable
data class AudiobookInboxEntry(
    @Serializable(with = LooseString::class) val name: String? = null,
    @SerialName("size_bytes") @Serializable(with = LooseString::class) val sizeBytesRaw: String? = null,
    @Serializable(with = LooseString::class) val status: String? = null,
    /** A pending entry's state: settling | copying | downloading | seeding | … (any new one is kept as text). */
    @Serializable(with = LooseString::class) val state: String? = null,
    @Serializable(with = LooseString::class) val kind: String? = null,
    @Serializable(with = LooseString::class) val note: String? = null,
    @Serializable(with = LooseString::class) val reason: String? = null,
    @SerialName("modified_at") @Serializable(with = LooseString::class) val modifiedAt: String? = null,
    @SerialName("failed_at") @Serializable(with = LooseString::class) val failedAt: String? = null,
) {
    val sizeBytes: Long? get() = sizeBytesRaw?.trim()?.toDoubleOrNull()?.toLong()
}

object AudiobookSummaryList : LossyListSerializer<AudiobookSummary>(AudiobookSummary.serializer())
object AudiobookPartList : LossyListSerializer<AudiobookPart>(AudiobookPart.serializer())
object AudiobookChapterList : LossyListSerializer<AudiobookChapter>(AudiobookChapter.serializer())
object AudiobookBookmarkList : LossyListSerializer<AudiobookBookmark>(AudiobookBookmark.serializer())
object InboxEntryList : LossyListSerializer<AudiobookInboxEntry>(AudiobookInboxEntry.serializer())
object AudiobookProgressOrNull : OrNullSerializer<AudiobookProgress>(AudiobookProgress.serializer())
object AudiobookRefOrNull : OrNullSerializer<AudiobookRef>(AudiobookRef.serializer())
object AudiobookRefList : LossyListSerializer<AudiobookRef>(AudiobookRef.serializer())

/**
 * `audiobooks` on a novel payload: null when it is not a list (null, or
 * anything else), so the older server's fallback applies; a list keeps its
 * well-formed entries.
 */
@OptIn(kotlinx.serialization.ExperimentalSerializationApi::class)
object AudiobookRefListOrNull : KSerializer<List<AudiobookRef>?> {
    override val descriptor: SerialDescriptor = AudiobookRefList.descriptor.nullable

    override fun deserialize(decoder: Decoder): List<AudiobookRef>? {
        val json = decoder as? JsonDecoder ?: return AudiobookRefList.deserialize(decoder)
        val element = json.decodeJsonElement() as? JsonArray ?: return null
        return json.json.decodeFromJsonElement(AudiobookRefList, element)
    }

    override fun serialize(encoder: Encoder, value: List<AudiobookRef>?) {
        if (value == null) encoder.encodeNull() else AudiobookRefList.serialize(encoder, value)
    }
}
object DoubleOrNull : OrNullSerializer<Double>(Double.serializer())

/** Reads and writes AudiobookDetail as one flat object, exactly as the server sends it. */
object AudiobookDetailSerializer : KSerializer<AudiobookDetail> {
    override val descriptor: SerialDescriptor = buildClassSerialDescriptor("AudiobookDetail")

    override fun deserialize(decoder: Decoder): AudiobookDetail {
        val json = decoder as JsonDecoder
        val element = json.decodeJsonElement()
        return AudiobookDetail(
            summary = json.json.decodeFromJsonElement(AudiobookSummary.serializer(), element),
            extras = runCatching { json.json.decodeFromJsonElement(AudiobookExtras.serializer(), element) }
                .getOrDefault(AudiobookExtras()),
        )
    }

    override fun serialize(encoder: Encoder, value: AudiobookDetail) {
        val json = encoder as JsonEncoder
        val summary = json.json.encodeToJsonElement(AudiobookSummary.serializer(), value.summary).jsonObject
        val extras = json.json.encodeToJsonElement(AudiobookExtras.serializer(), value.extras).jsonObject
        json.encodeJsonElement(JsonObject(summary + extras))
    }
}

/** POST /novels/{id}/audiobook/ask: {asked, message}. */
@kotlinx.serialization.Serializable
data class AudiobookAskAnswer(val asked: Boolean = false, val message: String? = null)

// Owner: matching an audiobook to a book (`GET audiobooks/{id}/book-matches`, `POST audiobooks/{id}/ask-ebook`).

/** One book of the library offered as the audiobook's match. */
@Serializable
data class BookMatch(
    val id: Int,
    @Serializable(with = LooseString::class) val title: String? = null,
    @Serializable(with = LooseString::class) val author: String? = null,
    @Serializable(with = LooseString::class) val series: String? = null,
    /** A whole number or a decimal ("1", 1, 1.5), kept as text like [AudiobookSummary.seriesIndex]. */
    @SerialName("series_index") @Serializable(with = LooseString::class) val seriesIndex: String? = null,
    @SerialName("cover_url") @Serializable(with = LooseString::class) val coverUrl: String? = null,
    @SerialName("has_audiobook") @Serializable(with = LooseFlag::class) val hasAudiobook: Boolean = false,
) {
    val titleOrUntitled: String get() = title?.takeIf { it.isNotBlank() } ?: "Untitled"
    val authorOrNull: String? get() = author?.takeIf { it.isNotBlank() }

    /** "Night Angel #1", "Scion #1.5", or just the series; null without one. */
    val seriesLabel: String? get() = au.com.atomicinsights.novarr.domain.Requests.seriesLabel(series, seriesIndex)
}

/** The ebook asked for and not yet arrived: the audiobook is matched to it when it does. */
@Serializable
data class AskedEbook(
    @SerialName("request_id") @Serializable(with = IntOrNull::class) val requestId: Int? = null,
    @Serializable(with = LooseString::class) val title: String? = null,
    @Serializable(with = LooseString::class) val author: String? = null,
)
object AskedEbookOrNull : OrNullSerializer<AskedEbook>(AskedEbook.serializer())
object BookMatchList : LossyListSerializer<BookMatch>(BookMatch.serializer())

/**
 * `GET audiobooks/{id}/book-matches`: what was searched ([q], [author]: filled
 * in from the audiobook on the first call), the books, whether they match
 * every word ([exact]; false: only the closest), and the ebook asked for.
 */
@Serializable
data class BookMatches(
    @Serializable(with = LooseString::class) val q: String? = null,
    @Serializable(with = LooseString::class) val author: String? = null,
    @Serializable(with = LooseFlag::class) val exact: Boolean = true,
    @Serializable(with = BookMatchList::class) val books: List<BookMatch> = emptyList(),
    @SerialName("asked_ebook") @Serializable(with = AskedEbookOrNull::class) val askedEbook: AskedEbook? = null,
)

/** The request `ask-ebook` made or joined. */
@Serializable
data class AskedEbookRequest(
    val id: Int,
    @Serializable(with = LooseString::class) val title: String? = null,
    @Serializable(with = LooseString::class) val author: String? = null,
    @Serializable(with = LooseString::class) val status: String? = null,
)
object AskedEbookRequestOrNull : OrNullSerializer<AskedEbookRequest>(AskedEbookRequest.serializer())

/** `POST audiobooks/{id}/ask-ebook` 201: {request, joined, message}. */
@Serializable
data class AskEbookAnswer(
    @Serializable(with = AskedEbookRequestOrNull::class) val request: AskedEbookRequest? = null,
    @Serializable(with = LooseFlag::class) val joined: Boolean = false,
    @Serializable(with = LooseString::class) val message: String? = null,
)
