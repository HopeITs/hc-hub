/**
 * Empty panels on My desk fold by themselves (pages/desk/⚡index, components/desk/panel).
 *
 * A panel with nothing to show at all (its x-desk.panel sets data-empty only
 * when no filter or search narrowed it) folds into a small 2×2 tile. Nothing
 * is saved: clicking the tile opens it for this visit only (deskPanel.peek()
 * adds it to the Alpine store `deskFlags.peeked`), and once it holds
 * something it stays open.
 * A folded tile leaves the rows: it is drawn after every open card (CSS order),
 * and the open cards close up their rows (desk-rows.js flush) on screen only.
 * Their saved cells (data-cols / data-rows) are left alone, so a drag, a
 * resize or Done in Customize saves the arrangement the person made.
 *
 * Only this file writes data-folded on the cards, and only when it changes,
 * so watching that attribute cannot loop.
 */

import { flip, layoutOf, panelsIn } from './desk-grid';
import { flush } from './desk-rows';

function setAttr(el, name, value) {
    if (value === null) {
        if (el.hasAttribute(name)) {
            el.removeAttribute(name);
        }
    } else if (el.getAttribute(name) !== value) {
        el.setAttribute(name, value);
    }
}

function setVar(el, name, value) {
    if (el.style.getPropertyValue(name) !== value) {
        el.style.setProperty(name, value);
    }
}

/** How a card is folded: 'empty' or null. Buttons and drop slots never fold. */
function foldOf(card, flags) {
    if (card.classList.contains('dk-tile') || card.classList.contains('dk-drop-slot')) {
        return null;
    }

    // An empty panel folds by itself, unless it was opened for this visit (an empty tile's click).
    return card.hasAttribute('data-empty') && ! flags.peeked.includes(card.dataset.panel) ? 'empty' : null;
}

export function applyFolds() {
    const grid = document.querySelector('[data-desk-grid]');
    const flags = window.Alpine?.store('deskFlags');

    // While a card is carried or pulled, desk-grid.js owns every cell; the folds are laid again once it lets go.
    if (! grid || ! flags || document.documentElement.matches('.dk-moving-doc, .dk-resizing-doc, .dk-dropping')) {
        return;
    }

    const cards = panelsIn(grid);
    const folds = cards.map((card) => foldOf(card, flags));
    const changed = cards.some((card, i) => (card.getAttribute('data-folded') ?? null) !== folds[i]);

    const lay = () => {
        cards.forEach((card, i) => {
            setAttr(card, 'data-folded', folds[i]);
        });

        // The open cards close up their rows on screen; a folded one keeps its saved cells for when it opens again.
        const entries = layoutOf(grid);
        const open = entries.filter((entry, i) => folds[i] === null);
        const shown = new Map(flush(open).map((entry) => [entry.panel, entry]));

        cards.forEach((card) => {
            const cell = shown.get(card.dataset.panel);

            setVar(card, '--span', String(cell ? cell.cols : card.dataset.cols));
            setVar(card, '--rows', String(cell ? cell.rows : card.dataset.rows));
        });
    };

    // A panel folding or opening glides the cards to their new places (desk-grid.js flip); the first lay-out is instant.
    if (changed && grid.dataset.foldsLaid === '1') {
        flip(grid, lay, null);
    } else {
        lay();
    }

    grid.dataset.foldsLaid = '1';
}

let queued = false;

function queueApply() {
    if (queued) {
        return;
    }

    queued = true;
    requestAnimationFrame(() => {
        queued = false;
        applyFolds();
    });
}

let watchers = [];

function watch() {
    watchers.forEach((watcher) => watcher.disconnect());
    watchers = [];

    const grid = document.querySelector('[data-desk-grid]');

    if (! grid || ! window.Alpine) {
        return;
    }

    // Cards added, moved or re-drawn, a panel that became empty or not, or a fold lost to a re-render.
    const cards = new MutationObserver(queueApply);
    cards.observe(grid, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-empty', 'data-folded', 'style'] });
    watchers.push(cards);

    applyFolds();
}

document.addEventListener('alpine:init', () => {
    window.Alpine.store('deskFlags', { peeked: [] });
    window.Alpine.effect(() => {
        // A tile opened for this visit lays the Desk out again.
        void window.Alpine.store('deskFlags').peeked.length;
        queueApply();
    });
});

document.addEventListener('livewire:navigated', watch);

// A drag or a pull ended: once desk-grid.js has let go of the cells, lay the folds again.
['pointerup', 'dragend'].forEach((type) => document.addEventListener(type, () => setTimeout(queueApply, 400)));
