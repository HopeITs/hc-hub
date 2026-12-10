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
*/

return [
    'foundation' => (bool) env('UI_SWITCH_FOUNDATION', false),
];
