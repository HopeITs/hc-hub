# Hub navigation and reports · session addendum to `docs/lifecycle/AGENT.md`

`/hub-nav NNN [slice]` loads `docs/lifecycle/AGENT.md` first, then this file, then `docs/lifecycle/quality-bar.md`, the
prompt. Everything in `docs/lifecycle/AGENT.md` still applies; this file only adds or replaces.

## 1. Sources of truth for this pack (replaces `AGENT.md §1`)
1. `docs/hub-nav/decisions.md` (D1…D21). There is no `contracts.md` for this pack: each prompt's **Contract** section
   is the frozen part. A name, signature or route a prompt fixes is not yours to change.
2. The task prompt `docs/hub-nav/prompts/NNN.md`.
3. Upstream handoffs `docs/hub-nav/handoffs/NNN.md` and the code on `sub_main`.
4. `CLAUDE.md`, `.ai/rules/index.md` and every rule file whose glob matches a path you touch. Read them before plan mode.
5. The old apps, read-only, for behaviour to match: hc-hr (`E:\10-hc-hr\hc_hr` on the reference machine) and
   hc-tracking. Ask the developer for their path if it is not there. Matching hc-hr is the goal wherever a prompt says
   "as in hc-hr": use the `legacy-port-verification` skill.

## 2. Branches, commits, ClickUp (replaces `AGENT.md §2.1` and §7's commit rule only where stated)
- Branch from the latest **`sub_main`**, not `main`: `git fetch origin`, then
  `git switch -c hub-nav/NNN-<slug> origin/sub_main` (step 4 of `/hub-nav`). In an isolated worktree, stay in the
  worktree but still cut this branch there: the worktree's own branch is not from `sub_main`.
- Never commit, push, merge or change ClickUp. The developer does all of them. Put the ClickUp task URL in the handoff header.
- The PR goes to `sub_main`.

## 3. Shared files (central code)
`app/Support/Desk/Destinations.php`, `Panels.php`, `Shortcuts.php` and `resources/views/components/desk/side-nav.blade.php`
serve every module. Change them only where the prompt names the change, keep the change small, and prefer a module
hook (`app/Support/Modules/Contracts/*`, registered in the module's service provider) to a new entry in a central list.

## 4. Running tests on this machine
- Never run the whole suite (it exhausts memory on Windows). Run only the files the prompt names, plus
  `tests/Feature/NavigationTest.php` and `tests/Feature/Desk/DeskRegistrySnapshotTest.php` whenever the sidebar,
  Ctrl+K or the Desk changes:
  `php -d memory_limit=1536M vendor/bin/pest --compact <files>`.
- When a change to destinations, actions or panels is intended, regenerate the Desk snapshot with
  `DESK_SNAPSHOT_UPDATE=1` and read its diff: every line must be explained by the task. Paste the diff summary in the handoff.
- Tests use MySQL `hc_hub_test`. When another agent may be running, use the database name the developer gave you
  (`DB_DATABASE=hc_hub_test_<n>`); never share a test database between two running sessions.
- After PHP changes: `vendor/bin/pint --dirty --format agent`.

## 5. Stop and escalate (adds to `AGENT.md §6`)
- A decision in `decisions.md` does not cover what you need, or two decisions seem to disagree.
- A page would become reachable by someone who cannot open it today (a card, tile or action never widens access).
- The change needs a new permission, a migration, or a change to another module's pages beyond what the prompt names.

## 6. Non-negotiables added for this pack
- **No access widened.** Every card, tile, action and sidebar item is shown by the same rule the page it opens
  enforces, and the page keeps its own gate. A test proves both for at least one role that may and one that may not.
- **Every visible string in `lang/en` and `lang/ar`**, Arabic first-class (RTL, the hub's own wording).
- **Reuse before writing.** Check `x-ui.*`, `x-desk.*` and Flux components before writing one.

## 7. Finish
`AGENT.md §9`, with the handoff written to `docs/hub-nav/handoffs/NNN.md` from `docs/hub-nav/handoffs/_TEMPLATE.md`.
The final chat report is at most 10 lines: files changed, test summary line, snapshot diff summary, deviations, open risks.
