<?php

namespace Tests\Support;

use App\Scraping\Fetcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The real Fetcher with no network behind it: what a test gets unless it
 * binds its own (a FakeFetcher, or a subclass with its own client). The
 * scraper's client is Symfony's, so Http::fake() and
 * Http::preventStrayRequests() never see its requests: without this a test
 * that forgets to route one (a cover for downloadCoverImage(), a page,
 * FlareSolverr) asks the real site, and passes or fails with that site.
 *
 * Every request throws UnexpectedFetch: an \Error, so a catch (\Exception)
 * such as downloadCoverImage()'s cannot turn it into a quiet "no answer".
 */
class OfflineFetcher extends Fetcher
{
    protected function buildClient(array $options): HttpClientInterface
    {
        return new MockHttpClient(function (string $method, string $url) {
            throw new UnexpectedFetch("No test reaches the network: unexpected {$method} {$url} (route it with a FakeFetcher)");
        });
    }
}
