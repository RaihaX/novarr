// The "furthest place" rules for "Jump to latest" and the automatic bar
// (resources/js/reader/latest-position.js, latest-check.js) — run with `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
    furthestManualDecision, shouldOfferFurthest, planLatest, rememberAnswered,
} from '../../resources/js/reader/latest-position.js';
import { createLatestCheck, fetchLatestPosition } from '../../resources/js/reader/latest-check.js';

function storage() {
    const m = new Map();
    return {
        getItem: (k) => (m.has(k) ? m.get(k) : null),
        setItem: (k, v) => { m.set(k, String(v)); },
        removeItem: (k) => { m.delete(k); },
    };
}

const F = (over = {}) => ({
    chapter_id: 130, chapter_label: 'Chapter 130', chapter_number: '130',
    progress: 69, downloaded: true, device_id: 'i_iphone01', device_name: 'iPhone',
    at: '2026-12-13T11:17:24+00:00', age_seconds: 1200, url: '/chapters/130', ahead: true, ...over,
});

test('manual: furthest ahead in another chapter goes there, whoever wrote last', () => {
    // The Boox's own (older) place is the server's latest; the iPhone is further on.
    const position = { ...F({ chapter_id: 115, device_id: 'w_boox', ahead: undefined }) };
    assert.deepEqual(furthestManualDecision({ furthest: F(), position, chapterId: 115, localProgress: 28 }), { decision: 'go', target: F() });
});

test('manual: nothing further on is "own"; nothing at all is "none"', () => {
    assert.equal(furthestManualDecision({ furthest: F({ ahead: false }), position: F(), chapterId: 140 }).decision, 'own');
    assert.equal(furthestManualDecision({ furthest: null, position: F(), chapterId: 140 }).decision, 'own');
    assert.equal(furthestManualDecision({ furthest: null, position: null, chapterId: 140 }).decision, 'none');
});

test('manual: same chapter goes only when more than 1 point further than here now', () => {
    assert.equal(furthestManualDecision({ furthest: F(), chapterId: 130, localProgress: 68 }).decision, 'own');
    assert.equal(furthestManualDecision({ furthest: F(), chapterId: 130, localProgress: 50 }).decision, 'go');
    assert.equal(furthestManualDecision({ furthest: F({ progress: null }), chapterId: 130 }).decision, 'own');
});

test('manual: an undownloaded furthest chapter is "unavailable"', () => {
    assert.equal(furthestManualDecision({ furthest: F({ downloaded: false }), chapterId: 100 }).decision, 'unavailable');
});

test('bar: offered when ahead, from another known device, not answered, openable', () => {
    const base = { furthest: F(), deviceId: 'w_boox', chapterId: 115, localProgress: 28 };
    assert.equal(shouldOfferFurthest(base), true);
    assert.equal(shouldOfferFurthest({ ...base, furthest: F({ ahead: false }) }), false, 'behind: never offered');
    assert.equal(shouldOfferFurthest({ ...base, deviceId: 'i_iphone01' }), false, 'own device');
    assert.equal(shouldOfferFurthest({ ...base, furthest: F({ device_id: null }) }), false, 'unknown device');
    assert.equal(shouldOfferFurthest({ ...base, declinedAt: F().at }), false, 'already answered');
    assert.equal(shouldOfferFurthest({ ...base, canOpen: false }), false);
    assert.equal(shouldOfferFurthest({ ...base, chapterId: 130, localProgress: 66 }), false, 'same chapter, < 5 points');
    assert.equal(shouldOfferFurthest({ ...base, chapterId: 130, localProgress: 60 }), true);
});

test('planLatest: a page with furthest_position offers that, not the latest', () => {
    const store = storage();
    const latest = F({ chapter_id: 100, device_id: 'k_kindle', ahead: undefined });
    let plan = planLatest({ position: latest, furthest: F(), device: { id: 'w_boox' }, chapterId: 115, novelId: 7, storage: store });
    assert.equal(plan.offer, true);
    assert.equal(plan.target.chapter_id, 130);
    plan = planLatest({ position: latest, furthest: null, device: { id: 'w_boox' }, chapterId: 115, novelId: 7, storage: store });
    assert.equal(plan.offer, false, 'the latest (behind) is not offered when the server says nothing is further');
    rememberAnswered(store, 7, F());
    plan = planLatest({ position: latest, furthest: F(), device: { id: 'w_boox' }, chapterId: 115, novelId: 7, storage: store });
    assert.equal(plan.offer, false);
});

test('fetchLatestPosition sends where the reader is and passes furthest through', async () => {
    let asked = null;
    const api = async (method, url) => {
        asked = url;
        return { ok: true, data: { position: null, other: null, furthest: { ...F(), url: undefined } } };
    };
    const r = await fetchLatestPosition(api, 7, { chapterId: 115, progress: 27.6 });
    assert.equal(asked, '/api/v1/novels/7/position?chapter=115&progress=28');
    assert.equal(r.furthest.url, '/chapters/130');
    const old = await fetchLatestPosition(async () => ({ ok: true, data: { position: null, other: null } }), 7);
    assert.equal('furthest' in old, false, 'older servers: no key');
});

function harness(answer, here = { chapterId: 115, progress: 28 }) {
    const log = [];
    let bar = false;
    const check = createLatestCheck({
        novelId: 7,
        storage: storage(),
        signal: new AbortController().signal,
        deviceId: () => 'w_boox',
        current: () => here,
        hold: () => () => {},
        goTo: (p) => log.push(['go', p.chapter_id]),
        offer: (p) => { bar = true; log.push(['offer', p.chapter_id]); },
        barOpen: () => bar,
        notify: (text) => log.push(['notify', text]),
        fetchPosition: (opts) => { log.push(['fetch', opts.chapterId, opts.progress]); return Promise.resolve(answer); },
    });
    return { check, log };
}

test('check: "Jump to latest" goes to the furthest even though this device wrote last (the Boox case)', async () => {
    const own = F({ chapter_id: 115, progress: 28, device_id: 'w_boox', ahead: undefined });
    const h = harness({ ok: true, position: own, other: null, furthest: F() });
    assert.equal(await h.check.checkLatestNow({ manual: true }), 'go');
    assert.deepEqual(h.log, [['fetch', 115, 28], ['go', 130]]);
});

test('check: the automatic bar never offers a place behind (the iPhone case)', async () => {
    const boox = F({ chapter_id: 115, progress: 28, device_id: 'w_boox', ahead: undefined });
    const h = harness({ ok: true, position: boox, other: null, furthest: F({ chapter_id: 115, progress: 28, device_id: 'a_boox', ahead: false }) }, { chapterId: 130, progress: 69 });
    assert.equal(await h.check.checkLatestNow(), false);
    const h2 = harness({ ok: true, position: boox, other: null, furthest: F() });
    assert.equal(await h2.check.checkLatestNow(), true);
    assert.deepEqual(h2.log.at(-1), ['offer', 130]);
});
