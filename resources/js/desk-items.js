/**
 * "Add to desk" (App\Http\Controllers\ToggleDeskItemController): show a page,
 * a page card, a button or a "New …" action as a tile on the home screen
 * (App\Support\Home\HomeLayout, the person's layout for their role) from
 * wherever the person is, or take it off. window.hcDeskItems is the one way in:
 *  - toggle({ item | route | url, placed? }) asks the server, then tells the
 *    home screen to read itself again (in this window directly; from a Desk
 *    tab through the Desk around it, resources/js/desk-tabs.js);
 *  - place(route) puts a page on the home screen from the sidebar's "+";
 *  - placeItem(id) does the same for one item by id (the Ask bar).
 * On the home screen itself place and placeItem go through the grid
 * (home-screen.js pinPage, event hc-home-pin), so the layout it keeps in the
 * browser stays the one saved; anywhere else through the server.
 *
 * hcAddToDesk is the button in a page's header (x-desk.add-to-desk).
 */

/** What stands for each page on the home screen (route => tile key), shipped with it; empty elsewhere. */
export function homeRoutes() {
    try {
        return JSON.parse(document.querySelector('[data-home-routes]')?.textContent ?? '{}');
    } catch {
        return {};
    }
}

function onHomeScreen() {
    return Boolean(document.querySelector('.hc-home-screen'));
}

/** On the home screen: the grid shows the tile itself, as a drop would. */
function pinHere(item) {
    window.dispatchEvent(new CustomEvent('hc-home-pin', { detail: { key: item } }));
    window.dispatchEvent(new CustomEvent('dk-desk-changed', { detail: { item, placed: true, local: true } }));

    return { item, placed: true };
}

async function send(payload) {
    const endpoint = document.querySelector('meta[name="desk-items-url"]')?.content;

    if (! endpoint) {
        throw new Error('Add to desk is not available here.');
    }

    const response = await fetch(endpoint, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        },
        body: JSON.stringify(payload),
    });

    if (! response.ok) {
        throw new Error(String(response.status));
    }

    const result = await response.json();

    window.dispatchEvent(new CustomEvent('dk-desk-changed', { detail: result }));

    try {
        if (window.top !== window.self && window.parent.location.origin === window.location.origin) {
            window.parent.postMessage({ hcTab: 'desk-changed' }, window.location.origin);
        }
    } catch {
        // Not inside the Desk: nothing to tell.
    }

    return result;
}

async function place(route) {
    const item = onHomeScreen() ? homeRoutes()[route] : null;

    return item ? pinHere(item) : send({ route, placed: true });
}

/** Put one item (panel, page card or button) on the home screen: there through the grid, elsewhere through the server. */
async function placeItem(item) {
    return onHomeScreen() ? pinHere(item) : send({ item, placed: true });
}

window.hcDeskItems = { toggle: send, place, placeItem };

document.addEventListener('alpine:init', () => {
    window.Alpine.data('hcAddToDesk', (config) => ({
        placed: config.placed,
        open: false,
        busy: false,
        failed: false,
        said: '',

        isOn(id) {
            return this.placed.includes(id);
        },

        async set(id, on = ! this.isOn(id)) {
            if (this.busy) {
                return;
            }

            this.busy = true;
            this.failed = false;

            // Adding flies a copy of the button into the sidebar's Dashboard link, as in hc-hr (fly-to-dashboard.js).
            if (on) {
                window.hcFlyToDashboard?.(this.$root.querySelector('[data-add-to-desk-main]'));
            }

            try {
                const result = await send({ item: id, placed: on });

                this.placed = result.placed ? [...new Set([...this.placed, result.item])] : this.placed.filter((each) => each !== result.item);
                this.said = (result.placed ? config.texts.added : config.texts.removed).replace('__I__', result.title);
            } catch {
                this.failed = true;
                this.said = config.texts.failed;
            } finally {
                this.busy = false;
            }
        },
    }));
});
