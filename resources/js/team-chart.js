/**
 * The team chart canvas (modules/Hr pages/positions/⚡team): drag to pan with a
 * little inertia, the wheel pans, Ctrl/Cmd + wheel zooms toward the pointer,
 * zoom buttons, Fit to screen, Expand all / Collapse all and a compact or
 * comfortable card size. Everything stays in the browser; the server only
 * draws the tree. The tree element is positioned from the physical left edge
 * so the same maths holds in right-to-left pages.
 */
const MIN_SCALE = 0.3;
const MAX_SCALE = 2;
const TOP_GAP = 24;

document.addEventListener('alpine:init', () => {
    window.Alpine.data('teamChart', () => ({
        scale: 1,
        x: 0,
        y: 0,
        compact: false,
        dragging: false,
        pointerId: null,
        lastX: 0,
        lastY: 0,
        lastTime: 0,
        vx: 0,
        vy: 0,
        inertia: null,
        wheelHandler: null,

        init() {
            this.wheelHandler = (event) => this.onWheel(event);
            this.$refs.viewport.addEventListener('wheel', this.wheelHandler, { passive: false });
            this.$nextTick(() => requestAnimationFrame(() => this.centerOnTop()));
        },

        destroy() {
            this.stopInertia();
            this.$refs.viewport?.removeEventListener('wheel', this.wheelHandler);
        },

        get percent() {
            return Math.round(this.scale * 100);
        },

        transformStyle() {
            return `transform: translate3d(${this.x}px, ${this.y}px, 0) scale(${this.scale})`;
        },

        /** Bring the top of the tree to the middle of what is visible. */
        centerOnTop() {
            const content = this.$refs.content;
            const viewport = this.$refs.viewport;
            if (!content || !viewport) return;
            const top = content.querySelector('[data-tc-top]');
            this.x = 0;
            this.y = 0;
            this.$nextTick(() => {
                const box = viewport.getBoundingClientRect();
                const rect = (top ?? content).getBoundingClientRect();
                this.x += box.left + box.width / 2 - (rect.left + rect.width / 2);
                this.y += box.top + TOP_GAP - rect.top;
            });
        },

        fit() {
            const content = this.$refs.content;
            const viewport = this.$refs.viewport;
            if (!content || !viewport) return;
            this.stopInertia();
            const width = content.offsetWidth || 1;
            const height = content.offsetHeight || 1;
            const wanted = Math.min((viewport.clientWidth - 32) / width, (viewport.clientHeight - TOP_GAP * 2) / height, 1);
            this.scale = +Math.min(MAX_SCALE, Math.max(MIN_SCALE, wanted)).toFixed(2);
            this.x = (viewport.clientWidth - width * this.scale) / 2;
            this.y = TOP_GAP;
        },

        zoomAt(clientX, clientY, delta) {
            const rect = this.$refs.viewport.getBoundingClientRect();
            const px = clientX - rect.left;
            const py = clientY - rect.top;
            const prev = this.scale;
            const next = Math.min(MAX_SCALE, Math.max(MIN_SCALE, +(prev + delta).toFixed(2)));
            if (next === prev) return;
            const ratio = next / prev;
            this.x = px - (px - this.x) * ratio;
            this.y = py - (py - this.y) * ratio;
            this.scale = next;
        },

        zoomBy(delta) {
            const rect = this.$refs.viewport.getBoundingClientRect();
            this.zoomAt(rect.left + rect.width / 2, rect.top + rect.height / 2, delta);
        },

        expandAll() {
            window.dispatchEvent(new CustomEvent('team-chart-expand'));
        },

        collapseAll() {
            window.dispatchEvent(new CustomEvent('team-chart-collapse'));
        },

        stopInertia() {
            if (this.inertia) cancelAnimationFrame(this.inertia);
            this.inertia = null;
        },

        startInertia() {
            const step = () => {
                this.vx *= 0.9;
                this.vy *= 0.9;
                if (Math.abs(this.vx) < 0.25 && Math.abs(this.vy) < 0.25) {
                    this.inertia = null;
                    return;
                }
                this.x += this.vx;
                this.y += this.vy;
                this.inertia = requestAnimationFrame(step);
            };
            if (Math.abs(this.vx) > 0.4 || Math.abs(this.vy) > 0.4) {
                this.inertia = requestAnimationFrame(step);
            }
        },

        onWheel(event) {
            event.preventDefault();
            this.stopInertia();
            if (event.ctrlKey || event.metaKey) {
                this.zoomAt(event.clientX, event.clientY, event.deltaY < 0 ? 0.06 : -0.06);
                return;
            }
            const factor = event.deltaMode === 1 ? 16 : 1;
            this.x -= event.deltaX * factor;
            this.y -= event.deltaY * factor;
        },

        onPointerDown(event) {
            if (event.button !== 0 || event.target.closest('button, a, input, select, textarea, [data-no-pan]')) return;
            this.stopInertia();
            this.dragging = true;
            this.pointerId = event.pointerId;
            this.lastX = event.clientX;
            this.lastY = event.clientY;
            this.lastTime = performance.now();
            this.vx = 0;
            this.vy = 0;
            this.$refs.viewport.setPointerCapture(event.pointerId);
        },

        onPointerMove(event) {
            if (!this.dragging || event.pointerId !== this.pointerId) return;
            const now = performance.now();
            const dt = Math.max(now - this.lastTime, 1);
            const dx = event.clientX - this.lastX;
            const dy = event.clientY - this.lastY;
            this.x += dx;
            this.y += dy;
            this.vx = (dx / dt) * 16;
            this.vy = (dy / dt) * 16;
            this.lastX = event.clientX;
            this.lastY = event.clientY;
            this.lastTime = now;
        },

        onPointerUp(event) {
            if (!this.dragging || event.pointerId !== this.pointerId) return;
            this.dragging = false;
            if (this.$refs.viewport.hasPointerCapture(event.pointerId)) {
                this.$refs.viewport.releasePointerCapture(event.pointerId);
            }
            this.startInertia();
        },
    }));
});
