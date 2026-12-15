---
description: Run one task (or slice) of the hub navigation and reports pack
argument-hint: NNN [slice]
---
You are starting hub-nav task `$ARGUMENTS`. The first word is the task id (e.g. N03); the optional second word is the slice number (default 1).

1. Read `docs/lifecycle/AGENT.md`, then `docs/hub-nav/AGENT.md`, and follow both for the whole session. Where they differ, `docs/hub-nav/AGENT.md` wins.
2. Read `docs/hub-nav/decisions.md`, then `docs/lifecycle/quality-bar.md`.
3. Read the prompt `docs/hub-nav/prompts/<task id>.md`. If it has slices, work **only** on the requested slice.
4. Cut the task's branch from the latest `sub_main`, before anything else touches the files:
   - Slice 1: `git status` must be clean (if not, report it and stop). Then `git fetch origin` and
     `git switch -c hub-nav/<task id>-<slug> origin/sub_main`. Do this in a worktree too: a worktree's own branch was cut
     from wherever its session started, not from `sub_main`, so never build on it.
   - A later slice: `git switch hub-nav/<task id>-<slug>` (the branch slice 1 made). If it does not exist, report it and stop.
   - Run `git log --oneline -1` and say which branch and base you are on before going on.
5. Read every upstream handoff the prompt lists (`docs/hub-nav/handoffs/`).
6. Read `.ai/rules/index.md` and every rule file whose glob matches a path the prompt touches.
7. Run the prompt's **Start state** checks. If any fails, report it and stop.
8. Enter plan mode and present the plan (`docs/lifecycle/AGENT.md §3`). Do not edit files before approval.

If the prompt file does not exist, list `docs/hub-nav/prompts/` and stop.
