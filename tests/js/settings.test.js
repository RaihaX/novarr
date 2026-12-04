// The Settings page (resources/js/settings-logic.js): unsaved changes and the section in view — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fieldState, snapshot, isDirty, isWatchedField, currentSection, isAtBottom } from '../../resources/js/settings-logic.js';

const text = (value) => ({ type: 'text', value });
const number = (value) => ({ type: 'number', value });
const box = (checked) => ({ type: 'checkbox', value: '1', checked });
const select = (value) => ({ type: 'select-one', value });

test('a checkbox is its ticked state, anything else its value', () => {
    assert.equal(fieldState(box(true)), true);
    assert.equal(fieldState(box(false)), false);
    assert.equal(fieldState({ type: 'radio', checked: true }), true);
    assert.equal(fieldState(text('kindle@example.test')), 'kindle@example.test');
    assert.equal(fieldState(number('3')), '3');
    assert.equal(fieldState(select('daily')), 'daily');
    assert.equal(fieldState({ type: 'password', value: undefined }), '', 'no value: empty');
});

test('the form as loaded is clean', () => {
    const fields = [text('a'), number('2'), box(true), select('x')];
    assert.equal(isDirty(snapshot(fields), snapshot(fields)), false);
});

test('a changed text, number, checkbox or select is a change', () => {
    const loaded = snapshot([text('a'), number('2'), box(true), select('x')]);
    assert.equal(isDirty(loaded, snapshot([text('ab'), number('2'), box(true), select('x')])), true, 'text');
    assert.equal(isDirty(loaded, snapshot([text('a'), number('3'), box(true), select('x')])), true, 'number');
    assert.equal(isDirty(loaded, snapshot([text('a'), number('2'), box(false), select('x')])), true, 'checkbox');
    assert.equal(isDirty(loaded, snapshot([text('a'), number('2'), box(true), select('y')])), true, 'select');
    assert.equal(isDirty(loaded, snapshot([text('a'), number(''), box(true), select('x')])), true, 'a field emptied');
});

test('a field put back by hand is clean again', () => {
    const loaded = snapshot([text('a'), box(false)]);
    assert.equal(isDirty(loaded, snapshot([text('a '), box(false)])), true);
    assert.equal(isDirty(loaded, snapshot([text('a'), box(false)])), false, 'text typed back');
    assert.equal(isDirty(loaded, snapshot([text('a'), box(true)])), true);
    assert.equal(isDirty(loaded, snapshot([text('a'), box(false)])), false, 'box unticked again');
});

test('Select all on boxes that were all ticked changes nothing; on one unticked it does', () => {
    assert.equal(isDirty(snapshot([box(true), box(true)]), snapshot([box(true), box(true)])), false);
    assert.equal(isDirty(snapshot([box(true), box(false)]), snapshot([box(true), box(true)])), true);
});

test('no snapshot is never dirty; a different number of fields is', () => {
    assert.equal(isDirty(undefined, []), false);
    assert.equal(isDirty(['a'], ['a', 'b']), true);
});

test('a section\'s Test button is not a field: pressing it is never an unsaved change', () => {
    const testButton = { type: 'button', name: '', id: 'testFlare', textContent: 'Test FlareSolverr' };
    const url = { type: 'url', name: 'flaresolverr_url', value: 'http://flare.test:8191' };
    assert.equal(isWatchedField(testButton), false);
    assert.equal(isWatchedField({ ...testButton, name: 'x' }), false, 'a named button neither');
    assert.equal(isWatchedField({ type: 'submit', name: 'save' }), false);
    assert.equal(isWatchedField({ type: 'hidden', name: 'discover_offered[]' }), false);
    assert.equal(isWatchedField(url), true);
    assert.equal(isWatchedField(box(true)), false, 'no name: not posted');
    assert.equal(isWatchedField({ ...box(true), name: 'discover_shown[]' }), true);

    // The form as loaded, then Test pressed (its label says Testing…, it is disabled, then back): still clean.
    const form = [url, testButton];
    const loaded = snapshot(form.filter(isWatchedField));
    Object.assign(testButton, { disabled: true, textContent: 'Testing…' });
    assert.equal(isDirty(loaded, snapshot(form.filter(isWatchedField))), false);
});

// Sections 300 px apart down the page; the top bar ends at 56, the line at 72.
const at = (scroll) => ['email', 'scraping', 'sources', 'tailscale'].map((id, i) => ({
    id, top: i * 300 + 100 - scroll, bottom: i * 300 + 380 - scroll,
}));
const opts = { line: 72, viewportHeight: 800 };

test('above every section the first is current', () => {
    assert.equal(currentSection(at(0), opts), 'email');
});

test('the current section is the last whose heading has reached the line', () => {
    assert.equal(currentSection(at(28), opts), 'email', 'exactly at the line');
    assert.equal(currentSection(at(330), opts), 'scraping', 'scraping has passed the line');
    assert.equal(currentSection(at(327), opts), 'scraping', 'a pixel under the line counts (rounding)');
    assert.equal(currentSection(at(640), opts), 'sources');
});

test('at the end of the page the last section is current', () => {
    assert.equal(currentSection(at(500), { ...opts, atBottom: true }), 'tailscale');
});

test('a section a link was used for stays current while it is in view', () => {
    // Tailscale's heading cannot reach the line, but it is on screen.
    assert.equal(currentSection(at(500), { ...opts, preferred: 'tailscale' }), 'tailscale');
    assert.equal(currentSection(at(500), { ...opts, atBottom: true, preferred: 'scraping' }), 'scraping', 'beats the end of the page');
    // Scrolled away from it: the position decides again.
    assert.equal(currentSection(at(0), { ...opts, preferred: 'tailscale', viewportHeight: 600 }), 'email');
    assert.equal(currentSection(at(640), { ...opts, preferred: 'nowhere' }), 'sources', 'an unknown id is ignored');
});

test('no sections: none current', () => {
    assert.equal(currentSection([], opts), null);
    assert.equal(currentSection(undefined), null);
});

test('the end of the page, with a pixel of rounding', () => {
    assert.equal(isAtBottom(1200, 800, 2000), true);
    assert.equal(isAtBottom(1198.5, 800, 2000), true);
    assert.equal(isAtBottom(1000, 800, 2000), false);
});
