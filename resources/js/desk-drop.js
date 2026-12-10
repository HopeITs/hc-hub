/**
 * Drag a page from the sidebar onto the home screen (pages/desk/⚡index).
 * The page lands as whatever stands for it there (Panels::itemForRoute, read
 * from the page's data-home-routes): its hand-made panel, its page card, or
 * else a button that opens it. This file only labels the drag: it puts the
 * tile key in application/x-hc-page, and the home screen's own drop handler
 * (resources/js/home/home-screen.js pinPage) shows the tile, or brings it
 * into view when it is shown already, and saves the layout. Nothing here
 * touches the grid, so a drop is handled once.
 *
 * Dropped on the tab bar (shown while carrying, even with no tab open) or on
 * the page in front, the page opens as a tab instead (desk-tabs.js); a
 * sidebar page with nothing to stand for it on the home screen can still be
 * dropped there. A page or "New ..." action carried out of the Ask bar
 * (data-ask-carry) drops the same way on the tab bar. While it is carried the
 * palette steps aside so the tab bar can be seen.
 *
 * HTML drag and drop has no touch support: the "+" beside each sidebar link
 * (x-desk.side-add) and every page's "Add to desk" do the same by tap or key.
 */

import { homeRoutes } from './desk-items';

const pageType = 'application/x-hc-page';
let drag = null;

function cleanUp() {
    if (! drag) {
        return;
    }

    document.documentElement.classList.remove('dk-carrying');
    // A frame later: a drop closes the palette first, so it never flashes back in between.
    requestAnimationFrame(() => document.documentElement.classList.remove('dk-carry-ask'));
    document.querySelector('[data-desk-tabs]')?.classList.remove('dk-tabs-droppable', 'dk-tabs-over');
    drag = null;
}

/** The tab bar, or the page in front under it: dropping there opens a tab. */
function overTabs(target) {
    return target.closest('.dk-tabs-bar, [data-desk-tabframes]');
}

/** Something carried out of the Ask bar: { key, kind, href, label, icon }. */
function askCarry(event) {
    const row = event.target instanceof Element ? event.target.closest('[data-ask-carry]') : null;

    try {
        return row ? JSON.parse(row.dataset.askCarry) : null;
    } catch {
        return null;
    }
}

/** A chip with the item's name rides under the pointer instead of the link's own picture. */
function chipFor(event, title) {
    const chip = document.createElement('div');

    chip.className = 'dk-drag-chip dk-scope';
    chip.textContent = title;
    document.body.append(chip);
    event.dataTransfer.setDragImage(chip, 18, 18);
    setTimeout(() => chip.remove(), 0);
}

// Registered when the app loads, so it runs before the home screen's own dragstart listener: the key is in by then.
document.addEventListener('dragstart', (event) => {
    const tabs = document.querySelector('[data-desk-tabs]');

    if (! tabs || ! event.dataTransfer || ! (event.target instanceof Element)) {
        return;
    }

    const carried = askCarry(event);

    if (carried) {
        event.dataTransfer.effectAllowed = 'copyLink';
        event.dataTransfer.setData('text/uri-list', carried.href);
        event.dataTransfer.setData('text/plain', carried.href);
        chipFor(event, carried.label);
        drag = { source: 'ask', href: carried.href };
        tabs.classList.add('dk-tabs-droppable');
        // A moment later, so the browser has taken its drag picture before the palette steps aside.
        setTimeout(() => drag && document.documentElement.classList.add('dk-carrying', 'dk-carry-ask'), 0);

        return;
    }

    const link = event.target.closest('[data-desk-route]');

    if (! link) {
        return;
    }

    // A page with nothing to stand for it on the home screen can still be opened as a tab.
    const item = homeRoutes()[link.dataset.deskRoute] ?? null;

    event.dataTransfer.effectAllowed = 'copyLink';
    event.dataTransfer.setData('text/uri-list', link.href);
    event.dataTransfer.setData('text/plain', link.href);

    if (item) {
        event.dataTransfer.setData(pageType, item);
    }

    chipFor(event, link.textContent.trim());
    drag = { source: 'side', href: link.href };
    document.documentElement.classList.add('dk-carrying');
    tabs.classList.add('dk-tabs-droppable');
});

document.addEventListener('dragover', (event) => {
    if (! drag || ! (event.target instanceof Element)) {
        return;
    }

    const tabs = document.querySelector('[data-desk-tabs]');

    if (overTabs(event.target)) {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'link';
        tabs?.classList.add('dk-tabs-over');

        return;
    }

    tabs?.classList.remove('dk-tabs-over');
});

document.addEventListener('drop', (event) => {
    if (! drag || ! (event.target instanceof Element)) {
        return;
    }

    if (overTabs(event.target)) {
        event.preventDefault();
        window.hcDeskTabs?.open(drag.href);

        if (drag.source === 'ask') {
            window.dispatchEvent(new CustomEvent('dk-ask-close'));
        }
    }

    // Anywhere else the home screen takes a sidebar page itself (home-screen.js).
    cleanUp();
});

document.addEventListener('dragend', cleanUp);
