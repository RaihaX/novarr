/**
 * The Settings page (/settings), owner only. Bound per Turbo visit:
 *
 *  - the section navigation (a sticky side list from 992 px, a sideways
 *    strip under the title below that) marks the section in view;
 *  - the save bar shows while the form differs from what the page loaded
 *    with; Discard puts every field back;
 *  - after a failed save the page opens at the section of the first error;
 *  - Show/Hide secret values, the source lists' Select all / Clear all and
 *    filter, the Test buttons, and the Tailscale card (which acts on its own).
 *
 * Decisions in ./settings-logic.js. The routes come from data-* attributes.
 */
import { snapshot, isDirty, currentSection, isAtBottom } from './settings-logic';
import { revealScroll } from './scroll-strip-logic';

let controller = null;
let observers = [];

// Fields the save bar watches: everything the form posts that a person can change.
const SKIP_TYPES = new Set(['hidden', 'submit', 'button', 'reset', 'fieldset', 'object', 'output']);

function watchedFields(form) {
    return [...form.elements].filter((el) => el.name && !SKIP_TYPES.has(el.type));
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

export function initSettings() {
    teardownSettings();
    const form = document.getElementById('settingsForm');
    const tailscale = document.getElementById('tailscaleCard');
    if (!form && !tailscale) return;
    controller = new AbortController();
    const { signal } = controller;

    if (form) {
        initSecretToggles(form, signal);
        initSaveBar(form, signal);
        initTests(form, signal);
    }
    initSectionNav(signal);
    if (tailscale) initTailscale(tailscale, signal);
}

export function teardownSettings() {
    controller?.abort();
    controller = null;
    observers.forEach((o) => o.disconnect());
    observers = [];
}

// ---- Secret fields: Show / Hide ----
function initSecretToggles(form, signal) {
    form.querySelectorAll('.toggle-secret').forEach((btn) => {
        btn.addEventListener('click', () => {
            const input = document.getElementById(btn.dataset.target);
            if (!input) return;
            const hidden = input.type === 'password';
            input.type = hidden ? 'text' : 'password';
            btn.textContent = hidden ? 'Hide' : 'Show';
        }, { signal });
    });
}

// ---- Unsaved changes: the save bar, Discard, Select all / Clear all ----
function initSaveBar(form, signal) {
    const bar = document.getElementById('settingsSaveBar');
    const fields = watchedFields(form);
    const loaded = snapshot(fields);

    const update = () => {
        const dirty = isDirty(loaded, snapshot(fields));
        if (bar) bar.hidden = !dirty;
        // The page keeps room under its last field while the bar shows.
        document.body.classList.toggle('settings-unsaved', dirty);
    };

    form.addEventListener('input', update, { signal });
    form.addEventListener('change', update, { signal });

    bar?.querySelector('[data-settings-discard]')?.addEventListener('click', () => {
        fields.forEach((el, i) => {
            if (el.type === 'checkbox' || el.type === 'radio') el.checked = loaded[i];
            else el.value = loaded[i];
        });
        update();
    }, { signal });

    // "Sources when adding": Select all / Clear all and the filter box, per group.
    form.querySelectorAll('.discover-source-group').forEach((group) => {
        const rows = () => group.querySelectorAll('.discover-source-row');
        group.querySelectorAll('[data-ds-all]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const on = btn.dataset.dsAll === '1';
                rows().forEach((row) => { row.querySelector('input[type="checkbox"]').checked = on; });
                update();
            }, { signal });
        });
        const filter = group.querySelector('[data-ds-filter]');
        filter?.addEventListener('input', () => {
            const needle = filter.value.trim().toLowerCase();
            rows().forEach((row) => row.classList.toggle('d-none', needle !== '' && !row.dataset.dsText.includes(needle)));
        }, { signal });
    });

    update();
}

// ---- Test buttons: they send what the form holds now, saved or not ----
function initTests(form, signal) {
    form.querySelectorAll('[data-settings-test]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const body = {};
            const sends = btn.dataset.sends;
            if (sends) body[sends] = document.getElementById(sends)?.value ?? '';

            const original = btn.textContent;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Testing…';
            try {
                const response = await fetch(btn.dataset.settingsTest, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify(body),
                });
                const data = await response.json();
                window.Novarr?.showToast(data.message, data.success ? 'success' : 'danger');
            } catch (err) {
                window.Novarr?.showToast('Error: ' + err.message, 'danger');
            } finally {
                btn.disabled = false;
                btn.textContent = original;
            }
        }, { signal });
    });
}

// ---- Section navigation ----
function initSectionNav(signal) {
    const sections = [...document.querySelectorAll('[data-settings-section]')].filter((s) => s.id);
    const links = [...document.querySelectorAll('[data-settings-nav] a[href^="#"]')];
    if (!sections.length || !links.length) return;

    let preferred = null;
    let current = null;

    // Just under the sticky top bar: where a section's heading lands.
    const line = () => (document.querySelector('.navbar')?.getBoundingClientRect().bottom || 0) + 16;

    const mark = (id) => {
        if (id === current) return;
        current = id;
        links.forEach((a) => {
            if (a.hash === '#' + id) a.setAttribute('aria-current', 'true');
            else a.removeAttribute('aria-current');
        });
        // The strip keeps its current link in view.
        document.querySelectorAll('[data-settings-nav][data-scroll-strip]').forEach((strip) => {
            const a = strip.querySelector('[aria-current]');
            if (!a || !strip.clientWidth) return;
            strip.scrollLeft = revealScroll(a.offsetLeft, a.offsetWidth, strip.scrollLeft, strip.clientWidth, strip.scrollWidth);
        });
    };

    const recompute = () => {
        const h = window.innerHeight;
        mark(currentSection(
            sections.map((s) => {
                const r = s.getBoundingClientRect();
                return { id: s.id, top: r.top, bottom: r.bottom };
            }),
            {
                line: line(),
                viewportHeight: h,
                atBottom: isAtBottom(window.scrollY, h, document.documentElement.scrollHeight),
                preferred,
            },
        ));
    };

    // A link used: its section is current while any of it is in view, until
    // the reader scrolls on their own.
    links.forEach((a) => a.addEventListener('click', () => {
        preferred = a.hash.slice(1);
        mark(preferred);
    }, { signal }));
    const letGo = () => { preferred = null; };
    ['wheel', 'touchstart'].forEach((type) => window.addEventListener(type, letGo, { passive: true, signal }));
    window.addEventListener('keydown', (e) => {
        if (['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End', ' '].includes(e.key)) letGo();
    }, { signal });

    // A thin band at the line sees a heading cross it; the whole window sees
    // the last sections come fully into view at the end of the page.
    const observe = () => {
        observers.forEach((o) => o.disconnect());
        const top = Math.round(line());
        const band = new IntersectionObserver(recompute, {
            rootMargin: `-${top}px 0px -${Math.max(0, window.innerHeight - top - 1)}px 0px`,
        });
        const whole = new IntersectionObserver(recompute, { threshold: [0, 1] });
        sections.forEach((s) => { band.observe(s); whole.observe(s); });
        observers = [band, whole];
    };
    if ('IntersectionObserver' in window) {
        observe();
        window.addEventListener('resize', observe, { passive: true, signal });
    }
    // A smooth scroll can cross the last threshold before it stops (the end
    // of the page is no crossing): look again where it stopped.
    if ('onscrollend' in window) {
        window.addEventListener('scrollend', recompute, { passive: true, signal });
    } else {
        let queued = false;
        window.addEventListener('scroll', () => {
            if (queued) return;
            queued = true;
            setTimeout(() => { queued = false; if (!signal.aborted) recompute(); }, 150);
        }, { passive: true, signal });
    }

    // Back with errors: open at the section of the first one (the summary
    // above the form still says how many and links to it).
    const invalid = document.querySelector('#settingsForm [aria-invalid="true"]');
    const errorSection = invalid?.closest('[data-settings-section]');
    const hashSection = location.hash && sections.find((s) => '#' + s.id === location.hash);
    if (errorSection) {
        preferred = errorSection.id;
        requestAnimationFrame(() => {
            if (!signal.aborted) errorSection.scrollIntoView({ block: 'start', behavior: 'instant' });
        });
    } else if (hashSection) {
        preferred = hashSection.id;
    }
    recompute();
}

// ---- Tailscale (acts on its own, outside the form) ----
function initTailscale(card, signal) {
    const badge = document.getElementById('tsBadge');
    const show = (id, on) => document.getElementById(id)?.classList.toggle('d-none', !on);
    const { statusUrl, serveUrl, funnelUrl, funnelConfirm } = card.dataset;

    async function load() {
        try {
            const res = await fetch(statusUrl, { headers: { Accept: 'application/json' }, signal });
            const d = await res.json();
            if (signal.aborted) return;
            show('tsLoading', false);

            if (!d.available) {
                show('tsUnavailable', true);
                show('tsConnected', false);
                document.getElementById('tsReason').textContent = d.reason || '';
                badge.className = 'badge badge-paused';
                badge.textContent = 'Not connected';
                window.Novarr?.setFunnelState?.(false);
                return;
            }

            show('tsUnavailable', false);
            show('tsConnected', true);

            const running = d.backend === 'Running';
            badge.className = 'badge ' + (running ? 'badge-active' : 'badge-attention');
            badge.textContent = running ? 'Connected' : (d.backend || 'Unknown');

            document.getElementById('tsHostname').textContent = d.hostname || '—';
            document.getElementById('tsIp').textContent = (d.ips || []).join(', ') || '—';

            const urlEl = document.getElementById('tsUrl');
            if (d.url) {
                urlEl.innerHTML = '';
                const a = document.createElement('a');
                a.href = d.url; a.target = '_blank'; a.rel = 'noopener'; a.textContent = d.url;
                urlEl.appendChild(a);
            } else {
                urlEl.textContent = '—';
            }

            document.getElementById('tsServe').checked = !!d.serve;
            document.getElementById('tsFunnel').checked = !!d.funnel;
            window.Novarr?.setFunnelState?.(!!d.funnel);
        } catch (err) {
            if (signal.aborted) return;
            show('tsLoading', false);
            show('tsUnavailable', true);
            document.getElementById('tsReason').textContent = 'Error: ' + err.message;
        }
    }

    async function toggle(checkbox, url) {
        checkbox.disabled = true;
        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify({ enable: checkbox.checked }),
            });
            const d = await res.json();
            window.Novarr?.showToast(d.message, d.success ? 'success' : 'danger');
            if (!d.success) checkbox.checked = !checkbox.checked;   // revert
        } catch (err) {
            checkbox.checked = !checkbox.checked;
            window.Novarr?.showToast('Error: ' + err.message, 'danger');
        } finally {
            checkbox.disabled = false;
            if (!signal.aborted) load();
        }
    }

    document.getElementById('tsServe')?.addEventListener('change', (e) => toggle(e.target, serveUrl), { signal });
    // Enabling Funnel needs an explicit confirmation; disabling never does.
    document.getElementById('tsFunnel')?.addEventListener('change', async (e) => {
        const checkbox = e.target;
        if (checkbox.checked) {
            checkbox.checked = false;   // stays off unless confirmed
            const ok = await window.Novarr.confirmDialog(
                funnelConfirm,
                { title: 'Expose Novarr publicly?', confirmText: 'Turn on Funnel', cancelText: 'Keep private', danger: true },
            );
            if (!ok) return;
            checkbox.checked = true;
        }
        toggle(checkbox, funnelUrl);
    }, { signal });

    load();
}
