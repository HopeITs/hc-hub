<?php

/*
|--------------------------------------------------------------------------
| UI unification switches (docs/hub-unification/08-ui-unification.md, D14)
|--------------------------------------------------------------------------
|
| Each part of the move to hc-hr's look lands on main switched off, and is
| switched on from .env once it is accepted. A switch is removed, with the
| old look behind it, when its part is final.
|
| foundation: hc-hr's colours (light and dark), palette lock and component
| look across every page (phase 2). On, the layouts put the `ui-hr` class on
| <html>, and every phase 2 rule is scoped under it.
|
| shell: hc-hr's keyboard shortcuts and the rest of the page frame that is
| not the sidebar, the header or the home page (phase 3; those three are
| ported straight onto main, decided 2026-12-10).
|
| tracking: the Tracking pages moved onto hc-hr's own components (x-button,
| x-card, x-status, x-tag, x-ic), page by page (phase 6). Each moved page
| reads this switch and keeps its old markup while it is off.
|
| media: the Media Requests pages moved onto the same hc-hr components
| (phase 7), page by page, in the same way.
|
*/

return [
    'foundation' => (bool) env('UI_SWITCH_FOUNDATION', false),
    'shell' => (bool) env('UI_SWITCH_SHELL', false),
    'tracking' => (bool) env('UI_SWITCH_TRACKING', false),
    'media' => (bool) env('UI_SWITCH_MEDIA', false),
];
