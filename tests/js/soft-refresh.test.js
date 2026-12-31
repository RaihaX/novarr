// When a finished background command may reload the page (resources/js/soft-refresh.js) — `yarn test:js`.
import { test, beforeEach, after } from 'node:test';
import assert from 'node:assert/strict';
import { audioPlaying, hasTypedText, mayReload, createSoftRefresh, REFRESH_MESSAGE } from '../../resources/js/soft-refresh.js';

let audio;
let fields;
let visits;
let toasts;
let stored;
let uploading;
let reader;

const field = (over = {}) => ({ type: 'text', value: '', defaultValue: '', disabled: false, readOnly: false, ...over });
const settle = () => new Promise((r) => { setTimeout(r, 5); });

beforeEach(() => {
    audio = []; fields = []; visits = []; toasts = []; stored = {};
    uploading = false; reader = false;
    globalThis.document = { querySelectorAll: (sel) => (sel === 'audio' ? audio : fields) };
    globalThis.sessionStorage = { setItem: (k, v) => { stored[k] = v; } };
    globalThis.window = {
        scrollY: 120.4,
        location: { pathname: '/novels/3', href: 'http://x/novels/3?tab=a' },
        Turbo: { visit: (url, opts) => visits.push([url, opts]) },
    };
});
after(() => { delete globalThis.document; delete globalThis.sessionStorage; delete globalThis.window; });

const make = () => createSoftRefresh({
    showToast: (...args) => toasts.push(args), uploadRunning: () => uploading, isReaderPage: () => reader,
});

test('audio counts as playing while it buffers, not when paused or ended', () => {
    assert.equal(audioPlaying(document), false);
    audio = [{ paused: true, ended: false }, { paused: false, ended: true }];
    assert.equal(audioPlaying(document), false);
    audio.push({ paused: false, ended: false, readyState: 1 });
    assert.equal(audioPlaying(document), true);
});

test('typed text is a changed text field, not a tick, a slider, or a field nobody can type in', () => {
    fields = [
        field({ value: 'saved', defaultValue: 'saved' }), field({ type: 'hidden', value: 'x' }),
        field({ type: 'checkbox', value: 'on' }), field({ type: 'range', value: '50' }),
        field({ value: 'x', readOnly: true }), field({ value: 'x', disabled: true }),
    ];
    assert.equal(hasTypedText(document), false);
    fields.push(field({ type: 'textarea', value: 'a note' }));
    assert.equal(hasTypedText(document), true);
    fields = [field({ value: '', defaultValue: 'was here' })];
    assert.equal(hasTypedText(document), true, 'a cleared field is a change too');
});

test('each reason alone keeps the page', () => {
    const quiet = { from: '/a', here: '/a', reader: false, uploading: false, playing: false, typed: false };
    assert.equal(mayReload(quiet), true);
    for (const over of [{ here: '/b' }, { reader: true }, { uploading: true }, { playing: true }, { typed: true }]) {
        assert.equal(mayReload({ ...quiet, ...over }), false, JSON.stringify(over));
    }
});

test('a reload the reader asked for goes ahead on a reader page, and only that is lifted', () => {
    const asked = { from: '/chapters/2', here: '/chapters/2', reader: true, asked: true, uploading: false, playing: false, typed: false };
    assert.equal(mayReload(asked), true);
    for (const over of [{ here: '/chapters/3' }, { uploading: true }, { playing: true }, { typed: true }]) {
        assert.equal(mayReload({ ...asked, ...over }), false, JSON.stringify(over));
    }
});

test('a quiet page is reloaded in place, keeping the scroll', async () => {
    make()();
    await settle();
    assert.deepEqual(visits, [['http://x/novels/3?tab=a', { action: 'replace' }]]);
    assert.equal(stored.novarr_restore_scroll, '120');
    assert.deepEqual(toasts, []);
});

test('otherwise a toast offers it, and its button reloads', async () => {
    audio = [{ paused: false, ended: false }];
    make()();
    await settle();
    assert.deepEqual(visits, []);
    assert.deepEqual(stored, {});
    const [message, type, { action }] = toasts[0];
    assert.equal(message, REFRESH_MESSAGE);
    assert.equal(type, 'info');
    assert.equal(action.label, 'Refresh');
    action.onClick();
    assert.equal(visits.length, 1);
});

test('what is on screen is read when the delay is over, not at the call', async () => {
    make()(1);
    window.location.pathname = '/audiobooks/9';
    await settle();
    assert.deepEqual(visits, []);
    assert.equal(toasts.length, 1);
});

test('work started on another page, an upload and a reader page keep the page; the text can be given', async () => {
    const refresh = make();
    refresh(0, { from: '/health/storage' });
    await settle();
    uploading = true;
    refresh();
    await settle();
    uploading = false;
    reader = true;
    refresh(0, { message: 'Chapter downloaded.' });
    await settle();
    assert.deepEqual(visits, []);
    assert.deepEqual(toasts.map((t) => t[0]), [REFRESH_MESSAGE, REFRESH_MESSAGE, 'Chapter downloaded.']);
});
