/**
 * Has the reader moved by their own hand since the page opened: scrolled, or
 * turned a page? A look-up (`?lookup=1`) marks its chapter read only after
 * that: its end being on screen when it opens, or once the page has scrolled
 * itself to the passage, is not reading it. Used by both readers
 * (reader/automark.js, manga-reader/index.js).
 *
 * A scroll event does not say who scrolled, so one counts only shortly after
 * the reader's own input (wheel, touch, a scrolling key, the scrollbar).
 */
import { isTypingTarget } from './shortcuts.js';

/** A scroll this soon after the reader's input is theirs. */
export const HAND_SCROLL_MS = 1000;

const SCROLL_KEYS = ['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End', ' ', 'Spacebar'];

/** Does this keydown scroll the page (not type, nor press the focused button)? */
export function isScrollKey(e) {
    if (!SCROLL_KEYS.includes(e.key) || isTypingTarget(e.target)) return false;
    return !((e.key === ' ' || e.key === 'Spacebar') && e.target?.closest?.('button, summary, [role="button"]'));
}

/** The decision, no DOM. `now` returns milliseconds. */
export function createHandMoves(now = () => Date.now()) {
    let moved = false;
    let inputAt = null;
    return {
        /** The reader used something that scrolls. */
        input() { inputAt = now(); },
        /** The page scrolled, whoever did it. */
        scrolled() { if (inputAt !== null && now() - inputAt <= HAND_SCROLL_MS) moved = true; },
        /** The reader certainly moved: a page turn, the scrollbar. */
        note() { moved = true; },
        get moved() { return moved; },
    };
}

/**
 * Feed `hand` from `target`: the document, or an element that scrolls.
 * `onMove` runs on each of its scrolls once the reader has moved.
 */
export function watchHandMoves(target, hand, { signal, onMove = () => {} }) {
    const scroller = target.documentElement ?? target;
    const opts = { passive: true, signal };
    target.addEventListener('wheel', (e) => { if (!e.ctrlKey) hand.input(); }, opts);   // ctrl + wheel zooms
    target.addEventListener('touchmove', () => hand.input(), opts);
    target.addEventListener('keydown', (e) => { if (isScrollKey(e)) hand.input(); }, opts);
    target.addEventListener('pointerdown', (e) => {
        // On the scrollbar: right of the content box of the scroller itself.
        if (e.target === scroller && e.clientX - scroller.getBoundingClientRect().left >= scroller.clientWidth) hand.note();
    }, opts);
    target.addEventListener('scroll', () => {
        hand.scrolled();
        if (hand.moved) onMove();
    }, opts);
}
