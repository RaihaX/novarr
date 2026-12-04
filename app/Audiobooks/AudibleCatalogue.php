<?php

namespace App\Audiobooks;

use App\Books\BookLookup;
use App\Books\CatalogueHttp;
use App\Services\Requests\Requests;

/**
 * Discover's Audiobooks kind: Audible's catalogue to browse and search, in
 * the library's audiobook language (no key; the store is
 * Audible::region()). The calls, all on api.audible.{tld}:
 *
 *   lists      GET /1.0/catalog/products?products_sort_by=BestSellers (Bestsellers)
 *              or -ReleaseDate (New & coming soon), optionally category_id=<id>
 *              (a genre), num_results, page, response_groups, image_sizes=500
 *   search     the same with keywords=<title or author> and
 *              products_sort_by=Relevance (the list does not apply)
 *   genres     GET /1.0/catalog/categories?categories_num_levels=1
 *              ({categories: [{id, name}]}: the top level)
 *   one        GET /1.0/catalog/products/{asin} ({product: …}): what "Get
 *              audiobook" asks for, so a request is made from Audible's
 *              answer, never from what the page sent
 *
 * A product has asin, title, subtitle, authors [{name}] (a translator or
 * an introducer named "Name - translator"), narrators [{name}],
 * runtime_length_min, language ("english"), content_type ("Product" for a
 * book, "Podcast" for a podcast), release_date, product_images {"500": url},
 * series [{title, sequence}], merchandising_summary. Podcasts and products
 * in another language than the library's (AudiobookLanguage::wanted()) are
 * left out (inLibraryLanguage()).
 *
 * Answers are cached by CatalogueHttp: the lists for LIST_CACHE_SECONDS (a
 * chart moves through the day), the genres and a product for the
 * catalogues' usual day; a failure is null (never cached, never thrown).
 */
class AudibleCatalogue
{
    /** List id => Audible's products_sort_by. */
    public const LISTS = [
        'bestsellers' => 'BestSellers',
        // Newest first, which on Audible starts with its pre-orders (months of
        // them in a busy genre): the list is named for what it shows.
        'upcoming' => '-ReleaseDate',
    ];

    public const LIST_NAMES = [
        'bestsellers' => 'Bestsellers',
        'upcoming' => 'New & coming soon',
    ];

    /** Products asked of Audible per page. */
    public const PER_PAGE = 30;

    /**
     * The deepest page the lists go: Audible serves about 500 products of a
     * list (checked live: every page past the 16th of 30 answers the 16th
     * again), so a 17th would repeat the 16th.
     */
    public const MAX_PAGE = 16;

    /** How long a list page is kept (three hours). */
    public const LIST_CACHE_SECONDS = 3 * 3600;

    public const RESPONSE_GROUPS = 'product_desc,contributors,media,series';

    /**
     * Is the Audiobooks kind offered? Only where an audiobook can be asked
     * for (Requests::audiobookRequestsEnabled(), the requests switch) and
     * Audible may be asked at all (AudiobookEnricher's sources: the owner can
     * leave Audible out of NOVARR_AUDIOBOOK_SOURCES).
     */
    public static function enabled(): bool
    {
        return Requests::audiobookRequestsEnabled() && AudiobookEnricher::enabled('audible');
    }

    private static function base(): string
    {
        return 'https://' . Audible::HOSTS[Audible::region()] . '/1.0/catalog';
    }

    /**
     * The query of a list page or a search: $q (trimmed, at least two
     * characters) searches every genre by keywords in Audible's relevance
     * order and leaves the list aside; otherwise $list's order, in
     * $category (one of Audible's genre ids: digits), else every genre.
     *
     * @return array<string, string|int>
     */
    public static function query(string $list, ?string $category, ?string $q, int $page): array
    {
        $q = trim(preg_replace('/\s+/u', ' ', (string) $q) ?? '');
        $params = [
            'num_results' => self::PER_PAGE,
            'page' => max(1, min(self::MAX_PAGE, $page)),
            'products_sort_by' => mb_strlen($q) >= 2 ? 'Relevance' : (self::LISTS[$list] ?? self::LISTS['bestsellers']),
            'response_groups' => self::RESPONSE_GROUPS,
            'image_sizes' => '500',
        ];
        if (mb_strlen($q) >= 2) {
            $params['keywords'] = mb_substr($q, 0, 100);
        } elseif ($category !== null && preg_match('/^\d{1,20}$/', $category)) {
            $params['category_id'] = $category;
        }

        return $params;
    }

    /**
     * Audible's top-level genres, by name; null when Audible could not be asked.
     *
     * @return ?list<array{id: string, name: string}>
     */
    public function categories(): ?array
    {
        $json = CatalogueHttp::getJson('Audible', self::base() . '/categories', ['categories_num_levels' => 1]);
        if ($json === null) {
            return null;
        }
        $out = [];
        foreach ((array) ($json['categories'] ?? []) as $c) {
            $id = is_array($c) ? (string) ($c['id'] ?? '') : '';
            $name = is_array($c) ? trim((string) ($c['name'] ?? '')) : '';
            if (preg_match('/^\d{1,20}$/', $id) && $name !== '') {
                $out[] = ['id' => $id, 'name' => $name];
            }
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * One page of a list or a search: its audiobooks in the library's
     * language (item() each), whether Audible has another page, and how
     * many products were left out (podcasts, other languages). Null when
     * Audible could not be asked.
     *
     * @return ?array{items: list<array>, has_more: bool, left_out: int}
     */
    public function page(string $list, ?string $category, ?string $q, int $page): ?array
    {
        $params = static::query($list, $category, $q, $page);
        $json = CatalogueHttp::getJson('Audible', self::base() . '/products', $params, self::LIST_CACHE_SECONDS);
        if ($json === null) {
            return null;
        }
        $products = array_values(array_filter((array) ($json['products'] ?? []), 'is_array'));
        $items = [];
        foreach ($products as $product) {
            if (static::inLibraryLanguage($product) && ($item = static::item($product)) !== null) {
                $items[] = $item;
            }
        }
        $total = (int) ($json['total_results'] ?? 0);

        return [
            'items' => $items,
            // Another page when Audible counts more than these pages hold (or,
            // without a count, when this page was full), up to MAX_PAGE.
            'has_more' => $params['page'] < self::MAX_PAGE
                && ($total > 0 ? $total > $params['page'] * self::PER_PAGE : count($products) >= self::PER_PAGE),
            'left_out' => count($products) - count($items),
        ];
    }

    /** One product by its ASIN (item()), or null: not one, not an audiobook, or Audible could not be asked. */
    public function product(string $asin): ?array
    {
        if (!Audible::validAsin($asin)) {
            return null;
        }
        $json = CatalogueHttp::getJson('Audible', self::base() . '/products/' . $asin, [
            'response_groups' => self::RESPONSE_GROUPS,
            'image_sizes' => '500',
        ]);
        $product = is_array($json['product'] ?? null) ? $json['product'] : null;
        if ($product === null || !static::isAudiobook($product)) {
            return null;
        }

        return static::item($product);
    }

    /** A book's recording, not a podcast (Audible's content_type "Podcast", delivery "PodcastParent" / "PodcastEpisode"). */
    public static function isAudiobook(array $product): bool
    {
        $type = strtolower(trim((string) ($product['content_type'] ?? '')));
        $delivery = strtolower(trim((string) ($product['content_delivery_type'] ?? '')));

        return !str_contains($type, 'podcast') && !str_contains($delivery, 'podcast');
    }

    /**
     * An audiobook (isAudiobook()) in the library's language: Audible's
     * language ("english", "mandarin_chinese") read by AudiobookLanguage::
     * code(), word by word when the whole is not one; a product that names
     * none counts as the library's (as an audiobook of unknown language does).
     */
    public static function inLibraryLanguage(array $product): bool
    {
        if (!static::isAudiobook($product)) {
            return false;
        }
        $code = static::languageCode($product['language'] ?? null);

        return $code === null ? trim((string) ($product['language'] ?? '')) === '' : $code === AudiobookLanguage::wanted();
    }

    /** Audible's language as an ISO 639-1 code, or null (none, or not one known). */
    public static function languageCode(mixed $language): ?string
    {
        $language = is_string($language) ? strtolower(trim($language)) : '';
        if ($language === '') {
            return null;
        }
        if (($code = AudiobookLanguage::code($language)) !== null) {
            return $code;
        }
        foreach (preg_split('/[\s_-]+/', $language) ?: [] as $word) {
            if (($code = AudiobookLanguage::code($word)) !== null) {
                return $code;
            }
        }

        return null;
    }

    /**
     * A product as a Discover card (and as what "Get audiobook" asks for):
     * Audible::product()'s fields, the authors without the contributors
     * Audible lists beside them ("Name - translator"), the length in
     * minutes, the full release date and the store page. Null without an
     * ASIN or a title.
     *
     * @return ?array{asin: string, title: string, subtitle: ?string, author: ?string, authors: list<string>,
     *                narrators: list<string>, runtime_min: ?int, year: ?int, release_date: ?string,
     *                series: ?string, series_index: mixed, cover_url: ?string, description: ?string,
     *                language: ?string, url: string}
     */
    public static function item(array $product): ?array
    {
        $p = Audible::product($product);
        if ($p === null) {
            return null;
        }
        $authors = array_values(array_filter($p['authors'], fn(string $name) => !preg_match('/\s-\s\S/u', $name)));

        return [
            'asin' => $p['asin'],
            'title' => $p['title'],
            'subtitle' => $p['subtitle'],
            'author' => $authors !== [] ? implode(', ', array_slice($authors, 0, 3)) : null,
            'authors' => $authors,
            'narrators' => $p['narrators'],
            'runtime_min' => $p['runtime_ms'] !== null ? intdiv($p['runtime_ms'], 60000) : null,
            'year' => $p['year'],
            'release_date' => BookLookup::fullDate(isset($product['release_date']) ? (string) $product['release_date'] : null),
            'series' => $p['series'],
            'series_index' => $p['series_index'],
            // The 500px image: a card's size (bigImage() would be the original, several MB).
            'cover_url' => static::coverOf($product),
            'description' => $p['description'],
            'language' => static::languageCode($product['language'] ?? null),
            'url' => static::storeUrl($p['asin']),
        ];
    }

    /** The product's 500px image (image_sizes=500), else the largest it has; https only. */
    private static function coverOf(array $product): ?string
    {
        $images = array_filter((array) ($product['product_images'] ?? []), 'is_string');
        $url = $images['500'] ?? null;
        if ($url === null && $images !== []) {
            krsort($images, SORT_NUMERIC);
            $url = reset($images);
        }
        $url = is_string($url) ? trim($url) : '';

        return preg_match('#^https?://#i', $url) ? (preg_replace('#^http://#i', 'https://', $url) ?? $url) : null;
    }

    /**
     * The product's page in the region's store ("https://www.audible.com/pd/B0…");
     * $region: another store's (an audiobook's audible_region; null = the home store).
     */
    public static function storeUrl(string $asin, ?string $region = null): string
    {
        return 'https://' . preg_replace('/^api\./', 'www.', Audible::HOSTS[Audible::storeRegion($region)]) . '/pd/' . $asin;
    }
}
