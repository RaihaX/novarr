package au.com.atomicinsights.novarr.store

import java.io.File
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.KSerializer
import kotlinx.serialization.builtins.ListSerializer
import au.com.atomicinsights.novarr.api.AudiobookDetail
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.AudiobooksPage
import au.com.atomicinsights.novarr.api.AuthUser
import au.com.atomicinsights.novarr.api.AuthorCatalogueAnswer
import au.com.atomicinsights.novarr.api.BookSeriesDetail
import au.com.atomicinsights.novarr.api.BrowsePage
import au.com.atomicinsights.novarr.api.ChapterContent
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.Highlight
import au.com.atomicinsights.novarr.api.HomeFeed
import au.com.atomicinsights.novarr.api.MangaPages
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelDetail
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.api.ReadingList
import au.com.atomicinsights.novarr.api.ReadingStats
import au.com.atomicinsights.novarr.api.SeriesByAuthorAnswer
import au.com.atomicinsights.novarr.api.ServerUrl
import au.com.atomicinsights.novarr.api.WantToReadEnvelope
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.localWrite

/**
 * On-disk cache for one (server, user): list responses as JSON plus chapter
 * content for offline reading. Lives in the app's files dir (not the cache
 * dir) so the system never purges chapters the user downloaded on purpose.
 *
 * Layout under [root]:
 *   novels.json, home.json, lists.json, want-to-read.json, pending-writes.json
 *   novels/<id>/detail.json, novels/<id>/chapters.json, novels/<id>/highlights.json
 *   novels/<id>/content/<chapterId>.json          a text chapter
 *   novels/<id>/content/<chapterId>.manga/        a manga chapter: page images,
 *                                                 then pages.json written last
 *   wanted-chapters.json                          chapter downloads not finished yet
 */
class OfflineStore(val root: File) {
    /** A series' chapters the reader asked to download and that are not all here yet (app.DownloadManager). */
    @kotlinx.serialization.Serializable
    data class WantedChapters(val novelId: Int, val chapterIds: List<Int>, val manga: Boolean)

    /** Held while manga chapters are deleted or marked complete, so an index never outlives its pages. */
    private val chapterFiles = Any()

    /** Held for a change to [Key.wantedChapters]: several series can finish at once. */
    private val wantedFile = Any()

    /** A cached response, by where it lives under the root. */
    class Key<T> private constructor(val path: String, val serializer: KSerializer<T>) {
        companion object {
            val novels = Key("novels.json", ListSerializer(NovelSummary.serializer()))
            val home = Key("home.json", HomeFeed.serializer())

            /** Chapter downloads under way or cut short, continued when the app is next opened. */
            val wantedChapters = Key("wanted-chapters.json", ListSerializer(WantedChapters.serializer()))

            /** What was read here since [home] was saved, sent or not (app.ContinueSurfaces). */
            val recentReading = Key("recent-reading.json", ListSerializer(PendingWrite.serializer()))

            /** The reader's lists, saved with each library refresh so they show offline (read-only). */
            val lists = Key("lists.json", ListSerializer(ReadingList.serializer()))

            /** The whole "Want to read" (its screen), so it shows offline too. */
            val wantToRead = Key("want-to-read.json", WantToReadEnvelope.serializer())
            fun novel(id: Int) = Key("novels/$id/detail.json", NovelDetail.serializer())
            fun chapters(id: Int) = Key("novels/$id/chapters.json", ListSerializer(ChapterListItem.serializer()))

            /** A series' highlights as the reader last saw them, so they are drawn offline too. */
            fun highlights(id: Int) = Key("novels/$id/highlights.json", ListSerializer(Highlight.serializer()))

            /** The Audiobooks screen's first page and Home's "Continue listening", so they show offline. */
            val audiobooks = Key("audiobooks.json", AudiobooksPage.serializer())
            val continueListening = Key("continue-listening.json", ListSerializer(AudiobookSummary.serializer()))

            /**
             * The first page of a Requests Discover list per medium ([list] FIRST_LIST: the medium's first list), so the shelf shows offline.
             * A Books [genre] page lives in its own folder, so a genre's page never shows as all books or the reverse.
             */
            fun requestBrowse(medium: String, list: String?, genre: String? = null) =
                Key("requests/browse/${safe(medium)}/${genreFolder(genre)}${safe(list ?: FIRST_LIST)}.json", BrowsePage.serializer())

            /** `genre-fiction_fantasy/` for `fiction:fantasy`; empty for no genre (all books keeps its old path). */
            private fun genreFolder(genre: String?): String =
                genre?.takeIf { it.isNotBlank() }?.let { "genre-${safe(it.replace(':', '_'))}/" }.orEmpty()

            const val FIRST_LIST = "_first"
            private fun safe(part: String) = part.filter { it.isLetterOrDigit() || it == '_' || it == '-' }.ifEmpty { "_" }

            /** The last Stats answer per range (30, 90, 365), so the screen and Home's card show offline. */
            fun stats(range: Int) = Key("stats/$range.json", ReadingStats.serializer())

            /**
             * A book series' page as last fetched, by its name compared as the
             * grouping compares it (case and spacing ignored), so it shows offline.
             */
            fun bookSeries(name: String) = Key(
                "book-series/${Integer.toHexString(BookSeries.key(name).orEmpty().hashCode())}.json",
                BookSeriesDetail.serializer(),
            )

            /** "Series by author" as last fetched. */
            val seriesByAuthor = Key("series-by-author/_all.json", SeriesByAuthorAnswer.serializer())

            /** An author's page as last fetched, by the author asked for (compared as series names are). */
            fun authorCatalogue(author: String) = Key(
                "author-catalogue/${Integer.toHexString(BookSeries.key(author).orEmpty().hashCode())}.json",
                AuthorCatalogueAnswer.serializer(),
            )

            /** An audiobook as last fetched (its part URLs may have expired: local files or a fresh fetch play). */
            fun audiobook(id: Int) = Key("audiobooks/$id/detail.json", AudiobookDetail.serializer())
        }
    }

    /** A downloaded audiobook: every part is in [audiobookFilesDir], then the marker is written last. */
    @kotlinx.serialization.Serializable
    data class AudiobookDownload(
        val audiobookId: Int,
        val title: String,
        /** Part index → file name in [audiobookFilesDir]. */
        val files: Map<Int, String>,
        val bytes: Long = 0,
    )

    fun audiobookDir(id: Int) = File(root, "audiobooks/$id")
    fun audiobookFilesDir(id: Int) = File(audiobookDir(id), "files")
    private fun audiobookMarker(id: Int) = File(audiobookDir(id), "download.json")

    val listeningFile: File get() = File(root, ListeningStore.FILE)

    /** The complete download of an audiobook, or null (none, or still downloading). */
    suspend fun audiobookDownload(id: Int): AudiobookDownload? = io {
        read(audiobookMarker(id), AudiobookDownload.serializer())?.takeIf { download ->
            download.files.values.all { File(audiobookFilesDir(id), it).isFile }
        }
    }

    /** Local files for each part of a complete download (empty when there is none). */
    suspend fun audiobookFiles(id: Int): Map<Int, File> =
        audiobookDownload(id)?.files?.mapValues { File(audiobookFilesDir(id), it.value) }.orEmpty()

    /** Throws a LocalWriteException when it can't be written: the audiobook then doesn't count as downloaded. */
    suspend fun saveAudiobookDownload(download: AudiobookDownload) = io { write(audiobookMarker(download.audiobookId), AudiobookDownload.serializer(), download) }

    /** Removes the downloaded files (the cached detail stays). */
    suspend fun removeAudiobookDownload(id: Int) = io {
        audiobookMarker(id).delete()
        audiobookFilesDir(id).deleteRecursively()
        Unit
    }

    /**
     * Audiobooks with downloaded files here but no finished download: one
     * under way or waiting, or what a stopped one left behind. No screen
     * lists these.
     */
    suspend fun unfinishedAudiobookIds(): List<Int> = audiobookFolderIds().filter { isUnfinishedAudiobook(it) }

    private suspend fun isUnfinishedAudiobook(id: Int): Boolean = io {
        audiobookFilesDir(id).exists() && read(audiobookMarker(id), AudiobookDownload.serializer()) == null
    }

    /** Removes what a stopped download of [id] left; a finished one stays. */
    suspend fun removeUnfinishedAudiobook(id: Int) {
        if (isUnfinishedAudiobook(id)) removeAudiobookDownload(id)
    }

    /** Audiobooks with a folder here: a saved detail, a download, or one under way. */
    suspend fun audiobookFolderIds(): List<Int> = io { File(root, "audiobooks").listFiles()?.mapNotNull { it.name.toIntOrNull() }.orEmpty() }

    /** Downloaded audiobooks, largest first. */
    suspend fun audiobookDownloads(): List<AudiobookDownload> = io {
        File(root, "audiobooks").listFiles()?.mapNotNull { it.name.toIntOrNull() }.orEmpty().mapNotNull { id ->
            read(audiobookMarker(id), AudiobookDownload.serializer())?.let { it.copy(bytes = sizeOf(audiobookFilesDir(id))) }
        }.sortedByDescending { it.bytes }
    }

    data class NovelDownloads(val novelId: Int, val name: String, val chapterCount: Int, val bytes: Long)

    init {
        root.mkdirs()
    }

    val writeQueueFile: File get() = File(root, WRITE_QUEUE_FILE)

    // Responses

    /** Best effort: a response that can't be cached (a full disk) is still shown, only not offline. */
    suspend fun <T> save(value: T, key: Key<T>) = io { writeQuietly(File(root, key.path), key.serializer, value) }

    suspend fun <T> load(key: Key<T>): T? = io { read(File(root, key.path), key.serializer) }

    /**
     * Changes a saved response in place (nothing saved: nothing to do). It keeps
     * its [savedAt]: it is still the server's answer of then, and what was read
     * since is told by that time (app.ContinueSurfaces).
     */
    suspend fun <T> amend(key: Key<T>, change: (T) -> T) = io {
        val file = File(root, key.path)
        val savedAt = file.lastModified()
        read(file, key.serializer)?.let { saved ->
            writeQuietly(file, key.serializer, change(saved))
            file.setLastModified(savedAt)
        }
        Unit
    }

    /** Forgets a saved response: what it shows is gone from the server. */
    suspend fun remove(key: Key<*>) = io {
        File(root, key.path).delete()
        Unit
    }

    /** When [key] was last saved (epoch ms); null when it never was. */
    suspend fun savedAt(key: Key<*>): Long? = io { File(root, key.path).lastModified().takeIf { it > 0 } }

    // Chapter content

    private fun contentDir(novelId: Int) = File(root, "novels/$novelId/content")
    private fun textFile(novelId: Int, chapterId: Int) = File(contentDir(novelId), "$chapterId.json")
    fun mangaDir(novelId: Int, chapterId: Int) = File(contentDir(novelId), "$chapterId.manga")
    private fun mangaIndex(novelId: Int, chapterId: Int) = File(mangaDir(novelId, chapterId), "pages.json")

    /** Keeps a chapter being read (or read next), best effort. Only real content is worth keeping offline. */
    suspend fun saveChapter(chapter: ChapterContent) = io {
        if (chapter.hasText) writeQuietly(textFile(chapter.novelId, chapter.id), ChapterContent.serializer(), chapter)
    }

    /** Saves a chapter the user asked to download: throws a LocalWriteException when it can't be written. */
    suspend fun saveDownloadedChapter(chapter: ChapterContent) = io {
        write(textFile(chapter.novelId, chapter.id), ChapterContent.serializer(), chapter)
    }

    suspend fun chapter(id: Int, novelId: Int): ChapterContent? = io { read(textFile(novelId, id), ChapterContent.serializer()) }

    /** A downloaded manga chapter: the pages index and the folder holding page images named by page number. */
    suspend fun mangaChapter(id: Int, novelId: Int): MangaPages? = io { read(mangaIndex(novelId, id), MangaPages.serializer()) }

    /** The local image of a page, when downloaded. */
    fun pageFile(novelId: Int, chapterId: Int, page: Int): File = File(mangaDir(novelId, chapterId), page.toString())

    /**
     * Marks a manga chapter complete: call after every page image is in
     * [mangaDir]. False, and not marked, when one is missing. Throws a
     * LocalWriteException when it can't be written.
     */
    suspend fun saveMangaIndex(pages: MangaPages, novelId: Int): Boolean = io {
        synchronized(chapterFiles) {
            val complete = pages.pages.all { pageFile(novelId, pages.chapter.id, it.page).length() > 0 }
            if (complete) write(mangaIndex(novelId, pages.chapter.id), MangaPages.serializer(), pages)
            complete
        }
    }

    /** Removes the pages of those of [chapterIds] that never became complete. */
    suspend fun removePartialChapters(novelId: Int, chapterIds: Collection<Int>) = io {
        chapterIds.forEach { removeIfPartial(mangaDir(novelId, it)) }
    }

    /** Removes every partly downloaded manga chapter that no download still wants ([wantedChapters]). */
    suspend fun sweepPartialChapters() = io {
        val wanted = readWanted().associate { it.novelId to it.chapterIds.toSet() }
        for (novelId in File(root, "novels").listFiles()?.mapNotNull { it.name.toIntOrNull() }.orEmpty()) {
            for (dir in contentDir(novelId).listFiles().orEmpty()) {
                if (!dir.name.endsWith(".manga")) continue
                val chapterId = dir.name.removeSuffix(".manga").toIntOrNull() ?: continue
                if (chapterId !in wanted[novelId].orEmpty()) removeIfPartial(dir)
            }
        }
    }

    private fun removeIfPartial(mangaDir: File) = synchronized(chapterFiles) {
        if (mangaDir.isDirectory && !File(mangaDir, "pages.json").exists()) mangaDir.deleteRecursively()
        Unit
    }

    // Chapter downloads still wanted

    suspend fun wantedChapters(): List<WantedChapters> = io { readWanted() }

    /** Remembers a download being started, next to what the series still wanted. */
    suspend fun wantChapters(novelId: Int, chapterIds: List<Int>, manga: Boolean) = changeWanted(novelId) { before ->
        WantedChapters(novelId, (before?.chapterIds.orEmpty() + chapterIds).distinct(), manga)
    }

    /** A download of [asked] ended: only [left] of them are still wanted. */
    suspend fun settleWantedChapters(novelId: Int, asked: Collection<Int>, left: Collection<Int>) = changeWanted(novelId) { before ->
        val done = asked.toSet() - left.toSet()
        before?.copy(chapterIds = before.chapterIds.filter { it !in done })
    }

    /** The reader cancelled or removed the series' download: nothing of it is wanted any more. */
    suspend fun forgetWantedChapters(novelId: Int) = changeWanted(novelId) { null }

    private fun readWanted(): List<WantedChapters> =
        read(File(root, Key.wantedChapters.path), Key.wantedChapters.serializer).orEmpty()

    /** Best effort, like every saved response: at worst the download isn't continued after a restart. */
    private suspend fun changeWanted(novelId: Int, change: (WantedChapters?) -> WantedChapters?) = io {
        synchronized(wantedFile) {
            val all = readWanted()
            val before = all.firstOrNull { it.novelId == novelId }
            val after = change(before)?.takeIf { it.chapterIds.isNotEmpty() }
            if (after != before) {
                val file = File(root, Key.wantedChapters.path)
                val next = all.filter { it.novelId != novelId } + listOfNotNull(after)
                if (next.isEmpty()) file.delete() else writeQuietly(file, Key.wantedChapters.serializer, next)
            }
            Unit
        }
    }

    suspend fun hasChapter(id: Int, novelId: Int): Boolean = io {
        textFile(novelId, id).exists() || mangaIndex(novelId, id).exists()
    }

    /**
     * Keeps the cached copy's read state in step with what the user did, so
     * reopening offline restores the right position. Best effort: the write
     * queue holds what is sent to the server.
     */
    suspend fun updateChapterState(id: Int, novelId: Int, progress: Int?, read: Boolean?) = io {
        read(textFile(novelId, id), ChapterContent.serializer())?.let { chapter ->
            writeQuietly(
                textFile(novelId, id), ChapterContent.serializer(),
                chapter.copy(readProgress = progress ?: chapter.readProgress, read = read ?: chapter.read),
            )
        }
        synchronized(chapterFiles) {
            read(mangaIndex(novelId, id), MangaPages.serializer())?.let { pages ->
                val info = pages.chapter.copy(progress = progress ?: pages.chapter.progress, read = read ?: pages.chapter.read)
                writeQuietly(mangaIndex(novelId, id), MangaPages.serializer(), pages.copy(chapter = info))
            }
            Unit
        }
    }

    suspend fun cachedChapterIds(novelId: Int): Set<Int> = io { cachedIds(contentDir(novelId)) }

    suspend fun removeChapters(novelId: Int) = io { synchronized(chapterFiles) { contentDir(novelId).deleteRecursively() } }

    /** Series with offline chapters, largest first. */
    suspend fun downloads(): List<NovelDownloads> = io {
        val ids = File(root, "novels").listFiles()?.mapNotNull { it.name.toIntOrNull() }.orEmpty()
        val library = read(File(root, Key.novels.path), Key.novels.serializer).orEmpty().associate { it.id to it.name }
        ids.mapNotNull { novelId ->
            val dir = contentDir(novelId)
            val count = cachedIds(dir).size
            if (count == 0) return@mapNotNull null
            val name = library[novelId]
                ?: read(File(root, Key.novel(novelId).path), NovelDetail.serializer())?.summary?.name
                ?: "Series $novelId"
            NovelDownloads(novelId, name, count, sizeOf(dir))
        }.sortedByDescending { it.bytes }
    }

    suspend fun totalSize(): Long = io { sizeOf(root) }

    suspend fun offlineChaptersSize(): Long = downloads().sumOf { it.bytes }

    /**
     * Removes everything cached for this (server, user) — lists, chapters and
     * downloaded audiobooks — but never the unsynced write queue (nor a copy
     * of it set aside as unreadable) or the ownership marker.
     */
    suspend fun clearAll() = io {
        synchronized(chapterFiles) {
            root.listFiles()?.filter { it.name !in KEEP && it.name.substringBefore(CORRUPT_SUFFIX) !in KEEP }?.forEach { it.deleteRecursively() }
        }
        Unit
    }

    private fun cachedIds(dir: File): Set<Int> = dir.listFiles().orEmpty().mapNotNull { file ->
        when {
            file.isFile && file.name.endsWith(".json") -> file.name.removeSuffix(".json").toIntOrNull()
            file.isDirectory && file.name.endsWith(".manga") && File(file, "pages.json").exists() ->
                file.name.removeSuffix(".manga").toIntOrNull()
            else -> null
        }
    }.toSet()

    /** Throws a LocalWriteException when the file can't be written. */
    private fun <T> write(file: File, serializer: KSerializer<T>, value: T) {
        val bytes = NovarrJson.encodeToString(serializer, value).toByteArray()
        localWrite {
            file.parentFile?.mkdirs()
            atomicWrite(file, bytes)
        }
    }

    private fun <T> writeQuietly(file: File, serializer: KSerializer<T>, value: T) {
        runCatching { write(file, serializer, value) }
    }

    private fun <T> read(file: File, serializer: KSerializer<T>): T? =
        if (!file.exists()) null else runCatching { NovarrJson.decodeFromString(serializer, file.readText()) }.getOrNull()

    private suspend fun <T> io(block: () -> T): T = withContext(Dispatchers.IO) { block() }

    companion object {
        const val WRITE_QUEUE_FILE = "pending-writes.json"

        /** Marks the server directory as belonging to one signed-in user; holds their id. */
        const val OWNER_MARKER_FILE = ".owner-user-id"
        // Listening progress not sent yet is kept like the write queue.
        private val KEEP = setOf(WRITE_QUEUE_FILE, OWNER_MARKER_FILE, ListeningStore.FILE, AudiobookUploadStore.FILE)

        fun sizeOf(dir: File): Long = dir.walkTopDown().filter { it.isFile }.sumOf { it.length() }

        /** The per-server directory used with sign-in off. */
        fun directory(base: File, server: String): File = File(base, ServerUrl.storageKey(server))

        /** A signed-in user's own directory: a sibling of the server's, so two accounts never mix. */
        fun directory(base: File, server: String, userId: Int): File =
            File(base, "${ServerUrl.storageKey(server)}@user-$userId")

        /**
         * Where a session's cache and write queue live (same rule as iOS):
         * - sign-in off (`user == null`): the server directory;
         * - signed in: the user's own directory, except that the first admin
         *   (the owner) to sign in on a server that already has data from
         *   before accounts adopts it (marked with their id), so their offline
         *   chapters and unsent writes carry over. Readers never adopt it: its
         *   queued writes are the owner's.
         */
        fun resolveDirectory(base: File, server: String, user: AuthUser?): File {
            val shared = directory(base, server)
            if (user == null) return shared

            val own = directory(base, server, user.id)
            val marker = File(shared, OWNER_MARKER_FILE)
            val claimedBy = runCatching { marker.readText().trim().toInt() }.getOrNull()

            if (claimedBy == user.id) return shared
            if (own.exists()) return own

            val sharedHasData = shared.listFiles().orEmpty().isNotEmpty()
            if (claimedBy == null && user.role.equals("admin", ignoreCase = true) && sharedHasData) {
                if (runCatching { marker.writeText(user.id.toString()) }.isSuccess) return shared
            }
            return own
        }
    }
}
