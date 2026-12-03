// Discover → Books by shelf and genre (resources/js/requests-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    BOOK_SHELVES, DEFAULT_CHART, genreParam, readShelfState, validShelfState, shelfStateQuery,
    chartsFor, fallbackChart, shelfHeading, browseUrl, requestBody,
} from '../../resources/js/requests-logic.js';

// The browse answer's `genres`, trimmed.
const TAXONOMY = {
    shelves: [
        { id: 'fiction', name: 'Fiction', all_name: 'All fiction', genres: [{ id: 'fiction:fantasy', name: 'Fantasy' }, { id: 'fiction:science-fiction', name: 'Science fiction' }] },
        { id: 'nonfiction', name: 'Non-fiction', all_name: 'All non-fiction', genres: [{ id: 'nonfiction:true-crime', name: 'True crime' }] },
    ],
    lists: [
        { id: 'popular', name: 'Most read' }, { id: 'trending', name: 'Reading now' },
        { id: 'top', name: 'Top rated' }, { id: 'new', name: 'Recent' },
    ],
};
const ALL_BOOKS = [
    { id: 'popular', name: 'Popular this week' }, { id: 'trending', name: 'Trending today' },
    { id: 'classics', name: 'Classics' }, { id: 'hardcover_trending', name: 'Trending on Hardcover' },
];

test('the two shelves, and Most read / Popular as the default chart', () => {
    assert.deepEqual(BOOK_SHELVES, ['fiction', 'nonfiction']);
    assert.equal(DEFAULT_CHART, 'popular');
});

test('a shelf state is sent as one flat genre', () => {
    assert.equal(genreParam({ shelf: '', genre: '' }), '');
    assert.equal(genreParam({ shelf: 'fiction', genre: '' }), 'fiction');
    assert.equal(genreParam({ shelf: 'fiction', genre: 'fantasy' }), 'fiction:fantasy');
    assert.equal(genreParam({ shelf: '', genre: 'fantasy' }), '', 'a genre needs a shelf');
    assert.equal(genreParam({ shelf: 'poetry', genre: 'sonnets' }), '');
    assert.equal(genreParam(), '');
});

test('which charts a shelf offers', () => {
    assert.deepEqual(chartsFor('', ALL_BOOKS, TAXONOMY), ALL_BOOKS, 'All books: its own lists, Classics and Hardcover included');
    assert.deepEqual(chartsFor('fiction', ALL_BOOKS, TAXONOMY).map((l) => l.id), ['popular', 'trending', 'top', 'new']);
    assert.deepEqual(chartsFor('nonfiction', ALL_BOOKS, TAXONOMY).map((l) => l.name), ['Most read', 'Reading now', 'Top rated', 'Recent']);
    assert.ok(!chartsFor('fiction', ALL_BOOKS, TAXONOMY).some((l) => l.id === 'classics' || l.id.startsWith('hardcover')));
    assert.deepEqual(chartsFor('fiction', ALL_BOOKS, null), [], 'no taxonomy yet');
    assert.deepEqual(chartsFor('', null, TAXONOMY), []);
});

test('changing shelf keeps the chart when offered, else falls back to Most read / Popular', () => {
    const genreCharts = TAXONOMY.lists;
    assert.equal(fallbackChart('trending', genreCharts), 'trending');
    assert.equal(fallbackChart('top', ALL_BOOKS), 'popular', 'Top rated is not an All books chart');
    assert.equal(fallbackChart('classics', genreCharts), 'popular');
    assert.equal(fallbackChart('hardcover_trending', genreCharts), 'popular');
    assert.equal(fallbackChart(null, genreCharts), 'popular');
    assert.equal(fallbackChart('x', [{ id: 'top' }, { id: 'new' }]), 'top', 'no default: the first');
    assert.equal(fallbackChart('x', []), null);
});

test('the shelf state is read from the page URL loosely, and checked against the taxonomy', () => {
    assert.deepEqual(readShelfState('?kind=book&shelf=fiction&genre=fantasy&chart=top'), { shelf: 'fiction', genre: 'fantasy', chart: 'top' });
    assert.deepEqual(readShelfState(''), { shelf: '', genre: '', chart: '' });
    assert.deepEqual(readShelfState('?genre=fantasy'), { shelf: '', genre: '', chart: '' }, 'a genre without a shelf');
    assert.deepEqual(readShelfState('?shelf=poetry&genre=x'), { shelf: '', genre: '', chart: '' });
    assert.deepEqual(readShelfState('?shelf=nonfiction&genre=<b>&chart=a%20b'), { shelf: 'nonfiction', genre: '', chart: '' }, 'malformed parts dropped');

    assert.deepEqual(validShelfState({ shelf: 'fiction', genre: 'fantasy', chart: 'new' }, TAXONOMY), { shelf: 'fiction', genre: 'fantasy', chart: 'new' });
    assert.deepEqual(validShelfState({ shelf: 'fiction', genre: 'true-crime', chart: '' }, TAXONOMY), { shelf: 'fiction', genre: '', chart: '' }, 'another shelf\'s genre');
    assert.deepEqual(validShelfState({ shelf: 'fiction', genre: 'fantasy', chart: '' }, null), { shelf: '', genre: '', chart: '' });
});

test('the shelf state is written into the page URL, keeping everything else', () => {
    assert.equal(shelfStateQuery('?kind=book', { shelf: 'fiction', genre: 'fantasy', chart: 'top' }), '?kind=book&shelf=fiction&genre=fantasy&chart=top');
    assert.equal(shelfStateQuery('?kind=book&shelf=fiction&genre=fantasy&chart=top', { shelf: 'fiction', genre: '', chart: 'popular' }), '?kind=book&shelf=fiction', 'the default chart and no genre left out');
    assert.equal(shelfStateQuery('?kind=book&shelf=fiction&genre=fantasy', { shelf: '', genre: '', chart: 'classics' }), '?kind=book&chart=classics', 'All books');
    assert.equal(shelfStateQuery('?shelf=fiction', { shelf: '', genre: 'x', chart: '' }), '');
    assert.equal(shelfStateQuery('?tab=find&medium=book', { shelf: 'nonfiction', genre: 'true-crime' }), '?tab=find&medium=book&shelf=nonfiction&genre=true-crime');
    // Round trip.
    const state = { shelf: 'nonfiction', genre: 'true-crime', chart: 'new' };
    assert.deepEqual(readShelfState(shelfStateQuery('?kind=book', state)), state);
});

test('the heading says the shelf or genre and the chart', () => {
    assert.equal(shelfHeading({ shelf: 'fiction', genre: 'fantasy' }, TAXONOMY, 'Most read'), 'Fantasy · Most read');
    assert.equal(shelfHeading({ shelf: 'fiction', genre: '' }, TAXONOMY, 'Recent'), 'All fiction · Recent');
    assert.equal(shelfHeading({ shelf: 'nonfiction', genre: 'true-crime' }, TAXONOMY, ''), 'True crime');
    assert.equal(shelfHeading({ shelf: 'fiction', genre: 'gone' }, TAXONOMY, 'Top rated'), 'All fiction · Top rated');
    assert.equal(shelfHeading({ shelf: '', genre: '' }, TAXONOMY, 'Popular this week'), '', 'All books keeps "Discover books"');
    assert.equal(shelfHeading({ shelf: 'fiction' }, null, 'Most read'), '');
});

test('the genre travels on the browse URL and in the request body', () => {
    assert.equal(browseUrl({ medium: 'book', genre: 'fiction:fantasy', list: 'top', page: 2 }), '/api/v1/requests/browse?medium=book&genre=fiction%3Afantasy&list=top&page=2');
    assert.equal(browseUrl({ medium: 'book', genre: '' }), '/api/v1/requests/browse?medium=book');
    assert.deepEqual(requestBody({ type: 'shelf', medium: 'book', list: 'new', page: 3, genre: 'nonfiction' }, 'k'), { medium: 'book', list: 'new', page: 3, key: 'k', genre: 'nonfiction' });
    assert.deepEqual(requestBody({ type: 'shelf', medium: 'book', list: 'popular', page: 1, genre: '' }, 'k'), { medium: 'book', list: 'popular', page: 1, key: 'k' }, 'All books sends no genre');
});
