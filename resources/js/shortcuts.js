/**
 * hc-hr's keyboard shortcuts (UI unification phase 3, x-ui.keyboard-shortcuts): "?" opens the list,
 * "g" then a letter opens a page. Ported from hc-hr's resources/js/shortcuts-guard.js and commands.js.
 *
 * A key is left alone while someone types (fields, selects, editable text), when held down, with
 * Ctrl/Cmd/Alt (the browser's and the system's), and inside dialogs, menus and list boxes, whose keys
 * are their own. With an Arabic layout the G key types «ل» and "?" types «؟»: the physical key decides.
 *
 * A page open in a Desk tab is a frame with no list of its own: its keys travel to the page around it
 * (a hcShortcut message, like the Ctrl+K the tab already hands on), which runs them as its own.
 */

/** "g" then the letter must come within this many milliseconds. */
export const SEQUENCE_TIMEOUT = 1500;

const IDLE = Object.freeze({ pending: false, at: 0 });
const FIELDS = new Set(['INPUT', 'TEXTAREA', 'SELECT']);
const WIDGET_ROLES = new Set(['dialog', 'alertdialog', 'menu', 'menubar', 'listbox', 'combobox', 'application']);
const MODIFIER_KEYS = new Set(['Shift', 'Control', 'Alt', 'AltGraph', 'Meta', 'CapsLock', 'Fn', 'OS']);

function* selfAndAncestors(element) {
    for (let node = element; node && node.nodeType === 1; node = node.parentElement) {
        yield node;
    }
}

function isTypingTarget(element) {
    for (const node of selfAndAncestors(element)) {
        if (FIELDS.has(node.tagName) || node.isContentEditable === true) {
            return true;
        }

        const editable = node.getAttribute?.('contenteditable');

        if (editable !== null && editable !== undefined && editable.toLowerCase() !== 'false') {
            return true;
        }
    }

    return false;
}

function isInsideWidget(element) {
    for (const node of selfAndAncestors(element)) {
        if (WIDGET_ROLES.has(node.getAttribute?.('role')) || node.getAttribute?.('aria-modal') === 'true') {
            return true;
        }
    }

    return false;
}

function shouldIgnore(event) {
    if (! event || event.defaultPrevented || event.isComposing || event.repeat || MODIFIER_KEYS.has(event.key)) {
        return true;
    }

    if (event.ctrlKey || event.metaKey || event.altKey) {
        return true;
    }

    return isTypingTarget(event.target) || isInsideWidget(event.target);
}

/** The latin letter a key stands for, or null; Shift (capitals) is not a shortcut. */
function letterOf(event) {
    if (event.shiftKey) {
        return null;
    }

    const key = String(event.key ?? '');

    if (/^[a-z]$/i.test(key)) {
        return key.toLowerCase();
    }

    const physical = /^Key([A-Z])$/.exec(String(event.code ?? ''));

    return physical && key.length === 1 ? physical[1].toLowerCase() : null;
}

/** One key of "g then a letter": the next state and, once a pair is complete, the letter after "g". */
function step(state, letter, now) {
    const waiting = state.pending && now - state.at <= SEQUENCE_TIMEOUT;

    if (waiting && letter && letter !== 'g') {
        return { state: IDLE, go: letter };
    }

    if (letter === 'g') {
        return { state: { pending: true, at: now }, go: null };
    }

    return { state: IDLE, go: null };
}

const isSheetKey = (key) => key === '?' || key === '؟';

if (document.body?.hasAttribute('data-desk-tab-page') && window.parent !== window) {
    document.addEventListener('keydown', (event) => {
        if (shouldIgnore(event) || ! (isSheetKey(event.key) || letterOf(event))) {
            return;
        }

        window.parent.postMessage({ hcShortcut: { key: event.key, code: event.code, shiftKey: event.shiftKey } }, window.location.origin);
    });
}

window.addEventListener('message', (event) => {
    if (event.origin === window.location.origin && event.data?.hcShortcut) {
        window.dispatchEvent(new CustomEvent('hc-shortcut-key', { detail: event.data.hcShortcut }));
    }
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('keyboardShortcuts', (goTo = {}) => ({
        open: false,
        sequence: IDLE,

        onKey(event) {
            if (this.open || shouldIgnore(event)) {
                return;
            }

            this.press(event);
        },

        /** A key from a page in a Desk tab, already checked there. */
        onForwarded(key) {
            if (! this.open) {
                this.press({ ...key, preventDefault() {} });
            }
        },

        press(event) {
            if (isSheetKey(event.key)) {
                event.preventDefault();
                this.show();

                return;
            }

            const { state, go } = step(this.sequence, letterOf(event), Date.now());
            this.sequence = state;

            if (go && goTo[go]) {
                event.preventDefault();
                window.Livewire?.navigate ? window.Livewire.navigate(goTo[go]) : window.location.assign(goTo[go]);
            }
        },

        show() {
            this.sequence = IDLE;
            this.open = true;
        },

        close() {
            this.open = false;
        },
    }));
});
