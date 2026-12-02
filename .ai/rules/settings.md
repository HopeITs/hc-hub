---
paths:
  - '{modules/Tracking/resources/views/pages/admin/**,modules/Hr/resources/views/pages/settings/**}'
---

# Settings

## Settings page template (reference: evidence types)
A settings page is x-desk.register (one primary create action) → a list partial of x-ui.panel rows → empty state → a create/edit modal partial → a confirm-modals partial. Each row shows at most two visible icons; edit, (de)activate and delete go in a row x-ui.action-menu icon-only with delete last in the `danger` slot. Inactive state is an x-ui.chip; row titles use type-heading. Reference: modules/Tracking/resources/views/pages/admin/⚡evidence-types.blade.php + _evidence-types-list.blade.php (UI 3.4, 82aba616).
