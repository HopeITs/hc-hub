/**
 * The application sidebar (components/desk/side-nav).
 *
 * Desktop: expanded with labels unless the person chose the icon rail. The state lives on
 * <html class="dk-nav-open"> (set before first paint by partials/head from
 * localStorage "hc-nav"), and kept through wire:navigate (which copies the new page's
 * <html> attributes) by the onSwap hook below, so a visit never flashes the other state; the rail's own look hangs on <html class="sidebar-rail">,
 * set in the same breath, so a refresh draws the right one from the first frame. On the rail, hovering a group shows its links in a
 * fly-out beside the rail; hovering a plain link shows its label in a tip.
 * Clicking a group on the rail expands the sidebar and opens that group.
 *
 * Expanded, each group folds open in place; the groups a person opened are
 * remembered (localStorage "hc-nav-groups"), and the group holding the
 * current page always opens. Group keys saved before the sidebar was
 * regrouped (hr_people, hr_leave, hr_recruitment) are read as the new ones.
 *
 * Pins: the star beside a link pins that page to the top of the sidebar
 * (POST nav/pins, stored on the user). The sidebar has no keyboard shortcuts.
 *
 * Below 900px the rail is hidden; the top bar's menu button lays the full
 * sidebar over the page (<html class="dk-nav-mobile">). Esc, the scrim or
 * following a link closes it.
 */

const desktop = () => window.matchMedia('(min-width: 900px)').matches;

/* --sidebar-duration (resources/css/sidebar.css), plus a frame so the column has settled. */
const SlideMs = 440;

/* When the sidebar's inside switches shape: while it is faded out (hc-nav-swap, 30%-42% of the clock). */
const SwapMs = 150;

/** A count drawn as the server draws it (components/desk/side-nav): beside the label, on the icon's corner on the rail. */
function showCount(host, count, extra = '') {
    let badge = host.querySelector(':scope > [data-side-badge]');

    if (count <= 0) {
        badge?.remove();

        return;
    }

    if (! badge) {
        badge = document.createElement('span');
        badge.className = `side-count ${extra}`.trim();
        badge.setAttribute('data-side-badge', '');
        host.append(badge);
    }

    badge.textContent = count > 99 ? '99+' : String(count);
}

function closeMobile() {
    document.documentElement.classList.remove('dk-nav-mobile');
}

const legacyGroups = { hr_people: 'people', hr_leave: 'people', hr_recruitment: 'recruitment' };

function readGroups() {
    try {
        const saved = JSON.parse(localStorage.getItem('hc-nav-groups') ?? '[]');

        if (!Array.isArray(saved)) {
            return [];
        }

        const groups = [...new Set(saved.filter((name) => typeof name === 'string').map((name) => legacyGroups[name] ?? name))];

        if (JSON.stringify(groups) !== JSON.stringify(saved)) {
            try {
                localStorage.setItem('hc-nav-groups', JSON.stringify(groups));
            } catch {
                // Without storage the old keys are simply mapped again next time.
            }
        }

        return groups;
    } catch {
        return [];
    }
}

window.hcSideNavClose = closeMobile;

window.hcSideNavOpenMobile = () => {
    document.documentElement.classList.add('dk-nav-mobile');
};

document.addEventListener('livewire:navigating', closeMobile);

/**
 * wire:navigate copies the new page's <html> attributes over the old ones, class
 * included, and the server never writes the sidebar's state there (partials/head adds
 * it before first paint). So the state is put back right after the swap and before
 * Alpine starts the new sidebar, which reads it: a visit never folds an open sidebar
 * into the rail, or opens the rail.
 */
const NAV_STATE = ['dk-nav-open', 'sidebar-rail'];

document.addEventListener('livewire:navigating', (event) => {
    const root = document.documentElement.classList;
    const kept = NAV_STATE.filter((name) => root.contains(name));

    event.detail?.onSwap?.(() => {
        const after = document.documentElement.classList;
        NAV_STATE.forEach((name) => after.toggle(name, kept.includes(name)));
        after.remove('dk-nav-closing', 'dk-nav-moving');
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && document.documentElement.classList.contains('dk-nav-mobile')) {
        closeMobile();
    }
});

document.addEventListener('alpine:init', () => {
    window.Alpine.store('hcNav', {
        groups: readGroups(),

        isOpen(group) {
            return this.groups.includes(group);
        },

        remember(group, open) {
            this.groups = open ? [...new Set([...this.groups, group])] : this.groups.filter((name) => name !== group);

            try {
                localStorage.setItem('hc-nav-groups', JSON.stringify(this.groups));
            } catch {
                // Without storage the groups simply start closed next time.
            }
        },
    });

    window.Alpine.data('hcSideNav', (config = {}) => ({
        expanded: document.documentElement.classList.contains('dk-nav-open'),
        pins: config.pins ?? [],
        pages: config.pages ?? {},
        context: config.context ?? false,
        tipText: '',
        tipTop: 0,
        tipInset: 0,
        tipSide: 'left',
        fly: null,
        flyStyle: {},
        flyAnchor: null,
        flyTimer: null,
        hideTimer: null,

        // Keep the rail where it was scrolled: wire:navigate re-renders it on every page.
        init() {
            try {
                const saved = Number(sessionStorage.getItem('hc-nav-scroll') ?? 0);

                if (saved > 0) {
                    this.$refs.scroll.scrollTop = saved;
                }
            } catch {
                // Storage may be refused; the rail then starts at the top.
            }

            this.countWaiting();
        },

        /** The Dashboard's number, counted after the page has opened when the one it came with is old. */
        async countWaiting() {
            if (! config.waitingUrl) {
                return;
            }

            try {
                const response = await fetch(config.waitingUrl, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });

                if (! response.ok) {
                    return;
                }

                const { count, label } = await response.json();

                this.$root.querySelectorAll('[data-side-link="dashboard"]').forEach((link) => {
                    showCount(link, count, 'nav-badge');
                    link.querySelector('[data-side-badge]')?.setAttribute('aria-label', label);
                });
            } catch {
                // Offline, or the page was left: the last number stays.
            }
        },

        remember() {
            try {
                sessionStorage.setItem('hc-nav-scroll', String(this.$refs.scroll.scrollTop));
            } catch {
                // Nothing to keep without storage.
            }
        },

        /**
         * Moves the sidebar between rail and full width (user decision 2026-11-11:
         * opening and closing animate). The column's width eases on its own clock (420 ms, sidebar.css) while
         * html.dk-nav-moving is set (desk-shell.css); a page load never has that
         * class, so nothing moves then. The column eases at once (dk-nav-open, or
         * dk-nav-closing until the end); its inside fades out, switches between the
         * full list and the rail at SwapMs while unseen (sidebar-rail), and fades
         * back in (html.dk-nav-swap, user decision 2026-12-21: smooth and easy on the
         * eye). Reduced motion and the narrow-screen overlay switch at once.
         */
        slide() {
            const root = document.documentElement.classList;

            clearTimeout(this.slideTimer);
            clearTimeout(this.swapTimer);
            root.remove('dk-nav-closing', 'dk-nav-swap');

            if (! desktop() || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                root.toggle('sidebar-rail', ! this.expanded);
                root.remove('dk-nav-moving');
                root.toggle('dk-nav-open', this.expanded);

                return;
            }

            // Restart the fade even when pressed again mid-move.
            void document.documentElement.offsetWidth;
            root.add('dk-nav-moving', 'dk-nav-swap');

            if (this.expanded) {
                root.add('dk-nav-open');
            } else {
                root.add('dk-nav-closing');
            }

            // The inside changes shape while it is faded out (sidebar.css hc-nav-swap).
            this.swapTimer = setTimeout(() => root.toggle('sidebar-rail', ! this.expanded), SwapMs);

            this.slideTimer = setTimeout(() => {
                root.toggle('sidebar-rail', ! this.expanded);
                root.toggle('dk-nav-open', this.expanded);
                root.remove('dk-nav-closing', 'dk-nav-moving', 'dk-nav-swap');
                // What waited out the move (the home grid's columns, its charts) lays out once, now.
                window.dispatchEvent(new Event('hc-nav-settled'));
            }, SlideMs);
        },

        /*
         * The unread counts changed in the bell (mark all read, one read, a new
         * arrival): redraw every badge and dot from the fresh per-module counts,
         * since the sidebar itself is only rendered once per page.
         */
        syncCounts(modules) {
            // A link may count several modules ("reports,monthly-reports,donor-reports").
            const countOf = (module) => String(module ?? '')
                .split(',')
                .filter(Boolean)
                .reduce((sum, one) => sum + Number(modules[one] ?? 0), 0);

            this.$root.querySelectorAll('[data-side-module]').forEach((link) => {
                showCount(link, countOf(link.dataset.sideModule), 'nav-badge');
            });

            this.$root.querySelectorAll('[data-side-group-modules]').forEach((toggle) => {
                const total = toggle.dataset.sideGroupModules
                    .split(',')
                    .filter(Boolean)
                    .reduce((sum, module) => sum + countOf(module), 0);

                showCount(toggle.querySelector('span') ?? toggle, total);
            });

            Object.values(this.pages).forEach((page) => {
                page.count = page.module ? countOf(page.module) : 0;
            });
        },

        rail() {
            return ! this.expanded && desktop();
        },

        toggle() {
            this.expanded = ! this.expanded;
            this.untip();
            this.unfly();

            this.slide();

            try {
                localStorage.setItem('hc-nav', this.expanded ? 'open' : 'rail');
            } catch {
                // Private windows may refuse storage; the toggle still works for this page.
            }
        },

        /*
         * A group row opens its links. On the collapsed desktop rail the links
         * have no room, so the click first expands the sidebar, then opens it.
         */
        openGroup(group, name) {
            if (this.rail()) {
                this.toggle();
                group.open = true;
                this.$store.hcNav.remember(name, true);

                return;
            }

            group.open = ! group.open;
            this.$store.hcNav.remember(name, group.open);
        },

        /** One listener for every row's star (partials/side-nav-item). */
        pinFrom(event) {
            const star = event.target instanceof Element ? event.target.closest('[data-side-pin]') : null;

            if (star) {
                event.preventDefault();
                this.pin(star.dataset.sidePin);
            }
        },

        /** Each star as its page stands: pinned or not. The page comes with them drawn; only a change touches one. */
        drawStars() {
            const pins = new Set(this.pins);

            this.$root.querySelectorAll('[data-side-pin]').forEach((star) => {
                const pinned = String(pins.has(star.dataset.sidePin));

                if (star.getAttribute('aria-pressed') !== pinned) {
                    const label = pinned === 'true' ? config.unpinLabel : config.pinLabel;

                    star.setAttribute('aria-pressed', pinned);
                    star.setAttribute('aria-label', label.replace(':page', this.pages[star.dataset.sidePin]?.label ?? ''));
                }
            });
        },

        async pin(route) {
            const was = [...this.pins];
            this.pins = this.pins.includes(route) ? this.pins.filter((name) => name !== route) : [...this.pins, route];

            try {
                const response = await fetch(config.pinUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: JSON.stringify({ route }),
                });

                if (! response.ok) {
                    throw new Error(String(response.status));
                }

                this.pins = (await response.json()).pins ?? this.pins;
            } catch {
                this.pins = was;
            }
        },

        hover(event) {
            const target = event.target instanceof Element ? event.target : null;
            const flyer = target?.closest('[data-fly]');

            clearTimeout(this.hideTimer);

            if (flyer && this.rail()) {
                this.untip();
                clearTimeout(this.flyTimer);
                this.flyTimer = setTimeout(() => this.showFly(flyer.dataset.fly, flyer), this.fly ? 0 : 120);

                return;
            }

            this.tip(event);
        },

        /*
         * The fly-out opens beside the icon it belongs to: its title row lines
         * up with the icon, a pointer on its edge aims at the icon's center,
         * and the icon stays highlighted while it is open. Near the bottom of
         * the screen the panel moves up, and the pointer still finds the icon.
         */
        showFly(name, anchor) {
            const box = anchor.getBoundingClientRect();
            const rtl = document.documentElement.dir === 'rtl';
            const center = box.top + box.height / 2;
            const side = rtl
                ? { right: `${window.innerWidth - box.left + 10}px`, left: 'auto' }
                : { left: `${box.right + 10}px`, right: 'auto' };

            this.flyAnchor?.classList.remove('dk-flying');
            this.flyAnchor = anchor;
            anchor.classList.add('dk-flying');

            // An object, not a string: a string binding replaces the whole style attribute and wipes x-show's display:none on the other fly-outs.
            const place = (height) => {
                const top = Math.max(8, Math.min(center - 26, window.innerHeight - height - 8));

                this.flyStyle = { ...side, top: `${top}px`, '--dk-fly-caret': `${center - top}px` };
            };

            place(0);
            this.fly = name;
            this.$nextTick(() => {
                const panel = this.$root.querySelector(`[data-side-fly="${name}"]`);

                if (panel) {
                    place(panel.offsetHeight);
                }
            });
        },

        keepFly() {
            clearTimeout(this.hideTimer);
        },

        leave() {
            clearTimeout(this.flyTimer);
            this.untip();
            this.hideTimer = setTimeout(() => this.unfly(), 220);
        },

        unfly() {
            this.fly = null;
            this.flyAnchor?.classList.remove('dk-flying');
            this.flyAnchor = null;
        },

        tip(event) {
            const link = event.target instanceof Element ? event.target.closest('[data-label]') : null;

            if (! link || ! this.rail()) {
                this.untip();

                return;
            }

            const box = link.getBoundingClientRect();
            const rtl = document.documentElement.dir === 'rtl';

            this.tipText = link.dataset.label;
            this.tipTop = box.top + box.height / 2;
            this.tipSide = rtl ? 'right' : 'left';
            this.tipInset = rtl ? window.innerWidth - box.left + 10 : box.right + 10;
        },

        untip() {
            this.tipText = '';
        },
    }));
});
