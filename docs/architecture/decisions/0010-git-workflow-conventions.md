# ADR-0010: Git workflow without server-side branch protection

- Status: Accepted
- Date: 2026-11-08
- Deciders: developer (Phase 0 checkpoint D6, D7, CO)
- Source: `docs/ai/reports/phase-0.md` §1, §14; master prompt §14, §23.0

## Context

`github.com/amediateam/homi` is private on the free plan: branch protection and required status checks return 403. Two developers and several AI agents (some in parallel worktrees) will commit. The mandate asks for a protected `main`, feature branches, PRs, CODEOWNERS, worktrees, conventional commits and a commit after every phase.

## Decision

Protection by convention and tooling, enforced where we control the tooling:

- `main` receives changes only through PRs; nobody pushes to `main` directly. A local `pre-push` hook (installed by `dev-setup`) refuses pushes to `main`; Claude Code `settings.json` denies `git push` to `main` and force-pushes. What exists of this is listed under "Implementation".
- Branch names: `feat/<area>-<slug>`, `fix/…`, `chore/…`, `docs/…`; phase work uses `chore/phase-<N>-<slug>`.
- Commits: Conventional Commits (`type(scope): subject`), English, one logical change each; AI-authored commits carry the `Co-Authored-By` trailer the tooling adds.
- CI runs on every PR and on `main`; a red CI is treated as blocking even though GitHub cannot enforce it.
- `.github/CODEOWNERS`: `@amediateam` owns `backend/database/migrations/`, `backend/composer.*`, `frontend/pnpm-lock.yaml`, `frontend/packages/`, `infra/`, `.claude/`, `.ai/`, `docs/api/`; a second owner is added when the second developer's login is known.
- Parallel agents work in separate `git worktree`s under `.worktrees/` (gitignored), one worktree = one agent = one task contract; only the coordinator merges.
- Destructive Git operations (`reset --hard`, `clean -f`, `push --force`, history rewrites on shared branches) require explicit human approval.
- Revisit this ADR if the organisation moves to a paid GitHub plan: enable branch protection + required checks and keep everything else.

## Consequences

- Phase 0 landed as PR from `chore/phase-0-discovery`; Phase 1 continues on `chore/phase-1-foundation`.
- Scaffolding (`backend/`, `frontend/`) is committed in Phase 1 on a branch after the pnpm conversion (ADR-0004).
- `scripts/git/install-hooks.sh` installs `pre-push` and `pre-commit` (see below).

## Implementation (2026-12-24, HANDOFF T10)

- `scripts/git/install-hooks.sh` copies the hooks of `scripts/git/hooks/` into the hooks directory that all worktrees of a clone share. `make dev-setup` runs it, `make git-hooks` runs it alone (also after a change of a hook), `--check` reports the state (`make dev-check` shows a missing or outdated hook as a warning) and `--uninstall` removes them. It never overwrites a hook that is not ours. Tests: `python3 scripts/git/test_hooks.py`, also in `tooling.yml`.
- `pre-push` refuses any push whose remote ref is `refs/heads/main`: by name, by refspec (`HEAD:main`), forced or a deletion. The only way past it is git's `--no-verify`, which is for the first developer's documented exceptions.
- `pre-commit` runs Pint in test mode over the staged content of the staged PHP files of `backend/`. A linked worktree without `vendor/` uses the Pint of the main checkout; without any Pint the hook prints a notice and lets the commit pass, and CI still checks the style.
- Not in the hook: gitleaks, which was not approved. CI scans for secrets with `scripts/security/scan-secrets.sh`.
- Claude Code: `.claude/settings.json` asks before `git push --force` and `git push -f`. It denies the plain spellings of a push to `main` (`git push <remote> main`, `<ref>:main`, `refs/heads/main`); a bare `git push` on `main`, `git -C … push` and `+main` pass those patterns, and the `pre-push` hook stops them.
- Limits: the hooks protect only a clone in which they were installed. GitHub itself still accepts a push to `main`.
- Session handoffs go through a PR as well. Some were committed straight to `main` (for example `6c5e7400`); how it is done now is in `docs/handoff/parallel-work.md` §2.

## Alternatives considered

- Paid GitHub plan — deferred; revisit when budget allows.
- Public repository — rejected: infrastructure details and product code would be exposed. (Found public on 2026-12-24; the
  developer leaves it open for now and closes it later, [launch checklist](../../launch/checklist.md) line 14a.)
- Direct commits to `main` — rejected: parallel agents would collide; the mandate requires review.
