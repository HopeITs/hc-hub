---
name: uat-media-requests
description: Run the user-story test scenarios for the Media Requests module (requester, program manager, media manager, media team member) against HC-Hub and report pass/fail per scenario. Use when asked to test, UAT or verify Media Requests, or ClickUp task "M15 · User testing and retiring the old app".
---

# UAT: Media Requests (module `modules/MediaRequests`)

Source: ClickUp list "HC-Hub Media Requests", task M15, and the M14 review. Four actors, by permission (`config/access-control.php`):

| Actor | Role in code | Permissions |
|---|---|---|
| Requester | any role, e.g. `'Team Member'` | `media-requests.view-own`, `.create` |
| Program manager | `'Managers'`, and `programs.manager_id` of the request's program | + `media-requests.approve` |
| Media team member | `'Media Team'` | + `media-requests.work` |
| Media manager | `'Media Manager'` (stand-ins: `'General Manager'`, Super Admin) | manage, view-log, export, and `work`; General Manager has no `work` |

Services (`modules/MediaRequests/config/media-requests.php`): design `001`, photo `002`, video `003`, LinkedIn `004`, HC_PACK `000`. Statuses: `Modules\MediaRequests\Enums\MediaRequestStatus`.

## How to run
1. Read `.ai/rules/index.md` and the rule files for the paths involved.
2. Automated pass: for each scenario, `Grep` `tests/Feature/MediaRequests` for coverage and run it: `php artisan test --compact <file> --filter=<name>`. Run from the main checkout, not from a worktree that links `vendor` (the bootstrap breaks there).
3. A scenario with no test is **NOT COVERED**. List proposed gap tests and wait for approval before writing them.
4. A scenario that fails because the app is wrong is a **DEFECT**: report it, do not bend the test. Do not change code unless asked.
5. Browser pass (layout, RTL, wording): Arabic and English, desktop and phone width. **Never** click Livewire actions on a dev port: it writes to the real dev DB. Read-only inspection, unless the owner names a throwaway database.
6. Report a table: ID, scenario, actor, result (PASS / FAIL / NOT COVERED), evidence. Do not post to ClickUp unless asked.

## Scenarios

### Full request per service
- **MR-01** ✅ Design: requester submits → program manager approves → media manager approves → team member claims, works, sends for internal review → requester reviews and accepts → delivered. Files: brief on submit, draft, result.
- **MR-02** ✅ Photo: same path with shoot date and time; lead-time warning shows when the date is too close.
- **MR-03** ✅ Video: same path through production to delivery; duration, orientation, voiceover and subtitles are kept and shown.
- **MR-04** ✅ LinkedIn: submit → approvals → text review → publishing → delivered.
- **MR-05** ✅ HC_PACK: request goes straight to delivery; the requester downloads the pack files.
- **MR-06** ✅ Request on behalf of another person: the other person sees it under their own requests and gets the notifications.

### Side paths
- **MR-07** ✅ Rejection: program manager rejects with a reason; requester sees the reason; request is closed.
- **MR-08** ✅ Request for information: team asks, requester answers, the request returns to the step it left.
- **MR-09** ✅ Hold and resume: the request returns to the step it left; reminders stop while on hold.
- **MR-10** ✅ Cancel: requester cancels own open request; a delivered request cannot be cancelled.
- **MR-11** ✅ Edit before approval; changing the program reroutes the approval to the new program's manager.
- **MR-12** ✅ Requester asks for changes at review; the work returns to the team member.

### Who sees what
- **MR-13** 🚫 Requester sees only own requests: index, show and file download of another person's request are forbidden by direct URL.
- **MR-14** 🚫 Requester cannot open approvals, board, stats, log; cannot manage HC_PACK files.
- **MR-15** ⚠ Program manager sees and approves only requests of the programs they manage.
- **MR-16** ✅ Team member sees the board and stats (`viewTeam`), claims an unclaimed request; cannot approve for a program or open the log.
- **MR-17** ✅ Media manager approves, reassigns, opens log and exports, adds/replaces/removes HC_PACK files.
- **MR-18** ⚠ A step out of order (e.g. deliver before approval) is refused for every actor.
- **MR-19** ✅ Delivered jpg/png results appear in the showcase for any signed-in user; other files do not.

### Hub integration
- **MR-20** ✅ Sidebar shows Media Requests entries by permission; Desk cards (my requests, waiting on me, team workload) show the right counts per actor.
- **MR-21** ✅ Each step notifies the next owner in the hub's notifications; the link opens the request.
- **MR-22** ✅ Hub search finds a request by reference and title, limited to what the user may see.
- **MR-23** ✅ Daily reminder and review alert are scheduled (`php artisan schedule:list`) and skip closed and held requests.
- **MR-24** ✅ Every step is written to the activity log; the module log page shows it.
- **MR-25** ✅ Proofreader on text fields corrects the text; the daily limit stops further calls with a clear message.
- **MR-26** ✅ Arabic RTL and English: every page reads correctly, no missing translation keys, one term for the media team throughout.

### Import (owner runs)
- **MR-27** ✅ `media-requests:import-sheet <csv> --map=<json> --dry-run` reports counts and unmatched people/programs and writes nothing.
- **MR-28** ✅ The real import creates the same count; running it twice creates no duplicates; no request is left without a requester (**stop and escalate** if one is).

## Retiring the old app (owner's word needed for every step)
1. All scenarios pass; open M14 decisions are answered.
2. Back up the hub database. Export the sheet as CSV, dry-run, complete the map file, run the real import, compare counts with the sheet.
3. Give roles to the real media team and managers; check each sees the right pages.
4. Announce the change. Make the sheet read-only. Put the old app in maintenance mode with a link to the hub.
5. After two quiet weeks (no new request in the old app or the sheet): archive the old repository, remove its scheduled jobs and server configuration.
6. Never delete the old database or the sheet.
