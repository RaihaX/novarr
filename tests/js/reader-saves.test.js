// The reader's position and highlight saves when they are queued or refused — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createSyncTracker } from '../../resources/js/reader/progress-sync-logic.js';
import { saveHighlight } from '../../resources/js/reader/highlight-save-logic.js';

test('a delivered position is not sent again for a small move', () => {
    const t = createSyncTracker();
    assert.equal(t.due(5, 0), true);
    t.sent(5, 40);
    assert.equal(t.due(5, 42), false);
    assert.equal(t.due(5, 45), true);
    assert.equal(t.due(5, 98), true, 'the end is always sent');
    assert.equal(t.due(6, 41), true, 'another chapter');
});

test('a queued position does not hold back the next save; a newer send stands', () => {
    const t = createSyncTracker();
    const queued = t.sent(5, 40);
    t.parked(queued);
    assert.equal(t.due(5, 40), true);

    const slow = t.sent(5, 50);
    t.sent(5, 60);
    t.parked(slow);
    assert.equal(t.due(5, 61), false);
});

const payload = { chapter_id: '5', excerpt: 'x', note: 'mine' };

test('a highlight delivered or queued is kept; only a delivered one has an id', async () => {
    const sent = [];
    const saved = await saveHighlight(payload, async (b) => { sent.push(b); return { success: true, id: 12 }; });
    assert.deepEqual([saved.kept, saved.id, saved.type], [true, 12, 'success']);
    assert.deepEqual(sent, [payload]);
    const queued = await saveHighlight(payload, async () => ({ success: true, queued: true }));
    assert.deepEqual([queued.kept, queued.id, queued.type], [true, null, 'info']);
    assert.match(queued.text, /saved offline/);
    const failing = await saveHighlight(payload, async () => ({ success: true, queued: true, reason: 'server' }));
    assert.match(failing.text, /when the server answers again/);
});

test('a refused highlight is not kept: the note must stay in the box', async () => {
    const refused = await saveHighlight(payload, async () => { throw new Error('HTTP 422'); });
    assert.deepEqual([refused.kept, refused.type], [false, 'danger']);
    assert.match(refused.text, /HTTP 422/);
    const worded = await saveHighlight(payload, async () => { throw Object.assign(new Error('The note is too long.'), { status: 422 }); });
    assert.equal(worded.text, 'The note is too long.');
    assert.equal((await saveHighlight(payload, async () => ({ success: false, message: 'No.' }))).text, 'No.');
});
