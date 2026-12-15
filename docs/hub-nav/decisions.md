# Hub navigation and reports · decisions

Agreed with the product owner on 2026-12-15, while reviewing the HR navigation brief
(`docs/hub-unification/08-navigation-paths.md` §4). **Do not re-decide.** A prompt that needs something these do not
answer stops and asks (`docs/hub-nav/AGENT.md §5`).

## The hub is one block
- **D1.** The hub is one application, not "HR + Tracking". Pages that share a name (programs, centers, reports, settings,
  activity) share the name only: their content differs, so they are told apart, never merged.
- **D2.** Old hc-hr URLs get no redirects: nobody used hc-hr, so there are no old links to keep. The `/hr/...` URL
  prefix stays as it is.

## Reports
- **D3.** The hub gets ONE place for the system's reports and statistics, built to grow: more reports and statistics
  will be added later, by any module.
- **D4.** The Report Tracker (`active-reports.index`) stays as it is and separate. It is MEAL's and the managers' tool
  for the reports they write; it is not the system reports place, and nothing is merged into it.
- **D5.** Shape of the reports place: one catalog every module adds its reports to (like `DestinationSource`), one
  card per report, each card gated by its own permission. A card is only a way in: the page it opens keeps its own gate.
- **D6.** Day one of the reports place holds three cards: Staff analytics (D7), the Monthly Matrix and Media
  statistics. The Matrix leaves the Monitoring & Evaluation sidebar group; Media statistics leaves My work.
- **D7.** HR statistics (`hr.statistics.*`) and HR reports (`hr.reports.*`) become ONE page with one sidebar item,
  named **"Staff analytics" / "تحليلات الكادر"**. Overview numbers on top, one card per question below: the six HR
  reports, contracts per program, salaries (HR roles only, as today), the full general breakdown.
- **D8.** The leave question asked twice today ("never requested annual leave" in General statistics, and "not taking
  their leave" = nothing after 90 days of service in the Leave report) gets ONE definition and ONE home: the Leave report.
- **D9.** The Monthly Matrix keeps its three status buttons (Report not sent / Waiting for approval / Up to date) as they are.
- **D10.** Media statistics moves in as one page (one card); it is not split.

## HR menu
- **D11.** Policies has its sidebar item, for HR and the general manager only. **Done** (PR #3).
- **D12.** Checklists "to deliver" / "to return" get no new sidebar items: they are already tabs of the Checklists
  page. Each tab shows its pending count.
- **D13.** Team contracts: unchanged. The Contracts page already shows a line manager only their team's contracts.

## Quick actions and Desk
- **D14.** hc-hr's five "New ..." actions come to the hub, in Ctrl+K and as Desk tiles, each shown only to who may
  use it, by hc-hr's rules (`app/Support/Navigation.php`, `newActions()`):
  | Action | Shown when | Opens |
  |---|---|---|
  | New leave | `leaves.create` + `leaves.view-own` | `hr.leave.index` |
  | Leave for an employee | `leaves.create` + `leaves.view-all` + HR or super admin | `hr.leave.team` |
  | New employee | `employees.create` | `hr.employees.index` |
  | New contract | `contracts.create` + may see salaries | `hr.contracts.index` |
  | New news post | `news.create` | `hr.news.index` / `hr.news.create` |
- **D15.** Modules register their own actions through a module hook (like `DestinationSource`), so HR (and later
  Media requests' "new request") stop growing the central `App\Support\Desk\Shortcuts::Actions` list.
- **D16.** A "Request leave" card on the Desk, as hc-hr's: it asks only the leave type (each with its days left) and the
  dates, then opens the one full leave form with those filled in. Nothing is sent from the card.

## Recruitment
- **D17.** An interview can be booked from the interviews calendar, as in hc-hr: click a day, pick the campaign and the
  application, the form opens with the day filled in, and saving returns to the calendar on the interview's month.
  Booked from anywhere else, saving still opens the interview page.

## Pages with the same name on both sides (decided 2026-12-15, after N01–N07)
- **D18.** ONE activity log: the hub's (`activity.index`). HR's "Activity archive (before the hub)" page
  (`hr.activity.index`, the read-only `hr_activity_log`) goes, but its data is NOT dropped: its rows join the hub's log.
  The usage statistics hc-hr showed above its log (total, top users, per day, per hour, per city, inactive users) stay;
  the hub already has them (`App\Support\ActivityReport`, `/activity?report=1`).
- **D19.** ONE "Cities" page, in Administration (`admin.cities.index`), holding everything: the coverage map, the MEAL
  officer and the center officers per city, AND HR's fields (names, 3-letter slug, ID-card code, HR hotline, on/off).
  Each part is shown and edited only by who may (national HR every governorate, regional HR its own, as HR's tab does
  today). The "Cities" tab of HR settings goes.
- **D20.** ONE "Centers" page (`centers.index`); changes still go through the proposal. Each center card also shows HR's
  facts (working hours, positions, current headcount) to who may see them (regional HR its own governorates). HR's
  centers page (`/hr/centers`) goes.
- **D21.** ONE "Settings" place in Administration, built like the reports place (D5): one card per setting, each module
  adds its own, each card gated by its own permission, ONE sidebar item instead of the scattered ones. Tracking's
  admin pages (sectors, risk library, evidence types, narrative questions) and HR settings' tables (departments,
  contract types, leave types, annual leave rules, job levels, termination reasons, checklist items, course categories)
  become its cards. Personal settings (security, notifications, under "You") are not part of it. Cities and Centers
  stay their own pages (D19, D20).
- Programs are already one list (`/hr/programs` redirects to `/programs`), and the team calendar already folds under the
  calendar: nothing to do.
