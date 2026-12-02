/**
 * The Desk's one Undo toast (pages/desk/⚡index). Three things can be undone for a few seconds, and only the
 * latest one is offered:
 *  - removed: a panel taken off the Desk (x-desk.panel's menu, dk-panel-removed) comes back where it was;
 *  - applied: a ready layout put on the Desk (desk-customize.js, dk-layout-applied) gives way to what was there;
 *  - placed:  something put on the Desk or in Quick access (ArrangesPanels, dk-item-placed) is taken off again.
 * `texts` holds each kind's sentence with __X__ standing for the item's title.
 */
const kinds = {
    removed: { ms: 6000, undo: ($wire, d) => $wire.undoRemove(d.panel, d.position, d.size, d.cols ?? null, d.rows ?? null) },
    applied: { ms: 8000, undo: ($wire, d) => $wire.saveLayout(d.previous) },
    placed: { ms: 5000, undo: ($wire, d) => (d.quick ? $wire.removeQuickItem(d.panel) : $wire.removePanel(d.panel)) },
};

document.addEventListener('alpine:init', () => {
    window.Alpine.data('deskUndo', (texts) => ({
        undo: null,
        timer: null,

        /** Offer the Undo of one change, replacing any earlier offer. */
        offer(kind, detail) {
            clearTimeout(this.timer);
            this.undo = { kind, detail, ms: kinds[kind].ms, at: Date.now() };
            this.timer = setTimeout(() => this.close(), kinds[kind].ms);

            if (kind === 'placed') {
                this.$nextTick(() => document.getElementById('dk-panel-' + detail.panel)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }));
            }
        },

        text() {
            if (! this.undo) {
                return '';
            }

            const d = this.undo.detail;
            const key = this.undo.kind === 'placed' && d.quick ? 'quick' : this.undo.kind;

            return texts[key].replace('__X__', d.title ?? '');
        },

        run() {
            if (this.undo) {
                kinds[this.undo.kind].undo(this.$wire, this.undo.detail);
            }

            this.close();
        },

        close() {
            clearTimeout(this.timer);
            this.undo = null;
        },
    }));
});
