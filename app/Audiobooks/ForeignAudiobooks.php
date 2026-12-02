<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Downloads\FailedDownloads;
use App\Downloads\WantedList;
use App\Novel;
use App\NovelRequest;
use Illuminate\Support\Facades\Log;

/**
 * Storing an audiobook's language (AudiobookLanguage) and what follows when
 * it is not the library's: the audiobook stays in the library, on its book,
 * marked; it answers nothing, so what was wanted is wanted again.
 *
 *   remember()     detect and store it (import, "Look up on Audible",
 *                  `audiobooks:languages --apply`); never over the owner's
 *                  own choice (language_source manual)
 *   setByOwner()   the owner's choice on the audiobook's page
 *   consequences() for a foreign one: the grab that brought it is noted
 *                  ("in German: still looking for the English one") and its
 *                  release blocklisted like a failed download's
 *                  (FailedDownloads::blocklist()); the wants re-open: its
 *                  grab's request's row and every pending audiobook request
 *                  bound to its book (WantedList::addRequest(): kept or made
 *                  again, searched soon), and the book's own audiobook when
 *                  the book has none in the library's language
 *                  (WantedList::monitorAudiobook()). A request stays pending.
 *
 * Back in the library's language (the owner's choice): the save's hook
 * (Audiobook::saved) fulfils the requests it answers and drops the book's
 * want, as for any audiobook.
 */
class ForeignAudiobooks
{
    public function __construct(private WantedList $wanted)
    {
    }

    /** How sure a source is: a weaker one never replaces a stronger one (the owner's is never replaced). */
    private const STRENGTH = [
        AudiobookLanguage::SOURCE_TEXT => 1,
        AudiobookLanguage::SOURCE_NAME => 2,
        AudiobookLanguage::SOURCE_TAGS => 3,
        AudiobookLanguage::SOURCE_AUDIBLE => 4,
        AudiobookLanguage::SOURCE_MANUAL => 5,
    ];

    /**
     * Detect and store its language: not over the owner's, nor over what a
     * stronger source said (a lookup without the files' tags must not undo
     * them). Returns the language when it became a foreign one (the caller
     * runs consequences()), else null.
     */
    public function remember(Audiobook $audiobook, array $tags = [], ?string $audible = null): ?string
    {
        $found = AudiobookLanguage::detect(AudiobookLanguage::factsFor($audiobook, $tags, $audible));
        if ($found === null || ($found['language'] === $audiobook->language && $found['source'] === $audiobook->language_source)) {
            return null;
        }
        if (self::STRENGTH[$found['source']] < (self::STRENGTH[(string) $audiobook->language_source] ?? 0)) {
            return null;
        }
        $wasForeign = AudiobookLanguage::isForeign($audiobook);
        $audiobook->forceFill(['language' => $found['language'], 'language_source' => $found['source']])->save();

        return !$wasForeign && AudiobookLanguage::isForeign($audiobook) ? $found['language'] : null;
    }

    /** The owner's choice: a code, or null for unknown. Then what follows from it. */
    public function setByOwner(Audiobook $audiobook, ?string $code): void
    {
        $code = $code !== null && trim($code) !== '' ? strtolower(trim($code)) : null;
        $audiobook->forceFill(['language' => $code, 'language_source' => $code !== null ? AudiobookLanguage::SOURCE_MANUAL : null])->save();
        if (AudiobookLanguage::isForeign($audiobook)) {
            $this->consequences($audiobook);
        }
    }

    /**
     * A foreign audiobook arrived (or was found to be one): note and
     * blocklist its grab, re-open the wants. $grab: the grab that imported
     * it, when the caller has it (else the newest that did). Never throws.
     */
    public function consequences(Audiobook $audiobook, ?DownloadGrab $grab = null): void
    {
        if (!AudiobookLanguage::isForeign($audiobook)) {
            return;
        }
        try {
            $this->applyConsequences($audiobook, $grab);
        } catch (\Throwable $e) {
            Log::warning("Audiobook {$audiobook->id}: the wants for another language were not re-opened: " . $e->getMessage());
        }
    }

    /** "in German: still looking for the English one" */
    public static function note(Audiobook $audiobook): string
    {
        return 'in ' . AudiobookLanguage::name($audiobook->language) . ': still looking for the '
            . AudiobookLanguage::name(AudiobookLanguage::wanted()) . ' one';
    }

    private function applyConsequences(Audiobook $audiobook, ?DownloadGrab $grab): void
    {
        $grab ??= DownloadGrab::where('kind', DownloadGrab::KIND_AUDIOBOOK)
            ->where('imported_type', DownloadGrab::IMPORTED_AUDIOBOOK)->where('imported_id', $audiobook->id)
            ->orderByDesc('id')->first();
        $note = self::note($audiobook);
        if ($grab !== null) {
            $grab->forceFill(['error' => $note])->save();
            FailedDownloads::blocklist($grab, $note);
        }

        // The audiobook requests it was meant for: its grab's, and those bound to its book.
        $requestIds = DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->whereNotNull('novel_request_id')
            ->when($audiobook->novel_id !== null, fn($q) => $q->where('novel_id', $audiobook->novel_id), fn($q) => $q->whereRaw('1 = 0'))
            ->pluck('novel_request_id')->map(fn($id) => (int) $id)->all();
        if ($grab?->novel_request_id) {
            $requestIds[] = (int) $grab->novel_request_id;
        }
        foreach (NovelRequest::whereIn('id', array_unique($requestIds) ?: [0])->where('medium', NovelRequest::MEDIUM_AUDIOBOOK)
            ->where('status', NovelRequest::STATUS_PENDING)->get() as $request) {
            // Its row kept (or made again) and searched soon; one the owner unmonitored stays so.
            $this->wanted->addRequest($request);
        }

        // The book's own audiobook, while it has none in the library's language.
        $book = $audiobook->novel_id !== null ? Novel::find($audiobook->novel_id) : null;
        if ($book !== null && $book->isBook()
            && !AudiobookLanguage::inLibraryLanguage(Audiobook::where('novel_id', $book->id))->exists()) {
            $this->wanted->monitorAudiobook($book);
        }
        Log::info("Audiobook {$audiobook->id} is {$note}");
    }
}
