{{--
    A Desk tab whose session ran out lands here: sign in again on the whole window, not inside the tab.
    A frame My desk only pre-loads on hover (.dk-tabframe-warm, desk-tabs.js warmUp) waits until the click
    adopts it: hovering a page behind RequirePassword (Security) must not take the whole window away.
--}}
<script>try { if (window.top !== window.self && window.top.location.origin === window.location.origin) { const leave = () => window.top.location.replace(window.location.pathname); const frame = window.frameElement; if (frame && frame.classList.contains('dk-tabframe-warm')) { new MutationObserver((changes, watcher) => { if (! frame.classList.contains('dk-tabframe-warm')) { watcher.disconnect(); leave(); } }).observe(frame, { attributes: true, attributeFilter: ['class'] }); } else { leave(); } } } catch (e) {}</script>
