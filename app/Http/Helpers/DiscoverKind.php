<?php

namespace App\Http\Helpers;

use App\Audiobooks\AudibleCatalogue;
use App\Novel;
use Illuminate\Http\Request;

/**
 * The four kinds of Discover (GET /novels/discover, the owner's): Web
 * Novels (the novel sources), Books (the book catalogues: the Requests
 * page's Find panel), Audiobooks (Audible's catalogue) and Comics (the manga
 * sources, or the comic catalogues: a second switch, Manga | Comics).
 *
 * Which one a visit shows (resolve()):
 *   1. ?kind=novel|book|audiobook|comic (a kind the server offers);
 *      Comics then shows ?medium=manga|comic, else the last of the two
 *      chosen, else Manga;
 *   2. else ?medium=novel|manga|book|comic (the links the libraries and the
 *      older pages make): novel → Web Novels, manga → Comics with Manga,
 *      book → Books, comic → Comics with Comics;
 *   3. else the kind last shown (the session), else the library last shown
 *      (LibraryMedium::remembered()), read as in 2.
 * The kind shown is remembered for the next visit; an explicit ?medium=
 * is remembered as the library too (LibraryMedium), as Discover always did.
 *
 * Books and Comics ask the catalogues through the request feature, and
 * Audiobooks also needs Audible: a kind that cannot work here is not
 * offered (offered()) and falls back to Web Novels.
 */
class DiscoverKind
{
    public const NOVEL = 'novel';
    public const BOOK = 'book';
    public const AUDIOBOOK = 'audiobook';
    public const COMIC = 'comic';

    public const ALL = [self::NOVEL, self::BOOK, self::AUDIOBOOK, self::COMIC];

    /** The Comics kind's two: the manga sources, or the comic catalogues. */
    public const COMIC_MEDIA = [Novel::MEDIUM_MANGA, Novel::MEDIUM_COMIC];

    public const SESSION_KEY = 'discover_kind';
    public const COMIC_SESSION_KEY = 'discover_comic_medium';

    /** The kinds this server offers, in switch order. */
    public static function offered(): array
    {
        $requests = (bool) config('novarr.requests.enabled', true);

        return array_values(array_filter(self::ALL, fn(string $kind) => match ($kind) {
            self::BOOK => $requests,
            self::AUDIOBOOK => AudibleCatalogue::enabled(),
            default => true,
        }));
    }

    /** Can the Comics kind's Comics (the comic catalogues, through requests) be browsed here? */
    public static function comicCataloguesOffered(): bool
    {
        return (bool) config('novarr.requests.enabled', true);
    }

    /**
     * The kind and medium this visit shows (see the class comment), remembered.
     *
     * @return array{kind: string, medium: string}  medium: novel | book | audiobook | manga | comic
     */
    public static function resolve(Request $request): array
    {
        $offered = self::offered();
        $askedKind = $request->query('kind');
        $askedMedium = $request->query('medium');

        if (is_string($askedKind) && in_array($askedKind, $offered, true)) {
            $kind = $askedKind;
            $medium = $kind === self::COMIC ? self::comicMedium($askedMedium) : $kind;
        } elseif (LibraryMedium::isValid($askedMedium)) {
            [$kind, $medium] = self::fromMedium($askedMedium, $offered);
        } else {
            $remembered = session(self::SESSION_KEY);
            if (is_string($remembered) && in_array($remembered, $offered, true)) {
                $kind = $remembered;
                $medium = $kind === self::COMIC ? self::comicMedium(null) : $kind;
            } else {
                [$kind, $medium] = self::fromMedium(LibraryMedium::remembered(), $offered);
            }
        }

        // The comic catalogues need requests: without them, Comics is Manga.
        if ($medium === Novel::MEDIUM_COMIC && !self::comicCataloguesOffered()) {
            $medium = Novel::MEDIUM_MANGA;
        }

        // An explicit library medium is remembered as the library too (as before).
        if (LibraryMedium::isValid($askedMedium)) {
            session([LibraryMedium::SESSION_KEY => $askedMedium]);
        }
        session([self::SESSION_KEY => $kind]);
        if ($kind === self::COMIC) {
            session([self::COMIC_SESSION_KEY => $medium]);
        }
        LibraryMedium::share($medium === self::AUDIOBOOK ? null : $medium);

        return ['kind' => $kind, 'medium' => $medium];
    }

    /** A library medium as a kind and medium (Web Novels when its kind is not offered). */
    public static function fromMedium(string $medium, ?array $offered = null): array
    {
        $offered ??= self::offered();
        [$kind, $shown] = match ($medium) {
            Novel::MEDIUM_MANGA, Novel::MEDIUM_COMIC => [self::COMIC, $medium],
            Novel::MEDIUM_BOOK => [self::BOOK, Novel::MEDIUM_BOOK],
            default => [self::NOVEL, Novel::MEDIUM_NOVEL],
        };

        return in_array($kind, $offered, true) ? [$kind, $shown] : [self::NOVEL, Novel::MEDIUM_NOVEL];
    }

    /** Comics' medium: $asked when it is manga or comic, else the last chosen, else manga. */
    private static function comicMedium(mixed $asked): string
    {
        if (in_array($asked, self::COMIC_MEDIA, true)) {
            return $asked;
        }
        $remembered = session(self::COMIC_SESSION_KEY);

        return in_array($remembered, self::COMIC_MEDIA, true) ? $remembered : Novel::MEDIUM_MANGA;
    }

    /** The switch's label: "Web Novels", "Books", "Audiobooks", "Comics". */
    public static function label(string $kind): string
    {
        return match ($kind) {
            self::BOOK => 'Books',
            self::AUDIOBOOK => 'Audiobooks',
            self::COMIC => 'Comics',
            default => 'Web Novels',
        };
    }

    /** The page's title and heading: "Discover web novels", … */
    public static function heading(string $kind): string
    {
        return 'Discover ' . mb_strtolower(self::label($kind));
    }

    /** The URL of a kind (and, for Comics, of Manga or Comics). */
    public static function url(string $kind, ?string $medium = null): string
    {
        $query = ['kind' => $kind];
        if ($kind === self::COMIC && in_array($medium, self::COMIC_MEDIA, true)) {
            $query['medium'] = $medium;
        }

        return route('novels.discover', $query);
    }
}
