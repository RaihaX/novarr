<?php

namespace App\Http\Helpers;

use App\Audiobooks\AudibleCatalogue;
use Illuminate\Http\Request;

/**
 * The five kinds of Discover (GET /novels/discover, the owner's): Web
 * Novels (the novel sources), Books (the book catalogues: the Requests
 * page's Find panel), Audiobooks (Audible's catalogue), Manga (the manga
 * sources) and Comics (the comic catalogues: the Find panel again).
 *
 * Each kind shows exactly one medium and is named after it (novel, book,
 * audiobook, manga, comic), so a kind IS its medium: the library links'
 * ?medium=novel|manga|book|comic name the kind to show as they are.
 *
 * Which one a visit shows (resolve()), among the kinds offered:
 *   1. ?kind=; an old Comics → Manga bookmark (?kind=comic&medium=manga)
 *      is Manga;
 *   2. else ?medium= (the links the libraries and the older pages make);
 *   3. else the kind last shown (the session), else the library last shown
 *      (LibraryMedium::remembered()).
 * A medium (2, 3) whose kind is not offered falls back to Web Novels.
 * The kind shown is remembered for the next visit; an explicit ?medium=
 * is remembered as the library too (LibraryMedium), as Discover always did.
 *
 * Books and Comics ask the catalogues through the request feature, and
 * Audiobooks also needs Audible: a kind that cannot work here is not
 * offered (offered()): its tab is absent and asking for it falls back as above.
 */
class DiscoverKind
{
    public const NOVEL = 'novel';
    public const BOOK = 'book';
    public const AUDIOBOOK = 'audiobook';
    public const MANGA = 'manga';
    public const COMIC = 'comic';

    /** Every kind, in switch order. */
    public const ALL = [self::NOVEL, self::BOOK, self::AUDIOBOOK, self::MANGA, self::COMIC];

    /** The switch's labels. */
    private const LABELS = [
        self::NOVEL => 'Web Novels',
        self::BOOK => 'Books',
        self::AUDIOBOOK => 'Audiobooks',
        self::MANGA => 'Manga',
        self::COMIC => 'Comics',
    ];

    public const SESSION_KEY = 'discover_kind';

    /** The kinds this server offers, in switch order. */
    public static function offered(): array
    {
        $requests = (bool) config('novarr.requests.enabled', true);

        return array_values(array_filter(self::ALL, fn(string $kind) => match ($kind) {
            self::BOOK, self::COMIC => $requests,
            self::AUDIOBOOK => AudibleCatalogue::enabled(),
            default => true,
        }));
    }

    /**
     * The kind and medium this visit shows (see the class comment), remembered.
     * They are the same string (each kind is its medium); both are returned
     * so callers read whichever they mean.
     *
     * @return array{kind: string, medium: string}  novel | book | audiobook | manga | comic
     */
    public static function resolve(Request $request): array
    {
        $offered = self::offered();
        $askedKind = $request->query('kind');
        $askedMedium = $request->query('medium');
        $remembered = session(self::SESSION_KEY);

        if (is_string($askedKind) && in_array($askedKind, $offered, true)) {
            $kind = $askedKind === self::COMIC && $askedMedium === self::MANGA ? self::MANGA : $askedKind;
        } elseif (LibraryMedium::isValid($askedMedium)) {
            $kind = self::fromMedium($askedMedium, $offered);
        } elseif (is_string($remembered) && in_array($remembered, $offered, true)) {
            $kind = $remembered;
        } else {
            $kind = self::fromMedium(LibraryMedium::remembered(), $offered);
        }

        // An explicit library medium is remembered as the library too (as before).
        if (LibraryMedium::isValid($askedMedium)) {
            session([LibraryMedium::SESSION_KEY => $askedMedium]);
        }
        session([self::SESSION_KEY => $kind]);
        LibraryMedium::share($kind === self::AUDIOBOOK ? null : $kind);

        return ['kind' => $kind, 'medium' => $kind];
    }

    /** The kind of a library medium: its own when offered, else Web Novels. */
    public static function fromMedium(string $medium, ?array $offered = null): string
    {
        return in_array($medium, $offered ?? self::offered(), true) ? $medium : self::NOVEL;
    }

    /** The switch's label: "Web Novels", "Books", "Audiobooks", "Manga", "Comics". */
    public static function label(string $kind): string
    {
        return self::LABELS[$kind] ?? self::LABELS[self::NOVEL];
    }

    /** The page's title and heading: "Discover web novels", "Discover manga", … */
    public static function heading(string $kind): string
    {
        return 'Discover ' . mb_strtolower(self::label($kind));
    }

    /** The URL of a kind. */
    public static function url(string $kind): string
    {
        return route('novels.discover', ['kind' => $kind]);
    }
}
