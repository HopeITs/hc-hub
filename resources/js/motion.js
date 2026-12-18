/**
 * The hub's motion: soft and quick (user decision 2026-12-15).
 *
 * One set of times and one easing for the whole site, the --motion-* and
 * --ease-soft tokens (resources/css/tokens.css), read from there so CSS and
 * JavaScript never disagree. Only opacity and transform move, which the
 * browser animates without laying the page out again. A motion starts with
 * the click and never holds anything back: what opens can be used at once.
 * Anyone who prefers reduced motion gets none of it.
 */
const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** A time token in milliseconds; the build may write 200ms as .2s. */
function time(token) {
    const value = getComputedStyle(document.documentElement).getPropertyValue(token).trim();

    return value.endsWith('ms') ? parseFloat(value) : parseFloat(value) * 1000 || 0;
}

function play(element, keyframes, token, options = {}) {
    if (!element || reduced()) {
        return null;
    }

    const easing = getComputedStyle(document.documentElement).getPropertyValue('--ease-soft').trim() || 'ease-out';

    return element.animate(keyframes, { duration: time(token), easing, ...options });
}

const fadeIn = (element, token = '--motion-base') => play(element, [{ opacity: 0 }, { opacity: 1 }], token);

/* Panels going away: element -> its animation, so one that is asked for again comes back. */
const leaving = new WeakMap();

/** A panel comes up from the bar it belongs to. */
function rise(element) {
    leaving.get(element)?.cancel();
    leaving.delete(element);

    // Open already when the page loaded: nothing was clicked, so nothing moves.
    if (navigator.userActivation && !navigator.userActivation.hasBeenActive) {
        return;
    }

    play(element, [{ opacity: 0, transform: 'translateY(16px) scale(0.98)' }, { opacity: 1, transform: 'none' }], '--motion-panel');
}

/** How long a panel waits for the server to take it away before it is shown again. */
const GiveUpMs = 4000;

/**
 * A panel goes back down at once, before the server has answered; the answer
 * then removes it. If it never does (a failed request), the panel returns.
 */
function sink(element) {
    if (!element || leaving.has(element)) {
        return;
    }

    const animation = play(
        element,
        [
            { opacity: 1, transform: 'none' },
            { opacity: 0, transform: 'translateY(12px) scale(0.98)', visibility: 'hidden' },
        ],
        '--motion-exit',
        { fill: 'forwards' },
    );

    if (!animation) {
        return;
    }

    leaving.set(element, animation);
    setTimeout(() => {
        if (leaving.get(element) === animation) {
            animation.cancel();
            leaving.delete(element);
        }
    }, GiveUpMs);
}

// Any button marked data-motion-close sends its data-motion-panel away.
document.addEventListener(
    'click',
    (event) => {
        if (event.button === 0 && event.target instanceof Element) {
            const button = event.target.closest('[data-motion-close]');

            if (button && !button.disabled) {
                const panel = button.dataset.motionClose ? document.querySelector(button.dataset.motionClose) : button.closest('[data-motion-panel]');

                if (panel && leaving.has(panel)) {
                    rise(panel);
                } else {
                    sink(panel);
                }
            }
        }
    },
    true,
);

/**
 * The items of a bar slide to their new places when one is added, opened or
 * taken away, instead of jumping. Places are measured from the bar's first
 * item, so the bar itself moving (the sidebar opening) is not mistaken for it.
 */
function glideItems(bar, selector) {
    const places = () => {
        const origin = bar.firstElementChild?.offsetLeft ?? 0;

        return new Map([...bar.querySelectorAll(selector)].map((item) => [item, item.offsetLeft - origin]));
    };
    let last = places();

    const observer = new MutationObserver((records) => {
        const now = places();
        const added = new Set(records.flatMap((record) => [...record.addedNodes]));

        // Phones have no bar: an open chat there is fixed to the screen, and moving its box would unfix it.
        if (window.innerWidth >= 768) {
            now.forEach((place, item) => {
                const distance = last.has(item) ? last.get(item) - place : 0;

                if (added.has(item)) {
                    fadeIn(item, '--motion-panel');
                } else if (Math.abs(distance) > 1) {
                    play(item, [{ transform: `translateX(${distance}px)` }, { transform: 'none' }], '--motion-panel');
                }
            });
        }

        last = now;
    });

    observer.observe(bar, { childList: true, subtree: true });

    return () => observer.disconnect();
}

/*
 * Page to page (wire:navigate): the new page's content fades in the moment it
 * is put in place; the sidebar and top bar stand still around it.
 */
document.addEventListener('livewire:navigating', (event) => {
    event.detail?.onSwap?.(() => fadeIn(document.querySelector('[data-page-scroll]')));
});

/* Tabs: the line under the chosen tab slides to it, and the tab's content fades in. */

/* The Desk's open pages (.dk-tabs) have a motion of their own (desk-workspace.css). */
const TabRows = '[role="tablist"]:not(.dk-tabs, .dk-tabs *), .dk-tk-tabs';

const isShown = (element) => element.getClientRects().length > 0;

/** What the tabs switch: the named panel, or else whatever follows the tab row. */
function panelsOf(list, tab) {
    const named = tab?.getAttribute('aria-controls');
    const panel = named ? document.getElementById(named) : null;

    if (panel) {
        return isShown(panel) ? [panel] : [];
    }

    const rest = [];

    for (let next = list.nextElementSibling; next; next = next.nextElementSibling) {
        // A toolbar between the tabs and the list stays put: someone may be typing in it.
        if (isShown(next) && !next.matches('[data-desk-register-bar], ui-modal, script, style')) {
            rest.push(next);
        }
    }

    const panels = rest.filter((element) => element.matches('[role="tabpanel"]'));

    return panels.length ? panels : rest;
}

const Clear = 'rgba(0, 0, 0, 0)';

/** The line under a tab: its bottom border, or (.dk-tk-tabs) its ::after. */
const underline = (tab) => {
    const style = getComputedStyle(tab);
    const size = parseFloat(style.borderBottomWidth) || 0;

    if (size >= 2 && style.borderBottomColor !== Clear) {
        return { size, color: style.borderBottomColor, drawn: 'border' };
    }

    const after = getComputedStyle(tab, '::after');
    const height = parseFloat(after.height) || 0;

    return after.content !== 'none' && after.position === 'absolute' && height >= 2 && height <= 4 && after.backgroundColor !== Clear
        ? { size: height, color: after.backgroundColor, drawn: 'after' }
        : null;
};

function slideUnderline(from, to) {
    // The one left still has its line here: its colour only starts to fade now.
    const line = underline(from);

    if (!line || reduced() || !isShown(from) || !isShown(to)) {
        return;
    }

    const start = from.getBoundingClientRect();
    const end = to.getBoundingClientRect();

    if (Math.abs(start.bottom - end.bottom) > 2) {
        return;
    }

    const bar = document.createElement('i');
    bar.setAttribute('aria-hidden', 'true');
    Object.assign(bar.style, {
        position: 'fixed',
        left: `${end.left}px`,
        top: `${end.bottom - line.size}px`,
        width: `${end.width}px`,
        height: `${line.size}px`,
        background: line.color,
        transformOrigin: '0 0',
        pointerEvents: 'none',
        zIndex: '30',
    });
    document.body.append(bar);

    const onAfter = line.drawn === 'after';
    const still = onAfter ? [{ opacity: 0 }, { opacity: 0 }] : [{ borderBottomColor: 'transparent' }, { borderBottomColor: 'transparent' }];
    [from, to].forEach((tab) => play(tab, still, '--motion-base', onAfter ? { pseudoElement: '::after' } : {}));
    play(bar, [{ transform: `translateX(${start.left - end.left}px) scaleX(${start.width / end.width})` }, { transform: 'none' }], '--motion-base').finished
        .catch(() => {})
        .then(() => bar.remove());
}

/* Tab rows whose content the server is still sending: it fades in when it arrives. */
const waiting = new Set();

const isWired = (tab) => [...tab.attributes].some((attribute) => attribute.name.startsWith('wire:click'));

function tabsChanged(records) {
    const changes = new Map();

    records.forEach(({ target, oldValue, attributeName }) => {
        const list = target.closest(TabRows);
        const chosen = (value) => value === 'true' || value === 'page';
        const selected = chosen(target.getAttribute(attributeName));

        // A first value is the page being set up, not someone changing tab.
        if (!list || oldValue === null || chosen(oldValue) === selected) {
            return;
        }

        const change = changes.get(list) ?? {};
        change[selected ? 'to' : 'from'] = target;
        changes.set(list, change);
    });

    changes.forEach(({ from, to }, list) => {
        if (!from || !to) {
            return;
        }

        slideUnderline(from, to);

        if (isWired(to)) {
            waiting.add(list);
        } else {
            requestAnimationFrame(() => panelsOf(list, to).forEach((panel) => fadeIn(panel)));
        }
    });
}

new MutationObserver(tabsChanged).observe(document.documentElement, {
    subtree: true,
    attributes: true,
    attributeFilter: ['aria-selected', 'aria-current'],
    attributeOldValue: true,
});

document.addEventListener('livewire:init', () => {
    window.Livewire.hook('morphed', ({ el }) => {
        waiting.forEach((list) => {
            if (!list.isConnected) {
                waiting.delete(list);
            } else if (el.contains(list)) {
                waiting.delete(list);
                panelsOf(list, list.querySelector('[aria-selected="true"], [aria-current="page"]')).forEach((panel) => fadeIn(panel));
            }
        });
    });
});

window.hcMotion = { rise, sink, fadeIn, glideItems, time };
