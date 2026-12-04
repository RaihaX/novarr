// A field's error in the browser, as <x-field-error> and @invalid (resources/js/field-error.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fieldErrorId, describedBy, fieldErrorFrom } from '../../resources/js/field-error.js';

test('the message id is the input id + "-error", as FieldErrors::id()', () => {
    assert.equal(fieldErrorId('reqDeclineReason'), 'reqDeclineReason-error');
});

test('aria-describedby keeps the help text first and adds the message once', () => {
    assert.equal(describedBy('reqDeclineCount', 'reqDeclineReason-error', true), 'reqDeclineCount reqDeclineReason-error');
    assert.equal(describedBy('reqDeclineCount reqDeclineReason-error', 'reqDeclineReason-error', true), 'reqDeclineCount reqDeclineReason-error');
    assert.equal(describedBy(null, 'x-error', true), 'x-error');
});

test('clearing takes only the message away', () => {
    assert.equal(describedBy('reqDeclineCount reqDeclineReason-error', 'reqDeclineReason-error', false), 'reqDeclineCount');
    assert.equal(describedBy('x-error', 'x-error', false), '');
});

test('a 422 naming a field the form shows gives that field and its first message', () => {
    const data = { message: 'The reason field must not be greater than 500 characters.', errors: { reason: ['The reason field must not be greater than 500 characters.'] } };
    assert.deepEqual(fieldErrorFrom(data, ['reason']), { name: 'reason', message: 'The reason field must not be greater than 500 characters.' });
});

test('a field the form does not show, or no field at all, is not a field error', () => {
    assert.equal(fieldErrorFrom({ errors: { search_id: ['Gone.'] } }, ['note']), null);
    assert.equal(fieldErrorFrom({ message: 'Already in the library.', code: 'in_library' }, ['title']), null);
    assert.equal(fieldErrorFrom(null, ['title']), null);
});

test('the first named field wins, in the answer\'s order', () => {
    assert.deepEqual(fieldErrorFrom({ errors: { key: ['x'], link: ['The link must be a web address.'], title: ['y'] } }, ['title', 'link']), { name: 'link', message: 'The link must be a web address.' });
});
