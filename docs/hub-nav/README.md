# Hub navigation and reports · prompt pack

Where it comes from: the HR navigation brief (`docs/hub-unification/08-navigation-paths.md` §4), reviewed with the
product owner on 2026-12-15. What was decided is in [`decisions.md`](decisions.md). Policies in the sidebar (D11) is
already done (PR #3). N08–N11 come from the same day's review of the pages that share a name on both sides (D18–D21).

Run a task with `/hub-nav NNN [slice]`. The command loads `docs/lifecycle/AGENT.md`, then [`AGENT.md`](AGENT.md)
(addendum), [`decisions.md`](decisions.md), `docs/lifecycle/quality-bar.md`, the prompt and its upstream handoffs.
Handoffs go to `handoffs/NNN.md`. Branch from `sub_main`; the PR goes to `sub_main`.

| Order | Prompt | Model | Group | Needs | Size | ClickUp |
|---|---|---|---|---|---|---|
| 1 | [N01](prompts/N01.md) The reports place: one catalog every module adds cards to | opus | A | — | M | — |
| 2 | [N02](prompts/N02.md) Staff analytics: HR statistics and HR reports become one page | opus | B | — | L · 2 slices | — |
| 3 | [N03](prompts/N03.md) The first three cards: Staff analytics, Monthly Matrix, Media statistics | sonnet | C | N01, N02 | M | — |
| 4 | [N04](prompts/N04.md) Checklists: pending counts on the "to deliver" and "to return" tabs | sonnet | D | — | S | — |
| 5 | [N05](prompts/N05.md) HR's five quick actions, through a module hook | opus | E | — | M · 2 slices | — |
| 6 | [N06](prompts/N06.md) "Request leave" card on the Desk | sonnet | F | — | M | — |
| 7 | [N07](prompts/N07.md) Book an interview from the interviews calendar | sonnet | G | — | L · 2 slices | — |
| 8 | [N08](prompts/N08.md) One activity log: HR's old log joins the hub's | opus | H | — | M · 2 slices | — |
| 9 | [N09](prompts/N09.md) One Cities page: HR's city fields join the Administration page | sonnet | I | — | M | — |
| 10 | [N10](prompts/N10.md) One Centers page: HR's facts on each center card | sonnet | J | — | M | — |
| 11 | [N11](prompts/N11.md) One Settings place: every module's settings as cards | opus | K | N01, N09, N10 | L · 2 slices | — |

**Parallel rules.** N01, N02, N04, N05, N06, N07, N08, N09 and N10 can start at once, each in its own worktree. N03
waits for N01 and N02 to be merged into `sub_main`; N11 waits for N01, N09 and N10.
- N09 and N10 both touch `modules/Hr/resources/views/pages/settings/⚡index.blade.php` (the cities tab, the centers
  button): expect a small merge conflict there.
- N01 and N05 both add a pair of methods to `app/Support/Modules/ModuleRegistry.php`: expect a small merge conflict;
  whoever merges second resolves it.
- N02 and N03 both change `modules/Hr/Support/Desk/HrDestinations.php`: never in parallel (N03 already waits).
- Every task that changes the sidebar, Ctrl+K or the Desk regenerates `tests/Feature/Desk/fixtures/desk-registry-snapshot.json`.
  Two branches that both regenerate it conflict on it: the second to merge rebases on `sub_main` and regenerates it again.

**Gates.** One PR per task into `sub_main`, reviewed by a second developer. The full suite runs (in batches, by the
developer) before the last task of the pack is merged.

## How a prompt is built
Goal (the outcome) → Sources of truth (reading order) → Start state (checks before plan mode) → Contract (frozen names)
→ Rules → Slices → Build order (test file first) → Definition of done (named test files, pasted output) → Stop and
escalate → Do not.
