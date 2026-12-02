---
paths:
  - '{resources/views/pages/**/⚡index.blade.php,modules/*/resources/views/pages/**/⚡index.blade.php,modules/*/resources/views/pages/**/_index-*.blade.php}'
  - '{resources/views/pages/**/⚡show.blade.php,modules/*/resources/views/pages/**/⚡show.blade.php,modules/*/resources/views/pages/**/_show-*.blade.php}'
  - '{resources/views/pages/**/⚡form.blade.php,modules/*/resources/views/pages/**/⚡form.blade.php,modules/*/resources/views/pages/**/_form-*.blade.php}'
---

# Resources Views Pages

## List page template (reference: hr employees index)
A list page is x-desk.register → filter bar → x-ui.data-table (or a card list) → x-ui.empty-state → x-ui.pager (never raw flux:pagination) with a loading skeleton via data-table `loading-target` naming the filters and pager actions. Status flags are x-ui.chip / enum badges, not hand-styled spans; no `!` width overrides on <th>. Reference: modules/Hr/resources/views/pages/employees/⚡index.blade.php + _index-table.blade.php (UI 3.1, 4acd3fe6).

## Detail page template (reference: funding agreement show)
A detail page is x-ui.detail-header (breadcrumb naming the record, status chip/enum badge, at most 1 primary + 2 secondary actions; the rest in the `menu` slot, destructive in `menuDanger`) → summary tiles → x-ui.relation-tabs → panels. The tab is a #[Url] property validated against a TABS const (unknown → first tab), and each tab's body is a _show-<tab> partial rendered only for the active tab, so deep links to a section must carry ?tab=. Reference: modules/Tracking/resources/views/pages/funding-agreements/⚡show.blade.php (UI 3.2, a1fafbdb).

## Form page template (reference: hr contract form)
A full-page form is x-ui.detail-header → x-ui.form-section groups (each passes `:fields` listing its wire:model paths so the section flags its own errors) → sticky save bar + x-ui.unsaved-guard on the bound properties. Errors sit under the field (role="alert"); long groups live in _form-<group> partials. Shared components only: no raw <input>/<button>, arbitrary text-[..] or `!` overrides. Reference: modules/Hr/resources/views/pages/contracts/⚡form.blade.php (UI 3.3, e14792ff).
