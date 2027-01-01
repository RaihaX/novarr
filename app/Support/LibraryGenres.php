<?php

namespace App\Support;

/**
 * The Library's Genre and Fiction / Non-fiction filters: a short list of
 * genres worked out from a series' tags, and whether a book is fiction.
 *
 * Tags are what the sources, catalogues, Calibre and ePub files call a
 * genre, so the same one arrives under many names ("Sci-Fi", "Scifi",
 * "Science Fiction & Fantasy", "Space Fleet"): Books alone carry hundreds.
 * Each genre here names the tag spellings that mean it (a regular
 * expression over the lower-cased tag). A tag can mean several genres
 * ("Science Fiction & Fantasy", "Xuanhuan"), and most tags mean none
 * (characters, places, store shelves): those stay tags, found with the
 * web Library's Tag filter.
 *
 * Fiction or non-fiction is a question for books (and the audiobooks of
 * books); web novels, manga and comics are fiction and are never asked.
 * Nothing is stored but the owner's correction (novels.fiction_override):
 * the answer is worked out from the tags each time, so it follows them.
 *
 *   - a tag that says "non-fiction" makes the book non-fiction, unless
 *     another says "fiction" ("General Nonfiction For Kids" beside "Fiction
 *     For Kids"): then the tags disagree and it is unknown;
 *   - else any fiction genre, or a tag that says "fiction", makes it fiction;
 *   - else a non-fiction genre (History, Biography & memoir…) makes it
 *     non-fiction: "Politics" beside "Fantasy" is a theme, alone a subject;
 *   - else it is unknown (null), and matches neither choice of the filter.
 *
 * A non-fiction genre is only given to a book that is not fiction.
 *
 * Pure: no database. Mirrored nowhere: the apps receive the names
 * (`genres`) and the answer (`fiction`) on each summary.
 */
final class LibraryGenres
{
    /**
     * Fiction genres in display order: name => pattern. The name is what
     * readers see and what travels (API `genres`, the web's ?genre[]=).
     */
    public const FICTION = [
        'Fantasy' => '/fantas|sword(s)? (&|and) sorcery|xuanhuan|\bwizards?\b|\bmagic(ians?)?\b|\bdragons?\b|\belves\b|\bfae\b|\bfair(y|ies)\b|grimdark|\bsorcer/',
        'Science fiction' => '/sci[- ]?fi|science[- ]fiction|^sf$|sf_fantasy|cyberpunk|steampunk|space opera|\bspace\b|\baliens?\b|galactic|interstellar|interplanetary|first contact|coloni[sz]ation|\bmecha\b|\brobots?\b|\bcyborg|artificial intelligence|^ai$|time travel|genetic engineering|life on other planets|high tech/',
        'Action & adventure' => '/\baction\b|adventure/',
        'Romance' => '/romance|romantic|^love\b/',
        'Mystery & crime' => '/myster|(?<!true )\bcrime\b|detective|\bnoir\b|\bmafia\b/',
        'Thriller & suspense' => '/thriller|suspense|espionage|\bspies\b|conspirac/',
        'Horror' => '/horror|scary|zombie|\bgore\b/',
        'Paranormal & supernatural' => '/paranormal|supernatural|vampire|werewol|were animals|occult|\bghosts?\b|\bdemons?\b|\bangels\b|\bmonsters?\b/',
        'Historical' => '/historical|alternat(e|ive) histor/',
        'Military & war' => '/militar|\bwars?\b|warfare|space marines?|space fleet|\bbattles?\b/',
        'Dystopian & post-apocalyptic' => '/dystopi|apocalyp|\bsurvival\b/',
        'LitRPG & game worlds' => '/litrpg|gamelit|\brpg\b|^system$|^game$|video games/',
        'Cultivation & martial arts' => '/xianxia|xuanhuan|wuxia|cultivation|martial arts|\bmurim\b|^eastern$/',
        'Isekai & reincarnation' => '/isekai|reincarnat|transmigrat/',
        'Superheroes' => '/super[- ]?hero|supervillain|super power/',
        'Comedy & humour' => '/humou?r|comed(y|ies)|\bjokes\b|\bsatire\b/',
        'Drama' => '/\bdrama\b|\btragedy\b/',
        'Psychological' => '/psychological/',
        'Slice of life' => '/slice of life|school life/',
        'Sports' => '/^sports?\b/',
        'Harem' => '/\bharem\b/',
        'Shounen' => '/^sh[oō]u?nen$/',
        'Seinen' => '/^seinen$/',
        'Young adult' => '/young adult|youngadult|^ya$|\bteens?\b/',
        "Children's" => '/\bchild|juvenile|\bkids\b|middle grade/',
        'Literary & classics' => '/literary|\bclassics?\b/',
        'Short stories & anthologies' => '/antholog|short stories/',
        'Adult & mature' => '/\bmature\b|(?<!young )\badults?\b|erotic|\bsmut\b|\becchi\b|\bnsfw\b|\bexplicit\b/',
    ];

    /** Non-fiction genres in display order (books only, after the fiction ones): name => pattern. */
    public const NONFICTION = [
        'Biography & memoir' => '/biograph|memoir/',
        'History' => '/^history\b|\bhistory$/',
        'Science & technology' => '/popular science|^science$|^computers?\b|^technology$|programming/',
        'Business & money' => '/business|econom|\bfinance/',
        'Self-help' => '/self[- ]?help|personal development/',
        'Psychology' => '/psychology/',
        'Philosophy' => '/philosophy/',
        'Health' => '/^health\b|fitness|^medic/',
        'True crime' => '/true crime/',
        'Travel' => '/^travel$|travel writing|^travel in\b/',
        'Politics' => '/^politics\b|political science/',
        'Religion & spirituality' => '/^religio|spiritual/',
    ];

    /** A tag that settles it: "Non-Fiction", "General Nonfiction For Kids". */
    private const SAYS_NONFICTION = '/non[- ]?fiction/';

    /** A tag that says fiction without naming a genre: "Fiction", "General Fiction", "Juvenile Fiction". */
    private const SAYS_FICTION = '/fiction|\bnovels?\b/';

    /** Never a fiction sign: "Alternative History" is Historical, and that pattern is too wide for History. */
    private const NOT_HISTORY = '/alternat(e|ive) histor/';

    /**
     * The genres of a series with these tags, in display order.
     *
     * @param  iterable<string>  $tags   tag names as stored
     * @param  bool  $book               a book: non-fiction genres apply too
     * @param  ?bool  $override          the owner's correction for a book (null: none)
     * @return list<string>
     */
    public static function forTags(iterable $tags, bool $book = false, ?bool $override = null): array
    {
        $tags = self::lower($tags);
        $fictionGenres = self::matching(self::FICTION, $tags);
        if (!$book) {
            return $fictionGenres;
        }

        $fiction = $override ?? self::derive($tags, $fictionGenres);
        if ($fiction === true) {
            return $fictionGenres;
        }

        $nonfiction = self::matching(self::NONFICTION, array_values(array_filter($tags, fn(string $t) => !preg_match(self::NOT_HISTORY, $t))));
        // Said to be non-fiction: a fiction-sounding tag on it is a subject
        // ("Science Fiction" on a book about the genre), so only these.
        return $fiction === false ? $nonfiction : [];
    }

    /**
     * Whether a book with these tags is fiction: true, false, or null for
     * unknown (no tag settles it). $override, the owner's correction, wins.
     *
     * @param  iterable<string>  $tags
     */
    public static function fiction(iterable $tags, ?bool $override = null): ?bool
    {
        if ($override !== null) {
            return $override;
        }
        $tags = self::lower($tags);

        return self::derive($tags, self::matching(self::FICTION, $tags));
    }

    /** Every genre name, fiction first, in display order. */
    public static function names(): array
    {
        return [...array_keys(self::FICTION), ...array_keys(self::NONFICTION)];
    }

    /**
     * Genre names as asked for (a request's ?genre[]=): the known ones, once
     * each, in display order; anything else is dropped.
     *
     * @return list<string>
     */
    public static function known(mixed $asked): array
    {
        $asked = array_map(fn($g) => is_scalar($g) ? mb_strtolower(trim((string) $g)) : '', (array) $asked);

        return array_values(array_filter(self::names(), fn(string $name) => in_array(mb_strtolower($name), $asked, true)));
    }

    /**
     * @param  list<string>  $tags           lower-cased
     * @param  list<string>  $fictionGenres  the fiction genres those tags mean
     */
    private static function derive(array $tags, array $fictionGenres): ?bool
    {
        $saysNonfiction = false;
        $saysFiction = false;
        foreach ($tags as $tag) {
            if (preg_match(self::SAYS_NONFICTION, $tag)) {
                $saysNonfiction = true;
            } elseif (preg_match(self::SAYS_FICTION, $tag)) {
                $saysFiction = true;
            }
        }
        if ($saysNonfiction) {
            return $saysFiction ? null : false;
        }
        if ($saysFiction) {
            return true;
        }
        if ($fictionGenres !== []) {
            return true;
        }
        $subjects = array_values(array_filter($tags, fn(string $t) => !preg_match(self::NOT_HISTORY, $t)));

        return self::matching(self::NONFICTION, $subjects) !== [] ? false : null;
    }

    /**
     * @param  array<string, string>  $genres  name => pattern
     * @param  list<string>  $tags             lower-cased
     * @return list<string>
     */
    private static function matching(array $genres, array $tags): array
    {
        $found = [];
        foreach ($genres as $name => $pattern) {
            foreach ($tags as $tag) {
                if (preg_match($pattern . 'u', $tag)) {
                    $found[] = $name;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * @param  iterable<string>  $tags
     * @return list<string>
     */
    private static function lower(iterable $tags): array
    {
        $out = [];
        foreach ($tags as $tag) {
            $tag = mb_strtolower(trim((string) $tag));
            if ($tag !== '') {
                $out[] = $tag;
            }
        }

        return $out;
    }
}
