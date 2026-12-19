# Notes for agents

How the project works is in `README.md`.

## One site, one folder (the owner's rule, 2026-12-19)

It comes before any other instruction in this repository or in a task brief:

- **One WordPress site.** Work and test on the one existing development site of this project. Never create another WordPress site or a copy of one: not for a test, not for CI, not for a second agent.
- **One folder.** Everything a task needs or produces (briefs, notes, reports, logs, scripts, screenshots, scratch files) stays inside this repository, in a git-ignored folder when it must not be committed. No work folders elsewhere on the machine. Remove scratch files when the task is done.
- **One writer.** One agent changes this repository at a time; others may read and review.
- **Parallel work only when the owner asks for it**, for that job only. Then each agent gets a git worktree in `.worktrees/<branch>` (git-ignored) without a site of its own and runs the code checks there. The main checkout, in the development site, is where branches are merged and tested in the browser, one at a time. Remove a worktree once its branch is merged.
- **Small checks often, the full suite once.** After a change: the code checks and the tests of what changed. The full suite runs once, before a release.
- If this stands in the way of a task, stop and ask the owner. Permission for an exception ends with that job: do not write it into a brief for another agent.
