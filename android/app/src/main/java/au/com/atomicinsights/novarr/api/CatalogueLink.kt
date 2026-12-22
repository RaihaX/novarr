package au.com.atomicinsights.novarr.api

import kotlinx.serialization.KSerializer
import kotlinx.serialization.Serializable
import kotlinx.serialization.descriptors.PrimitiveKind
import kotlinx.serialization.descriptors.PrimitiveSerialDescriptor
import kotlinx.serialization.descriptors.SerialDescriptor
import kotlinx.serialization.encoding.Decoder
import kotlinx.serialization.encoding.Encoder
import kotlinx.serialization.json.JsonDecoder
import kotlinx.serialization.json.JsonPrimitive

/**
 * One entry of `catalogue_links` (requests, novel and audiobook details, book
 * series): the title's page on a catalogue. The server decides who sees which
 * link and in what order; [au.com.atomicinsights.novarr.domain.CatalogueLinks]
 * picks the ones that can be shown. An entry without a label or url is dropped
 * by [CatalogueLinkList]; an older server sends no list at all.
 */
@Serializable
data class CatalogueLink(
    val label: String,
    val url: String,
    /** The record itself; false is a search on the catalogue (its label says "Search …"). */
    @Serializable(with = StrictFlag::class) val exact: Boolean = false,
)

object CatalogueLinkList : LossyListSerializer<CatalogueLink>(CatalogueLink.serializer())

/** Only a JSON `true` is true; anything else (null, "true", 1, objects) is false. */
object StrictFlag : KSerializer<Boolean> {
    override val descriptor: SerialDescriptor = PrimitiveSerialDescriptor("StrictFlag", PrimitiveKind.BOOLEAN)

    override fun deserialize(decoder: Decoder): Boolean {
        val json = decoder as? JsonDecoder ?: return decoder.decodeBoolean()
        val element = json.decodeJsonElement() as? JsonPrimitive ?: return false
        return !element.isString && element.content == "true"
    }

    override fun serialize(encoder: Encoder, value: Boolean) = encoder.encodeBoolean(value)
}
