---
paths:
  - '**'
---

# Git branches

## Every task starts on its own branch, cut from the latest sub_main
`sub_main` is the team's base branch (product owner, 2026-12-15). Before writing anything for a task: `git fetch origin`, then
`git switch -c <type>/<short-slug> origin/sub_main` (or `git switch sub_main && git pull` first, then `git switch -c ...`).
A later slice of the same task re-uses that task's branch. The pull request goes back into `sub_main`, never `main`.

In a worktree, do the same inside it: a worktree's own branch (`claude/...`) was cut from wherever its session started, so it
is not a base. `git switch sub_main` fails there when `sub_main` is checked out elsewhere; `origin/sub_main` always works.

Never start a task on a branch someone else works on (such as `edits-by-hikmat`), on an old feature branch, or on `main`.
If the branch you are on is not new and was not cut from today's `sub_main`, stop and cut a new one; a prompt pack that
still says "from `main`" is out of date on this point.
