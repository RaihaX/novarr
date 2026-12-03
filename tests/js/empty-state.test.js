// The list pages' empty state built in the browser (resources/js/empty-state.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { emptyStateHtml } from '../../resources/js/empty-state.js';

test('a title and an explanation, the markup of <x-empty>', () => {
    assert.equal(
        emptyStateHtml({ title: 'Nothing to review.', body: 'New requests from readers appear here.', tag: 'li' }),
        '<li class="nv-empty"><p class="nv-empty-title">Nothing to review.</p><p class="nv-empty-body">New requests from readers appear here.</p></li>',
    );
});

test('no explanation line or actions when there are none', () => {
    assert.equal(emptyStateHtml({ title: 'Nothing declined.' }), '<div class="nv-empty"><p class="nv-empty-title">Nothing declined.</p></div>');
});

test('one primary action and one quiet link', () => {
    const html = emptyStateHtml({ title: 'No offline novels', action: { href: '/novels', label: 'Browse the library' }, secondary: { href: '/help', label: 'How it works' } });
    assert.match(html, /<div class="nv-empty-actions"><a href="\/novels" class="btn btn-primary">Browse the library<\/a><a href="\/help" class="nv-empty-link">How it works<\/a><\/div>/);
    assert.equal((html.match(/btn-primary/g) || []).length, 1);
});

test('text is escaped', () => {
    const html = emptyStateHtml({ title: '<b>x</b>', body: 'Tom & "Jerry"', action: { href: '/a?b=1&c="2"', label: '<i>' }, id: 'e"1' });
    assert.ok(!html.includes('<b>') && !html.includes('<i>'));
    assert.match(html, /Tom &amp; &quot;Jerry&quot;/);
    assert.match(html, /href="\/a\?b=1&amp;c=&quot;2&quot;"/);
    assert.match(html, /id="e&quot;1"/);
});

test('only div or li wrappers', () => {
    assert.match(emptyStateHtml({ title: 'x', tag: 'script' }), /^<div class="nv-empty">/);
});
