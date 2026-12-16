/**
 * The chat dock's browser side (Modules\Hr\Livewire\Chat\Dock and Window).
 *
 * - Realtime: listens on the person's own channel (chat.user.{id}). A signal
 *   carries ids only; it tells the Livewire components which chat changed,
 *   and they fetch the change from the site.
 * - Fallback: while the realtime connection is down, open chats ask the site
 *   every 3 seconds and the dock every 15, so nothing is missed.
 * - Which tabs are on the bar is remembered in this browser only, so a
 *   refresh brings them back. The server re-checks every id it is handed.
 */

const live = () => window.Echo?.connector?.pusher?.connection?.state === 'connected';

window.hcChatLive = live;

// "Message" beside a person anywhere in the hub (x-hr::chat.message-button):
// the dock opens their private chat as a tab, on top of the page. In the
// capture phase, so the click never also opens the card or row around the
// button. Drawers close themselves on the same window event ('chat-start').
document.addEventListener('click', (event) => {
    const button = event.target instanceof Element && event.target.closest('[data-chat-with]');
    if (!button) return;

    event.preventDefault();
    event.stopPropagation();
    window.Livewire?.dispatch('chat-start', { employeeId: Number(button.dataset.chatWith) });
}, true);

/**
 * Where a menu opens: under its button, or at the pointer. Downwards in the
 * top half of the screen and upwards in the bottom half, so it fits whatever
 * it offers without being measured (x-show reveals its items only after).
 */
function menuPlace(button, point, width) {
    const rect = button?.getBoundingClientRect();
    const x = rect ? rect.left : point.clientX;
    const up = (rect ? rect.top : point.clientY) > window.innerHeight / 2;
    const top = rect ? rect.bottom + 4 : point.clientY;
    const bottom = window.innerHeight - (rect ? rect.top - 4 : point.clientY);

    return {
        // 8px clear of either side.
        left: `clamp(8px, ${x}px, calc(100vw - ${width} - 8px))`,
        top: up ? 'auto' : `${top}px`,
        bottom: up ? `${bottom}px` : 'auto',
    };
}

// ---- notifications on the device (Web Push, PushChatMessage) -------------

// One was clicked while the site is open: the chat opens where one is (on the
// dock, or on the full page) instead of loading the full page.
window.addEventListener('hc-notification-open', (event) => {
    const url = new URL(event.detail.url, window.location.origin);
    const conversationId = Number(url.searchParams.get('c'));

    if (url.pathname.endsWith('/hr/chat') && conversationId && document.querySelector('[data-testid="chat-dock"]')) {
        event.preventDefault();
        window.Livewire.dispatch('chat-open', { conversationId });
    }
});

/** Read here: its notification on this device is done with. */
async function clearNotification(conversationId) {
    const registration = await navigator.serviceWorker?.getRegistration();
    const shown = (await registration?.getNotifications({ tag: `hchub-chat-${conversationId}` })) ?? [];

    shown.forEach((notification) => notification.close());
}

// ---- a phone's keyboard --------------------------------------------------
//
// On a phone a chat fills the screen, and the keyboard covers the bottom of
// it without resizing the page. The part still visible is kept in
// --chat-top and --chat-height, so the composer stays above the keyboard.

const viewport = window.visualViewport;

function fitViewport() {
    const style = document.documentElement.style;

    // Zoomed in by hand: the visible part is a detail, not the screen.
    if (viewport.scale > 1.01) {
        style.removeProperty('--chat-top');
        style.removeProperty('--chat-height');
    } else {
        style.setProperty('--chat-top', `${viewport.offsetTop}px`);
        style.setProperty('--chat-height', `${viewport.height}px`);
    }

    window.dispatchEvent(new Event('chat-viewport'));
}

if (viewport) {
    viewport.addEventListener('resize', fitViewport);
    viewport.addEventListener('scroll', fitViewport);
    fitViewport();
}

// ---- a chat's options (pin, mute, search) --------------------------------
//
// Any [data-chat-options] (a row of the chats list, an open chat's header):
// its ⋮ button, a right-click, or a long press on a phone. The dock holds the
// menu (chat/partials/chat-options), also while it is hidden on the full page.

function openChatOptions(host, button, point) {
    try {
        window.dispatchEvent(new CustomEvent('chat-options', {
            detail: { ...JSON.parse(host.dataset.chatOptions), ...menuPlace(button, point, '14rem') },
        }));
    } catch {
        // No readable options: no menu.
    }
}

const optionsHost = (event) => (event.target instanceof Element ? event.target.closest('[data-chat-options]') : null);

document.addEventListener('click', (event) => {
    const host = optionsHost(event);
    const button = host && event.target.closest('[data-chat-options-button]');

    if (button) {
        // Stopped, or the menu would take this same click for one outside it.
        event.stopPropagation();
        openChatOptions(host, button, event);
    }
}, true);

document.addEventListener('contextmenu', (event) => {
    const host = optionsHost(event);

    if (host) {
        event.preventDefault();
        openChatOptions(host, null, event);
    }
});

let optionsPress = null;
let optionsPressed = false;

document.addEventListener('touchstart', (event) => {
    const host = optionsHost(event);
    clearTimeout(optionsPress);
    optionsPressed = false;

    if (host && event.touches.length === 1) {
        const { clientX, clientY } = event.touches[0];

        optionsPress = setTimeout(() => {
            optionsPressed = true;
            openChatOptions(host, null, { clientX, clientY });
        }, 500);
    }
}, { passive: true });
document.addEventListener('touchmove', () => clearTimeout(optionsPress), { passive: true });
document.addEventListener('touchcancel', () => clearTimeout(optionsPress), { passive: true });
document.addEventListener('touchend', (event) => {
    clearTimeout(optionsPress);

    // The click that follows a long press would open the chat and close the menu.
    if (optionsPressed) {
        event.preventDefault();
        optionsPressed = false;
    }
}, { passive: false });

// A message found by a search: its chat may be open already or be opening
// now, so the jump waits here for that chat's window to take it.
let pendingJump = null;

window.addEventListener('chat-jump', (event) => {
    pendingJump = { ...event.detail, until: Date.now() + 5000 };
    window.dispatchEvent(new Event('chat-jump-waiting'));
});

let subscribed = false;

function subscribe() {
    if (subscribed || !window.Echo || !document.querySelector('meta[name="chat-enabled"]')) {
        return;
    }

    const userId = document.querySelector('meta[name="user-id"]')?.content;

    if (!userId) {
        return;
    }

    subscribed = true;

    window.Echo.private(`chat.user.${userId}`).listen('.chat.updated', (event) => {
        window.Livewire?.dispatch('chat-updated', {
            conversationId: event.conversation_id,
            kind: event.kind,
            by: event.by ?? 0,
        });
    });

    // Who is online now: everyone on this presence channel (ids only).
    window.Echo.join('chat.online')
        .here((users) => {
            online.clear();
            users.forEach((u) => online.add(Number(u.id)));
            applyStatus();
        })
        .joining((user) => {
            online.add(Number(user.id));
            applyStatus();
        })
        .leaving((user) => {
            online.delete(Number(user.id));
            applyStatus();
        });
}

// ---- "New message from …" and the sound --------------------------------

let audio = null;

// Browsers only allow sound after the person has interacted with the page:
// the audio context is made on the first click or key press.
function unlockAudio() {
    if (audio || !window.AudioContext) {
        return;
    }

    try {
        audio = new window.AudioContext();
    } catch {
        audio = null;
    }
}

document.addEventListener('pointerdown', unlockAudio, { once: true, capture: true });
document.addEventListener('keydown', unlockAudio, { once: true, capture: true });

/** A short, soft two-note ping, made in the browser (no sound file). */
function playPing() {
    if (!audio) {
        return;
    }

    try {
        if (audio.state === 'suspended') {
            audio.resume();
        }

        const now = audio.currentTime;

        [[880, 0], [1320, 0.11]].forEach(([frequency, offset]) => {
            const osc = audio.createOscillator();
            const gain = audio.createGain();

            osc.type = 'sine';
            osc.frequency.value = frequency;
            gain.gain.setValueAtTime(0.0001, now + offset);
            gain.gain.exponentialRampToValueAtTime(0.08, now + offset + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + offset + 0.18);
            osc.connect(gain).connect(audio.destination);
            osc.start(now + offset);
            osc.stop(now + offset + 0.2);
        });
    } catch {
        // No sound is better than an error.
    }
}

/** Whether this chat is open and actually in front of the person. */
function chatOnScreen(conversationId) {
    if (document.visibilityState !== 'visible' || !document.hasFocus()) {
        return false;
    }

    return [...document.querySelectorAll(`[data-chat-conversation="${conversationId}"][data-chat-open="1"]`)]
        .some((el) => el.getClientRects().length > 0);
}

let toastRegion = null;

function showChatToast(conversationId, title) {
    if (!toastRegion || !document.body.contains(toastRegion)) {
        toastRegion = document.createElement('div');
        toastRegion.setAttribute('role', 'status');
        toastRegion.setAttribute('aria-live', 'polite');
        toastRegion.dataset.testid = 'chat-toasts';
        toastRegion.className = 'pointer-events-none fixed end-6 top-20 z-[9600] flex w-72 flex-col gap-2';
        document.body.appendChild(toastRegion);
    }

    // One per chat: a newer message replaces the earlier toast.
    toastRegion.querySelector(`[data-chat-toast="${conversationId}"]`)?.remove();

    const toast = document.createElement('button');
    toast.type = 'button';
    toast.dataset.chatToast = String(conversationId);
    toast.className = 'pointer-events-auto flex w-full items-center gap-2.5 rounded-xl border border-line bg-surface-1 px-3 py-2.5 text-start text-sm font-semibold text-ink shadow-overlay hover:bg-surface-2';
    toast.innerHTML = '<svg class="size-4 shrink-0 text-ink-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.5 7.2L4 21l1.8-5.2A8 8 0 1 1 21 12z"/></svg>';

    const text = document.createElement('span');
    text.className = 'min-w-0 flex-1 truncate';
    text.textContent = title; // text, never HTML
    toast.appendChild(text);

    toast.addEventListener('click', () => {
        window.Livewire?.dispatch('chat-open', { conversationId });
        toast.remove();
    });

    toastRegion.prepend(toast);
    [...toastRegion.children].slice(3).forEach((el) => el.remove());
    setTimeout(() => toast.remove(), 5000);
}

// The dock decides whether a message deserves a notice (not one's own, not a
// muted chat) and says whether the sound is on; here it is skipped while that
// chat is open on screen.
window.addEventListener('chat-notify', (event) => {
    const detail = event.detail ?? {};
    const conversationId = Number(detail.conversationId);

    if (!conversationId || chatOnScreen(conversationId)) {
        return;
    }

    showChatToast(conversationId, detail.title ?? '');

    if (detail.sound) {
        playPing();
    }
});

// ---- "typing…" and "online", applied straight to the page ---------------
//
// Plain state plus data- attributes, not Alpine stores: elements Livewire
// renders can be evaluated before a store is registered, and Alpine then
// never looks at them again. Here the state is (re)applied on every change
// and after every Livewire update (a MutationObserver on the page).
//
//   data-chat-online-dot="<userId>"        shown while that person is online
//   data-chat-when-online="<userId>"       shown while online
//   data-chat-when-offline="<userId>"      shown while not online
//   data-chat-when-typing="<chatId>"       shown while someone types there
//   data-chat-when-not-typing="<chatId>"   hidden while someone types there
//   data-chat-typing-name="<chatId>"       filled with who is typing (groups)

/** User ids online now (presence channel chat.online). */
const online = new Set();

/** chatId -> { name, until }: who is typing where; each lasts 4 seconds. */
const typing = new Map();

function isTyping(conversationId) {
    const entry = typing.get(conversationId);

    return Boolean(entry && entry.until > Date.now());
}

function setTyping(conversationId, name) {
    typing.set(conversationId, { name, until: Date.now() + 4000 });
    applyStatus();
    setTimeout(applyStatus, 4100);
}

function clearTyping(conversationId) {
    if (typing.delete(conversationId)) {
        applyStatus();
    }
}

function applyStatus() {
    document.querySelectorAll('[data-chat-online-dot],[data-chat-when-online]').forEach((el) => {
        el.hidden = !online.has(Number(el.dataset.chatOnlineDot ?? el.dataset.chatWhenOnline));
    });
    document.querySelectorAll('[data-chat-when-offline]').forEach((el) => {
        el.hidden = online.has(Number(el.dataset.chatWhenOffline));
    });
    document.querySelectorAll('[data-chat-when-typing]').forEach((el) => {
        el.hidden = !isTyping(Number(el.dataset.chatWhenTyping));
    });
    document.querySelectorAll('[data-chat-when-not-typing]').forEach((el) => {
        el.hidden = isTyping(Number(el.dataset.chatWhenNotTyping));
    });
    document.querySelectorAll('[data-chat-typing-name]').forEach((el) => {
        const entry = typing.get(Number(el.dataset.chatTypingName));
        el.textContent = (el.dataset.template ?? ':name').replace(':name', entry?.name ?? '');
    });
    // Every chat on the page listens for its own "typing…".
    document.querySelectorAll('[data-chat-conversation]').forEach((el) => {
        listenForTyping(Number(el.dataset.chatConversation) || 0);
    });
}

let statusFrame = null;

function scheduleStatus() {
    if (statusFrame) {
        return;
    }

    statusFrame = (window.requestAnimationFrame ?? setTimeout)(() => {
        statusFrame = null;
        applyStatus();
    });
}

// Livewire re-renders put back the server's markup: apply the state again.
if (typeof window !== 'undefined' && window.MutationObserver) {
    const startObserving = () => {
        new MutationObserver(scheduleStatus).observe(document.body, { childList: true, subtree: true });
        scheduleStatus();
    };

    if (document.body) {
        startObserving();
    } else {
        document.addEventListener('DOMContentLoaded', startObserving, { once: true });
    }
}

/**
 * One chat's "typing…" signal, by conversation id: listens on the
 * conversation's private channel. Whispers go browser to browser through
 * Reverb and are never stored.
 */
const typingSubscribed = new Set();

function listenForTyping(conversationId) {
    if (!window.Echo || !conversationId || typingSubscribed.has(conversationId)) {
        return;
    }

    typingSubscribed.add(conversationId);
    window.Echo.private(`chat.conversation.${conversationId}`).listenForWhisper('typing', (event) => {
        setTyping(conversationId, event.name ?? '');
    });
}

// A message from them ends their "typing…" at once.
window.addEventListener('chat-updated', (event) => {
    const detail = event.detail ?? {};

    if (detail.kind === 'message' && detail.conversationId) {
        clearTyping(Number(detail.conversationId));
    }
});

// While typing: at most one whisper every 2.5 seconds per chat. The chat id
// is read from the composer's own wrapper at the moment of typing (Livewire
// may have patched the element to another chat since the page loaded).
const lastWhisper = new Map();

document.addEventListener('input', (event) => {
    const composer = event.target instanceof Element ? event.target.closest('[data-chat-composer]') : null;

    if (!composer || !window.Echo) {
        return;
    }

    const id = Number(composer.closest('[data-chat-conversation]')?.dataset.chatConversation) || 0;

    if (!id || Date.now() - (lastWhisper.get(id) ?? 0) < 2500) {
        return;
    }

    lastWhisper.set(id, Date.now());
    window.Echo.private(`chat.conversation.${id}`).whisper('typing', { name: composer.dataset.chatComposer || '' });
});

function readTabs(key) {
    try {
        const saved = JSON.parse(window.localStorage.getItem(key) || '[]');

        return Array.isArray(saved) ? saved : [];
    } catch {
        return [];
    }
}

function writeTabs(key, tabs) {
    try {
        window.localStorage.setItem(key, JSON.stringify(tabs));
    } catch {
        // Private mode or storage blocked: tabs just won't survive a refresh.
    }
}

/**
 * How much of the page footer is on screen, so the dock (and the assistant
 * button above it) sits on the footer's top line instead of over it. Zero
 * when the footer is scrolled out of view, and on phones (no dock bar there).
 */
function footerLift() {
    if (window.innerWidth < 768) {
        return 0;
    }

    const footer = document.querySelector('[data-desk-footer]');

    if (!footer) {
        return 0;
    }

    return Math.max(0, Math.round(window.innerHeight - footer.getBoundingClientRect().top));
}

let liftFrame = null;

function updateLift() {
    if (liftFrame) {
        return;
    }

    liftFrame = window.requestAnimationFrame(() => {
        liftFrame = null;
        document.documentElement.style.setProperty('--chat-dock-lift', `${footerLift()}px`);
    });
}

/**
 * The chat "back to the dock" asked to keep open over the next navigation;
 * every other chat is minimised when the person goes to another page.
 */
let keepOpenOnNavigate = 0;

const chatDock = (key) => ({
    // On the full chat page the dock steps aside: the page is the chat.
    onPage: false,

    // The open chat options ({ id, pinned, muted, search, left, top, bottom }), or null.
    menu: null,

    openOptions(detail) {
        this.menu = detail;
        this.$nextTick(() =>
            setTimeout(() => this.$refs.options?.querySelector('[role="menuitem"]:not([style*="display: none"])')?.focus({ preventScroll: true }), 50),
        );
    },

    searchIn(conversationId) {
        window.dispatchEvent(new CustomEvent('chat-search', { detail: { conversationId } }));
    },

    init() {
        subscribe();

        try {
            window.hcChatText = JSON.parse(this.$root.dataset.texts || '{}');
        } catch {
            window.hcChatText = {};
        }

        // Tabs slide along the bar as chats open, close and arrive (motion.js).
        this.stopGlide = window.hcMotion.glideItems(this.$refs.bar, '[data-testid="chat-window"]');
        updateLift();
        // The hub scrolls inside .dk-page-scroll, not the window: listen in
        // the capture phase so any scrolling box moves the dock, and watch
        // the page's size so the footer line is followed as content loads.
        document.addEventListener('scroll', updateLift, { passive: true, capture: true });
        window.addEventListener('resize', updateLift, { passive: true });
        this.sizeWatch = new ResizeObserver(updateLift);
        this.watchPage = () => {
            this.sizeWatch.disconnect();
            const page = document.querySelector('[data-desk-footer]')?.parentElement;

            if (page) {
                this.sizeWatch.observe(page);
            }
        };
        this.watchPage();
        document.addEventListener('livewire:navigated', this.watchPage);
        // Shown or hidden by hand rather than with x-show: the dock is a
        // persisted element, and its x-show stopped reacting after
        // wire:navigate, leaving it hidden on the page one came back to.
        const root = this.$root;
        this.checkPage = () => {
            this.onPage = !!document.querySelector('[data-chat-page]');
            root.style.display = this.onPage ? 'none' : '';
            updateLift();
        };
        this.checkPage();
        document.addEventListener('livewire:navigated', this.checkPage);

        // Another page: open chats close down to their tabs.
        this.minimizeOnNavigate = () => {
            const except = keepOpenOnNavigate;
            keepOpenOnNavigate = 0;

            if ((this.$wire.tabs || []).some((t) => t.open && t.id !== except)) {
                this.$wire.minimizeAll(except);
            }
        };
        document.addEventListener('livewire:navigated', this.minimizeOnNavigate);

        const saved = readTabs(key);

        if (saved.length) {
            this.$wire.restore(saved);
        }

        this.poll = setInterval(() => {
            if (!live() && document.visibilityState === 'visible') {
                this.$wire.$refresh();
            }
        }, 15000);
    },

    destroy() {
        clearInterval(this.poll);
        this.stopGlide?.();
        document.removeEventListener('scroll', updateLift, { capture: true });
        window.removeEventListener('resize', updateLift);
        this.sizeWatch?.disconnect();
        document.removeEventListener('livewire:navigated', this.watchPage);
        document.removeEventListener('livewire:navigated', this.checkPage);
        document.removeEventListener('livewire:navigated', this.minimizeOnNavigate);
    },

    save(tabs) {
        writeTabs(key, tabs);
    },

    maximize(url) {
        openFullPage(url);
    },
});

/**
 * The full chats page, remembering where to come back to. A full load, not
 * wire:navigate: on the dashboard the workspace (dashboard/workspace.js)
 * would otherwise open it in its panel over the dashboard.
 */
function openFullPage(url) {
    try {
        window.sessionStorage.setItem('hc-chat-return', window.location.href);
    } catch {
        // Storage blocked: "back" goes to the dashboard instead.
    }

    window.location.assign(url);
}

/** Back from the full page to wherever it was opened from. */
function leaveFullPage(fallbackUrl) {
    let back = fallbackUrl;

    try {
        back = window.sessionStorage.getItem('hc-chat-return') || fallbackUrl;
        window.sessionStorage.removeItem('hc-chat-return');
    } catch {
        // Storage blocked: go to the fallback.
    }

    window.Livewire.navigate(back);
}

window.hcChatLeaveFullPage = leaveFullPage;

/** As many messages as one forward carries (Forward::MAX_MESSAGES). */
const MAX_SELECTED = 100;

const chatWindow = () => ({
    nearBottom: true,

    // Files chosen to send, before sending. Each: { key, file, name, sizeLabel, preview }.
    files: [],
    uploading: false,
    progress: 0,
    uploadError: '',
    dragging: false,

    // The photo shown full size over the page (a URL), or null.
    lightbox: null,

    // The open message menu ({ id, edit, everyone, copy, left, top, bottom }), or null;
    // and the message whose delete question is showing.
    menu: null,
    confirming: null,

    // Selecting messages to forward: on, and the ids picked.
    selecting: false,
    selected: [],

    init() {
        // Not on the full chat page, which is a page, not a window.
        if (this.$root.hasAttribute('data-motion-panel')) {
            window.hcMotion.rise(this.$root);
        }

        this.$nextTick(() => {
            this.toBottom();
            this.takeJump();
        });

        // New messages keep the view at the bottom, unless the person has
        // scrolled up to read older ones.
        this.observer = new MutationObserver(() => {
            if (this.nearBottom) {
                this.toBottom();
            }

            this.markSeen();
        });

        if (this.$refs.scroller) {
            this.observer.observe(this.$refs.scroller, { childList: true, subtree: true });
        }

        this.poll = setInterval(() => {
            if (!live() && document.visibilityState === 'visible') {
                this.$wire.$refresh();
            }
        }, 3000);

        // Coming back to this browser tab reads what arrived meanwhile.
        this.onVisible = () => this.markSeen();
        document.addEventListener('visibilitychange', this.onVisible);
        window.addEventListener('focus', this.onVisible);

        this.markSeen();
        this.$nextTick(() => this.$refs.composer?.focus({ preventScroll: true }));

        // Reply or edit chosen (Window::replyTo / startEdit): the composer, ready.
        const conversationId = Number(this.$root.closest('[data-chat-conversation]')?.dataset.chatConversation) || 0;
        this.onComposerFocus = (event) => {
            if (Number(event.detail?.conversationId) === conversationId) {
                this.focusComposer();
            }
        };
        window.addEventListener('chat-composer-focus', this.onComposerFocus);
        this.onSearch = (event) => {
            if (Number(event.detail?.conversationId) === conversationId && this.onScreen()) {
                this.$wire.openSearch();
            }
        };
        window.addEventListener('chat-search', this.onSearch);
        this.takeJump = () => {
            if (pendingJump?.conversationId !== conversationId || pendingJump.until < Date.now() || !this.onScreen()) {
                return;
            }

            const { messageId } = pendingJump;
            pendingJump = null;
            setTimeout(() => this.jumpTo(messageId), 100);
        };
        window.addEventListener('chat-jump-waiting', this.takeJump);
        // The keyboard opened under the latest messages: keep them in view.
        this.keepBottom = () => this.nearBottom && this.toBottom();
        window.addEventListener('chat-viewport', this.keepBottom);
        this.closeMenu = () => (this.menu = null);
        window.addEventListener('resize', this.closeMenu);
    },

    destroy() {
        this.observer?.disconnect();
        clearInterval(this.poll);
        clearTimeout(this.seenTimer);
        document.removeEventListener('visibilitychange', this.onVisible);
        window.removeEventListener('focus', this.onVisible);
        window.removeEventListener('chat-composer-focus', this.onComposerFocus);
        window.removeEventListener('chat-search', this.onSearch);
        window.removeEventListener('chat-jump-waiting', this.takeJump);
        window.removeEventListener('chat-viewport', this.keepBottom);
        window.removeEventListener('resize', this.closeMenu);
        this.pressCancel();
    },

    // Read only what is actually in front of the person: the chat is open
    // here and this browser tab is visible. Batched, so a burst of updates
    // makes one call.
    markSeen() {
        clearTimeout(this.seenTimer);
        this.seenTimer = setTimeout(() => {
            if (document.visibilityState === 'visible' && this.onScreen()) {
                this.$wire.seen();
                clearNotification(Number(this.$root.closest('[data-chat-conversation]')?.dataset.chatConversation)).catch(() => {});
            }
        }, 400);
    },

    // The dock is hidden on the full chat page, its open chats with it.
    onScreen() {
        return this.$root.getClientRects().length > 0;
    },

    onScroll() {
        const s = this.$refs.scroller;

        this.nearBottom = s.scrollHeight - s.scrollTop - s.clientHeight < 60;
        this.menu = null;
    },

    // ---- a message's menu ------------------------------------------------

    // From the ⋮ button (under it), a right-click or a long press (at the
    // pointer). What it offers comes from the row; the server checks again.
    openMenu(event) {
        const row = event.target.closest('[data-chat-message-id]');

        if (!row || this.selecting) {
            return;
        }

        let info = {};

        try {
            info = JSON.parse(row.dataset.chatMenu || '{}');
        } catch {
            return;
        }

        const button = event.type === 'click' ? event.currentTarget : null;

        this.menu = { ...info, ...menuPlace(button, event, '11rem') };

        this.$nextTick(() =>
            setTimeout(() => this.$refs.menu?.querySelector('[role="menuitem"]:not([style*="display: none"])')?.focus({ preventScroll: true }), 50),
        );
    },

    // A long press on a touch screen. Where the browser sends contextmenu
    // for it too, the same menu just opens once more in the same place.
    pressStart(event) {
        this.pressCancel();

        if (event.touches.length !== 1 || this.selecting) {
            return;
        }

        const { target } = event;
        const { clientX, clientY } = event.touches[0];

        this.pressed = false;
        this.pressTimer = setTimeout(() => {
            this.pressed = true;
            this.openMenu({ type: 'press', target, clientX, clientY });
        }, 500);
    },

    pressCancel() {
        clearTimeout(this.pressTimer);
    },

    // The click that follows a long press would close the menu (or open the photo).
    pressEnd(event) {
        this.pressCancel();

        if (this.pressed) {
            event.preventDefault();
            this.pressed = false;
        }
    },

    // ---- selecting and forwarding ------------------------------------------

    startSelecting(id) {
        this.selected = [id];
        this.selecting = true;
    },

    stopSelecting() {
        this.selecting = false;
        this.selected = [];
    },

    isSelected(id) {
        return this.selected.includes(id);
    },

    // While selecting, a click on a message picks it and does nothing else
    // (no photo, no download, no jump to a quote).
    selectClick(event) {
        if (!this.selecting) {
            return;
        }

        event.stopPropagation();

        const id = Number(event.currentTarget.dataset.chatMessageId);
        const full = !this.isSelected(id) && this.selected.length >= MAX_SELECTED;

        // Its own checkbox turns by itself; undoing that here would leave it wrong.
        if (full || !event.target.matches('input[type="checkbox"]')) {
            event.preventDefault();
        }

        if (!full) {
            this.selected = this.isSelected(id) ? this.selected.filter((x) => x !== id) : [...this.selected, id];
        }
    },

    // "Forward to…" (Modules\Hr\Livewire\Chat\Forward, once in the layout).
    forward(ids) {
        window.Livewire.dispatch('chat-forward', { messageIds: [...ids] });
        this.stopSelecting();
    },

    copyText(id) {
        const text = this.$refs.scroller?.querySelector(`[data-chat-message-id="${id}"] [data-chat-text]`)?.innerText ?? '';

        if (text) {
            navigator.clipboard?.writeText(text).catch(() => {});
        }
    },

    // Go to a message (a reply's quote, the reply/edit bar), loading older
    // history first if it is further back, and mark it for a moment.
    async jumpTo(id) {
        const find = () => this.$refs.scroller?.querySelector(`[data-chat-message-id="${id}"]`);
        let row = find();

        if (!row) {
            this.nearBottom = false;
            await this.$wire.showMessage(id);
            await new Promise((resolve) => this.$nextTick(resolve));
            row = find();
        }

        if (!row) {
            return;
        }

        this.nearBottom = false;
        row.scrollIntoView({ block: 'center', behavior: 'smooth' });

        const bubble = row.querySelector('[data-chat-bubble]');
        bubble?.toggleAttribute('data-chat-found', true);
        setTimeout(() => bubble?.removeAttribute('data-chat-found'), 1400);
    },

    // After Livewire has put the draft in (edit) or the bar above (reply).
    focusComposer() {
        setTimeout(() => {
            const c = this.$refs.composer;

            if (!c) {
                return;
            }

            c.focus({ preventScroll: true });
            c.style.height = 'auto';
            c.style.height = `${Math.min(c.scrollHeight, 120)}px`;
            c.setSelectionRange(c.value.length, c.value.length);
        }, 0);
    },

    toBottom() {
        const s = this.$refs.scroller;

        if (s) {
            s.scrollTop = s.scrollHeight;
        }
    },

    // Keep the message that was at the top in place while older ones load above.
    older() {
        const s = this.$refs.scroller;
        const before = s.scrollHeight - s.scrollTop;

        this.nearBottom = false;
        this.$wire.loadOlder().then(() => {
            this.$nextTick(() => {
                s.scrollTop = s.scrollHeight - before;
            });
        });
    },

    // Maximise: the full chat page on this chat (the dock brings its tabs
    // back from this browser's memory after the full load).
    maximize(url) {
        openFullPage(url);
    },

    // From the full page: the chat goes back on the dock as an open tab, and
    // the person returns to the page they maximised from. The dock is still
    // mounted (hidden) on the full page, so it opens the tab and keeps it
    // across the navigation back.
    backToDock(conversationId, fallbackUrl) {
        keepOpenOnNavigate = conversationId;
        window.Livewire.dispatch('chat-open', { conversationId });
        leaveFullPage(fallbackUrl);
    },

    // Desktop: Enter sends, Shift+Enter is a new line, never while an IME is
    // composing. Phone width: Enter is a new line and the send button sends
    // (a phone keyboard has no Shift+Enter; the button shows only there).
    //
    // Escape leaves an edit or a reply. Up arrow in an empty composer edits
    // one's latest message (desktop).
    keydown(event) {
        if (event.key === 'Escape' && (this.$wire.editingId || this.$wire.replyToId)) {
            event.preventDefault();
            event.stopPropagation();
            this.$wire.editingId ? this.$wire.cancelEdit() : this.$wire.cancelReply();

            return;
        }

        if (window.matchMedia('(max-width: 767px)').matches) {
            return;
        }

        if (event.key === 'ArrowUp' && event.target.value === '' && !this.files.length && !this.$wire.editingId) {
            event.preventDefault();
            this.$wire.editLast();

            return;
        }

        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            this.submit();
        }
    },

    submit() {
        if (this.uploading) {
            return;
        }

        // Editing changes the text only (a photo's caption may become empty).
        if (this.$wire.editingId) {
            this.$wire.send();

            return;
        }

        if (this.files.length) {
            this.upload();

            return;
        }

        if (this.$refs.composer && this.$refs.composer.value.trim() === '') {
            return;
        }

        this.nearBottom = true;
        this.$wire.send();
    },

    // ---- files ---------------------------------------------------------

    form() {
        return this.$root.querySelector('form[data-upload-url]');
    },

    addFiles(list) {
        const form = this.form();

        if (!form || !list || this.$wire.editingId) {
            return;
        }

        const maxBytes = Number(form.dataset.maxBytes) || 0;
        const maxFiles = Number(form.dataset.maxFiles) || 10;

        this.uploadError = '';

        for (const file of Array.from(list)) {
            if (this.files.length >= maxFiles) {
                this.uploadError = window.hcChatText?.tooManyFiles ?? '';
                break;
            }

            if (maxBytes && file.size > maxBytes) {
                this.uploadError = (window.hcChatText?.tooLarge ?? ':name').replace(':name', file.name);
                continue;
            }

            this.files.push({
                key: `${file.name}-${file.size}-${Math.random()}`,
                file,
                name: file.name || 'image.png',
                sizeLabel: sizeLabel(file.size),
                preview: /^image\/(jpeg|png|gif|webp)$/.test(file.type) ? URL.createObjectURL(file) : null,
            });
        }

        this.$nextTick(() => this.$refs.composer?.focus({ preventScroll: true }));
    },

    removeFile(index) {
        const [gone] = this.files.splice(index, 1);

        if (gone?.preview) {
            URL.revokeObjectURL(gone.preview);
        }
    },

    // A pasted image (a screenshot, a copied photo) becomes an attachment.
    pasted(event) {
        const images = Array.from(event.clipboardData?.files ?? []).filter((f) => f.type.startsWith('image/'));

        if (images.length) {
            event.preventDefault();
            this.addFiles(images);
        }
    },

    // Files go to the chat's own endpoint (encrypted on arrival), with the
    // text as their caption, and the progress shown as they go.
    upload() {
        const form = this.form();
        const data = new FormData();

        data.append('body', this.$refs.composer?.value ?? '');

        if (this.$wire.replyToId) {
            data.append('reply_to', this.$wire.replyToId);
        }

        this.files.forEach((item) => data.append('files[]', item.file, item.name));

        this.uploading = true;
        this.progress = 0;
        this.uploadError = '';
        this.nearBottom = true;

        const request = new XMLHttpRequest();
        request.open('POST', form.dataset.uploadUrl);
        request.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]')?.content ?? '');
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        request.upload.onprogress = (event) => {
            if (event.lengthComputable) {
                this.progress = Math.round((event.loaded / event.total) * 100);
            }
        };
        request.onload = () => {
            this.uploading = false;

            if (request.status >= 200 && request.status < 300) {
                this.files.forEach((item) => item.preview && URL.revokeObjectURL(item.preview));
                this.files = [];

                if (this.$refs.composer) {
                    this.$refs.composer.value = '';
                    this.$refs.composer.style.height = 'auto';
                }

                this.$wire.set('draft', '', false);
                this.$wire.cancelReply();

                return;
            }

            let message = window.hcChatText?.uploadFailed ?? '';

            try {
                const body = JSON.parse(request.responseText);
                message = Object.values(body.errors ?? {}).flat()[0] ?? body.message ?? message;
            } catch {
                // Not JSON (e.g. the server refused a request too large): the general message.
            }

            this.uploadError = request.status === 413 ? (window.hcChatText?.tooLargeGeneric ?? message) : message;
        };
        request.onerror = () => {
            this.uploading = false;
            this.uploadError = window.hcChatText?.uploadFailed ?? '';
        };
        request.send(data);
    },
});

/**
 * A group's photo, chosen here and sent to the chat's own endpoint (encrypted
 * on arrival, like chat files): right away for a group there is, or once a new
 * group has been created.
 */
const chatGroupPhoto = () => ({
    file: null,
    preview: null,
    busy: false,
    error: '',

    choose(file) {
        if (this.preview) {
            URL.revokeObjectURL(this.preview);
        }

        this.file = file ?? null;
        this.preview = file ? URL.createObjectURL(file) : null;
    },

    async createGroup() {
        if (this.busy) {
            return;
        }

        this.busy = true;

        try {
            const id = await this.$wire.create();

            if (id && this.file) {
                // This panel is gone by now: a refusal is said in a toast.
                const problem = await sendGroupPhoto(id, this.file);

                if (problem) {
                    window.Flux?.toast({ variant: 'danger', text: problem });
                }
            }
        } finally {
            this.busy = false;
        }
    },

    async replace(id, file) {
        if (!file || this.busy) {
            return;
        }

        this.busy = true;
        this.error = await sendGroupPhoto(id, file);
        this.busy = false;
    },

    destroy() {
        if (this.preview) {
            URL.revokeObjectURL(this.preview);
        }
    },
});

/** Sends the photo; what went wrong, or '' when it is in place. */
async function sendGroupPhoto(conversationId, file) {
    const failed = window.hcChatText?.uploadFailed || 'Error';
    const data = new FormData();
    data.append('photo', file);

    try {
        const response = await fetch((window.hcChatText?.photoUrl ?? '').replace(':id', conversationId), {
            method: 'POST',
            body: data,
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                Accept: 'application/json',
            },
        });

        if (!response.ok) {
            const body = await response.json().catch(() => ({}));

            return Object.values(body.errors ?? {}).flat()[0] ?? failed;
        }
    } catch {
        return failed;
    }

    window.Livewire?.dispatch('chat-updated', { conversationId, kind: 'group', by: 0 });

    return '';
}

function sizeLabel(bytes) {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    if (bytes < 1024 * 1024) {
        return `${Math.round(bytes / 1024)} KB`;
    }

    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

if (typeof window !== 'undefined') {
    const register = () => {
        window.Alpine.data('chatDock', chatDock);
        window.Alpine.data('chatWindow', chatWindow);
        window.Alpine.data('chatGroupPhoto', chatGroupPhoto);
    };

    // On a full load Alpine is there but not started; after wire:navigate it is running.
    if (window.Alpine) {
        register();
    } else {
        document.addEventListener('alpine:init', register);
    }
}
