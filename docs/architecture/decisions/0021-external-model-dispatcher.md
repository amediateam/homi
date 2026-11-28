# ADR-0021: External model dispatcher for delegated tasks

- Status: Proposed
- Date: 2026-11-29
- Deciders: first developer (request of 2026-11-28; merged on his instruction on 2026-11-29, before the second developer reviewed it)
- Source: the pull request that adds `scripts/ai/`; `scripts/ai/README.md`

## Context

The lead Claude Code session spends its quota on work another model can do: an independent review of a diff,
reading a large amount of code. Codex and Antigravity (Gemini) are installed, but each has its own quota, and a
quota that runs out stops the work until a person switches tools. Started by hand, these CLIs run with the
developer's full rights: the hooks of `.ai/hooks` and the permission lists of `.claude/settings.json` do not
apply to them (`docs/handoff/environment.md` §4), and neither the brief nor the answer is kept.

## Decision

`scripts/ai/run.py` is the one way the lead session hands a task to an external AI CLI.

- **Roles and chains.** `review`, `research`, `mechanical`, `complex` each have an ordered chain in
  `scripts/ai/routing.json`. A provider out of quota, switched off or not installed is skipped. A chain entry
  `claude:<agent>` ends the run with exit code 75, and the lead starts that agent itself.
- **Technical limits, not instructions.** Three access modes — `isolated`, `repo-read`, `repo-write` — map to
  a Codex permission profile and to Antigravity sandbox settings. In every mode the network is off, the home
  directory is closed and the secret list (`.env*`, `envprod*`, `key.md`, keys, `backend/storage`) is closed.
  CLI bypass flags are never used.
- **Writing is explicit.** An external CLI writes only with `--write`, one writer per checkout. The writing
  chains start with a Claude agent, because an external model cannot run the tests in its sandbox.
- **Delegates never commit or push.** The lead accepts their work by the diff and by its own run of the gates.
- **Personal state stays personal.** Quotas, switched-off providers and own chains live in `~/.ai-run/` on
  each machine, never in the repository.
- **No project texts in the script.** Everything HOMI-specific is in the `project` block of `routing.json`.
  The same `run.py` serves the first developer's other repositories; change it there and copy it, do not
  fork it here.

## Consequences

- Reviews and large reads move off the lead's quota; one provider's quota no longer stops the work.
- An external model cannot run PostgreSQL, Redis or anything on the network, so code it wrote is unverified
  until the lead runs `composer ci:check` / `pnpm test`.
- git inside the sandbox runs without the developer's global git config and does not work in a linked
  worktree; `--diff` is taken by the script outside the sandbox and is not affected.
- Checked on macOS only. A real Codex answer is not verified until its quota resets (2026-12-03); what was
  verified is listed in `scripts/ai/README.md`.
- `scripts/ai/test_run.py` runs in the `tooling` workflow.

## Alternatives considered

- Starting the CLIs by hand — rejected: no permission profile, no fallback on a quota, no record of the task.
- Opening the network so delegates can run tests — rejected for now: with the network on, push, ssh and
  deploys become technically possible. Revisit if a localhost-only rule proves enforceable in both CLIs.
- Waiting for the per-agent adapters of Phase 4 — they solve another problem: adapters give other agents
  HOMI's rules, the dispatcher starts them with limited rights.
