// ---- Continuous reading: append the next chapter as you reach the end ----
// The next chapter's full page is fetched and only its section and
// #readerState are lifted out; the page's own <script> tags are never
// inserted, so the reader module is not evaluated again by an append.
import { nextReady } from './navigation.js';
import { endBarIds } from './end-bar-logic.js';

const MAX_APPENDED = 15;

export function initContinuous(ctx) {
    const { signal, sections, sectionsEl } = ctx;
    const cta = document.getElementById('nextChapterCta');
    const sentinel = document.getElementById('readerSentinel');
    let inflight = null;
    ctx.autoLoadStopped = false;

    // Resolves once the append (or the decision not to) is done; concurrent
    // callers (sentinel + read-aloud) share the same in-flight load.
    function loadNextInline() {
        if (inflight) return inflight;
        const last = sections[sections.length - 1];
        if (ctx.autoLoadStopped || !last.next || ctx.store.prefs.autoNext !== '1') return Promise.resolve();
        // The next chapter is not downloaded yet: stop at the gap (the footer
        // offers "Mark read" and a check), never skip past it.
        if (!nextReady(last.next)) return Promise.resolve();
        if (sections.length > MAX_APPENDED) { ctx.autoLoadStopped = true; return Promise.resolve(); }
        inflight = appendNext(last).finally(() => { inflight = null; });
        return inflight;
    }
    ctx.loadNextInline = loadNextInline;

    async function appendNext(last) {
        try {
            // Tagged as a background fetch: the server must not record it as
            // the reading position just because we loaded it ahead of the reader.
            const res = await fetch(last.next.url, { headers: { 'Accept': 'text/html', 'X-Novarr-Fetch': 'continuous' } });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            if (signal.aborted) return;
            const nextState = JSON.parse(doc.getElementById('readerState').textContent);
            const fetched = doc.querySelector('.reader-section');
            const content = doc.getElementById('chapterContent');
            if (!nextState.hasContent || !content || !fetched) {
                // Pending chapter — stop auto-loading and leave the CTA as a
                // normal link so its page (with the download button) is reachable.
                ctx.autoLoadStopped = true;
                return;
            }

            const section = document.createElement('section');
            section.className = 'reader-section';
            section.dataset.id = nextState.id;
            section.dataset.words = fetched.dataset.words || '0';
            // Reuse the fetched page's own kicker/title block, so appended
            // chapters carry the same header as the one they were rendered with.
            const head = fetched.querySelector('.reader-head');
            if (head) section.appendChild(head);
            const body = document.createElement('div');
            body.className = 'chapter-content';
            body.innerHTML = content.innerHTML;
            section.appendChild(body);
            sectionsEl.appendChild(section);
            // Its end bar comes along (hidden until a chapter follows it).
            const endBar = doc.querySelector('.reader-endbar');
            if (endBar) sectionsEl.appendChild(endBar);

            const entry = { ...nextState, el: section, words: parseInt(section.dataset.words, 10) || 0 };
            sections.push(entry);
            syncEndBars();
            // Its highlights rode in with its reader state (reader/highlights.js).
            ctx.drawSectionHighlights?.(entry);
            // Read marks for it come from automark.js once it is the chapter
            // being read (its own clock starts then).
        } catch (err) {
            ctx.autoLoadStopped = true; // fall back to the CTA link
        }
    }

    // The chapter that just ended gets its slim end bar ("End of chapter N"
    // + its read control) before the next one's heading.
    function syncEndBars() {
        const shown = new Set(endBarIds(sections));
        sectionsEl.querySelectorAll('.reader-endbar').forEach((bar) => {
            bar.hidden = !shown.has(bar.dataset.endbarFor);
        });
    }

    let sentinelObserver = null;
    if (sentinel && 'IntersectionObserver' in window) {
        sentinelObserver = new IntersectionObserver((entries) => {
            if (entries.some(e => e.isIntersecting)) loadNextInline();
        }, { rootMargin: '600px 0px' });
        sentinelObserver.observe(sentinel);
    }

    ctx.cta = cta;

    return function cleanup() {
        sentinelObserver?.disconnect();
    };
}
